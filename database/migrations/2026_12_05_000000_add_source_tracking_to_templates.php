<?php

declare(strict_types=1);

use App\Domains\Marketplace\Models\Template;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Which file in database/templates a template came from and what that file looked like when
 * last synced, so a changed file updates the template on deploy. A template an admin has
 * edited is held instead and flagged as having an update available.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('templates', function (Blueprint $table) {
            $table->string('source_file', 120)->nullable()->after('is_active');
            $table->char('source_hash', 64)->nullable()->after('source_file');
            $table->timestamp('edited_at')->nullable()->after('source_hash');
            $table->boolean('update_available')->default(false)->after('edited_at');
        });

        // Admin edits made before this column existed are in the audit log: keep holding them.
        $edited = DB::table('audit_logs')
            ->where('action', 'template.updated')
            ->where('subject_type', (new Template)->getMorphClass())
            ->groupBy('subject_id')
            ->selectRaw('subject_id, max(created_at) as edited_at')
            ->pluck('edited_at', 'subject_id');

        foreach ($edited as $id => $at) {
            DB::table('templates')->where('id', $id)->update(['edited_at' => $at]);
        }
    }

    public function down(): void
    {
        Schema::table('templates', function (Blueprint $table) {
            $table->dropColumn(['source_file', 'source_hash', 'edited_at', 'update_available']);
        });
    }
};
