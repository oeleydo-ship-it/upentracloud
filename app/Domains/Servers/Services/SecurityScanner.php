<?php

declare(strict_types=1);

namespace App\Domains\Servers\Services;

use App\Domains\Servers\Models\Server;
use App\Domains\Servers\Models\ServerSecurityScan;
use App\Domains\Ssh\Contracts\SshService;
use App\Domains\Ssh\Exceptions\SshException;
use App\Models\User;

/**
 * A read-only security scan over SSH. Each check is pass / warn / fail, or unknown when it
 * couldn't run; unknown checks never change the score. Score: 100 minus 25 / 10 / 5 per
 * failed high / medium / low check, half that for a warning.
 */
final class SecurityScanner
{
    public const WEIGHTS = ['high' => 25, 'medium' => 10, 'low' => 5];

    /** Ports a web server is expected to expose. */
    public const EXPECTED_PORTS = [22, 80, 443];

    /** Every line is `KEY=value`; nothing here changes the server. */
    public const SCRIPT = <<<'BASH'
        export LC_ALL=C
        if command -v ufw >/dev/null 2>&1; then
          s=$(ufw status 2>/dev/null | head -n1); case "$s" in *active*) case "$s" in *inactive*) echo "UFW=inactive";; *) echo "UFW=active";; esac;; *) echo "UFW=unknown";; esac
          ufw status 2>/dev/null | sed -n '/^--/,$p' | tail -n +2 | head -n 50 | sed 's/^/UFW_RULE=/'
        else echo "UFW=missing"; fi
        if command -v fail2ban-client >/dev/null 2>&1; then
          echo "F2B=installed"
          jails=$(fail2ban-client status 2>/dev/null | sed -n 's/.*Jail list:[[:space:]]*//p' | tr ',' ' ')
          for j in $jails; do echo "F2B_JAIL=$j:$(fail2ban-client status "$j" 2>/dev/null | sed -n 's/.*Currently banned:[[:space:]]*//p')"; done
        else echo "F2B=missing"; fi
        if [ -x /usr/lib/update-notifier/apt-check ]; then echo "UPDATES=$(/usr/lib/update-notifier/apt-check 2>&1 | tail -n1)"; else echo "UPDATES=$(apt list --upgradable 2>/dev/null | grep -c upgradable);$(apt list --upgradable 2>/dev/null | grep -c -- -security)"; fi
        sshd -T 2>/dev/null | grep -E '^(permitrootlogin|passwordauthentication|port) ' | sed 's/^/SSHD=/'
        ss -H -tln 2>/dev/null | awk '{print "LISTEN=" $4}'
        if [ -f /var/run/reboot-required ]; then echo "REBOOT=yes"; else echo "REBOOT=no"; fi
        BASH;

    public function __construct(private readonly SshService $ssh) {}

    public function scan(Server $server, ?User $by): ServerSecurityScan
    {
        $scan = new ServerSecurityScan;
        $scan->forceFill(['team_id' => $server->team_id, 'server_id' => $server->id, 'scanned_by' => $by?->id]);

        try {
            $result = $this->ssh->execute($server, self::SCRIPT, timeout: 60);
            [$checks, $details] = self::evaluate($result->output, $server->ssh_port ?? 22);
            $scan->forceFill(['status' => 'completed', 'checks' => $checks, 'details' => $details, 'score' => self::score($checks)]);
        } catch (SshException $e) {
            $scan->forceFill(['status' => 'failed', 'error' => mb_substr($e->getMessage(), 0, 500)]);
        }

        $scan->save();

        // Keep the last KEEP scans per server.
        $keep = ServerSecurityScan::withoutTeamScope()->where('server_id', $server->id)->latest('id')->limit(ServerSecurityScan::KEEP)->pluck('id');
        ServerSecurityScan::withoutTeamScope()->where('server_id', $server->id)->whereNotIn('id', $keep)->delete();

        return $scan;
    }

    /**
     * @return array{0: list<array{key: string, label: string, status: string, severity: string, detail: string}>, 1: array<string, mixed>}
     */
    public static function evaluate(string $output, int $sshPort = 22): array
    {
        $values = [];
        foreach (preg_split('/\r?\n/', $output) ?: [] as $line) {
            if (preg_match('/^([A-Z0-9_]+)=(.*)$/', trim($line), $m) === 1) {
                $values[$m[1]][] = trim($m[2]);
            }
        }
        $one = fn (string $key): ?string => $values[$key][0] ?? null;

        $sshd = [];
        foreach ($values['SSHD'] ?? [] as $pair) {
            [$k, $v] = array_pad(explode(' ', $pair, 2), 2, '');
            $sshd[$k] = $v;
        }

        $jails = [];
        foreach ($values['F2B_JAIL'] ?? [] as $jail) {
            [$name, $banned] = array_pad(explode(':', $jail, 2), 2, '');
            $jails[] = ['name' => $name, 'banned' => $banned === '' ? null : (int) $banned];
        }

        $updates = null;
        if (preg_match('/^(\d+);(\d+)$/', (string) $one('UPDATES'), $u) === 1) {
            $updates = ['total' => (int) $u[1], 'security' => (int) $u[2]];
        }

        $ports = [];
        foreach ($values['LISTEN'] ?? [] as $address) {
            if (preg_match('/^(.*):(\d+)$/', $address, $p) !== 1) {
                continue;
            }
            // "127.0.0.53%lo" → "127.0.0.53"; "*", "0.0.0.0" and "::" mean every interface.
            $host = explode('%', trim($p[1], '[]'))[0];
            $public = in_array($host, ['*', '0.0.0.0', '::'], true)
                || (filter_var($host, FILTER_VALIDATE_IP) !== false
                    && filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false);
            if ($public) {
                $ports[] = (int) $p[2];
            }
        }
        $ports = array_values(array_unique($ports));
        sort($ports);
        $expected = array_unique([...self::EXPECTED_PORTS, $sshPort, (int) ($sshd['port'] ?? $sshPort)]);
        $unexpected = array_values(array_diff($ports, $expected));

        $ufw = $one('UFW');
        $root = $sshd['permitrootlogin'] ?? null;
        $password = $sshd['passwordauthentication'] ?? null;

        $checks = [
            self::check('firewall', 'Firewall (UFW) is on', 'high', match ($ufw) {
                'active' => ['pass', count($values['UFW_RULE'] ?? []).' rules'],
                'inactive' => ['fail', 'UFW is installed but inactive.'],
                'missing' => ['fail', 'UFW is not installed.'],
                default => ['unknown', 'Could not read the firewall status.'],
            }),
            self::check('ssh_password', 'SSH password logins are off', 'high', match ($password) {
                'no' => ['pass', 'Key-based logins only.'],
                'yes' => ['fail', 'PasswordAuthentication is yes: passwords can be brute-forced.'],
                default => ['unknown', 'Could not read the SSH configuration.'],
            }),
            self::check('ssh_root', 'Root cannot log in with a password', 'high', match ($root) {
                'no', 'prohibit-password', 'without-password', 'forced-commands-only' => ['pass', "PermitRootLogin {$root}"],
                'yes' => ['fail', 'PermitRootLogin yes allows root password logins.'],
                default => ['unknown', 'Could not read the SSH configuration.'],
            }),
            self::check('fail2ban', 'Brute-force protection (fail2ban)', 'medium', match (true) {
                $one('F2B') === 'missing' => ['fail', 'fail2ban is not installed.'],
                $one('F2B') === 'installed' && $jails === [] => ['warn', 'fail2ban is installed but no jail is active.'],
                $one('F2B') === 'installed' => ['pass', count($jails).' jail(s), '.array_sum(array_map(fn ($j) => (int) $j['banned'], $jails)).' address(es) banned now'],
                default => ['unknown', 'Could not check fail2ban.'],
            }),
            self::check('security_updates', 'Security updates are installed', 'medium', match (true) {
                $updates === null => ['unknown', 'Could not list pending updates.'],
                $updates['security'] > 0 => ['fail', "{$updates['security']} security update(s) pending, {$updates['total']} updates in total."],
                $updates['total'] > 0 => ['warn', "{$updates['total']} non-security update(s) pending."],
                default => ['pass', 'No pending updates.'],
            }),
            self::check('open_ports', 'Only expected ports are public', 'low', match (true) {
                ! isset($values['LISTEN']) => ['unknown', 'Could not list listening ports.'],
                $unexpected !== [] => ['warn', 'Also listening publicly on: '.implode(', ', $unexpected).'. The firewall may still block them.'],
                default => ['pass', 'Public ports: '.implode(', ', $ports)],
            }),
            self::check('reboot', 'No reboot pending', 'low', match ($one('REBOOT')) {
                'no' => ['pass', 'Running the installed kernel.'],
                'yes' => ['warn', 'Updates need a reboot to take effect.'],
                default => ['unknown', 'Could not check.'],
            }),
        ];

        return [$checks, [
            'firewallRules' => $values['UFW_RULE'] ?? [],
            'jails' => $jails,
            'updates' => $updates,
            'publicPorts' => $ports,
            'ssh' => ['permitRootLogin' => $root, 'passwordAuthentication' => $password, 'port' => $sshd['port'] ?? null],
        ]];
    }

    /** @param  list<array{status: string, severity: string}>  $checks */
    public static function score(array $checks): ?int
    {
        $known = array_filter($checks, fn (array $c) => $c['status'] !== 'unknown');
        if ($known === []) {
            return null;
        }

        $score = 100;
        foreach ($known as $c) {
            $weight = self::WEIGHTS[$c['severity']] ?? 0;
            $score -= match ($c['status']) {
                'fail' => $weight,
                'warn' => intdiv($weight, 2),
                default => 0,
            };
        }

        return max(0, $score);
    }

    /**
     * @param  array{0: string, 1: string}  $result
     * @return array{key: string, label: string, status: string, severity: string, detail: string}
     */
    private static function check(string $key, string $label, string $severity, array $result): array
    {
        return ['key' => $key, 'label' => $label, 'status' => $result[0], 'severity' => $severity, 'detail' => $result[1]];
    }
}
