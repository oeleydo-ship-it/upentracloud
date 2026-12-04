<?php

declare(strict_types=1);

namespace App\Http\Controllers\SourceControl;

use App\Domains\Applications\Models\Application;
use App\Domains\Audit\Services\AuditLogger;
use App\Domains\Audit\Services\SecurityEventRecorder;
use App\Domains\SourceControl\Models\SourceControlAccount;
use App\Domains\SourceControl\Services\GitHubAccounts;
use App\Domains\SourceControl\Services\GitHubOAuth;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use Inertia\Response;
use Laravel\Socialite\Two\User as GitHubUser;
use Symfony\Component\HttpFoundation\RedirectResponse as SymfonyRedirect;
use Throwable;

/** Connects a user's GitHub account with OAuth (scopes: repo, admin:repo_hook). State is checked by Socialite. */
class GitHubOAuthController extends Controller
{
    public function __construct(
        private readonly GitHubAccounts $accounts,
        private readonly AuditLogger $audit,
        private readonly SecurityEventRecorder $security,
        private readonly GitHubOAuth $oauth,
        private readonly GitHubSignInController $signIn,
    ) {}

    /** Session key: which flow the GitHub callback finishes ("connect" or "login"). */
    public const INTENT = 'github.oauth_intent';

    public function show(Request $request): Response
    {
        $account = $this->accounts->for($this->user($request));

        return Inertia::render('settings/github', [
            'available' => $this->oauth->repositoriesEnabled(),
            'github' => $account === null ? null : [
                'username' => $account->username,
                'connectedAt' => $account->created_at?->toIso8601String(),
            ],
            // Apps in the current team that deploy from GitHub, for the disconnect warning.
            'githubApps' => Application::query()->where('repository_provider', 'github')->count(),
        ]);
    }

    public function redirect(Request $request): SymfonyRedirect|RedirectResponse
    {
        if (! $this->oauth->repositoriesEnabled()) {
            Inertia::flash('toast', ['type' => 'error', 'message' => $this->oauth->isConfigured()
                ? 'Connecting GitHub is turned off on this platform.'
                : "GitHub isn't set up on this platform yet. A super admin adds it in Admin → Settings → GitHub."]);

            return back(fallback: '/settings/github');
        }

        // Come back to where the button was (only same-site paths), e.g. the New app page.
        $next = $request->query('next');
        if (is_string($next) && str_starts_with($next, '/') && ! str_starts_with($next, '//') && ! str_contains($next, '\\')) {
            $request->session()->put('url.intended', url($next));
        }

        $request->session()->put(self::INTENT, 'connect');

        $driver = $this->oauth->driver()->setScopes(GitHubOAuth::REPOSITORY_SCOPES);

        // Reconnecting keeps the account. A first connect, a connect after "Disconnect", or
        // "Use a different account" shows GitHub's account chooser instead of silently
        // reusing whoever is signed in to github.com.
        if ($request->boolean('switch') || $this->accounts->for($this->user($request)) === null) {
            $driver->with(['prompt' => 'select_account']);
        }

        return $driver->redirect();
    }

    /** The one callback for both flows: guests who started "Continue with GitHub" sign in, others connect. */
    public function callback(Request $request): RedirectResponse
    {
        $intent = $request->session()->pull(self::INTENT);

        if ($intent === 'login' && Auth::guest()) {
            return $this->signIn->callback($request);
        }

        if (Auth::guest()) {
            return redirect()->route('login');
        }

        $user = $this->user($request);

        try {
            /** @var GitHubUser $gitHub */
            $gitHub = $this->oauth->driver()->user();
        } catch (Throwable $e) {
            report($e);
            Inertia::flash('toast', ['type' => 'error', 'message' => "GitHub didn't confirm the connection. Try again."]);

            return redirect('/settings/github');
        }

        SourceControlAccount::query()->updateOrCreate(
            ['user_id' => $user->id, 'provider' => 'github'],
            [
                'provider_user_id' => (string) $gitHub->getId(),
                'username' => (string) $gitHub->getNickname(),
                'token' => $gitHub->token,
                'scopes' => implode(',', $gitHub->approvedScopes),
            ],
        );

        // Lets this GitHub account sign in here too, unless another user already uses it.
        if ($user->github_id === null && ! User::query()->where('github_id', (string) $gitHub->getId())->exists()) {
            $user->forceFill(['github_id' => (string) $gitHub->getId()])->save();
        }

        $this->audit->record('github.connected', null, ['username' => $gitHub->getNickname()]);
        $this->security->record('github.connected', $user, ['username' => $gitHub->getNickname()]);
        Inertia::flash('toast', ['type' => 'success', 'message' => "GitHub connected as {$gitHub->getNickname()}."]);

        return redirect()->intended('/settings/github');
    }

    public function destroy(Request $request): RedirectResponse
    {
        $user = $this->user($request);
        $account = $this->accounts->for($user);

        $revoked = true;

        if ($account !== null) {
            // Revoke at GitHub first (best effort), then forget the token here either way.
            $token = $this->accounts->token($account);
            $revoked = $token !== null && $this->oauth->revokeGrant($token);

            $account->delete();
            $this->audit->record('github.disconnected', null, ['username' => $account->username, 'revoked_at_github' => $revoked]);
            $this->security->record('github.disconnected', $user, ['username' => $account->username, 'revoked_at_github' => $revoked]);
        }

        $message = 'GitHub disconnected. Existing apps keep deploying on push with their own deploy keys and webhooks.';
        if (! $revoked) {
            $message .= " GitHub didn't confirm revoking Upentra's access: remove it at github.com/settings/applications.";
        }

        Inertia::flash('toast', ['type' => $revoked ? 'success' : 'warning', 'message' => $message]);

        return back(fallback: '/settings/github');
    }

    private function user(Request $request): User
    {
        /** @var User */
        return $request->user();
    }
}
