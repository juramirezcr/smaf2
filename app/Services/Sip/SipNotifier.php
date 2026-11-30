<?php

namespace App\Services\Sip;

use App\Models\Client;
use App\Services\AdminAlertNotifier;
use App\Services\TelegramNotifier;
use Throwable;

/**
 * Avisos de Trazas SIP por Telegram: a administración todo, y a cada cliente
 * solo lo que afecta a cuentas de su propio entorno.
 */
class SipNotifier
{
    private const MAX_PER_MESSAGE = 10;

    public function __construct(private readonly AdminAlertNotifier $admin, private readonly TelegramNotifier $telegram) {}

    /**
     * @param  array<int, array{ip: string, country: string|null, lines: array<int, string>, accounts: array<int, array{client_id: int, account: string, customer: string|null}>}>  $events
     * @return bool true si algún destinatario recibió el aviso.
     */
    public function send(string $title, array $events): bool
    {
        if ($events === []) {
            return false;
        }

        $sent = $this->admin->notify(
            $this->message($title, $events, fn (array $event) => $event['accounts'])."\n\n".route('sip-traces.ips.index')
        );

        $clientIds = collect($events)->flatMap(fn (array $event) => array_column($event['accounts'], 'client_id'))->unique();

        foreach (Client::query()->whereIn('id', $clientIds)->whereNotNull('telegram_chat_id')->where('telegram_chat_id', '!=', '')->get() as $client) {
            // Cada cliente ve únicamente los eventos y las cuentas que son suyos.
            $own = fn (array $event) => array_values(array_filter($event['accounts'], fn (array $a) => (int) $a['client_id'] === $client->id));
            $relevant = array_values(array_filter($events, fn (array $event) => $own($event) !== []));

            try {
                $sent = $this->telegram->send($client->telegram_chat_id, $this->message($title, $relevant, $own), $client->effectiveTelegramBotToken()) || $sent;
            } catch (Throwable $exception) {
                // Un chat mal configurado no debe impedir los demás avisos.
                report($exception);
            }
        }

        return $sent;
    }

    private function message(string $title, array $events, callable $accounts): string
    {
        $blocks = array_map(function (array $event) use ($accounts) {
            $mine = $accounts($event);
            $customers = implode(', ', array_unique(array_filter(array_column($mine, 'customer'))));

            return implode("\n", [
                'IP: '.e($event['ip']).' ('.e($event['country'] ?? 'sin país').')',
                'Customer: <b>'.e($customers !== '' ? $customers : '—').'</b>',
                'Cuentas: '.e($mine === [] ? 'ninguna conocida' : implode(', ', array_unique(array_column($mine, 'account')))),
                ...array_map('e', $event['lines']),
            ]);
        }, array_slice($events, 0, self::MAX_PER_MESSAGE));

        $more = count($events) - self::MAX_PER_MESSAGE;

        return "<b>{$title}</b>\n\n".implode("\n\n", $blocks).($more > 0 ? "\n\n… y {$more} más." : '');
    }
}
