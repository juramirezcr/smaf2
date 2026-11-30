<?php

namespace App\Services\Sip;

use DateTimeImmutable;
use DateTimeZone;
use Generator;

/**
 * Extrae mensajes SIP de un log de texto (plano o .gz) leyendo línea por línea.
 *
 * Reconoce el log de señalización de PortaSIP
 * ("2026-11-30T16:13:59.238.004Z|b2bua[1]|<call-id>|IS|10| RECEIVED message from UDP:ip:puerto at UDP:ip:puerto:"),
 * el del B2BUA Sippy ("20 Nov 16:12:12.123/<call-id>/b2bua: RECEIVED message from ip:puerto:")
 * y, en general, cualquier mensaje SIP completo precedido por una línea con
 * fecha y direcciones. Las líneas que no pertenecen a un mensaje se ignoran.
 */
class SipLogParser
{
    private const START_LINE = '~(?:^|\s)((?:INVITE|ACK|BYE|CANCEL|OPTIONS|REGISTER|PRACK|UPDATE|INFO|REFER|NOTIFY|SUBSCRIBE|MESSAGE|PUBLISH) (?:sips?|tel):\S+ SIP/2\.0$|SIP/2\.0 [1-6]\d\d\b.*$)~';

    /** Solo se indexa la señalización de llamadas; registros y keepalives se descartan. */
    private const CALL_METHODS = ['INVITE', 'ACK', 'BYE', 'CANCEL', 'PRACK', 'UPDATE', 'INFO', 'REFER'];

    private const MONTHS = ['jan' => 1, 'feb' => 2, 'mar' => 3, 'apr' => 4, 'may' => 5, 'jun' => 6, 'jul' => 7, 'aug' => 8, 'sep' => 9, 'oct' => 10, 'nov' => 11, 'dec' => 12];

    private const MAX_RAW = 16000;

    private const LOCAL_NODE = 'PortaSIP';

    private readonly DateTimeImmutable $reference;

    private int $bytesRead = 0;

    /** @var array<string, array{account: string, i_customer: int|null, rank: int}> */
    private array $accounts = [];

    /** @var array<string, string> IP de origen por Call-ID */
    private array $sources = [];

    /** @var array<int, array{ip: string, kind: string, result: string, account: string}> */
    private array $authEvents = [];

    /** Prefijo de las líneas de datos que agrega el agente entre los mensajes. */
    private const MARK = '#smaf-';

    public function __construct(
        private readonly string $timezone = 'UTC',
        ?DateTimeImmutable $reference = null,
    ) {
        $this->reference = $reference ?? new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }

    /** @var array<string, mixed>|null Call-ID a los que limitar la lectura (como claves). */
    private ?array $only = null;

    /**
     * @param  array<string, mixed>|null  $only
     * @return Generator<int, array<string, mixed>>
     */
    public function parseFile(string $path, ?array $only = null): Generator
    {
        $this->only = $only;
        $handle = gzopen($path, 'rb');

        if ($handle === false) {
            return;
        }

        try {
            yield from $this->parseLines($this->readLines($handle));
        } finally {
            gzclose($handle);
        }
    }

    /**
     * Cuenta de origen por Call-ID, según las líneas que agrega el agente.
     * Está completa al terminar de recorrer el archivo.
     *
     * @return array<string, array{account: string, i_customer: int|null, rank: int}>
     */
    public function accounts(): array
    {
        return $this->accounts;
    }

    /** @return array<string, string> */
    public function sources(): array
    {
        return $this->sources;
    }

    /** @return array<int, array{ip: string, kind: string, result: string, account: string}> */
    public function authEvents(): array
    {
        return $this->authEvents;
    }

    private function readMark(string $line): void
    {
        $parts = explode('|', $line);

        match ($parts[0]) {
            '#smaf-account' => $this->readAccount($line),
            '#smaf-source' => $this->readSource($parts),
            '#smaf-auth' => $this->readAuth($parts),
            default => null,
        };
    }

    private function readSource(array $parts): void
    {
        [, $callId, $ip] = array_pad($parts, 3, '');
        $callId = $this->baseCallId($this->clip($callId, 191));

        if ($callId !== '' && filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            $this->sources[$callId] ??= $ip;
        }
    }

    private function readAuth(array $parts): void
    {
        [, $ip, $kind, $result, $account] = array_pad($parts, 5, '');

        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) && in_array($kind, ['register', 'call'], true)) {
            $this->authEvents[] = ['ip' => $ip, 'kind' => $kind, 'result' => $this->clip($result, 40), 'account' => $this->clip($account, 64)];
        }
    }

    private function readAccount(string $line): void
    {
        [, $callId, $account, $customer, $rank] = array_pad(explode('|', $line), 5, '');
        $callId = $this->baseCallId($this->clip($callId, 191));

        if ($callId !== '' && $account !== '' && (int) $rank > ($this->accounts[$callId]['rank'] ?? 0)) {
            $this->accounts[$callId] = [
                'account' => $this->clip($account, 64),
                'i_customer' => ctype_digit($customer) ? (int) $customer : null,
                'rank' => (int) $rank,
            ];
        }
    }

    /** El B2BUA marca el tramo saliente con el sufijo -b2b_N sobre el mismo Call-ID. */
    private function baseCallId(string $callId): string
    {
        return preg_replace('~(?:-b2b_\d+)+$~', '', $callId) ?: $callId;
    }

    /** Bytes sin comprimir leídos hasta ahora, para mostrar el avance. */
    public function bytesRead(): int
    {
        return $this->bytesRead;
    }

    /**
     * @param  resource  $handle
     * @return Generator<int, string>
     */
    private function readLines($handle): Generator
    {
        while (($line = gzgets($handle, 65536)) !== false) {
            $this->bytesRead += strlen($line);
            $line = rtrim($line, "\r\n");

            // rsyslog escapa los saltos de línea de un mensaje como #015#012.
            if (str_contains($line, '#012')) {
                foreach (explode("\n", str_replace(['#015', '#012'], ['', "\n"], $line)) as $part) {
                    yield $part;
                }
            } else {
                yield $line;
            }
        }
    }

    /**
     * @param  iterable<string>  $lines
     * @return Generator<int, array<string, mixed>>
     */
    public function parseLines(iterable $lines): Generator
    {
        $context = ['time' => null, 'direction' => null, 'addresses' => []];
        $message = null;

        foreach ($lines as $line) {
            if (str_starts_with($line, self::MARK)) {
                if ($message !== null && ($built = $this->build($message)) !== null) {
                    yield $built;
                }

                $message = null;
                $this->readMark($line);

                continue;
            }

            if ($message !== null) {
                if ($this->append($message, $line)) {
                    continue;
                }

                if (($built = $this->build($message)) !== null) {
                    yield $built;
                }

                $message = null;
            }

            if (preg_match(self::START_LINE, $line, $match, PREG_OFFSET_CAPTURE)) {
                $prefix = substr($line, 0, $match[1][1]);

                if (trim($prefix) !== '') {
                    $context = $this->readContext($prefix, $context);
                }

                $message = ['lines' => [$match[1][0]], 'inBody' => false, 'length' => null, 'read' => 0, 'context' => $context];
                // La dirección y las IP solo valen para el mensaje que anuncian.
                $context = ['time' => $context['time'], 'direction' => null, 'addresses' => []];

                continue;
            }

            if (trim($line) !== '') {
                $context = $this->readContext($line, $context);
            }
        }

        if ($message !== null && ($built = $this->build($message)) !== null) {
            yield $built;
        }
    }

    /** Agrega la línea al mensaje en curso; devuelve false si el mensaje ya terminó. */
    private function append(array &$message, string $line): bool
    {
        if (! $message['inBody']) {
            if ($line === '') {
                $message['inBody'] = true;
                $message['lines'][] = '';

                return $message['length'] !== 0;
            }

            if (! preg_match('~^(?:[A-Za-z0-9._\-]+[ \t]*:|[ \t])~', $line)) {
                return false;
            }

            if (preg_match('~^(?:Content-Length|l)[ \t]*:[ \t]*(\d+)~i', $line, $match)) {
                $message['length'] = (int) $match[1];
            }

            $message['lines'][] = $line;

            return count($message['lines']) < 200;
        }

        // Cuerpo (SDP u otro): hasta completar Content-Length o hasta que deje de parecerlo.
        $complete = $message['length'] !== null && $message['read'] >= $message['length'];

        if ($complete || ! preg_match('~^(?:[a-z]=|--|Content-|<|Signal=|Duration=|SIP/2\.0 )~', $line)) {
            return false;
        }

        $message['lines'][] = $line;
        $message['read'] += strlen($line) + 2;

        return $message['read'] < 8000;
    }

    private function readContext(string $line, array $context): array
    {
        $time = $this->parseTime($line);

        if ($time !== null) {
            // Una línea con fecha nueva descarta direcciones de entradas anteriores.
            $context = ['time' => $time, 'direction' => null, 'addresses' => []];
        }

        if (preg_match('~\b(RECEIVED|RECEIVING|RECV|SENDING|SENT|SEND)\b~i', $line, $match)) {
            $context['direction'] = stripos($match[1], 'RE') === 0 ? 'in' : 'out';
        }

        if (preg_match_all('~(?<![\d.])(?:(?:\d{1,3}\.){3}\d{1,3}|\[[0-9a-fA-F:]+\]):\d{1,5}~', $line, $matches)) {
            $context['addresses'] = $matches[0];
        }

        return $context;
    }

    private function parseTime(string $line): ?string
    {
        $clock = '(\d\d):(\d\d):(\d\d)(?:[.,](\d{1,6}))?';
        $month = '(Jan|Feb|Mar|Apr|May|Jun|Jul|Aug|Sep|Oct|Nov|Dec)';

        if (preg_match('~(\d{4})-(\d\d)-(\d\d)[T ]'.$clock.'(?:\.\d{3})?(Z|[+-]\d\d:?\d\d)?~', $line, $m)) {
            return $this->toUtc((int) $m[1], (int) $m[2], (int) $m[3], $m[4], $m[5], $m[6], $m[7] ?? '', $m[8] ?? '');
        }

        // "20 Nov 16:12:12.123" (Sippy) o "Nov 20 16:12:12.123" (syslog): sin año.
        if (preg_match('~\b(\d{1,2}) '.$month.' '.$clock.'~i', $line, $m)) {
            [$day, $name] = [(int) $m[1], $m[2]];
        } elseif (preg_match('~\b'.$month.' {1,2}(\d{1,2}) '.$clock.'~i', $line, $m)) {
            [$day, $name] = [(int) $m[2], $m[1]];
        } else {
            return null;
        }

        $number = self::MONTHS[strtolower($name)];
        $year = (int) $this->reference->format('Y');

        // Un mes posterior al de referencia pertenece al año anterior.
        if ($number > (int) $this->reference->format('n') + 1) {
            $year--;
        }

        return $this->toUtc($year, $number, $day, $m[3], $m[4], $m[5], $m[6] ?? '', '');
    }

    private function toUtc(int $year, int $month, int $day, string $hour, string $minute, string $second, string $fraction, string $offset): ?string
    {
        if (! checkdate($month, $day, $year) || $hour > 23 || $minute > 59 || $second > 59) {
            return null;
        }

        $local = sprintf('%04d-%02d-%02d %s:%s:%s.%s', $year, $month, $day, $hour, $minute, $second, str_pad($fraction, 3, '0'));

        return (new DateTimeImmutable($local, new DateTimeZone($offset !== '' ? $offset : $this->timezone)))
            ->setTimezone(new DateTimeZone('UTC'))
            ->format('Y-m-d H:i:s.v');
    }

    private function build(array $message): ?array
    {
        $lines = $message['lines'];

        while (end($lines) === '') {
            array_pop($lines);
        }

        $headers = [];

        foreach (array_slice($lines, 1) as $line) {
            if ($line === '') {
                break;
            }

            if (preg_match('~^([A-Za-z0-9._\-]+)[ \t]*:[ \t]*(.*)$~', $line, $match)) {
                $headers[strtolower($match[1])] ??= trim($match[2]);
            }
        }

        $callId = $headers['call-id'] ?? $headers['i'] ?? '';
        $startLine = $lines[0];

        if ($callId === '') {
            return null;
        }

        $legCallId = $this->clip($callId, 191);
        $baseCallId = $this->baseCallId($legCallId);

        if ($this->only !== null && ! isset($this->only[$baseCallId])) {
            return null;
        }

        $isResponse = str_starts_with($startLine, 'SIP/2.0');
        $cseqMethod = preg_match('~^\d+\s+([A-Z]+)~', $headers['cseq'] ?? '', $match) ? $match[1] : '';
        $method = $isResponse ? $cseqMethod : strtok($startLine, ' ');

        if (! in_array($method, self::CALL_METHODS, true)) {
            return null;
        }

        $status = $isResponse ? (int) substr($startLine, 8, 3) : null;
        [$source, $destination] = $this->endpoints($message['context'], $headers, $startLine, $isResponse);
        $source = $this->clip($source, 100);
        $destination = $this->clip($destination, 100);

        // No se guardan las credenciales digest de los teléfonos.
        $raw = preg_replace('~^((?:Proxy-)?Authorization[ \t]*:).*(?:\n[ \t].*)*~im', '$1 [oculto]', implode("\n", $lines));
        $raw = mb_strcut(mb_scrub($raw, 'UTF-8'), 0, self::MAX_RAW, 'UTF-8');

        $sdp = preg_match('~^m=audio ~m', $raw) ? ' (SDP)' : '';
        $occurredAt = $message['context']['time'];

        return [
            'call_id' => $baseCallId,
            'leg_call_id' => $legCallId,
            'occurred_at' => $occurredAt,
            'source' => $source,
            'destination' => $destination,
            'method' => $method,
            'status_code' => $status,
            'summary' => $this->clip(($isResponse ? substr($startLine, 8) : $method).$sdp, 191),
            'from_user' => $this->user($headers['from'] ?? $headers['f'] ?? ''),
            'to_user' => $this->user($headers['to'] ?? $headers['t'] ?? ''),
            'conf_id' => $this->clip($headers['h323-conf-id'] ?? $headers['cisco-guid'] ?? '', 64) ?: null,
            'raw' => $raw,
            'hash' => sha1("{$occurredAt}|{$source}|{$destination}|{$raw}"),
        ];
    }

    /** @return array{0: string, 1: string} */
    private function endpoints(array $context, array $headers, string $startLine, bool $isResponse): array
    {
        $addresses = $context['addresses'];

        if ($context['direction'] === null && count($addresses) >= 2) {
            return [$addresses[0], $addresses[1]];
        }

        if ($context['direction'] !== null && $addresses !== []) {
            // La primera dirección es el otro extremo; PortaSIP añade después la propia ("at"/"from").
            [$peer, $local] = [$addresses[0], $addresses[1] ?? self::LOCAL_NODE];

            return $context['direction'] === 'in' ? [$peer, $local] : [$local, $peer];
        }

        // Sin direcciones en el log: se deducen del Via superior y del Request-URI.
        $via = preg_match('~SIP/2\.0/\w+\s+([^;,\s]+)~', $headers['via'] ?? $headers['v'] ?? '', $match) ? $match[1] : 'desconocido';

        if ($isResponse) {
            return [self::LOCAL_NODE, $via];
        }

        $target = preg_match('~\ssips?:(?:[^@\s]*@)?([^;>\s]+)~', $startLine, $match) ? $match[1] : self::LOCAL_NODE;

        return [$via, $target];
    }

    private function user(string $header): ?string
    {
        return preg_match('~(?:sips?|tel):([^@;>\s]+)~', $header, $match) ? $this->clip($match[1], 64) : null;
    }

    private function clip(string $value, int $length): string
    {
        return mb_substr(mb_scrub($value, 'UTF-8'), 0, $length);
    }
}
