<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Rangos IPv4 como enteros, para buscar el país sin servicios externos.
        Schema::create('ip_countries', function (Blueprint $table) {
            $table->unsignedBigInteger('start')->primary();
            $table->unsignedBigInteger('end');
            $table->char('country', 2);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ip_countries');
    }
};
