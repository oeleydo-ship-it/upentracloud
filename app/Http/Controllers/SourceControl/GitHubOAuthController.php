<?php

declare(strict_types=1);

namespace App\Http\Controllers\SourceControl;

use App\Domains\Audit\Services\AuditLogger;
use App\Domains\Audit\Services\SecurityEventRecorder;
use App\Domains\SourceControl\Models\SourceControlAccount;
use App\Domains\SourceControl\Services\GitHubAccounts;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\AbstractProvider;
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
    ) {}

    public function show(Request $request): Response
    {
        $account = $this->accounts->for($this->user($request));

        return Inertia::render('settings/github', [
            'github' => $account === null ? null : [
                'username' => $account->username,
                'connectedAt' => $account->created_at?->toIso8601String(),
            ],
        ]);
    }

    public function redirect(): SymfonyRedirect
    {
        /** @var AbstractProvider $driver */
        $driver = Socialite::driver('github');

        return $driver->setScopes(['repo', 'admin:repo_hook'])->redirect();
    }

    public function callback(Request $request): RedirectResponse
    {
        $user = $this->user($request);

        try {
            /** @var GitHubUser $gitHub */
            $gitHub = Socialite::driver('github')->user();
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

        $this->audit->record('github.connected', null, ['username' => $gitHub->getNickname()]);
        $this->security->record('github.connected', $user, ['username' => $gitHub->getNickname()]);
        Inertia::flash('toast', ['type' => 'success', 'message' => "GitHub connected as {$gitHub->getNickname()}."]);

        return redirect()->intended('/settings/github');
    }

    public function destroy(Request $request): RedirectResponse
    {
        $user = $this->user($request);
        $account = $this->accounts->for($user);

        if ($account !== null) {
            $account->delete();
            $this->audit->record('github.disconnected', null, ['username' => $account->username]);
            $this->security->record('github.disconnected', $user, ['username' => $account->username]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => 'GitHub disconnected. Existing apps keep deploying with their own deploy keys.']);

        return back();
    }

    private function user(Request $request): User
    {
        /** @var User */
        return $request->user();
    }
}
