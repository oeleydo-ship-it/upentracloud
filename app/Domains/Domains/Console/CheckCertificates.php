<?php

declare(strict_types=1);

namespace App\Domains\Domains\Console;

use App\Domains\Domains\Models\Domain;
use App\Domains\Domains\Services\PreviewUrl;
use App\Domains\Notifications\Enums\NotificationEvent;
use App\Domains\Notifications\Services\Notifier;
use App\Domains\Servers\Enums\ServerStatus;
use App\Domains\Servers\Models\Server;
use App\Domains\Ssh\Contracts\SshService;
use App\Domains\Teams\Models\Team;
use Carbon\CarbonInterface;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Date;
use Throwable;

/** Daily: reads `certbot certificates` on each server and records real expiry dates. */
final class CheckCertificates extends Command
{
    protected $signature = 'certificates:check';

    protected $description = 'Record certificate expiry dates from each server';

    private const WARN_DAYS = 14;

    public function handle(SshService $ssh, Notifier $notifier): int
    {
        $serverIds = Domain::withoutTeamScope()
            ->where('certificate_status', 'issued')
            ->join('applications', 'applications.id', '=', 'domains.application_id')
            ->distinct()
            ->pluck('applications.server_id');

        foreach (Server::withoutTeamScope()->whereIn('id', $serverIds)->where('status', ServerStatus::Ready)->get() as $server) {
            try {
                $output = $ssh->execute($server, 'certbot certificates 2>/dev/null', timeout: 120)->output;
            } catch (Throwable $e) {
                report($e);

                continue;
            }

            foreach ($this->expiries($output) as $host => $expiry) {
                Domain::withoutTeamScope()->where('hostname', $host)->where('certificate_status', 'issued')
                    ->whereHas('application', fn ($q) => $q->where('server_id', $server->id))
                    ->update(['certificate_expires_at' => $expiry]);
            }
        }

        $this->notifyExpiring($notifier);

        return self::SUCCESS;
    }

    /**
     * Warns once per certificate when it is within 14 days of expiry. A renewal moves the
     * expiry date out of the window, which clears the marker for the next cycle.
     */
    private function notifyExpiring(Notifier $notifier): void
    {
        $window = now()->addDays(self::WARN_DAYS);

        Domain::withoutTeamScope()->whereNotNull('expiry_notified_at')
            ->where('certificate_expires_at', '>', $window)
            ->update(['expiry_notified_at' => null]);

        // A free address switched off with "Disable Upentra Preview URL" serves no one, so its
        // certificate (still renewed by certbot) isn't worth a warning.
        $expiring = PreviewUrl::withoutHidden(Domain::withoutTeamScope())->with('application')
            ->where('certificate_status', 'issued')->whereNull('expiry_notified_at')
            ->where('certificate_expires_at', '>', now())->where('certificate_expires_at', '<=', $window)
            ->get();

        foreach ($expiring as $domain) {
            $domain->forceFill(['expiry_notified_at' => now()])->save();
            $team = Team::query()->find($domain->team_id);

            if ($team !== null) {
                $notifier->send($team, NotificationEvent::CertificateExpiring, $domain);
            }
        }
    }

    /** @return array<string, CarbonInterface> */
    private function expiries(string $output): array
    {
        preg_match_all('/Certificate Name:\s*(\S+).*?Expiry Date:\s*([0-9-]+ [0-9:]+)/s', $output, $matches, PREG_SET_ORDER);

        $expiries = [];

        foreach ($matches as $match) {
            $expiries[strtolower($match[1])] = Date::parse($match[2], 'UTC');
        }

        return $expiries;
    }
}
