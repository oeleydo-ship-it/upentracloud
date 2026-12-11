<?php

declare(strict_types=1);

namespace App\Domains\Ai\Services;

use App\Domains\Applications\Models\Application;
use App\Domains\Deployments\Models\Deployment;
use App\Domains\Deployments\Models\DeploymentStage;
use App\Domains\Domains\Models\Domain;

/**
 * Grounds AI deployment diagnosis and "how to deploy" guidance in the real
 * application configuration, uptime status, and deployment stage logs
 * (strictly excluding secret environment values).
 */
final class DeploymentAssistant
{
    public function __construct(private readonly AiClient $client) {}

    /**
     * Analyzes the application's latest (or specified) deployment, detects any error,
     * explains the root cause, and provides step-by-step fix & deployment instructions.
     *
     * @return array{
     *   summary: string,
     *   detectedError: string|null,
     *   category: string,
     *   rootCause: string,
     *   steps: list<string>,
     *   commands: list<string>,
     *   deployGuide: list<string>
     * }
     */
    public function analyze(Application $app, ?Deployment $deployment = null): array
    {
        $context = $this->buildContext($app, $deployment);

        $systemPrompt = <<<'PROMPT'
You are the Upentra Cloud AI Deployment Assistant.
Analyze the provided application configuration, domain uptime status, and deployment logs.
Detect any build, dependency, runtime, database, SSL/DNS, or configuration error, explain the root cause clearly, and give concrete step-by-step instructions on how to fix it and deploy on Upentra Cloud (mentioning Upentra tabs like Environment, Domains, Runtime Logs, Console, Settings, and Redeploy / Build Boost where relevant).

Respond ONLY with a valid JSON object matching this exact schema (no markdown code fences, no extra text):
{
  "summary": "1-2 sentence high-level status or diagnosis",
  "detectedError": "Exact error detected from logs or uptime, or null if no error is present",
  "category": "one of: build, dependency, runtime, database, network, configuration, healthy, setup",
  "rootCause": "Clear explanation of why this happened (or current deployment readiness)",
  "steps": ["Actionable step 1", "Actionable step 2"],
  "commands": ["Optional shell or artisan/npm command to run, if helpful"],
  "deployGuide": ["Step 1 to deploy/verify this stack on Upentra Cloud", "Step 2"]
}
PROMPT;

        $raw = $this->client->chat(
            systemPrompt: $systemPrompt,
            messages: [['role' => 'user', 'content' => $context]],
            maxTokens: 1500,
        );

        return $this->parseAnalysis($raw);
    }

    /**
     * Answers a user question about deploying or troubleshooting the application.
     *
     * @param  list<array{role: 'user'|'assistant', content: string}>  $history
     */
    public function ask(Application $app, string $question, ?Deployment $deployment = null, array $history = []): string
    {
        $context = $this->buildContext($app, $deployment);

        $systemPrompt = <<<PROMPT
You are the Upentra Cloud AI Deployment Assistant.
Help the user deploy their application, diagnose errors, configure environment variables, domains, SSL, databases, workers, and cron jobs on Upentra Cloud.
Be concise, practical, and accurate. Never ask for or output secret values.

Current application context:
{$context}
PROMPT;

        $messages = array_slice($history, -8);
        $messages[] = ['role' => 'user', 'content' => $question];

        return $this->client->chat(
            systemPrompt: $systemPrompt,
            messages: $messages,
            maxTokens: 1200,
        );
    }

    private function buildContext(Application $app, ?Deployment $deployment): string
    {
        $app->loadMissing(['server', 'domains', 'environments.variables']);
        $deployment ??= $app->deployments()->latest('id')->first();

        $type = $app->effectiveType()?->value ?? $app->type->value;
        $envKeys = $app->environments
            ->flatMap(fn ($env) => $env->variables->pluck('key'))
            ->unique()
            ->sort()
            ->values()
            ->all();

        $domainLines = $app->domains->map(function (Domain $d): string {
            $status = $d->uptime_status ?? 'pending';
            $cert = $d->certificate_status ?? 'none';

            return "- {$d->hostname} (kind={$d->kind}, ssl={$cert}, uptime={$status})";
        })->all();

        $lines = [
            "App Name: {$app->name}",
            "Framework / Type: {$type}",
            'Repository: '.($app->repository_url ?? 'marketplace template')." (branch: {$app->branch})",
            'Health Check Path: '.($app->health_check_path ?: '/'),
            'Build Command: '.($app->build_command ?: '(auto)'),
            'Start Command: '.($app->start_command ?: '(auto)'),
            'PHP Version: '.($app->php_version ?: '(default)'),
            'Environment Variable Keys (values redacted): '.($envKeys === [] ? 'none' : implode(', ', $envKeys)),
            'Domains:',
            ...($domainLines === [] ? ['- none'] : $domainLines),
        ];

        if ($deployment !== null) {
            $lines[] = '';
            $lines[] = "Latest Deployment ({$deployment->ulid}):";
            $lines[] = "Status: {$deployment->status->value} (trigger: {$deployment->trigger}, branch: {$deployment->branch})";
            if ($deployment->failure_reason !== null && $deployment->failure_reason !== '') {
                $lines[] = "Failure Reason: {$deployment->failure_reason}";
            }

            $stages = $deployment->stages()->get();
            foreach ($stages as $stage) {
                /** @var DeploymentStage $stage */
                $output = trim((string) $stage->output);
                if ($output === '' && $stage->status->value !== 'failed') {
                    continue;
                }
                // Keep the tail of each stage log so errors at the end are always preserved.
                $limit = $stage->status->value === 'failed' ? 4000 : 1200;
                if (strlen($output) > $limit) {
                    $output = "...(truncated)...\n".substr($output, -$limit);
                }
                $lines[] = "--- Stage: {$stage->stage->value} ({$stage->status->value}) ---";
                $lines[] = $output !== '' ? $output : '(no output)';
            }
        } else {
            $lines[] = '';
            $lines[] = 'Latest Deployment: None yet (not deployed).';
        }

        return implode("\n", $lines);
    }

    /**
     * @return array{
     *   summary: string,
     *   detectedError: string|null,
     *   category: string,
     *   rootCause: string,
     *   steps: list<string>,
     *   commands: list<string>,
     *   deployGuide: list<string>
     * }
     */
    private function parseAnalysis(string $raw): array
    {
        $cleaned = trim($raw);
        if (preg_match('/^```(?:json)?\s*(.*?)\s*```$/is', $cleaned, $m) === 1) {
            $cleaned = trim($m[1]);
        }

        $decoded = json_decode($cleaned, true);
        if (is_array($decoded)) {
            return [
                'summary' => is_string($decoded['summary'] ?? null) ? trim($decoded['summary']) : 'Analysis complete.',
                'detectedError' => is_string($decoded['detectedError'] ?? null) && trim($decoded['detectedError']) !== ''
                    ? trim($decoded['detectedError'])
                    : null,
                'category' => is_string($decoded['category'] ?? null) ? trim($decoded['category']) : 'configuration',
                'rootCause' => is_string($decoded['rootCause'] ?? null) ? trim($decoded['rootCause']) : '',
                'steps' => $this->stringList($decoded['steps'] ?? []),
                'commands' => $this->stringList($decoded['commands'] ?? []),
                'deployGuide' => $this->stringList($decoded['deployGuide'] ?? []),
            ];
        }

        return [
            'summary' => 'AI Deployment Analysis',
            'detectedError' => null,
            'category' => 'configuration',
            'rootCause' => $raw,
            'steps' => [],
            'commands' => [],
            'deployGuide' => [],
        ];
    }

    /** @return list<string> */
    private function stringList(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }

        return array_values(array_filter(
            array_map(fn ($item) => is_string($item) ? trim($item) : '', $value),
            fn (string $item) => $item !== '',
        ));
    }
}
