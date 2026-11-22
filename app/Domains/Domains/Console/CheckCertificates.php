<?php

declare(strict_types=1);

namespace App\Domains\Domains\Console;

use App\Domains\Domains\Models\Domain;
use App\Domains\Servers\Enums\ServerStatus;
use App\Domains\Servers\Models\Server;
use App\Domains\Ssh\Contracts\SshService;
use Carbon\CarbonInterface;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Date;
use Throwable;

/** Daily: reads `certbot certificates` on each server and records real expiry dates. */
final class CheckCertificates extends Command
{
    protected $signature = 'certificates:check';

    protected $description = 'Record certificate expiry dates from each server';

    public function handle(SshService $ssh): int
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

        return self::SUCCESS;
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
