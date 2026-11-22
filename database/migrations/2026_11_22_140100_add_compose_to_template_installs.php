<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** The compose file as installed: later template edits never change a running install. */
    public function up(): void
    {
        Schema::table('template_installs', function (Blueprint $table) {
            $table->longText('compose')->after('template_version');
        });
    }

    public function down(): void
    {
        Schema::table('template_installs', function (Blueprint $table) {
            $table->dropColumn('compose');
        });
    }
};
