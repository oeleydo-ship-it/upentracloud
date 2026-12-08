<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The ports sshd listens on, as the server's agent reports them, so a moved SSH port is noticed;
 * and since when Upentra can't open the SSH port (the server is up, but deploys can't connect).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('servers', function (Blueprint $table) {
            $table->json('sshd_ports')->nullable()->after('ssh_port');
            $table->timestamp('ssh_unreachable_since')->nullable()->after('unreachable_since');
            $table->string('ssh_unreachable_reason', 255)->nullable()->after('ssh_unreachable_since');
        });
    }

    public function down(): void
    {
        Schema::table('servers', function (Blueprint $table) {
            $table->dropColumn(['sshd_ports', 'ssh_unreachable_since', 'ssh_unreachable_reason']);
        });
    }
};
