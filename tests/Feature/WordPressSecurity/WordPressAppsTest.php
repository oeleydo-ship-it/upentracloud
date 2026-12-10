<?php

declare(strict_types=1);

use App\Domains\Applications\Models\Application;
use App\Domains\WordPressSecurity\Models\WpSecurityState;
use App\Domains\WordPressSecurity\Services\WordPressApps;

it('treats wordpress and woocommerce template apps as WordPress', function () {
    $detector = app(WordPressApps::class);

    expect($detector->isWordPress(templateApp('wordpress')))->toBeTrue()
        ->and($detector->isWordPress(templateApp('woocommerce')))->toBeTrue();
});

it('does not treat other apps as WordPress', function () {
    $detector = app(WordPressApps::class);
    $git = Application::factory()->create();
    $bare = Application::factory()->create(['source' => 'template']);

    expect($detector->isWordPress($git))->toBeFalse()
        ->and($detector->isWordPress(templateApp('ghost')))->toBeFalse()
        ->and($detector->isWordPress($bare))->toBeFalse();
});

it('keeps one security state per app', function () {
    $app = templateApp();

    $first = WpSecurityState::for($app);
    $second = WpSecurityState::for($app);

    expect($first->id)->toBe($second->id)
        ->and($first->team_id)->toBe($app->team_id)
        ->and($first->score)->toBeNull();
});
