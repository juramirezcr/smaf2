<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sip_calls', function (Blueprint $table) {
            $table->string('source_ip', 45)->nullable();
            $table->index(['source_ip', 'first_at']);
        });

        // Autorizaciones por IP en cada lote; se borra junto con su archivo.
        Schema::create('sip_ip_stats', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sip_log_file_id')->constrained()->cascadeOnDelete();
            $table->string('ip', 45);
            $table->dateTime('seen_at');
            $table->unsignedInteger('register_ok')->default(0);
            $table->unsignedInteger('register_failed')->default(0);
            $table->unsignedInteger('call_ok')->default(0);
            $table->unsignedInteger('call_failed')->default(0);
            $table->unsignedInteger('invalid_account')->default(0);
            // Cuentas con las que se intentó y fueron rechazadas.
            $table->string('accounts', 500)->default('');
            $table->index(['seen_at', 'ip']);
            $table->index(['ip', 'seen_at']);
        });

        // Historial de bloqueos: no se borra con los logs.
        Schema::create('sip_ip_blocks', function (Blueprint $table) {
            $table->id();
            $table->string('ip', 45)->index();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('reason')->default('');
            $table->timestamp('expires_at')->index();
            $table->timestamp('released_at')->nullable();
            $table->unsignedBigInteger('released_by')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sip_ip_blocks');
        Schema::dropIfExists('sip_ip_stats');
        Schema::table('sip_calls', function (Blueprint $table) {
            $table->dropIndex(['source_ip', 'first_at']);
            $table->dropColumn('source_ip');
        });
    }
};
