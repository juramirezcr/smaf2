import Pagination from '@/Components/Pagination';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { formatDateTime, useTimezone } from '@/lib/datetime';
import { Head, Link, router } from '@inertiajs/react';
import { useEffect, useRef, useState, type FormEvent } from 'react';
import ResultBadge from './ResultBadge';
import SyncPanel from './SyncPanel';
import Tabs from './Tabs';
import type { SipCall, SyncStatus } from './types';

interface Props {
    calls: { data: SipCall[]; links: { url: string | null; label: string; active: boolean }[]; total: number };
    filters: Partial<Record<'from' | 'to' | 'call_id' | 'status' | 'since' | 'until' | 'window' | 'account' | 'code', string>>;
    sync: SyncStatus;
}

const FIELD = 'rounded-md border-gray-300 text-sm shadow-sm focus:border-indigo-500 focus:ring-indigo-500 dark:border-gray-600 dark:bg-gray-700 dark:text-gray-100';

const WINDOWS = [
    { value: '5', label: 'Últimos 5 min' },
    { value: '15', label: 'Últimos 15 min' },
    { value: '60', label: 'Última hora' },
    { value: '', label: 'Todas' },
];

export default function SipTracesIndex({ calls, filters, sync }: Props) {
    const timeZone = useTimezone();
    const [query, setQuery] = useState({
        from: filters.from ?? '',
        to: filters.to ?? '',
        call_id: filters.call_id ?? '',
        status: filters.status ?? '',
        since: filters.since ?? '',
        until: filters.until ?? '',
        window: filters.window ?? '',
        account: filters.account ?? '',
        code: filters.code ?? '',
    });
    const lastProcessed = useRef(sync.last?.id);

    useEffect(() => {
        const interval = setInterval(() => router.reload({ only: ['sync'] }), 5000);

        return () => clearInterval(interval);
    }, []);

    // Las llamadas se vuelven a pedir solo cuando terminó de procesarse algo nuevo,
    // o cada 30 s con un atajo de tiempo activo (para que salgan las que ya vencieron).
    useEffect(() => {
        if (lastProcessed.current !== sync.last?.id) {
            lastProcessed.current = sync.last?.id;
            router.reload({ only: ['calls'] });
        }
    }, [sync.last?.id]);

    useEffect(() => {
        if (!filters.window) {
            return;
        }

        const interval = setInterval(() => router.reload({ only: ['calls'] }), 30000);

        return () => clearInterval(interval);
    }, [filters.window]);

    const apply = (next: typeof query) => {
        setQuery(next);
        router.get(route('sip-traces.index'), Object.fromEntries(Object.entries(next).filter(([, value]) => value !== '')), { preserveState: true });
    };

    const search = (event: FormEvent) => {
        event.preventDefault();
        apply(query);
    };

    const field = (name: keyof typeof query, label: string, type = 'text') => (
        <label className="flex flex-col gap-1 text-xs text-gray-500 dark:text-gray-400">
            {label}
            <input
                type={type}
                value={query[name]}
                // Escribir una fecha reemplaza al atajo de "últimos N minutos".
                onChange={(event) => setQuery({ ...query, [name]: event.target.value, ...(type === 'datetime-local' ? { window: '' } : {}) })}
                className={FIELD}
            />
        </label>
    );

    return (
        <AuthenticatedLayout header={<h2 className="text-xl font-semibold leading-tight text-gray-800 dark:text-gray-100">Trazas SIP</h2>}>
            <Head title="Trazas SIP" />
            <div className="py-8">
                <div className="mx-auto max-w-7xl space-y-6 px-4 sm:px-6 lg:px-8">
                    <Tabs />
                    <SyncPanel sync={sync} />

                    <div className="flex flex-wrap gap-2" role="group" aria-label="Llamadas por antigüedad">
                        {WINDOWS.map(({ value, label }) => (
                            <button
                                key={label}
                                type="button"
                                aria-pressed={(filters.window ?? '') === value}
                                onClick={() => apply({ ...query, window: value, since: '', until: '' })}
                                className={`rounded px-3 py-1.5 text-sm font-medium transition-colors ${
                                    (filters.window ?? '') === value
                                        ? 'bg-indigo-600 text-white'
                                        : 'border border-gray-300 bg-white text-gray-700 hover:bg-gray-50 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-300 dark:hover:bg-gray-700'
                                }`}
                            >
                                {label}
                            </button>
                        ))}
                    </div>

                    <form onSubmit={search} className="flex flex-wrap items-end gap-3 rounded-lg bg-white p-4 shadow-sm dark:bg-gray-800">
                        {field('account', 'Cuenta o customer')}
                        {field('from', 'Origen (CLI)')}
                        {field('to', 'Destino (CLD)')}
                        {field('call_id', 'Call-ID o H323-Conf-ID')}
                        <label className="flex flex-col gap-1 text-xs text-gray-500 dark:text-gray-400">
                            Resultado
                            <select value={query.status} onChange={(event) => setQuery({ ...query, status: event.target.value })} className={FIELD}>
                                <option value="">Todos</option>
                                <option value="answered">Contestadas</option>
                                <option value="failed">Fallidas</option>
                                <option value="pending">Sin respuesta final</option>
                            </select>
                        </label>
                        {field('code', 'Código SIP', 'number')}
                        {field('since', 'Desde', 'datetime-local')}
                        {field('until', 'Hasta', 'datetime-local')}
                        <button className="rounded bg-indigo-600 px-4 py-2 text-sm text-white">Buscar</button>
                        <button type="button" onClick={() => apply({ from: '', to: '', call_id: '', status: '', since: '', until: '', window: '', account: '', code: '' })} className="py-2 text-sm text-gray-500 underline dark:text-gray-400">
                            Limpiar
                        </button>
                    </form>

                    <div className="overflow-hidden rounded-lg bg-white shadow-sm dark:bg-gray-800">
                        <div className="border-b px-4 py-3 text-sm font-semibold text-gray-800 dark:border-gray-700 dark:text-gray-100">Llamadas ({calls.total})</div>
                        <div className="overflow-x-auto">
                            <table className="min-w-full divide-y divide-gray-200 text-sm dark:divide-gray-700">
                                <thead className="bg-gray-50 text-left text-gray-500 dark:bg-gray-900/40 dark:text-gray-400">
                                    <tr>
                                        <th className="px-4 py-3">Inicio</th>
                                        <th className="whitespace-nowrap px-4 py-3">Cuenta de origen</th>
                                        <th className="px-4 py-3">Origen</th>
                                        <th className="px-4 py-3">Destino</th>
                                        <th className="px-4 py-3">Resultado</th>
                                        <th className="px-4 py-3 text-right">Mensajes</th>
                                        <th className="px-4 py-3" />
                                    </tr>
                                </thead>
                                <tbody className="divide-y divide-gray-200 dark:divide-gray-700 dark:text-gray-100">
                                    {calls.data.map((call) => (
                                        <tr key={call.id} className="hover:bg-gray-50 dark:hover:bg-gray-700">
                                            <td className="whitespace-nowrap px-4 py-3">
                                                {call.startedAt ? formatDateTime(call.startedAt, timeZone, { dateStyle: 'short', timeStyle: 'medium' }) : '—'}
                                            </td>
                                            <td className="px-4 py-3">
                                                <p className="whitespace-nowrap font-medium">{call.account ?? '—'}</p>
                                                {call.customer && <p className="whitespace-nowrap text-xs text-gray-500 dark:text-gray-400">{call.customer}</p>}
                                            </td>
                                            <td className="px-4 py-3">{call.from ?? '—'}</td>
                                            <td className="px-4 py-3">{call.to ?? '—'}</td>
                                            <td className="px-4 py-3">
                                                <ResultBadge status={call.status} />
                                            </td>
                                            <td className="px-4 py-3 text-right">{call.messages}</td>
                                            <td className="whitespace-nowrap px-4 py-3 text-right" title={call.callId}>
                                                <Link href={route('sip-traces.show', call.id)} className="text-indigo-600 hover:underline dark:text-indigo-400">
                                                    Ver traza
                                                </Link>
                                            </td>
                                        </tr>
                                    ))}
                                    {calls.data.length === 0 && (
                                        <tr>
                                            <td colSpan={7} className="px-6 py-8 text-center text-gray-500 dark:text-gray-400">
                                                No hay llamadas que coincidan.
                                            </td>
                                        </tr>
                                    )}
                                </tbody>
                            </table>
                        </div>
                        <Pagination links={calls.links} />
                    </div>

                </div>
            </div>
        </AuthenticatedLayout>
    );
}
