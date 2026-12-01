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
            $table->string('horizon_user', 64)->nullable();
            // Encrypted with the app key: shown to the team, and hashed into nginx's htpasswd at install time.
            $table->text('horizon_password')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('applications', function (Blueprint $table) {
            $table->dropColumn(['horizon_user', 'horizon_password']);
        });
    }
};
