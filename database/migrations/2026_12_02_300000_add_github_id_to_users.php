<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** The GitHub account a user signs in with ("Continue with GitHub"). */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('github_id', 32)->nullable()->unique()->after('email_verified_at');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropUnique(['github_id']);
            $table->dropColumn('github_id');
        });
    }
};
