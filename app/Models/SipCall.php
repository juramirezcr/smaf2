<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Índice de una llamada. Sus archivos están en la tabla sip_call_files.
 *
 * first_at/last_at/final_at se guardan en UTC y se dejan sin cast a propósito:
 * el cast de Eloquent los interpretaría en la zona horaria de la aplicación.
 */
class SipCall extends Model
{
    protected $guarded = [];
}
