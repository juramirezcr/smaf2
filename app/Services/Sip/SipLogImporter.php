<?php

namespace App\Services\Sip;

use App\Models\SipCall;
use App\Models\SipLogFile;
use DateTimeImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/** Indexa las llamadas de un archivo; los mensajes no se copian a la base. */
class SipLogImporter
{
    public function import(SipLogFile $file): void
    {
        $parser = new SipLogParser(
            config('smaf.siplog.timezone'),
            new DateTimeImmutable($file->created_at->toIso8601String()),
        );

        $calls = [];
        $found = 0;

        $path = Storage::path($file->storage_path);
        $total = $this->uncompressedSize($path);
        $progress = 0;

        foreach ($parser->parseFile($path) as $message) {
            $found++;
            $this->collect($calls, $message);

            // La lectura llega al 90 %; el resto es guardar el índice.
            if ($found % 1000 === 0 && $total > 0) {
                $current = (int) min(90, $parser->bytesRead() * 90 / $total);

                if ($current >= $progress + 5) {
                    $file->update(['progress' => $progress = $current]);
                }
            }
        }

        // Cuentas de llamadas sin mensajes en este lote (ya indexadas antes).
        $pending = [];

        foreach ($parser->accounts() as $callId => $account) {
            if (isset($calls[$callId])) {
                $calls[$callId] = [...$calls[$callId], 'account' => $account['account'], 'i_customer' => $account['i_customer'], 'account_rank' => $account['rank']];
            } else {
                $pending[$callId] = $account;
            }
        }

        if ($found === 0 && $pending === []) {
            throw new RuntimeException('No se encontraron mensajes SIP de llamadas en el archivo. Puede que su formato no esté soportado.');
        }

        // Todo o nada: si el trabajo se reintenta, no se cuentan dos veces los mensajes.
        DB::transaction(function () use ($file, $calls, $found, $pending) {
            foreach (array_chunk($calls, 500, true) as $chunk) {
                $this->save($file, $chunk);
            }

            $this->saveLateAccounts($pending);

            $file->update([
                'status' => 'completed',
                'messages_count' => $found,
                'calls_count' => count($calls),
                'failure_reason' => null,
            ]);
        });
    }

    private function saveLateAccounts(array $accounts): void
    {
        foreach (array_chunk($accounts, 500, true) as $chunk) {
            $existing = SipCall::query()->whereIn('call_id', array_map('strval', array_keys($chunk)))->get(['id', 'call_id', 'account_rank']);

            foreach ($existing as $call) {
                $account = $chunk[$call->call_id];

                if ($account['rank'] > (int) $call->account_rank) {
                    $call->update(['account' => $account['account'], 'i_customer' => $account['i_customer'], 'account_rank' => $account['rank']]);
                }
            }
        }
    }

    /** El formato gzip guarda el tamaño original en sus últimos 4 bytes. */
    private function uncompressedSize(string $path): int
    {
        $handle = fopen($path, 'rb');

        if ($handle === false || fseek($handle, -4, SEEK_END) !== 0) {
            return 0;
        }

        $size = unpack('V', (string) fread($handle, 4))[1] ?? 0;
        fclose($handle);

        return $size;
    }

    private function collect(array &$calls, array $message): void
    {
        $status = $message['status_code'];
        // Resultado de la llamada: respuesta final al INVITE, sin contar los retos de autenticación.
        $isFinal = $message['method'] === 'INVITE' && $status >= 200 && ! in_array($status, [401, 407], true);
        $callId = $message['call_id'];

        $new = [
            'conf_id' => $message['conf_id'],
            'from_user' => $message['from_user'],
            'to_user' => $message['to_user'],
            'first_at' => $message['occurred_at'],
            'last_at' => $message['occurred_at'],
            'final_at' => $isFinal ? $message['occurred_at'] : null,
            'final_status' => $isFinal ? $status : null,
            'has_invite' => $message['method'] === 'INVITE' && $status === null,
            'message_count' => 1,
            'account' => null,
            'i_customer' => null,
            'account_rank' => 0,
        ];

        $calls[$callId] = isset($calls[$callId]) ? $this->merge($calls[$callId], $new) : $new;
    }

    /** Combina datos parciales de una llamada, lleguen en el orden que lleguen. */
    private function merge(array $old, array $new): array
    {
        $earlier = $new['first_at'] !== null && ($old['first_at'] === null || $new['first_at'] < $old['first_at']);
        // Origen y destino salen del primer INVITE; las respuestas o el BYE solo los suplen.
        $takeParties = $new['has_invite'] && (! $old['has_invite'] || $earlier);
        $takeFinal = $new['final_status'] !== null && ($old['final_status'] === null || $new['final_at'] >= $old['final_at']);

        // La cuenta facturada (rango 2) pesa más que el usuario de la autorización (rango 1).
        $takeAccount = $new['account_rank'] > $old['account_rank'];

        return [
            'account' => $takeAccount ? $new['account'] : $old['account'],
            'i_customer' => $takeAccount ? $new['i_customer'] : $old['i_customer'],
            'account_rank' => max($old['account_rank'], $new['account_rank']),
            'conf_id' => $old['conf_id'] ?? $new['conf_id'],
            'from_user' => $takeParties ? $new['from_user'] : $old['from_user'],
            'to_user' => $takeParties ? $new['to_user'] : $old['to_user'],
            'first_at' => $earlier ? $new['first_at'] : $old['first_at'],
            'last_at' => max($old['last_at'], $new['last_at']),
            'final_at' => $takeFinal ? $new['final_at'] : $old['final_at'],
            'final_status' => $takeFinal ? $new['final_status'] : $old['final_status'],
            'has_invite' => $old['has_invite'] || $new['has_invite'],
            'message_count' => $old['message_count'] + $new['message_count'],
        ];
    }

    private function save(SipLogFile $file, array $calls): void
    {
        // PHP convierte las claves numéricas en enteros; los Call-ID son texto.
        $ids = array_map('strval', array_keys($calls));

        foreach (SipCall::query()->whereIn('call_id', $ids)->get() as $existing) {
            $calls[$existing->call_id] = $this->merge([
                'conf_id' => $existing->conf_id,
                'from_user' => $existing->from_user,
                'to_user' => $existing->to_user,
                'first_at' => $existing->first_at,
                'last_at' => $existing->last_at,
                'final_at' => $existing->final_at,
                'final_status' => $existing->final_status === null ? null : (int) $existing->final_status,
                'has_invite' => (bool) $existing->has_invite,
                'message_count' => (int) $existing->message_count,
                'account' => $existing->account,
                'i_customer' => $existing->i_customer,
                'account_rank' => (int) $existing->account_rank,
            ], $calls[$existing->call_id]);
        }

        $now = now();
        $rows = [];

        foreach ($calls as $callId => $call) {
            $rows[] = ['call_id' => (string) $callId, ...$call, 'created_at' => $now, 'updated_at' => $now];
        }

        SipCall::query()->upsert($rows, ['call_id'], [
            'conf_id', 'from_user', 'to_user', 'first_at', 'last_at', 'final_at', 'final_status', 'has_invite', 'message_count', 'account', 'i_customer', 'account_rank', 'updated_at',
        ]);

        DB::table('sip_call_files')->insertOrIgnore(
            SipCall::query()->whereIn('call_id', $ids)->pluck('id')
                ->map(fn ($id) => ['sip_call_id' => $id, 'sip_log_file_id' => $file->id])
                ->all()
        );
    }
}
