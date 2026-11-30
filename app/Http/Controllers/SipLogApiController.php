<?php

namespace App\Http\Controllers;

use App\Services\Sip\SipLogUploader;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Recepción automática de logs SIP desde el servidor PortaOne (token en Authorization: Bearer). */
class SipLogApiController extends Controller
{
    public function __invoke(Request $request, SipLogUploader $uploader): JsonResponse
    {
        $token = (string) config('smaf.siplog.token');

        // Sin token configurado la recepción queda deshabilitada.
        abort_if($token === '' || ! hash_equals($token, (string) $request->bearerToken()), 401);

        // 507: el agente conserva su posición y reintenta cuando haya espacio.
        abort_unless($uploader->hasFreeSpace(), 507, 'Sin espacio suficiente para más logs SIP.');

        $validated = validator($request->all(), [
            'file' => ['required', 'file', 'max:'.config('smaf.siplog.max_kb')],
            'source' => ['nullable', 'string', 'max:100'],
        ])->validate();

        $file = $uploader->store($validated['file'], $validated['source'] ?? 'api');

        return response()->json(
            ['id' => $file->id, 'status' => $file->status],
            $file->wasRecentlyCreated ? 201 : 200,
        );
    }
}
