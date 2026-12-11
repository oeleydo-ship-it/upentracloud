<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('team_members', function (Blueprint $table): void {
            if (! Schema::hasColumn('team_members', 'permissions')) {
                $table->json('permissions')->nullable()->after('role');
            }
            if (! Schema::hasColumn('team_members', 'restrict_to_assigned_sites')) {
                $table->boolean('restrict_to_assigned_sites')->default(false)->after('permissions');
            }
        });

        if (! Schema::hasTable('team_member_applications')) {
            Schema::create('team_member_applications', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('team_id')->constrained('teams')->cascadeOnDelete();
                $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
                $table->foreignId('application_id')->constrained('applications')->cascadeOnDelete();
                $table->timestamps();

                $table->unique(['team_id', 'user_id', 'application_id'], 'team_member_apps_unique');
                $table->index(['team_id', 'user_id'], 'team_member_apps_team_user_idx');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('team_member_applications');

        Schema::table('team_members', function (Blueprint $table): void {
            $cols = array_values(array_filter(
                ['permissions', 'restrict_to_assigned_sites'],
                static fn (string $c): bool => Schema::hasColumn('team_members', $c),
            ));
            if ($cols !== []) {
                $table->dropColumn($cols);
            }
        });
    }
};
