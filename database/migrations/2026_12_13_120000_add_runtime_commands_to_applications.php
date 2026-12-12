<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * start_command replaces `<package manager> run start` (Node) or the built binary (Rust, Go).
 * Rust and Go apps build with the toolchain on the server, or with build_with = docker from
 * dockerfile_path (default Dockerfile), listening on container_port (default 3000).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('applications', function (Blueprint $table) {
            $table->string('start_command', 1000)->nullable()->after('build_command');
            $table->string('build_with', 10)->nullable()->after('start_command');
            $table->string('dockerfile_path', 200)->nullable()->after('build_with');
            $table->unsignedInteger('container_port')->nullable()->after('dockerfile_path');
        });
    }

    public function down(): void
    {
        Schema::table('applications', function (Blueprint $table) {
            $table->dropColumn(['start_command', 'build_with', 'dockerfile_path', 'container_port']);
        });
    }
};
