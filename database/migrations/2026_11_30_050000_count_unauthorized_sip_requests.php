<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sip_calls', function (Blueprint $table) {
            // IP externa a la que se le envió el reto de autenticación (401/407).
            $table->string('challenged_ip', 45)->nullable();
            $table->index(['challenged_ip', 'first_at']);
        });

        Schema::table('sip_ip_stats', function (Blueprint $table) {
            // Rechazos por cuenta inválida o clave errónea (no por saldo o destino).
            $table->unsignedInteger('unauthorized')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('sip_calls', function (Blueprint $table) {
            $table->dropIndex(['challenged_ip', 'first_at']);
            $table->dropColumn('challenged_ip');
        });
        Schema::table('sip_ip_stats', fn (Blueprint $table) => $table->dropColumn('unauthorized'));
    }
};
