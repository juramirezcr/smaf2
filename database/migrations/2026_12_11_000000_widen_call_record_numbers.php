<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * PortaOne no siempre devuelve un número en CLD/CLI: en llamadas internas
     * añade una etiqueta, ej. "2000 (Vacante Servicio al cliente)". Con 32
     * caracteres el insert fallaba y tumbaba todo el lote de sincronización.
     */
    public function up(): void
    {
        Schema::table('call_records', function (Blueprint $table) {
            $table->string('origin')->nullable()->change();
            $table->string('destination')->change();
        });
    }

    public function down(): void
    {
        Schema::table('call_records', function (Blueprint $table) {
            $table->string('origin', 32)->nullable()->change();
            $table->string('destination', 32)->change();
        });
    }
};
