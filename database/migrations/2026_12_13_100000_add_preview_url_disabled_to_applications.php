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
            // "Disable Upentra Preview URL": the free <app>.upentra.com address stops serving
            // the app. Honoured only while a verified HTTPS custom domain exists.
            $table->boolean('preview_url_disabled')->default(false)->after('force_https');
        });
    }

    public function down(): void
    {
        Schema::table('applications', function (Blueprint $table) {
            $table->dropColumn('preview_url_disabled');
        });
    }
};
