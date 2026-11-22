<?php

declare(strict_types=1);

use App\Domains\Applications\Enums\AppType;
use App\Domains\Applications\Models\Application;
use App\Domains\Domains\Actions\CreatePlatformDomain;
use App\Domains\Domains\Drivers\FakeDns;
use App\Domains\Marketplace\Models\Template;
use App\Domains\Marketplace\Services\ComposeRenderer;
use Illuminate\Validation\ValidationException;
use Symfony\Component\Yaml\Yaml;

function rendererTemplate(): Template
{
    return Template::factory()->make([
        'docker_template' => "services:\n  web:\n    image: x:1\n    ports:\n      - \"127.0.0.1:{{UPENTRA_PORT}}:80\"\n    environment:\n      PASS: {{DB_PASSWORD}}\n      URL: \"{{UPENTRA_URL}}\"\n      EMAIL: '{{ADMIN_EMAIL}}'\n",
        'environment_variables' => [
            ['key' => 'DB_PASSWORD', 'label' => 'Database password', 'default' => null, 'required' => true, 'generate' => 'password'],
            ['key' => 'ADMIN_EMAIL', 'label' => 'Admin email', 'default' => null, 'required' => true, 'generate' => 'none'],
            ['key' => 'SITE_TITLE', 'label' => 'Site title', 'default' => 'My site', 'required' => false, 'generate' => 'none'],
        ],
    ]);
}

it('turns placeholders into compose variables and stays valid YAML', function () {
    $compose = (new ComposeRenderer)->compose(rendererTemplate());

    expect($compose)->toContain('PASS: ${DB_PASSWORD}')->toContain('"${UPENTRA_URL}"')->not->toContain('{{')
        ->and(Yaml::parse($compose)['services']['web']['environment']['URL'])->toBe('${UPENTRA_URL}');
});

it('writes literal single-quoted env lines', function () {
    $env = (new ComposeRenderer)->envFile(['A' => 'p@$$w0rd ${HOME} $(id) `x` "q" \\n', 'B' => '']);

    expect($env)->toBe("A='p@\$\$w0rd \${HOME} \$(id) `x` \"q\" \\n'\nB=''\n");
});

it('refuses values that would break the env file', function (string $value) {
    (new ComposeRenderer)->envFile(['A' => $value]);
})->throws(InvalidArgumentException::class)->with(["it's", "a\nb", "a\rb"]);

it('generates secrets, applies input and defaults', function () {
    $values = (new ComposeRenderer)->values(rendererTemplate(), ['ADMIN_EMAIL' => 'me@example.com', 'DB_PASSWORD' => 'ignored']);

    expect($values['DB_PASSWORD'])->toMatch('/^[A-Za-z0-9]{32}$/')
        ->and($values['ADMIN_EMAIL'])->toBe('me@example.com')
        ->and($values['SITE_TITLE'])->toBe('My site')
        ->and($values)->not->toHaveKey('UPENTRA_URL');
});

it('asks for required input and rejects unsafe input', function (array $input, string $field, string $message) {
    try {
        (new ComposeRenderer)->values(rendererTemplate(), $input);
        $this->fail('Expected a validation error.');
    } catch (ValidationException $e) {
        expect($e->errors()[$field][0])->toBe($message);
    }
})->with([
    'missing' => [[], 'values.ADMIN_EMAIL', 'Enter admin email.'],
    'quote' => [['ADMIN_EMAIL' => "o'neil@example.com"], 'values.ADMIN_EMAIL', "Admin email can't contain quotes or line breaks, or end with a backslash."],
    'newline' => [['ADMIN_EMAIL' => "a\nb"], 'values.ADMIN_EMAIL', "Admin email can't contain quotes or line breaks, or end with a backslash."],
    'too long' => [['ADMIN_EMAIL' => str_repeat('a', 501)], 'values.ADMIN_EMAIL', 'Admin email must be 500 characters or fewer.'],
]);

it('fills the reserved values from the app', function () {
    FakeDns::install();
    $app = Application::factory()->type(AppType::Docker)->create();
    $domain = app(CreatePlatformDomain::class)->handle($app);

    expect((new ComposeRenderer)->reserved($app))->toBe([
        'UPENTRA_PORT' => (string) $app->port_blue,
        'UPENTRA_DOMAIN' => $domain->hostname,
        'UPENTRA_URL' => 'https://'.$domain->hostname,
    ]);
});

it('refuses a trailing backslash, which would swallow the closing quote', function () {
    expect(fn () => (new ComposeRenderer)->envFile(['A' => 'abc\\']))->toThrow(InvalidArgumentException::class)
        ->and((new ComposeRenderer)->envFile(['A' => 'a\\b']))->toBe("A='a\\b'\n");

    try {
        (new ComposeRenderer)->values(rendererTemplate(), ['ADMIN_EMAIL' => 'me@example.com\\']);
        $this->fail('Expected a validation error.');
    } catch (ValidationException $e) {
        expect($e->errors()['values.ADMIN_EMAIL'][0])->toBe("Admin email can't contain quotes or line breaks, or end with a backslash.");
    }
});
