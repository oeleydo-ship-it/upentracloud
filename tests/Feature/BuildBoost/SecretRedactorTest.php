<?php

declare(strict_types=1);

use App\Domains\Applications\Models\Application;
use App\Domains\Deployments\Models\Deployment;
use App\Domains\Deployments\Pipeline\DeploymentContext;
use App\Domains\Deployments\Support\SecretRedactor;
use App\Domains\Shared\Support\LiveOutputBuffer;

function appWithSecrets(): Application
{
    $app = Application::factory()->create();
    $app->production()->variables()->create(['key' => 'API_TOKEN', 'value' => 's3cr3t-value-123']);
    $app->production()->variables()->create(['key' => 'SHORT', 'value' => 'abcde']);

    return $app;
}

it('masks env values of 8 or more characters', function () {
    $redactor = SecretRedactor::for(appWithSecrets());

    expect($redactor->redact("token is s3cr3t-value-123 and abcde\n"))->toBe("token is •••••• and abcde\n");
});

it('masks a value split across two output chunks once the line completes', function () {
    $app = appWithSecrets();
    $context = DeploymentContext::for(Deployment::factory()->for($app, 'application')->create());
    $out = '';
    $context->useOutput(new LiveOutputBuffer(
        stored: fn (): string => $out,
        persist: function (string $text) use (&$out): void {
            $out = $text;
        },
        broadcast: fn (string $piece) => null,
    ));
    $context->useRedactor(SecretRedactor::for($app));

    $context->output('key=s3cr3t-va');
    $context->output("lue-123\nnext s3cr3t-value-1");
    $context->flushOutput();

    expect($out)->toBe("key=••••••\nnext s3cr3t-value-1")
        ->not->toContain('s3cr3t-value-123');
});
