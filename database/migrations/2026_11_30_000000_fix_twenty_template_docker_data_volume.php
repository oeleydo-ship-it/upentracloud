<?php

declare(strict_types=1);

use App\Domains\Marketplace\Services\ComposeRenderer;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Yaml\Yaml;

/**
 * The first Twenty CRM template never mounted /app/docker-data, so the server
 * container restarted forever and every deploy timed out in Testing. The seeder
 * only adds missing templates, and installs keep their own copy of the compose
 * file, so push the fixed compose to both. Rows that already have the mount
 * (fixed, or edited by an admin) are left alone. The next deploy applies it.
 */
return new class extends Migration
{
    public function up(): void
    {
        $file = database_path('templates/twenty.yaml');
        if (! is_file($file)) {
            return;
        }

        $fixed = (string) Yaml::parseFile($file)['compose'];

        $template = DB::table('templates')->where('slug', 'twenty')->first(['id', 'docker_template']);
        if ($template === null) {
            return;
        }

        if (! str_contains((string) $template->docker_template, '/app/docker-data')) {
            DB::table('templates')->where('id', $template->id)->update([
                'docker_template' => $fixed,
                'updated_at' => now(),
            ]);
        }

        DB::table('template_installs')
            ->where('template_id', $template->id)
            ->where('compose', 'not like', '%/app/docker-data%')
            ->update([
                'compose' => ComposeRenderer::placeholdersToVariables($fixed),
                'updated_at' => now(),
            ]);
    }

    public function down(): void
    {
        // Not reversible: the old compose can't start Twenty.
    }
};
