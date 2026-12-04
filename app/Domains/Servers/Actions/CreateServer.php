<?php

declare(strict_types=1);

namespace App\Domains\Servers\Actions;

use App\Domains\Audit\Services\AuditLogger;
use App\Domains\Billing\Contracts\BillingGateway;
use App\Domains\Billing\Gateways\FakeBillingGateway;
use App\Domains\Billing\Models\ManagedServerPlan;
use App\Domains\Billing\Services\PlanLimitGuard;
use App\Domains\Platform\Enums\PlatformSettingKey;
use App\Domains\Platform\Services\PlatformSettings;
use App\Domains\Providers\Enums\ProviderType;
use App\Domains\Providers\Models\ProviderAccount;
use App\Domains\Providers\Models\ProviderRegion;
use App\Domains\Providers\Models\ProviderSize;
use App\Domains\Providers\Repositories\ProviderAccountRepository;
use App\Domains\Provisioning\ProvisioningPipeline;
use App\Domains\Servers\Enums\ServerMode;
use App\Domains\Servers\Enums\ServerStatus;
use App\Domains\Servers\Models\Server;
use App\Domains\Servers\Models\SshKey;
use App\Domains\Ssh\KeyGenerator;
use App\Domains\Teams\Models\Team;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Adds a server to a team in one of the three modes (spec §5). Authorization is the
 * caller's job (ServerPolicy::create); input shape is validated by StoreServerRequest.
 */
final class CreateServer
{
    public function __construct(
        private readonly PlatformSettings $settings,
        private readonly ProviderAccountRepository $accounts,
        private readonly ProvisioningPipeline $pipeline,
        private readonly KeyGenerator $keys,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array{name: string, provider_type?: string, provider_account?: string, region?: string, size?: string, ipv4?: string, ssh_port?: int|string|null}  $input
     *
     * @throws ValidationException
     */
    public function handle(Team $team, User $by, ServerMode $mode, array $input): Server
    {
        $this->ensureModeEnabled($mode);

        $attributes = $mode === ServerMode::Byo
            ? ['ipv4' => $input['ipv4'] ?? null, 'ssh_port' => (int) ($input['ssh_port'] ?? 22)]
            : $this->providerAttributes($team, $mode, $input);

        try {
            $server = DB::transaction(function () use ($team, $mode, $input, $attributes): Server {
                // The platform plan limits own-provider and BYO servers; managed ones are paid per server.
                if ($mode !== ServerMode::Managed) {
                    app(PlanLimitGuard::class)->ensure($team, 'servers');
                }

                return $this->insert($team, $mode, $input, $attributes);
            });
        } catch (UniqueConstraintViolationException) {
            // A concurrent submit with the same name won the race (unique team_id + live_name).
            throw ValidationException::withMessages(['name' => 'You already have a server with this name.']);
        }

        $this->audit->record('server.created', $server, ['name' => $server->name, 'mode' => $mode->value], $team);

        // A monthly managed server is created at the provider once its checkout is paid.
        if ($mode->usesProvider() && ! $server->awaitingPayment()) {
            $this->pipeline->start($server);
        }

        return $server;
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  array<string, mixed>  $attributes
     */
    private function insert(Team $team, ServerMode $mode, array $input, array $attributes): Server
    {
        $server = Server::withoutTeamScope()->create([
            'team_id' => $team->id,
            'mode' => $mode,
            'name' => $input['name'],
            'status' => ServerStatus::Pending,
            ...$attributes,
        ]);

        $pair = $this->keys->ed25519("upentra {$server->name}");
        SshKey::query()->create([
            'server_id' => $server->id,
            'public_key' => $pair['public'],
            'private_key' => $pair['private'],
            'fingerprint' => $pair['fingerprint'],
        ]);

        return $server;
    }

    private function ensureModeEnabled(ServerMode $mode): void
    {
        $modes = $this->settings->serverModes();
        $enabled = match ($mode) {
            ServerMode::Managed => $modes['managed'],
            ServerMode::OwnProvider => $modes['ownProvider'],
            ServerMode::Byo => $modes['byo'],
        };

        if (! $enabled) {
            throw ValidationException::withMessages(['mode' => 'This way of adding servers is turned off right now.']);
        }
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function providerAttributes(Team $team, ServerMode $mode, array $input): array
    {
        $account = $mode === ServerMode::Managed
            ? $this->platformAccount((string) ($input['provider_type'] ?? ''))
            : $this->accounts->findForTeam($team, (string) ($input['provider_account'] ?? ''));

        if (! $account instanceof ProviderAccount) {
            throw ValidationException::withMessages(['provider_account' => 'Choose one of your provider accounts.']);
        }

        $region = (string) ($input['region'] ?? '');
        $size = $this->size($account->type, $region, (string) ($input['size'] ?? ''));

        $attributes = [
            'provider_account_id' => $account->id,
            'provider_type' => $account->type,
            'region' => $region,
            'size' => $size->slug,
            'hourly_cost' => $size->price_hourly,
            'monthly_cost' => $size->price_monthly,
        ];

        if ($mode !== ServerMode::Managed) {
            return $attributes;
        }

        // Managed servers are sold as monthly plans, one per size, each server its own
        // subscription. The price is snapshotted so later changes never reprice it.
        $plan = ManagedServerPlan::forSize($account->type, $size->slug)
            ?? throw ValidationException::withMessages(['size' => "That size isn't sold as a managed server."]);
        $attributes = [...$attributes, 'managed_plan_id' => $plan->id, 'hourly_price' => null, 'monthly_cap' => $plan->price_monthly];

        if (! (bool) $this->settings->get(PlatformSettingKey::BillingRequirePaymentForManaged)) {
            return $attributes;
        }

        if ($team->dunning_step !== null && $team->dunning_step !== 'deleted') {
            throw ValidationException::withMessages(['payment' => 'Pay the overdue invoice in Billing before creating managed servers.']);
        }

        if (app(BillingGateway::class) instanceof FakeBillingGateway && ! app()->runningUnitTests()) {
            throw ValidationException::withMessages(['payment' => 'Managed server billing is not configured yet. Configure Stripe in SuperAdmin → Settings first.']);
        }

        if (! $plan->purchasable()) {
            throw ValidationException::withMessages(['size' => "That size can't be bought right now."]);
        }

        return [...$attributes, 'payment_pending_at' => now()];
    }

    private function platformAccount(string $type): ProviderAccount
    {
        $providerType = ProviderType::tryFrom($type);
        $account = $providerType !== null ? $this->accounts->platformFor($providerType) : null;

        if ($account === null) {
            $label = $providerType?->label() ?? 'that provider';

            throw ValidationException::withMessages(['provider_type' => "Managed servers on {$label} aren't available right now."]);
        }

        return $account;
    }

    private function size(ProviderType $type, string $region, string $slug): ProviderSize
    {
        $regionAvailable = ProviderRegion::query()
            ->where('provider_type', $type)->where('slug', $region)->where('available', true)->exists();

        if (! $regionAvailable) {
            throw ValidationException::withMessages(['region' => "That region isn't available."]);
        }

        $size = ProviderSize::query()
            ->where('provider_type', $type)->where('slug', $slug)->where('available', true)->first();

        if ($size === null || ! in_array($region, $size->regions, true)) {
            throw ValidationException::withMessages(['size' => "That size isn't offered in this region."]);
        }

        return $size;
    }
}
