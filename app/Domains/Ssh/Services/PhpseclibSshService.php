<?php

declare(strict_types=1);

namespace App\Domains\Ssh\Services;

use App\Domains\Servers\Models\Server;
use App\Domains\Shared\Support\Shell;
use App\Domains\Ssh\Contracts\InteractiveShell;
use App\Domains\Ssh\Contracts\SshService;
use App\Domains\Ssh\Data\CommandResult;
use App\Domains\Ssh\Exceptions\HostKeyMismatch;
use App\Domains\Ssh\Exceptions\SshException;
use App\Domains\Ssh\Exceptions\SshUnreachable;
use App\Domains\Ssh\KeyGenerator;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use phpseclib3\Crypt\Common\PrivateKey;
use phpseclib3\Crypt\PublicKeyLoader;
use phpseclib3\Net\SFTP;
use Throwable;

/**
 * SSH over phpseclib 3 as root with the server's own key (decrypted in memory only).
 * Host keys are trusted on first use and verified on every later connection.
 */
final class PhpseclibSshService implements SshService
{
    private const CONNECT_TIMEOUT = 10;

    private const SCRIPT_DIR = '/root/.upentra';

    public function execute(Server $server, string $command, ?callable $onOutput = null, int $timeout = 300): CommandResult
    {
        $ssh = $this->connect($server);
        $ssh->setTimeout($timeout);
        $output = '';

        $ssh->exec($command, function (string $chunk) use (&$output, $onOutput): void {
            $output .= $chunk;
            if ($onOutput !== null) {
                $onOutput($chunk);
            }
        });

        $timedOut = $ssh->isTimeout();
        $exitCode = $ssh->getExitStatus();
        $ssh->disconnect();

        return new CommandResult(is_int($exitCode) ? $exitCode : -1, $output, $timedOut);
    }

    public static function scriptLockKey(int $serverId): string
    {
        return "ssh:script:{$serverId}";
    }

    public static function releaseScriptLock(int $serverId): void
    {
        Cache::lock(self::scriptLockKey($serverId))->forceRelease();
    }

    public function runScript(Server $server, string $script, ?callable $onOutput = null, int $timeout = 1800): CommandResult
    {
        $lock = Cache::lock(self::scriptLockKey($server->id), $timeout + 60);

        try {
            $lock->block(30);
        } catch (LockTimeoutException $e) {
            throw new SshException('Another task is still running on this server. Try again when it finishes.', previous: $e);
        }

        try {
            $path = self::SCRIPT_DIR.'/'.Str::uuid().'.sh';
            $prep = $this->execute($server, 'mkdir -p '.self::SCRIPT_DIR.' && chmod 700 '.self::SCRIPT_DIR, timeout: 30);
            if ($prep->exitCode !== 0) {
                $detail = trim($prep->output);
                if (str_contains(strtolower($detail), 'password has expired') || str_contains(strtolower($detail), 'password change required')) {
                    throw new SshException('Root password on this VM was expired by the cloud provider before SSH key registration. Use "Recreate VM" to provision a clean instance.');
                }

                throw new SshException($detail !== '' ? "SSH command rejected: {$detail}" : "Couldn't prepare ".self::SCRIPT_DIR.' on the server.');
            }

            $normalized = str_replace(["\r\n", "\r"], "\n", $script);
            $this->upload($server, $normalized, $path);

            $quoted = Shell::quote($path);

            return $this->execute(
                $server,
                "chmod 700 {$quoted}; bash {$quoted} 2>&1; code=\$?; rm -f {$quoted}; exit \$code",
                $onOutput,
                $timeout,
            );
        } finally {
            $lock->release();
        }
    }

    public function upload(Server $server, string $contents, string $remotePath): void
    {
        try {
            $sftp = $this->connect($server);
            $ok = $sftp->put($remotePath, $contents);
            if ($ok) {
                $sftp->chmod(0600, $remotePath);
            }
            $sftp->disconnect();

            if ($ok) {
                return;
            }
        } catch (HostKeyMismatch $e) {
            throw $e;
        } catch (Throwable) {
            // Fall back to SSH exec + base64 when SFTP subsystem closes or is unavailable.
        }

        $encoded = Shell::quote(base64_encode($contents));
        $target = Shell::quote($remotePath);
        $result = $this->execute($server, "umask 077 && printf '%s' {$encoded} | base64 -d > {$target} && chmod 600 {$target}", timeout: 60);

        if ($result->exitCode !== 0) {
            $detail = trim($result->output);
            throw new SshException($detail !== '' ? "Couldn't write {$remotePath}: {$detail}" : "Couldn't write {$remotePath} on the server.");
        }
    }

    public function download(Server $server, string $remotePath): string
    {
        $sftp = $this->connect($server);
        $contents = $sftp->get($remotePath);
        $sftp->disconnect();

        if (! is_string($contents)) {
            throw new SshException("Couldn't read {$remotePath} on the server.");
        }

        return $contents;
    }

    public function openShell(Server $server, int $cols, int $rows): InteractiveShell
    {
        $connection = $this->connect($server);

        try {
            $connection->setTerminal('xterm-256color');
            $connection->setWindowSize(max(20, min(500, $cols)), max(5, min(200, $rows)));
            $connection->setKeepAlive(30);
            $connection->openShell();
        } catch (Throwable $e) {
            $connection->disconnect();
            throw new SshException("Couldn't open a shell on {$server->name}: {$e->getMessage()}", previous: $e);
        }

        return new PhpseclibShell($connection);
    }

    public function checkConnection(Server $server): bool
    {
        try {
            $this->connect($server)->disconnect();

            return true;
        } catch (HostKeyMismatch $e) {
            throw $e;
        } catch (Throwable) {
            return false;
        }
    }

    public function restartService(Server $server, string $service): CommandResult
    {
        return $this->execute($server, 'systemctl restart '.Shell::quote($service), timeout: 120);
    }

    public function readLog(Server $server, string $path, int $lines = 200): string
    {
        return $this->execute($server, 'tail -n '.max(1, $lines).' '.Shell::quote($path), timeout: 30)->output;
    }

    /**
     * @throws SshException
     */
    private function connect(Server $server): SFTP
    {
        $sshKey = $server->sshKey;

        if ($server->ipv4 === null || $sshKey === null) {
            throw new SshException('This server has no address or key yet.');
        }

        try {
            $connection = new SFTP($server->ipv4, $server->ssh_port, self::CONNECT_TIMEOUT);
            $hostKey = $connection->getServerPublicHostKey();
        } catch (Throwable $e) {
            throw new SshUnreachable($server->ipv4, $server->ssh_port, SshUnreachable::classify($e->getMessage()));
        }

        if (! is_string($hostKey)) {
            throw new SshUnreachable($server->ipv4, $server->ssh_port);
        }

        $this->verifyHostKey($server, $hostKey);

        try {
            $key = PublicKeyLoader::load($sshKey->private_key);
            $loggedIn = $key instanceof PrivateKey && $connection->login('root', $key);
        } catch (Throwable) {
            $loggedIn = false;
        }

        if (! $loggedIn) {
            throw new SshException('The server refused our key. Check the Upentra key is in /root/.ssh/authorized_keys.');
        }

        return $connection;
    }

    private function verifyHostKey(Server $server, string $hostKey): void
    {
        $fingerprint = KeyGenerator::fingerprint($hostKey);

        if ($server->host_key_fingerprint === null) {
            $server->forceFill(['host_key_fingerprint' => $fingerprint])->saveQuietly();

            return;
        }

        if (! hash_equals($server->host_key_fingerprint, $fingerprint)) {
            throw new HostKeyMismatch;
        }
    }
}
