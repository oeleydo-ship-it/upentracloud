<?php

declare(strict_types=1);

namespace App\Domains\Domains\Jobs;

use App\Domains\Domains\Models\Domain;
use App\Domains\Domains\Services\SiteRefresher;
use App\Domains\Provisioning\ScriptRenderer;
use App\Domains\Ssh\Contracts\SshService;
use App\Domains\Ssh\Exceptions\SshException;
use Carbon\CarbonInterface;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Date;
use Throwable;

/**
 * Gets a Let's Encrypt certificate for a verified domain (webroot validation, which also
 * works through Cloudflare's proxy: it passes /.well-known/acme-challenge/ to the origin), then
 * re-installs the nginx site so the domain is served over HTTPS. Renewal is certbot's
 * own timer; its deploy hook reloads nginx.
 */
final class IssueCertificate implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 300;

    public function __construct(public readonly int $domainId)
    {
        $this->onConnection((string) config('queue.long_connection'));
        $this->onQueue('ssh');
    }

    public function handle(SiteRefresher $site, SshService $ssh, ScriptRenderer $scripts): void
    {
        $domain = Domain::withoutTeamScope()->find($this->domainId);

        if ($domain === null || $domain->verified_at === null) {
            return;
        }

        $app = $domain->application;
        $domain->forceFill(['certificate_status' => 'pending', 'failure_reason' => null])->save();

        $configuredEmail = (string) config('domains.acme_email');
        $ownerEmail = $app->team->owner->email ?? '';
        $candidateEmail = ($configuredEmail !== '' && $configuredEmail !== 'ssl@upentra.app')
            ? $configuredEmail
            : $ownerEmail;
        $email = self::isPublicEmail($candidateEmail) ? $candidateEmail : null;

        try {
            $result = $ssh->runScript($app->server, $scripts->render('domains.issue-certificate', [
                'hostname' => $domain->hostname,
                'email' => $email,
            ]), timeout: 240);
        } catch (SshException $e) {
            $this->failWith($domain, "Couldn't reach the server to request a certificate: {$e->getMessage()}");

            return;
        }

        if (! $result->successful()) {
            $this->failWith($domain, $this->explain($result->output, $domain->hostname, (string) $app->server->ipv4, $domain->behind_cloudflare));

            return;
        }

        $domain->forceFill([
            'certificate_status' => 'issued',
            'certificate_expires_at' => $this->expiry($result->output),
            'failure_reason' => null,
        ])->save();

        try {
            $site->refresh($app);
        } catch (Throwable $e) {
            report($e);
            $domain->forceFill(['failure_reason' => 'Certificate issued, but nginx could not be updated yet. Deploy again to serve HTTPS.'])->save();
        }
    }

    public function failed(?Throwable $exception): void
    {
        $domain = Domain::withoutTeamScope()->find($this->domainId);

        if ($domain !== null && $domain->certificate_status === 'pending') {
            $this->failWith($domain, 'The certificate request was interrupted. Verify the domain again to retry.');
        }
    }

    private static function isPublicEmail(string $email): bool
    {
        if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return false;
        }

        return preg_match('/\.(test|local|localhost|internal|example|invalid)$/i', $email) !== 1;
    }

    private function explain(string $output, string $host, string $ip, bool $behindCloudflare = false): string
    {
        if (preg_match('/too many (certificates|failed authorizations)|rateLimited/i', $output) === 1) {
            return "Let's Encrypt's limit for {$host} was reached. Upentra will try again later.";
        }

        if (preg_match('/invalidContact|invalid email/i', $output) === 1) {
            return "Let's Encrypt rejected the ACME contact email address. Set DOMAINS_ACME_EMAIL to a valid public email.";
        }

        if ($behindCloudflare) {
            // HTTP-01 through the proxy: Cloudflare passes /.well-known/acme-challenge/ to the
            // origin unless a redirect, page or WAF rule catches it first.
            return "Let's Encrypt couldn't validate {$host} through Cloudflare. In Cloudflare, make sure http://{$host}/.well-known/acme-challenge/ "
                ."reaches your server: no redirect, page or WAF rule may block or redirect that path, and the A record must point to {$ip}. "
                .'Or set the record to DNS only (grey cloud) until the certificate is issued, then turn the proxy back on. Then verify again.';
        }

        return "Let's Encrypt couldn't reach {$host}. Check the A record points to {$ip} and port 80 is open.";
    }

    private function expiry(string $output): CarbonInterface
    {
        if (preg_match('/::expires::\s*notAfter=(.+)$/m', $output, $m) === 1) {
            try {
                return Date::parse(trim($m[1]));
            } catch (Throwable) {
                // fall through to the Let's Encrypt default
            }
        }

        return now()->addDays(90);
    }

    private function failWith(Domain $domain, string $reason): void
    {
        $domain->forceFill(['certificate_status' => 'failed', 'failure_reason' => $reason])->save();
    }
}
