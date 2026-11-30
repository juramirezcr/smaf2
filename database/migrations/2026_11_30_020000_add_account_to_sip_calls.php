<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sip_calls', function (Blueprint $table) {
            // Cuenta que origina la llamada y su customer en PortaOne.
            $table->string('account', 64)->nullable()->index();
            $table->unsignedBigInteger('i_customer')->nullable()->index();
            $table->unsignedTinyInteger('account_rank')->default(0);
            // El dashboard agrupa por resultado dentro de un rango de tiempo.
            $table->index(['first_at', 'final_status']);
        });
    }

    public function down(): void
    {
        Schema::table('sip_calls', function (Blueprint $table) {
            $table->dropIndex(['first_at', 'final_status']);
            $table->dropIndex(['account']);
            $table->dropIndex(['i_customer']);
            $table->dropColumn(['account', 'i_customer', 'account_rank']);
        });
    }
};
