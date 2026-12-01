<?php

namespace Tests;

use Illuminate\Database\Migrations\Migrator;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Laravel\Fortify\Features;

abstract class TestCase extends BaseTestCase
{
    /**
     * Also run tests/Support/migrations, so test-only tables exist without
     * DDL inside test transactions (which would force a full DB rebuild).
     */
    public function createApplication(): Application
    {
        $app = parent::createApplication();

        $app->afterResolving('migrator', function (Migrator $migrator): void {
            $migrator->path(base_path('tests/Support/migrations'));
        });

        return $app;
    }

    protected function setUp(): void
    {
        parent::setUp();

        // Pages are rendered without the Vite manifest so tests don't depend on a fresh asset build.
        $this->withoutVite();

        // A running Vite dev server (public/hot) would make Inertia try server-side rendering through it.
        config(['inertia.ssr.enabled' => false]);

        // Feature tests start on an empty database; don't send them to the setup wizard.
        config(['install.assume_installed' => true]);
    }

    protected function skipUnlessFortifyHas(string $feature, ?string $message = null): void
    {
        if (! Features::enabled($feature)) {
            $this->markTestSkipped($message ?? "Fortify feature [{$feature}] is not enabled.");
        }
    }
}
