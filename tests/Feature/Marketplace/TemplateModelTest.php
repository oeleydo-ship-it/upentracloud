<?php

declare(strict_types=1);

use App\Domains\Applications\Models\Application;
use App\Domains\Marketplace\Enums\TemplateCategory;
use App\Domains\Marketplace\Models\Template;
use App\Domains\Marketplace\Models\TemplateInstall;
use App\Domains\Teams\Tenancy\CurrentTeam;
use App\Models\User;

it('has exactly the spec categories', function () {
    expect(array_map(fn (TemplateCategory $c) => $c->label(), TemplateCategory::cases()))
        ->toBe(['CMS', 'ERP', 'CRM', 'Helpdesk', 'Ecommerce', 'Analytics', 'Automation', 'Dev tools']);
});

it('lists the placeholders its compose file uses', function () {
    $template = Template::factory()->create([
        'docker_template' => "services:\n  web:\n    image: x:1\n    environment:\n      A: '{{DB_PASSWORD}}'\n      B: '{{UPENTRA_URL}}'\n      C: '{{DB_PASSWORD}}'\n",
    ]);

    expect($template->placeholders())->toBe(['DB_PASSWORD', 'UPENTRA_URL']);
});

it('keeps variables as a list and hides retired templates from the active scope', function () {
    $live = Template::factory()->create(['environment_variables' => [['key' => 'ADMIN_EMAIL', 'label' => 'Admin email', 'default' => null, 'required' => true, 'generate' => 'none']]]);
    Template::factory()->create(['is_active' => false]);

    expect($live->fresh()->environment_variables[0]['key'])->toBe('ADMIN_EMAIL')
        ->and(Template::query()->active()->pluck('id')->all())->toBe([$live->id]);
});

it('marks apps installed from a template and scopes installs to the team', function () {
    $app = Application::factory()->create();
    $app->forceFill(['source' => 'template', 'repository_url' => null])->save();
    $install = TemplateInstall::query()->forceCreate(['team_id' => $app->team_id, 'application_id' => $app->id, 'template_id' => Template::factory()->create()->id, 'template_version' => '6.7', 'compose' => "services: {}\n"]);
    $stranger = User::factory()->withPersonalTeam()->create();

    expect($app->fresh()->isTemplate())->toBeTrue()
        ->and($app->fresh()->templateInstall->is($install))->toBeTrue()
        ->and(Application::factory()->create()->isTemplate())->toBeFalse();

    app(CurrentTeam::class)->set($stranger->currentTeam);
    expect(TemplateInstall::query()->count())->toBe(0);
});
