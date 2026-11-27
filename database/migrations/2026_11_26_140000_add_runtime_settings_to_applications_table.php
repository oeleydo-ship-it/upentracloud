<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('applications', function (Blueprint $table) {
            $table->string('client_max_body_size', 16)->default('64m')->after('health_check_path');
            $table->unsignedSmallInteger('proxy_read_timeout')->default(300)->after('client_max_body_size');
            $table->boolean('force_https')->default(true)->after('proxy_read_timeout');
            $table->boolean('security_headers')->default(false)->after('force_https');
            $table->boolean('maintenance_mode')->default(false)->after('security_headers');
            $table->boolean('basic_auth_enabled')->default(false)->after('maintenance_mode');
            $table->string('basic_auth_user', 64)->nullable()->after('basic_auth_enabled');
            $table->string('basic_auth_password_hash', 255)->nullable()->after('basic_auth_user');
        });
    }

    public function down(): void
    {
        Schema::table('applications', function (Blueprint $table) {
            $table->dropColumn([
                'client_max_body_size',
                'proxy_read_timeout',
                'force_https',
                'security_headers',
                'maintenance_mode',
                'basic_auth_enabled',
                'basic_auth_user',
                'basic_auth_password_hash',
            ]);
        });
    }
};
