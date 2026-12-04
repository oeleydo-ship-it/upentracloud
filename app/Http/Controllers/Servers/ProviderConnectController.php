<?php

declare(strict_types=1);

namespace App\Http\Controllers\Servers;

use App\Domains\Platform\Services\PlatformSettings;
use App\Domains\Providers\Enums\ProviderType;
use App\Domains\Providers\Exceptions\ProviderException;
use App\Domains\Providers\Models\ProviderAccount;
use App\Domains\Providers\OAuth\DigitalOceanOAuth;
use App\Domains\Providers\Repositories\ProviderAccountRepository;
use App\Domains\Servers\Enums\ServerMode;
use App\Domains\Servers\Models\Server;
use App\Domains\Teams\Models\Team;
use App\Domains\Teams\Tenancy\CurrentTeam;
use App\Http\Controllers\Controller;
use App\Http\Requests\Providers\StoreProviderAccountRequest;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

/**
 * "Bring your own server": pick a cloud provider, then connect an account of it to the
 * current team, by DigitalOcean's OAuth login or by pasting an API token.
 */
class ProviderConnectController extends Controller
{
    /** Providers Upentra can create servers on. Others are listed as coming soon. */
    private const CONNECTABLE = [ProviderType::DigitalOcean, ProviderType::Hetzner, ProviderType::Contabo];

    private const COMING_SOON = ['vultr' => 'Vultr', 'linode' => 'Linode (Akamai)', 'aws' => 'AWS', 'gcp' => 'Google Cloud', 'hostinger' => 'Hostinger'];

    private const SESSION_KEY = 'provider_oauth.digitalocean';

    public function __construct(
        private readonly ProviderAccountRepository $accounts,
        private readonly DigitalOceanOAuth $oauth,
    ) {}

    public function index(PlatformSettings $settings): Response
    {
        Gate::authorize('create', Server::class);
        $team = $this->team();
        $modes = $settings->serverModes();
        $accounts = $this->accounts->forTeam($team);

        $providers = array_map(fn (ProviderType $type) => [
            'key' => $type->value,
            'name' => $type->label(),
            'available' => $modes['ownProvider'],
            'accounts' => $accounts->where('type', $type)->count(),
            'connect' => $type === ProviderType::DigitalOcean && $this->oauth->isConfigured() ? 'oauth' : 'token',
        ], self::CONNECTABLE);

        foreach (self::COMING_SOON as $key => $name) {
            $providers[] = ['key' => $key, 'name' => $name, 'available' => false, 'accounts' => 0, 'connect' => null];
        }

        return Inertia::render('servers/providers', [
            'providers' => $providers,
            'byo' => [
                'available' => $modes['byo'],
                'servers' => Server::query()->where('mode', ServerMode::Byo)->count(),
            ],
        ]);
    }

    public function show(string $type): Response
    {
        Gate::authorize('create', Server::class);
        $team = $this->team();
        $providerType = self::connectable($type);

        return Inertia::render('servers/provider-connect', [
            'provider' => [
                'key' => $providerType->value,
                'name' => $providerType->label(),
                'fields' => $providerType->credentialFields(),
                'monthly' => $providerType->billsMonthly(),
            ],
            'oauth' => $providerType === ProviderType::DigitalOcean && $this->oauth->isConfigured(),
            'canManage' => Gate::allows('manageProviders', $team),
            'accounts' => $this->accounts->forTeam($team)
                ->filter(fn (ProviderAccount $a) => $a->type === $providerType)
                ->map(fn (ProviderAccount $a) => [
                    'ulid' => $a->ulid,
                    'name' => $a->name,
                    'viaOAuth' => DigitalOceanOAuth::isOAuth($a),
                    'servers' => Server::withoutTeamScope()->where('provider_account_id', $a->id)->count(),
                ])->values()->all(),
        ]);
    }

    /** Pasted API credentials: a token for Hetzner (and DigitalOcean without OAuth), four fields for Contabo. */
    public function store(Request $request, string $type): RedirectResponse
    {
        $team = $this->team();
        Gate::authorize('manageProviders', $team);
        $providerType = self::connectable($type);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:80'],
            ...StoreProviderAccountRequest::credentialRules($providerType),
        ]);

        $account = $this->accounts->createForTeam(
            $team,
            $providerType,
            trim($data['name']),
            StoreProviderAccountRequest::credentialsFrom($providerType, $data),
        );

        return $this->connected($account);
    }

    public function redirectToDigitalOcean(Request $request): SymfonyResponse
    {
        $team = $this->team();
        Gate::authorize('manageProviders', $team);

        if (! $this->oauth->isConfigured()) {
            Inertia::flash('toast', ['type' => 'error', 'message' => 'DigitalOcean authorization is not set up yet. Paste an API token instead.']);

            return redirect()->route('servers.providers.show', 'digitalocean');
        }

        $state = Str::random(40);
        $request->session()->put(self::SESSION_KEY, ['state' => $state, 'team_id' => $team->id]);

        // A full-page redirect: Inertia must leave the app for DigitalOcean's login.
        return Inertia::location($this->oauth->authorizeUrl($state));
    }

    public function callback(Request $request): RedirectResponse
    {
        /** @var array{state?: string, team_id?: int}|null $pending */
        $pending = $request->session()->pull(self::SESSION_KEY);
        $state = $request->query('state');

        if (! is_array($pending) || ! is_string($state) || ! isset($pending['state']) || ! hash_equals($pending['state'], $state)) {
            return $this->failed('The authorization request expired or did not match. Start again.');
        }

        $team = $this->team();
        if ($team->id !== ($pending['team_id'] ?? null) || Gate::denies('manageProviders', $team)) {
            return $this->failed('Switch back to the project you started from, then authorize again.');
        }

        $code = $request->query('code');
        if (! is_string($code) || $code === '') {
            return $this->failed($request->query('error') === 'access_denied'
                ? 'Authorization was cancelled on DigitalOcean.'
                : 'DigitalOcean did not return an authorization code.');
        }

        try {
            $result = $this->oauth->exchange($code);
            $name = Str::limit('DigitalOcean'.($result['accountName'] !== null ? " ({$result['accountName']})" : ''), 80, '');
            $account = $this->accounts->connectOAuthForTeam($team, ProviderType::DigitalOcean, $name, $result['credentials']);
        } catch (ProviderException $e) {
            return $this->failed($e->getMessage());
        } catch (ValidationException $e) {
            return $this->failed((string) collect($e->errors())->flatten()->first());
        }

        return $this->connected($account);
    }

    private function connected(ProviderAccount $account): RedirectResponse
    {
        Inertia::flash('toast', ['type' => 'success', 'message' => "{$account->name} connected."]);

        return redirect()->route('servers.create', ['mode' => 'own_provider', 'account' => $account->ulid]);
    }

    private function failed(string $message): RedirectResponse
    {
        Inertia::flash('toast', ['type' => 'error', 'message' => $message]);

        return redirect()->route('servers.providers.show', 'digitalocean');
    }

    private function team(): Team
    {
        return app(CurrentTeam::class)->get() ?? abort(403);
    }

    private static function connectable(string $type): ProviderType
    {
        $providerType = ProviderType::tryFrom($type);

        return $providerType !== null && in_array($providerType, self::CONNECTABLE, true) ? $providerType : abort(404);
    }
}
