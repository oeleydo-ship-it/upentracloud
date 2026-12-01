<?php

declare(strict_types=1);

namespace App\Domains\Servers\Tools;

use App\Domains\Applications\Models\Application;
use App\Domains\Servers\Models\Server;
use App\Domains\Shared\Support\Shell;
use App\Domains\Ssh\Contracts\SshService;
use App\Domains\Ssh\Data\CommandResult;
use App\Domains\Ssh\Exceptions\SshException;

/**
 * Files on a server, inside fixed roots. Every path is resolved on the server
 * (`readlink -m`, which follows symlinks) and must stay inside a root, so `..` and
 * symlinks can't reach anything else. Writes are only allowed under writable roots.
 */
final class FileManager
{
    /** root => writable */
    public const ROOTS = [
        '/home/upentra' => true,
        '/etc/nginx' => false,
        '/etc/supervisor' => false,
        '/var/log' => false,
    ];

    public const MAX_LIST = 1000;

    public const MAX_EDIT_BYTES = 1048576;

    public const MAX_DOWNLOAD_BYTES = 20971520;

    public const MAX_UPLOAD_BYTES = 10485760;

    public function __construct(private readonly SshService $ssh) {}

    /**
     * The real absolute path, or an exception when it is outside the roots (or not writable when asked).
     *
     * @throws FileException
     * @throws SshException
     */
    public function resolve(Server $server, string $path, bool $write = false): string
    {
        $path = self::clean($path);
        $real = trim($this->run($server, 'readlink -m -- '.Shell::quote($path))->output);

        if ($real === '' || ! str_starts_with($real, '/')) {
            throw new FileException("Couldn't resolve {$path}.");
        }

        $root = self::rootOf($real) ?? throw new FileException('That path is outside the folders you can open here.');

        if ($write && ! self::ROOTS[$root]) {
            throw new FileException("{$root} is read-only here: Upentra manages the files in it.");
        }

        return $real;
    }

    /**
     * @return array{path: string, writable: bool, entries: list<array{name: string, type: string, size: int, modified: int, mode: string, owner: string}>, truncated: bool}
     *
     * @throws FileException|SshException
     */
    public function list(Server $server, string $path): array
    {
        $dir = $this->resolve($server, $path);
        $quoted = Shell::quote($dir);
        $result = $this->run($server, "[ -d {$quoted} ] || { echo 'NOT_A_DIRECTORY'; exit 3; }; cd {$quoted} && find . -mindepth 1 -maxdepth 1 -printf '%y\\t%s\\t%T@\\t%m\\t%u\\t%P\\0' | head -z -n ".(self::MAX_LIST + 1));

        if (str_contains($result->output, 'NOT_A_DIRECTORY')) {
            throw new FileException("{$dir} is not a folder.");
        }

        $entries = [];
        foreach (explode("\0", $result->output) as $record) {
            $parts = explode("\t", $record, 6);
            if (count($parts) !== 6 || $parts[5] === '') {
                continue;
            }
            [$type, $size, $mtime, $mode, $owner, $name] = $parts;
            $entries[] = [
                'name' => $name,
                'type' => match ($type) {
                    'd' => 'dir',
                    'l' => 'link',
                    'f' => 'file',
                    default => 'other',
                },
                'size' => (int) $size,
                'modified' => (int) $mtime,
                'mode' => $mode,
                'owner' => $owner,
            ];
        }

        $truncated = count($entries) > self::MAX_LIST;
        $entries = array_slice($entries, 0, self::MAX_LIST);
        usort($entries, fn (array $a, array $b) => [$a['type'] !== 'dir', strtolower($a['name'])] <=> [$b['type'] !== 'dir', strtolower($b['name'])]);

        return ['path' => $dir, 'writable' => self::ROOTS[self::rootOf($dir) ?? ''] ?? false, 'entries' => $entries, 'truncated' => $truncated];
    }

    /**
     * @return array{path: string, content: string|null, size: int, binary: bool, writable: bool}
     *
     * @throws FileException|SshException
     */
    public function read(Server $server, string $path): array
    {
        $file = $this->resolve($server, $path);
        $size = $this->fileSize($server, $file);
        $writable = self::ROOTS[self::rootOf($file) ?? ''] ?? false;

        if ($size > self::MAX_EDIT_BYTES) {
            return ['path' => $file, 'content' => null, 'size' => $size, 'binary' => false, 'writable' => $writable];
        }

        $content = $this->ssh->download($server, $file);
        $binary = str_contains($content, "\0") || ! mb_check_encoding($content, 'UTF-8');

        return ['path' => $file, 'content' => $binary ? null : $content, 'size' => $size, 'binary' => $binary, 'writable' => $writable];
    }

    /** @throws FileException|SshException */
    public function download(Server $server, string $path): array
    {
        $file = $this->resolve($server, $path);
        $size = $this->fileSize($server, $file);
        if ($size > self::MAX_DOWNLOAD_BYTES) {
            throw new FileException('Files over 20 MB can\'t be downloaded here.');
        }

        return ['name' => basename($file), 'content' => $this->ssh->download($server, $file)];
    }

    /**
     * Writes a file (new or existing). New files under /home/upentra belong to upentra;
     * an existing file keeps its owner and mode.
     *
     * @throws FileException|SshException
     */
    public function write(Server $server, string $path, string $content): string
    {
        if (strlen($content) > self::MAX_UPLOAD_BYTES) {
            throw new FileException('Files over 10 MB can\'t be written here.');
        }

        $file = $this->resolve($server, $path, write: true);
        $quoted = Shell::quote($file);
        $state = trim($this->run($server, "if [ -d {$quoted} ]; then echo dir; elif [ -e {$quoted} ]; then echo file; elif [ -d \"\$(dirname -- {$quoted})\" ]; then echo new; else echo noparent; fi")->output);

        match ($state) {
            'dir' => throw new FileException("{$file} is a folder."),
            'noparent' => throw new FileException('The folder for this file does not exist.'),
            default => null,
        };

        $this->ssh->upload($server, $content, $file);

        if ($state === 'new') {
            $this->run($server, "chown upentra:upentra {$quoted} && chmod 664 {$quoted}");
        }

        return $file;
    }

    /** @throws FileException|SshException */
    public function makeDirectory(Server $server, string $path): string
    {
        $dir = $this->resolve($server, $path, write: true);
        $quoted = Shell::quote($dir);
        $result = $this->run($server, "if [ -e {$quoted} ]; then echo EXISTS; exit 3; fi; mkdir -- {$quoted} && chown upentra:upentra {$quoted}");
        if (str_contains($result->output, 'EXISTS')) {
            throw new FileException("{$dir} already exists.");
        }
        $this->ensure($result, "Couldn't create {$dir}.");

        return $dir;
    }

    /** @throws FileException|SshException */
    public function move(Server $server, string $from, string $to): string
    {
        $source = $this->resolve($server, $from, write: true);
        $target = $this->resolve($server, $to, write: true);
        $this->guardProtected($source);

        $result = $this->run($server, 'if [ -e '.Shell::quote($target).' ]; then echo EXISTS; exit 3; fi; mv -- '.Shell::quote($source).' '.Shell::quote($target));
        if (str_contains($result->output, 'EXISTS')) {
            throw new FileException("{$target} already exists.");
        }
        $this->ensure($result, "Couldn't move {$source}.");

        return $target;
    }

    /** @throws FileException|SshException */
    public function delete(Server $server, string $path, bool $recursive): string
    {
        $target = $this->resolve($server, $path, write: true);
        $this->guardProtected($target);
        $quoted = Shell::quote($target);

        $result = $this->run($server, $recursive
            ? "rm -rf -- {$quoted}"
            : "if [ -d {$quoted} ] && [ ! -L {$quoted} ]; then rmdir -- {$quoted} 2>&1 || { echo NOT_EMPTY; exit 3; }; else rm -f -- {$quoted}; fi");

        if (str_contains($result->output, 'NOT_EMPTY')) {
            throw new FileException('The folder is not empty. Confirm deleting everything in it.');
        }
        $this->ensure($result, "Couldn't delete {$target}.");

        return $target;
    }

    /** The root a resolved path belongs to, or null. */
    public static function rootOf(string $real): ?string
    {
        foreach (array_keys(self::ROOTS) as $root) {
            if ($real === $root || str_starts_with($real, $root.'/')) {
                return $root;
            }
        }

        return null;
    }

    /** Absolute, no NUL or newline, at most 1024 characters. */
    public static function clean(string $path): string
    {
        $path = trim($path);
        if ($path === '' || $path[0] !== '/' || strlen($path) > 1024 || preg_match('/[\x00\r\n]/', $path) === 1) {
            throw new FileException('Use an absolute path.');
        }

        return $path;
    }

    /** Roots, the apps folder and each app's own folder can't be deleted or moved. */
    private function guardProtected(string $real): void
    {
        $protected = [...array_keys(self::ROOTS), Application::BASE_PATH, '/home/upentra/.ssh', '/home/upentra/.upentra'];

        if (in_array($real, $protected, true) || dirname($real) === Application::BASE_PATH) {
            throw new FileException("{$real} is protected: Upentra needs it.");
        }
    }

    /** @throws FileException|SshException */
    private function fileSize(Server $server, string $file): int
    {
        $out = trim($this->run($server, '[ -f '.Shell::quote($file).' ] && stat -c %s -- '.Shell::quote($file).' || echo NOT_A_FILE')->output);
        if (! ctype_digit($out)) {
            throw new FileException("{$file} is not a file.");
        }

        return (int) $out;
    }

    /** @throws SshException */
    private function run(Server $server, string $command): CommandResult
    {
        return $this->ssh->execute($server, $command, timeout: 30);
    }

    /** @throws FileException */
    private function ensure(CommandResult $result, string $message): void
    {
        if ($result->exitCode !== 0) {
            $detail = trim($result->output);
            throw new FileException($detail !== '' ? "{$message} {$detail}" : $message);
        }
    }
}
