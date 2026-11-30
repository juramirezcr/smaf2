<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Solo se indexan las llamadas. Los mensajes se quedan en los archivos
 * comprimidos y se leen al abrir una traza.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sip_log_files', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('source', 100);
            $table->string('original_filename');
            $table->string('storage_path');
            $table->char('checksum', 64)->unique();
            $table->unsignedBigInteger('size_bytes');
            $table->string('status', 20)->default('pending');
            $table->unsignedInteger('messages_count')->default(0);
            $table->unsignedInteger('calls_count')->default(0);
            $table->text('failure_reason')->nullable();
            $table->timestamps();
            $table->index('created_at');
        });

        Schema::create('sip_calls', function (Blueprint $table) {
            $table->id();
            $table->string('call_id', 191)->unique();
            $table->string('conf_id', 64)->nullable()->index();
            $table->string('from_user', 64)->nullable()->index();
            $table->string('to_user', 64)->nullable()->index();
            // Siempre en UTC, con milisegundos.
            $table->dateTime('first_at', 3)->nullable()->index();
            $table->dateTime('last_at', 3)->nullable();
            $table->dateTime('final_at', 3)->nullable();
            $table->unsignedSmallInteger('final_status')->nullable()->index();
            $table->boolean('has_invite')->default(false);
            $table->unsignedInteger('message_count')->default(0);
            $table->timestamps();
        });

        Schema::create('sip_call_files', function (Blueprint $table) {
            $table->foreignId('sip_call_id')->constrained()->cascadeOnDelete();
            $table->foreignId('sip_log_file_id')->constrained()->cascadeOnDelete();
            $table->primary(['sip_call_id', 'sip_log_file_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sip_call_files');
        Schema::dropIfExists('sip_calls');
        Schema::dropIfExists('sip_log_files');
    }
};
