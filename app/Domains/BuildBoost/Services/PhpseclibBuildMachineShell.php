<?php

declare(strict_types=1);

namespace App\Domains\BuildBoost\Services;

use App\Domains\BuildBoost\Contracts\BuildMachineShell;
use App\Domains\BuildBoost\Exceptions\BuildMachineLost;
use App\Domains\BuildBoost\Models\BuildMachine;
use App\Domains\Shared\Support\Shell;
use App\Domains\Ssh\Data\CommandResult;
use App\Domains\Ssh\KeyGenerator;
use Illuminate\Support\Str;
use phpseclib3\Crypt\Common\PrivateKey;
use phpseclib3\Crypt\PublicKeyLoader;
use phpseclib3\Net\SFTP;
use Throwable;

/**
 * phpseclib SSH to a build machine. The host key is trusted on first use and stored on the
 * machine's row; a later mismatch is treated as a lost machine. No per-server script lock:
 * a build machine runs one deployment's scripts, in order.
 */
final class PhpseclibBuildMachineShell implements BuildMachineShell
{
    private const CONNECT_TIMEOUT = 10;

    private const SCRIPT_DIR = '/root/.upentra';

    public function runScript(BuildMachine $machine, string $script, ?callable $onOutput, int $timeout): CommandResult
    {
        $path = self::SCRIPT_DIR.'/'.Str::uuid().'.sh';
        $this->upload($machine, str_replace(["\r\n", "\r"], "\n", $script), $path, 0700);
        $quoted = Shell::quote($path);

        try {
            $ssh = $this->connect($machine);
            $ssh->setTimeout($timeout);
            $output = '';
            $ssh->exec("bash {$quoted} 2>&1; code=\$?; rm -f {$quoted}; exit \$code", function (string $chunk) use (&$output, $onOutput): void {
                $output .= $chunk;
                if ($onOutput !== null) {
                    $onOutput($chunk);
                }
            });
            $timedOut = $ssh->isTimeout();
            $exitCode = $ssh->getExitStatus();
            $ssh->disconnect();
        } catch (BuildMachineLost $e) {
            throw $e;
        } catch (Throwable $e) {
            throw new BuildMachineLost($e);
        }

        if (! $timedOut && ! is_int($exitCode)) {
            throw new BuildMachineLost;
        }

        return new CommandResult(is_int($exitCode) ? $exitCode : -1, $output, $timedOut);
    }

    public function upload(BuildMachine $machine, string $contents, string $path, int $mode = 0600): void
    {
        try {
            $sftp = $this->connect($machine);
            $dir = dirname($path);
            if (! $sftp->is_dir($dir)) {
                $sftp->mkdir($dir, 0700, true);
            }
            $ok = $sftp->put($path, $contents) && $sftp->chmod($mode, $path) !== false;
            $sftp->disconnect();
        } catch (BuildMachineLost $e) {
            throw $e;
        } catch (Throwable $e) {
            throw new BuildMachineLost($e);
        }

        if (! $ok) {
            throw new BuildMachineLost;
        }
    }

    public function isReady(BuildMachine $machine): bool
    {
        try {
            $sftp = $this->connect($machine);
            $ready = $sftp->file_exists('/var/lib/upentra-build-ready');
            $sftp->disconnect();

            return $ready;
        } catch (Throwable) {
            return false;
        }
    }

    /** @throws BuildMachineLost */
    private function connect(BuildMachine $machine): SFTP
    {
        if ($machine->ipv4 === null || $machine->private_key === null) {
            throw new BuildMachineLost;
        }

        try {
            $connection = new SFTP($machine->ipv4, 22, self::CONNECT_TIMEOUT);
            $hostKey = $connection->getServerPublicHostKey();
        } catch (Throwable $e) {
            throw new BuildMachineLost($e);
        }

        if (! is_string($hostKey)) {
            throw new BuildMachineLost;
        }

        $fingerprint = KeyGenerator::fingerprint($hostKey);
        if ($machine->host_key_fingerprint === null) {
            $machine->forceFill(['host_key_fingerprint' => $fingerprint])->saveQuietly();
        } elseif (! hash_equals($machine->host_key_fingerprint, $fingerprint)) {
            throw new BuildMachineLost;
        }

        try {
            $key = PublicKeyLoader::load($machine->private_key ?? throw new BuildMachineLost);
            $loggedIn = $key instanceof PrivateKey && $connection->login('root', $key);
        } catch (Throwable) {
            $loggedIn = false;
        }

        if (! $loggedIn) {
            throw new BuildMachineLost;
        }

        return $connection;
    }
}
