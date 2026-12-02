<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * How to sign in to a marketplace app: the template's `admin` block, and the login each
 * install got from it (encrypted, since it holds the generated admin password).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('templates', function (Blueprint $table) {
            $table->json('admin_login')->nullable()->after('environment_variables');
        });

        Schema::table('template_installs', function (Blueprint $table) {
            $table->text('admin_login')->nullable()->after('compose');
        });
    }

    public function down(): void
    {
        Schema::table('template_installs', function (Blueprint $table) {
            $table->dropColumn('admin_login');
        });

        Schema::table('templates', function (Blueprint $table) {
            $table->dropColumn('admin_login');
        });
    }
};
