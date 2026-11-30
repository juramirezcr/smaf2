#!/usr/bin/env python3
"""Aplica en el PortaSIP las IP bloqueadas desde SMAF. Se ejecuta como root, cada minuto.

SMAF no entra al servidor: este script consulta la lista y la deja en un conjunto
ipset propio ("smaf-block"), con una regla DROP en iptables (en este servidor
firewalld esta apagado). No toca otras reglas; si algo la quita, se repone al minuto.

Nunca bloquea las IP propias, las redes privadas, las de "ignoreip" de fail2ban ni
las de --allow-file. Cada entrada vence sola aunque SMAF deje de responder.

Sin dependencias; compatible con el Python 3.4 del servidor.
Probar sin cambiar nada: --dry-run. Quitar todo: --remove.
"""
import argparse
import glob
import ipaddress
import re
import subprocess
import sys
import urllib.request

SET_NAME = 'smaf-block'
MAX_ENTRIES = 500
MAX_TIMEOUT = 2147483
RULE = ['-m', 'set', '--match-set', SET_NAME, 'src', '-j', 'DROP']
IPTABLES = ['iptables', '-w']
PRIVATE = ['0.0.0.0/8', '10.0.0.0/8', '100.64.0.0/10', '127.0.0.0/8', '169.254.0.0/16',
           '172.16.0.0/12', '192.168.0.0/16', '224.0.0.0/3']


def output(command):
    return subprocess.check_output(command).decode('utf-8', 'replace')


def parse_networks(words):
    networks = []
    for word in words:
        try:
            networks.append(ipaddress.ip_network(word.strip().split('%')[0], strict=False))
        except ValueError:
            pass
    return [n for n in networks if n.version == 4]


def protected_networks(allow_file):
    words = list(PRIVATE)
    words += re.findall(r'inet (\d+\.\d+\.\d+\.\d+)', output(['ip', '-4', 'addr']))
    for path in ['/etc/fail2ban/jail.conf', '/etc/fail2ban/jail.local'] + glob.glob('/etc/fail2ban/jail.d/*'):
        try:
            with open(path, encoding='utf-8', errors='replace') as handle:
                for line in re.findall(r'^\s*ignoreip\s*=\s*(.+)$', handle.read(), re.M):
                    words += re.split(r'[\s,]+', line)
        except IOError:
            pass
    if allow_file:
        with open(allow_file, encoding='utf-8', errors='replace') as handle:
            words += [line.split('#')[0] for line in handle]
    return parse_networks(words)


def wanted_entries(text, protected):
    lines = text.strip().split('\n')
    if lines[-1] != '#fin':
        raise ValueError('respuesta incompleta de SMAF')
    entries = {}
    for line in lines[:-1]:
        match = re.match(r'^(\d{1,3}(?:\.\d{1,3}){3}) (\d+)$', line)
        if not match:
            raise ValueError('linea inesperada: %r' % line[:60])
        try:
            address = ipaddress.ip_address(match.group(1))
        except ValueError:
            continue
        if any(address in network for network in protected):
            print('No se bloquea %s: direccion protegida.' % address, file=sys.stderr)
            continue
        entries[str(address)] = min(int(match.group(2)), MAX_TIMEOUT)
    if len(entries) > MAX_ENTRIES:
        raise ValueError('demasiadas IP (%d): no se aplica nada' % len(entries))
    return entries


def run(command, dry_run):
    if dry_run:
        print(' '.join(command))
    else:
        subprocess.check_call(command, stdout=subprocess.DEVNULL)


def current_set_exists():
    return subprocess.call(['ipset', 'list', '-n', SET_NAME], stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL) == 0


def current_members():
    try:
        saved = output(['ipset', 'save', SET_NAME])
    except subprocess.CalledProcessError:
        return set()
    return set(re.findall(r'^add %s (\S+)' % SET_NAME, saved, re.M))


def main():
    parser = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    parser.add_argument('--url', help='URL de SMAF')
    parser.add_argument('--token-file', help='Archivo con SMAF_BLOCKLIST_TOKEN (permisos 600)')
    parser.add_argument('--allow-file', help='IP o redes adicionales que nunca se bloquean, una por línea')
    parser.add_argument('--dry-run', action='store_true', help='Mostrar los cambios sin aplicarlos')
    parser.add_argument('--remove', action='store_true', help='Quitar la regla y el conjunto')
    args = parser.parse_args()

    has_rule = subprocess.call(IPTABLES + ['-C', 'INPUT'] + RULE,
                               stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL) == 0

    if args.remove:
        if has_rule:
            run(IPTABLES + ['-D', 'INPUT'] + RULE, args.dry_run)
        if current_set_exists():
            run(['ipset', 'destroy', SET_NAME], args.dry_run)
        return

    if not args.url or not args.token_file:
        parser.error('--url y --token-file son obligatorios')

    with open(args.token_file) as handle:
        token = handle.read().strip()
    request = urllib.request.Request(args.url.rstrip('/') + '/api/sip-blocklist', headers={'Authorization': 'Bearer ' + token})
    with urllib.request.urlopen(request, timeout=30) as response:
        wanted = wanted_entries(response.read().decode('utf-8'), protected_networks(args.allow_file))

    run(['ipset', 'create', SET_NAME, 'hash:ip', 'timeout', '3600', '-exist'], args.dry_run)
    if not has_rule:
        # Primera posicion: antes de las reglas que aceptan SIP.
        run(IPTABLES + ['-I', 'INPUT', '1'] + RULE, args.dry_run)

    present = current_members()
    for address, seconds in sorted(wanted.items()):
        run(['ipset', 'add', SET_NAME, address, 'timeout', str(seconds), '-exist'], args.dry_run)
    for address in sorted(present - set(wanted)):
        run(['ipset', 'del', SET_NAME, address, '-exist'], args.dry_run)

    added, removed = sorted(set(wanted) - present), sorted(present - set(wanted))
    if added or removed:
        print('Bloqueadas: %s | Liberadas: %s' % (', '.join(added) or '-', ', '.join(removed) or '-'))


if __name__ == '__main__':
    main()
