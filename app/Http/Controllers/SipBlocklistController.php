<?php

namespace App\Http\Controllers;

use App\Models\SipIpBlock;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;

/**
 * Lista de IP bloqueadas que consulta el PortaSIP. Una línea "ip segundos" por
 * bloqueo vigente y "#fin" al final, para distinguir una respuesta completa.
 */
class SipBlocklistController extends Controller
{
    public const FETCHED_KEY = 'sip-blocklist-fetched-at';

    public function __invoke(Request $request): Response
    {
        $token = (string) config('smaf.siplog.blocklist_token');

        abort_if($token === '' || ! hash_equals($token, (string) $request->bearerToken()), 401);

        $lines = SipIpBlock::query()
            ->active()
            ->orderBy('id')
            ->get()
            ->unique('ip')
            ->map(fn (SipIpBlock $block) => $block->ip.' '.max(1, $block->expires_at->getTimestamp() - now()->getTimestamp()));

        Cache::put(self::FETCHED_KEY, now()->getTimestamp(), now()->addDay());

        return response($lines->push('#fin')->implode("\n")."\n", 200, ['Content-Type' => 'text/plain']);
    }
}
