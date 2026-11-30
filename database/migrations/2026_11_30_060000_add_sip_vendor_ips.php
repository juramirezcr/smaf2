<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // IP de las conexiones de vendors configuradas en PortaOne: nunca se bloquean.
        Schema::create('sip_vendor_ips', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('client_id');
            $table->string('ip', 45)->index();
            $table->string('vendor_name')->default('');
            $table->string('description')->default('');
            $table->timestamps();
            $table->unique(['client_id', 'ip']);
        });

        Schema::table('sip_ip_stats', function (Blueprint $table) {
            // Cuentas que sí se autorizaron desde la IP, para asociarla a un cliente.
            $table->string('ok_accounts', 500)->default('');
        });
    }

    public function down(): void
    {
        Schema::table('sip_ip_stats', fn (Blueprint $table) => $table->dropColumn('ok_accounts'));
        Schema::dropIfExists('sip_vendor_ips');
    }
};
