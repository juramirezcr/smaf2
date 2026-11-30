#!/usr/bin/env python3
"""Envía a SMAF, de forma continua, la señalización SIP de llamadas de un PortaSIP.

Pensado para cron (cada minuto) con un usuario sin privilegios. Solo LEE los logs.
De signaling-<IP>.log toma los mensajes SIP de llamadas (IS) y, de la facturación, la
cuenta, la IP de origen y el resultado de la autorización. Quita las
credenciales y la copia doble de cada salto interno, y los sube comprimidos.
La posición leída solo avanza cuando SMAF confirma la recepción.

Sin dependencias. El PortaSIP trae Python 3.4: no usar sintaxis posterior (f-strings, etc.).
"""
import argparse
import fcntl
import glob
import gzip
import io
import json
import lzma
import os
import re
import sys
import time
import urllib.request
import uuid
from datetime import datetime

# grupos: hora, proceso, Call-ID, tipo, resto de la cabecera
HEADER = re.compile(rb'^(\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d\.\d{3})(?:\.\d{3})?Z\|([^|\n]*)\|([^|\n]*)\|(\w\w)\|\d+\|(.*)$', re.M)
CALLING_PARTY = re.compile(rb'^PortaOne-Calling-Party\s*=\s*"([^"\n]*)"', re.M)
REMOTE_ADDRESS = re.compile(rb'h323-remote-address\s*=\s*"?(?:h323-remote-address=)?((?:\d{1,3}\.){3}\d{1,3})')
REASON = re.compile(rb'ErrorExplanation:([A-Za-z0-9_\-]+)')
USER_NAME = re.compile(rb'^User-Name\s*=\s*"([^"|\n]+)"', re.M)
CSEQ = re.compile(rb'^CSeq:[ \t]*\d+[ \t]+([A-Z]+)', re.M | re.I)
AUTH = re.compile(rb'^((?:Proxy-)?Authorization[ \t]*:).*(?:\n[ \t].*)*', re.M | re.I)
ADDRESS = re.compile(rb'(?:\d{1,3}\.){3}\d{1,3}:\d+|\[[0-9a-fA-F:]+\]:\d+')
RPORT = re.compile(rb'rport=\d+')
CALL_METHODS = {b'INVITE', b'ACK', b'BYE', b'CANCEL', b'PRACK', b'UPDATE', b'INFO', b'REFER'}

CHUNK = 8 * 1024 * 1024
BATCH_LIMIT = 24 * 1024 * 1024  # texto sin comprimir por envío


def split_records(data, final=False):
    """Devuelve (registros, bytes consumidos). El último puede estar a medio escribir."""
    heads = list(HEADER.finditer(data))
    if not heads:
        return [], len(data) if final else max(0, data.rfind(b'\n') + 1)
    records = []
    for index, head in enumerate(heads):
        if index + 1 < len(heads):
            end = heads[index + 1].start()
        elif final:
            end = len(data)
        else:
            return records, head.start()
        records.append((head, data[head.start():end]))
    return records, len(data)


class Filter:
    def __init__(self):
        self.seen = {}
        self.accounts = set()
        self.requests = {}

    def billing(self, head, block):
        """Datos que salen de los mensajes de facturación (RADIUS).

        Solo salen la cuenta, el customer, la IP de origen y el resultado de la
        autorización: esos mensajes traen además las credenciales digest de los
        teléfonos, que nunca se envían.
        """
        process = head.group(2).split(b'[')[0]
        if process not in (b'b2bua', b'registrar') or not head.group(3):
            return None

        call_id, title, marks = head.group(3), head.group(5), []

        if b'sending AAA request' in title:
            address = REMOTE_ADDRESS.search(block)
            user = USER_NAME.search(block)
            if address:
                self.requests[(process, call_id)] = (address.group(1), user.group(1) if user else b'')
                if process == b'b2bua':
                    marks.append([b'#smaf-source', call_id, address.group(1)])
        elif b'AAA request accepted' in title or b'AAA request rejected' in title:
            request = self.requests.pop((process, call_id), None)
            if request:
                reason = REASON.search(block)
                if b'accepted' in title:
                    result = b'ok'
                else:
                    result = reason.group(1) if reason else b'rejected'
                kind = b'register' if process == b'registrar' else b'call'
                marks.append([b'#smaf-auth', request[0], kind, result, request[1].replace(b'|', b'')])

        if process == b'b2bua':
            marks.extend(self.account(call_id, title, block))

        return b''.join(b'|'.join(mark) + b'\n' for mark in marks) or None

    def account(self, call_id, title, block):
        """Cuenta que origina la llamada: la facturada pesa más que el usuario."""
        account, customer, rank = None, b'', 0
        party = CALLING_PARTY.search(block)
        if party:
            fields = dict(item.split(b'=', 1) for item in party.group(1).split(b';') if b'=' in item)
            if b'bill-to' in fields:
                account, customer, rank = fields[b'bill-to'], fields.get(b'x', b''), 2
        if account is None and b'sending AAA request' in title:
            user = USER_NAME.search(block)
            if user:
                account, rank = user.group(1), 1

        if account is None or b'|' in account or (call_id, account, rank) in self.accounts:
            return []
        self.accounts.add((call_id, account, rank))
        return [[b'#smaf-account', call_id, account, customer, str(rank).encode()]]

    def keep(self, head, block):
        # IA, EA, WA...: mensajes de facturación, con cualquier nivel.
        if head.group(4)[1:] == b'A':
            return self.billing(head, block)
        if head.group(4) != b'IS':
            return None
        method = CSEQ.search(block)
        if not method or method.group(1).upper() not in CALL_METHODS:
            return None
        block = AUTH.sub(rb'\1 [oculto]', block)

        # Quien envía y quien recibe registran el mismo salto con milisegundos de diferencia.
        addresses = ADDRESS.findall(head.group(5))
        if b'RECEIVED' not in head.group(5):
            addresses.reverse()
        # El otro extremo puede registrar las cabeceras en otro orden y anotar el rport.
        lines = RPORT.sub(b'rport', block[block.find(b'\n') + 1:]).split(b'\n')
        key = (tuple(addresses[:2]), hash(tuple(sorted(line.strip() for line in lines if line.strip()))))
        stamp = datetime.strptime(head.group(1).decode(), '%Y-%m-%dT%H:%M:%S.%f').timestamp()
        previous = self.seen.get(key)
        self.seen[key] = stamp
        if previous is not None and abs(stamp - previous) < 0.1:
            return None
        return block if block.endswith(b'\n') else block + b'\n'


def upload(args, token, payload):
    boundary = uuid.uuid4().hex
    name = 'portasip-%d-%s.log.gz' % (int(time.time()), boundary[:6])
    body = b''.join([
        ('--%s\r\nContent-Disposition: form-data; name="source"\r\n\r\n%s\r\n' % (boundary, args.source)).encode(),
        ('--%s\r\nContent-Disposition: form-data; name="file"; filename="%s"\r\n'
         'Content-Type: application/gzip\r\n\r\n' % (boundary, name)).encode(),
        gzip.compress(payload, 6),
        ('\r\n--%s--\r\n' % boundary).encode(),
    ])
    request = urllib.request.Request(args.url.rstrip('/') + '/api/sip-logs', data=body, headers={
        'Authorization': 'Bearer ' + token,
        'Accept': 'application/json',
        'Content-Type': 'multipart/form-data; boundary=' + boundary,
    })
    with urllib.request.urlopen(request, timeout=120) as response:
        response.read()


def save_state(path, state):
    with open(path + '.tmp', 'w') as handle:
        json.dump(state, handle)
    os.replace(path + '.tmp', path)


def log_files(directory):
    return sorted(glob.glob(os.path.join(directory, 'signaling-[0-9]*.log')))


def read_new(path, saved, max_lag):
    """Genera (datos, posición nueva, es final) desde donde se quedó, incluida la rotación."""
    info = os.stat(path)
    offset = saved['offset']

    if saved['inode'] != info.st_ino or info.st_size < offset:
        # Se rotó: lo que faltaba del archivo anterior está en .1.xz.
        rotated = path + '.1.xz'
        if os.path.exists(rotated):
            with lzma.open(rotated, 'rb') as handle:
                handle.seek(offset)
                pending = b''
                while True:
                    chunk = handle.read(CHUNK)
                    pending += chunk
                    records, used = split_records(pending, final=not chunk)
                    pending = pending[used:]
                    yield records, None
                    if not chunk:
                        break
        offset = 0
        yield [], {'inode': info.st_ino, 'offset': 0}

    if info.st_size - offset > max_lag:
        print('Atraso de %d MB en %s: se salta lo antiguo.' % ((info.st_size - offset) >> 20, path), file=sys.stderr)
        offset = info.st_size - max_lag

    with open(path, 'rb') as handle:
        while offset < info.st_size:
            handle.seek(offset)
            data = handle.read(min(CHUNK, info.st_size - offset))
            records, used = split_records(data)
            if used == 0:
                break
            offset += used
            yield records, {'inode': info.st_ino, 'offset': offset}


def run(args):
    with open(args.token_file) as handle:
        token = handle.read().strip()

    try:
        with open(args.state) as handle:
            state = json.load(handle)
    except FileNotFoundError:
        state = {}

    keeper = Filter()
    batch, size, pending_state = [], 0, {}

    def flush():
        nonlocal batch, size
        if batch:
            upload(args, token, b''.join(batch))
        state.update(pending_state)
        pending_state.clear()
        save_state(args.state, state)
        batch, size = [], 0

    for path in log_files(args.dir):
        if path not in state:
            # La primera vez se empieza desde el final: no se envía el histórico.
            info = os.stat(path)
            pending_state[path] = {'inode': info.st_ino, 'offset': info.st_size}
            continue
        for records, position in read_new(path, state[path], args.max_lag_mb << 20):
            for head, block in records:
                kept = keeper.keep(head, block)
                if kept:
                    batch.append(kept)
                    size += len(kept)
            if position:
                pending_state[path] = position
            if size >= BATCH_LIMIT:
                flush()
    flush()


def stats(args):
    """Mide el volumen con los últimos MB de cada archivo. No envía ni guarda nada."""
    keeper = Filter()
    total_rate = {'bytes': 0.0, 'messages': 0.0, 'gzip': 0.0, 'raw': 0.0}
    calls = set()

    for path in log_files(args.dir):
        size = os.path.getsize(path)
        if size == 0:
            continue
        with open(path, 'rb') as handle:
            handle.seek(max(0, size - (args.stats << 20)))
            data = handle.read()
        records, _ = split_records(data)
        if len(records) < 2:
            continue
        first, last = [datetime.strptime(r[0].group(1).decode(), '%Y-%m-%dT%H:%M:%S.%f') for r in (records[0], records[-1])]
        seconds = max((last - first).total_seconds(), 1.0)
        kept = [k for k in (keeper.keep(head, block) for head, block in records) if k]
        payload = b''.join(kept)
        calls.update(re.findall(rb'^Call-ID:[ \t]*(\S+)', payload, re.M))
        total_rate['raw'] += len(data) / seconds
        total_rate['bytes'] += len(payload) / seconds
        total_rate['messages'] += len(kept) / seconds
        total_rate['gzip'] += len(gzip.compress(payload, 6)) / seconds
        # Cada mensaje comprimido por separado, como lo guarda SMAF.
        per_message = sum(len(gzip.compress(k, 6)) for k in kept[:3000]) / max(1, sum(len(k) for k in kept[:3000]))
        print('%s: %.0f s, %d mensajes, compresión por mensaje %.0f%%' % (os.path.basename(path), seconds, len(kept), per_message * 100))

    print('Por día (extrapolado): log %.1f GB, SIP útil %.1f GB, envío comprimido %.2f GB, %.1f millones de mensajes' % (
        total_rate['raw'] * 86400 / 1e9, total_rate['bytes'] * 86400 / 1e9,
        total_rate['gzip'] * 86400 / 1e9, total_rate['messages'] * 86400 / 1e6))
    print('Llamadas distintas vistas en las muestras: %d' % len(calls))


def main():
    parser = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    parser.add_argument('--dir', default='/porta_var/psmsc/log')
    parser.add_argument('--url', help='URL de SMAF, p. ej. https://servidor/smaf2')
    parser.add_argument('--token-file', help='Archivo con el token (permisos 600)')
    parser.add_argument('--state', default=os.path.expanduser('~/.smaf-siplog-state.json'))
    parser.add_argument('--source', default=os.uname().nodename)
    parser.add_argument('--max-lag-mb', type=int, default=500, help='Atraso máximo a recuperar por archivo')
    parser.add_argument('--stats', type=int, metavar='MB', help='Solo medir con los últimos MB de cada archivo')
    args = parser.parse_args()

    if args.stats:
        stats(args)
        return

    if not args.url or not args.token_file:
        parser.error('--url y --token-file son obligatorios para enviar')

    with open(args.state + '.lock', 'w') as lock:
        try:
            fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
        except OSError:
            return  # todavía corre la ejecución anterior
        run(args)


if __name__ == '__main__':
    main()
