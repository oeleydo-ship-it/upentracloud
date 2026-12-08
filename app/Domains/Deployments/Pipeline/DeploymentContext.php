<?php

declare(strict_types=1);

namespace App\Domains\Deployments\Pipeline;

use App\Domains\BuildBoost\Models\BuildMachine;
use App\Domains\BuildBoost\Enums\BoostSize;
use App\Domains\Deployments\Support\SecretRedactor;
use App\Domains\Applications\Enums\AppType;
use App\Domains\Applications\Models\Application;
use App\Domains\Deployments\Exceptions\DeploymentFailed;
use App\Domains\Deployments\Models\Deployment;
use App\Domains\Provisioning\ScriptRenderer;
use App\Domains\Servers\Models\Server;
use App\Domains\Shared\Support\LiveOutputBuffer;
use App\Domains\Ssh\Contracts\SshService;
use App\Domains\Ssh\Data\CommandResult;

/**
 * Everything a deployment's stages share: the deployment, app and server, the release
 * being built, the resolved app type and what earlier stages learned.
 */
final class DeploymentContext
{
    public AppType $type;

    public string $packageManager = 'npm';

    /** @var array<string, mixed>|null decoded package.json, when there is one */
    public ?array $package = null;

    /** Node major the repository asks for, when it isn't the server's own (see NodeVersion). */
    public ?int $nodeMajor = null;

    /** The server's own Node major (from the detect step), so a build machine can match it. */
    public ?int $serverNodeMajor = null;

    /** @var array<string, string> package manager => version installed on the server, e.g. ['pnpm' => '9.12.0'] */
    public array $packageManagerVersions = [];

    /** The build machine size when Install and Build run on a Build boost machine. */
    public ?BoostSize $boost = null;

    /** The machine this deployment builds on, once started. */
    public ?BuildMachine $buildMachine = null;

    /** Color the new release starts on (proxied types). */
    public ?string $color = null;

    /** Release the app served before this deploy (PHP/static), from the activate script. */
    public ?string $previousRelease = null;

    private ?LiveOutputBuffer $output = null;

    private ?SecretRedactor $redactor = null;

    /** Output held back until its line completes, so a secret split across chunks is still masked. */
    private string $pendingLine = '';

    /** Added to a failure reason when the step was killed for memory. */
    public const OUT_OF_MEMORY = 'The server ran out of memory during this step';

    private function __construct(
        public readonly Deployment $deployment,
        public readonly Application $app,
        public readonly Server $server,
        public string $releasePath,
    ) {
        $this->type = $app->type;
        $this->boost = $deployment->build_boost;
    }

    public static function for(Deployment $deployment): self
    {
        $app = $deployment->application;
        $target = $deployment->rollback_of !== null
            ? Deployment::withoutTeamScope()->whereKey($deployment->rollback_of)->value('release_path')
            : null;

        return new self($deployment, $app, $app->server, is_string($target) ? $target : $app->path().'/releases/'.$deployment->ulid);
    }

    /** A rollback re-activates an existing release: nothing is cloned, installed or built. */
    public function isRollback(): bool
    {
        return $this->deployment->rollback_of !== null;
    }

    public function useOutput(?LiveOutputBuffer $output): void
    {
        $this->output = $output;
    }

    public function output(string $text): void
    {
        if ($this->redactor === null) {
            $this->output?->write($text);

            return;
        }

        $text = $this->pendingLine.$text;
        $cut = strrpos($text, "\n");

        if ($cut === false) {
            $this->pendingLine = $text;

            return;
        }

        $this->pendingLine = substr($text, $cut + 1);
        $this->output?->write($this->redactor->redact(substr($text, 0, $cut + 1)));
    }

    public function useRedactor(?SecretRedactor $redactor): void
    {
        $this->redactor = $redactor;
    }

    public function redactor(): ?SecretRedactor
    {
        return $this->redactor;
    }

    /** Write any held-back partial line (redacted) and push buffered output out. */
    public function flushOutput(): void
    {
        if ($this->pendingLine !== '') {
            $pending = $this->pendingLine;
            $this->pendingLine = '';
            $this->output?->write($this->redactor?->redact($pending) ?? $pending);
        }

        $this->output?->flush();
    }

    /**
     * Run a deploy script on the server as the upentra user (or as root), streaming its
     * output into the current stage.
     *
     * @param  array<string, mixed>  $data
     * @param  string|null  $outOfMemoryHelp  what to try, added when the step was killed for memory
     * @param  array<int, string>  $exitReasons  a more precise reason than $failure for some exit codes
     *
     * @throws DeploymentFailed when the script exits non-zero (with $failure as the reason)
     */
    public function run(string $script, array $data, string $failure, bool $asRoot = false, int $timeout = 1800, ?string $outOfMemoryHelp = null, array $exitReasons = []): CommandResult
    {
        $result = $this->attempt($script, $data, $asRoot, $timeout);

        if ($result->timedOut) {
            throw new DeploymentFailed("{$failure} It ran for longer than ".intdiv($timeout, 60).' minutes.');
        }

        if (! $result->successful() && isset($exitReasons[$result->exitCode])) {
            throw new DeploymentFailed($exitReasons[$result->exitCode]);
        }

        if (! $result->successful()) {
            throw new DeploymentFailed(self::killedForMemory($result)
                ? trim("{$failure} ".self::OUT_OF_MEMORY.' (the process was killed). '.($outOfMemoryHelp ?? ''))
                : $failure);
        }

        return $result;
    }

    /**
     * Exit 137 is SIGKILL, what the OOM killer sends; docker, the kernel and task runners also say so
     * in the output. Turborepo and friends exit 1 and keep printing the other tasks' output after the
     * killed one, so the tail searched is long.
     */
    public static function killedForMemory(CommandResult $result): bool
    {
        return $result->exitCode === 137
            || preg_match('/out of memory|oom[- ]?kill|exit code:? 137|exited \(137\)|signal:? "?SIGKILL|\bKilled\b\s*$/mi', substr($result->output, -50000)) === 1;
    }

    /**
     * Like run(), but returns the result whatever the exit code.
     *
     * @param  array<string, mixed>  $data
     */
    public function attempt(string $script, array $data, bool $asRoot = false, int $timeout = 1800): CommandResult
    {
        $renderer = app(ScriptRenderer::class);
        $rendered = $asRoot ? $renderer->render($script, $data) : $renderer->renderAsUser($script, $data);

        return app(SshService::class)->runScript($this->server, $rendered, $this->output(...), $timeout);
    }

    /**
     * The server facts the detect step prints: OS release, CPU, Node major and package manager
     * versions. Missing markers come back null or empty.
     *
     * @return array{osVersion: string|null, arch: string|null, nodeMajor: int|null, packageManagers: array<string, string>}
     */
    public static function serverFacts(string $output): array
    {
        $text = fn (string $name): ?string => ($value = trim((string) self::marker($output, $name))) !== '' && preg_match('/^[A-Za-z0-9._-]{1,16}$/', $value) === 1 ? $value : null;
        $node = $text('servernode');

        $managers = [];
        foreach (explode("\n", (string) base64_decode((string) self::marker($output, 'pm'), true)) as $line) {
            if (preg_match('/^(pnpm|yarn|bun) (\d+\.\d+\.\d+)\s*$/', trim($line), $m) === 1) {
                $managers[$m[1]] = $m[2];
            }
        }

        return [
            'osVersion' => $text('osversion'),
            'arch' => $text('arch'),
            'nodeMajor' => $node !== null && ctype_digit($node) ? (int) $node : null,
            'packageManagers' => $managers,
        ];
    }

    /** The value printed by a script as `::{name}:: value`. */
    public static function marker(string $output, string $name): ?string
    {
        return preg_match('/^::'.preg_quote($name, '/').'::[ \t]*(.*)$/m', $output, $m) === 1 ? trim($m[1]) : null;
    }
}
