import { router, usePage } from '@inertiajs/react';
import { useState } from 'react';

export interface Address {
    ip: string;
    country: string | null;
    calls: number;
    answered: number;
    registerOk: number;
    registerFailed: number;
    callRejected: number;
    invalidAccount: number;
    failedAuth: number;
    kind: 'client' | 'registered' | 'own' | 'unknown';
    protection: string | null;
    canBlock: boolean;
    blockedUntil: string | null;
}

export interface Block {
    ip: string;
    reason: string;
    by: string;
    createdAt: string;
    expiresAt: string;
    releasedAt: string | null;
    releasedBy: string | null;
}

const KINDS: Record<Address['kind'], [string, string]> = {
    client: ['Cliente', 'bg-emerald-100 text-emerald-800 dark:bg-emerald-900/40 dark:text-emerald-300'],
    registered: ['Registro válido', 'bg-emerald-100 text-emerald-800 dark:bg-emerald-900/40 dark:text-emerald-300'],
    own: ['Propia', 'bg-gray-100 text-gray-700 dark:bg-gray-700 dark:text-gray-300'],
    unknown: ['Desconocida', 'bg-amber-100 text-amber-800 dark:bg-amber-900/40 dark:text-amber-300'],
};

const REGIONS = new Intl.DisplayNames(['es'], { type: 'region' });

export function countryName(code: string | null): string {
    return code ? (REGIONS.of(code) ?? code) : 'Sin país';
}

export function KindBadge({ address }: { address: Address }) {
    const [label, tone] = address.blockedUntil ? ['Bloqueada', 'bg-red-100 text-red-800 dark:bg-red-900/40 dark:text-red-300'] : KINDS[address.kind];

    return (
        <span className={`whitespace-nowrap rounded-full px-2.5 py-0.5 text-xs font-semibold ${tone}`} title={address.protection ?? undefined}>
            {label}
        </span>
    );
}

/** Avisa cuando nadie está aplicando los bloqueos en el PortaSIP. */
export function EnforcementWarning({ seconds }: { seconds: number | null }) {
    if (seconds !== null && seconds < 300) {
        return null;
    }

    return (
        <p role="alert" className="rounded-lg bg-amber-100 px-4 py-3 text-sm text-amber-900 dark:bg-amber-900/40 dark:text-amber-200">
            {seconds === null
                ? 'El PortaSIP todavía no consulta la lista: los bloqueos se registran, pero no se aplican en la central.'
                : `El PortaSIP no consulta la lista desde hace ${Math.floor(seconds / 60)} min: los bloqueos nuevos no se están aplicando.`}
        </p>
    );
}

export function BlockButton({ address }: { address: Address }) {
    const readOnly = usePage().props.auth.user.readOnly;
    const [hours, setHours] = useState(24);

    if (readOnly) {
        return null;
    }

    if (address.blockedUntil) {
        return (
            <button
                type="button"
                onClick={() => window.confirm(`¿Desbloquear ${address.ip}?`) && router.delete(route('sip-traces.ips.release', address.ip), { preserveScroll: true })}
                className="rounded border border-gray-300 px-3 py-1 text-xs text-gray-700 hover:bg-gray-50 dark:border-gray-600 dark:text-gray-200 dark:hover:bg-gray-700"
            >
                Desbloquear
            </button>
        );
    }

    if (!address.canBlock) {
        return <span className="text-xs text-gray-400">{address.protection ?? '—'}</span>;
    }

    return (
        <span className="inline-flex items-center gap-1">
            <select
                aria-label={`Duración del bloqueo de ${address.ip}`}
                value={hours}
                onChange={(event) => setHours(Number(event.target.value))}
                className="rounded border-gray-300 py-1 text-xs dark:border-gray-600 dark:bg-gray-700 dark:text-gray-100"
            >
                <option value={1}>1 hora</option>
                <option value={24}>24 horas</option>
                <option value={168}>7 días</option>
                <option value={720}>30 días</option>
            </select>
            <button
                type="button"
                onClick={() =>
                    window.confirm(`¿Bloquear ${address.ip}? Dejará de poder comunicarse con la central.`) &&
                    router.post(route('sip-traces.ips.block', address.ip), { hours }, { preserveScroll: true })
                }
                className="rounded bg-red-600 px-3 py-1 text-xs font-semibold text-white hover:bg-red-700"
            >
                Bloquear
            </button>
        </span>
    );
}
