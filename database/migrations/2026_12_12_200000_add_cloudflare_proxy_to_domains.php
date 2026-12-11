<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('domains', function (Blueprint $table) {
            // DNS resolved to Cloudflare's proxy (orange cloud) at the last verification.
            $table->boolean('behind_cloudflare')->default(false)->after('verified_at');
            // Ownership proof for proxied domains: served over HTTP or published as TXT.
            $table->string('verification_token', 64)->nullable()->after('behind_cloudflare');
        });
    }

    public function down(): void
    {
        Schema::table('domains', function (Blueprint $table) {
            $table->dropColumn(['behind_cloudflare', 'verification_token']);
        });
    }
};
