<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Corteza behind Upentra's HTTPS proxy rejected its own sign-in redirect ("invalid redirect uri")
 * because it thought it was served over plain HTTP. Template sync never changes a template that
 * already exists, so this adds the three settings to the stored Corteza template, right after its
 * DOMAIN line, leaving anything else an admin changed alone. New installs pick it up; an existing
 * Corteza app needs a reinstall (its first boot stored the http:// redirect).
 */
return new class extends Migration
{
    private const MARKER = 'HTTP_SSL_TERMINATED';

    public function up(): void
    {
        if (! Schema::hasTable('templates')) {
            return;
        }

        $template = DB::table('templates')->where('slug', 'corteza')->first(['id', 'docker_template']);

        if ($template === null || str_contains((string) $template->docker_template, self::MARKER)) {
            return;
        }

        $compose = preg_replace(
            '/^(\s*)DOMAIN: "\{\{UPENTRA_DOMAIN\}\}"\r?\n/m',
            "\$0\$1HTTP_SSL_TERMINATED: \"true\"\n\$1AUTH_BASE_URL: \"{{UPENTRA_URL}}/auth\"\n\$1AUTH_SESSION_COOKIE_SECURE: \"true\"\n",
            (string) $template->docker_template,
            1,
            $count,
        );

        if ($count === 1 && is_string($compose)) {
            DB::table('templates')->where('id', $template->id)->update(['docker_template' => $compose, 'updated_at' => now()]);
        }
    }

    public function down(): void
    {
        // Nothing to undo: the settings are correct for every HTTPS install.
    }
};
