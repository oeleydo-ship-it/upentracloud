<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Manual deploys: new apps no longer deploy on every push (existing apps keep their
 * setting), and a push to a manual app is kept as the "waiting" commit to deploy.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('applications', function (Blueprint $table): void {
            $table->boolean('auto_deploy')->default(false)->change();
            $table->string('pending_commit_sha', 40)->nullable()->after('auto_deploy');
            $table->string('pending_commit_message', 500)->nullable()->after('pending_commit_sha');
            $table->timestamp('pending_commit_at')->nullable()->after('pending_commit_message');
        });
    }

    public function down(): void
    {
        Schema::table('applications', function (Blueprint $table): void {
            $table->dropColumn(['pending_commit_sha', 'pending_commit_message', 'pending_commit_at']);
            $table->boolean('auto_deploy')->default(true)->change();
        });
    }
};
