<?php

declare(strict_types=1);

use App\Domains\Marketplace\Models\Template;
use App\Domains\Marketplace\Services\ComposeValidator;
use Database\Seeders\TemplateSeeder;

beforeEach(fn () => $this->seed(TemplateSeeder::class));

it('seeds the sixteen marketplace apps from the spec', function () {
    expect(Template::query()->active()->orderBy('slug')->pluck('slug')->all())->toBe([
        'appsmith', 'chatwoot', 'directus', 'erpnext', 'flarum', 'ghost', 'invoice-ninja', 'mautic',
        'meilisearch', 'n8n', 'nocodb', 'openproject', 'penpot', 'plausible', 'strapi', 'wordpress',
    ]);
});

it('only seeds templates that pass the safety checks', function () {
    $validator = new ComposeValidator;

    foreach (Template::all() as $template) {
        expect($validator->errors($template->docker_template, $template->environment_variables, $template->web_port))
            ->toBe([], "{$template->slug} failed validation");
    }
});

it('pins every image to an exact version', function () {
    foreach (Template::all() as $template) {
        preg_match_all('/image:\s*(\S+)/', $template->docker_template, $images);

        foreach ($images[1] as $image) {
            expect($image)->toMatch('/:(v?\d+(\.\d+)+)(-[a-z0-9.-]+)?$/', "{$template->slug} uses {$image}");
        }
    }
});

it('asks customers only for what can not be generated', function () {
    foreach (Template::all() as $template) {
        foreach ($template->environment_variables as $variable) {
            if ($variable['required'] && $variable['generate'] === 'none' && $variable['default'] === null) {
                expect($variable['key'])->toEndWith('EMAIL', "{$template->slug} asks for {$variable['key']}");
            }
        }

        expect($template->description)->not->toBe('')
            ->and($template->min_ram_mb)->toBeGreaterThanOrEqual(256)
            ->and($template->ready_timeout)->toBeBetween(60, 1200);
    }
});

it('is safe to run twice', function () {
    $this->seed(TemplateSeeder::class);

    expect(Template::query()->count())->toBe(16);
});
