<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sip_log_files', function (Blueprint $table) {
            $table->unsignedTinyInteger('progress')->default(0)->after('status');
            $table->unsignedInteger('duration_ms')->nullable()->after('calls_count');
            $table->timestamp('processed_at')->nullable()->after('duration_ms')->index();
        });
    }

    public function down(): void
    {
        Schema::table('sip_log_files', function (Blueprint $table) {
            $table->dropIndex(['processed_at']);
            $table->dropColumn(['progress', 'duration_ms', 'processed_at']);
        });
    }
};
