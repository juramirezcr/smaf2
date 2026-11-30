import Pagination from '@/Components/Pagination';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { formatDateTime, useTimezone } from '@/lib/datetime';
import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import { useEffect, useRef, useState, type FormEvent } from 'react';
import { statusClass, type SipCall } from './types';

interface LogFile {
    id: number;
    name: string;
    source: string;
    status: string;
    messages: number;
    calls: number;
    failureReason: string | null;
    createdAt: string;
}

interface Props {
    calls: { data: SipCall[]; links: { url: string | null; label: string; active: boolean }[]; total: number };
    filters: Partial<Record<'from' | 'to' | 'call_id' | 'status' | 'since' | 'until', string>>;
    files: LogFile[];
    maxUploadMb: number;
}

const FIELD = 'rounded-md border-gray-300 text-sm shadow-sm focus:border-indigo-500 focus:ring-indigo-500 dark:border-gray-600 dark:bg-gray-700 dark:text-gray-100';

const FILE_STATUS: Record<string, string> = { pending: 'En cola', processing: 'Procesando', completed: 'Importado', failed: 'Falló' };

export default function SipTracesIndex({ calls, filters, files, maxUploadMb }: Props) {
    const timeZone = useTimezone();
    const readOnly = usePage().props.auth.user.readOnly;
    const inputRef = useRef<HTMLInputElement>(null);
    const [query, setQuery] = useState({
        from: filters.from ?? '',
        to: filters.to ?? '',
        call_id: filters.call_id ?? '',
        status: filters.status ?? '',
        since: filters.since ?? '',
        until: filters.until ?? '',
    });
    const upload = useForm<{ files: File[] }>({ files: [] });
    // Solo por las subidas manuales: el envío automático siempre tiene algo en cola.
    const processing = files.some((file) => file.source === 'manual' && (file.status === 'pending' || file.status === 'processing'));

    // Mientras haya archivos en cola se refresca solo, para ver aparecer las llamadas.
    useEffect(() => {
        if (!processing) {
            return;
        }

        const interval = setInterval(() => router.reload({ only: ['files', 'calls'] }), 4000);

        return () => clearInterval(interval);
    }, [processing]);

    const search = (event: FormEvent) => {
        event.preventDefault();
        router.get(route('sip-traces.index'), Object.fromEntries(Object.entries(query).filter(([, value]) => value !== '')), { preserveState: true });
    };

    const submitUpload = (event: FormEvent) => {
        event.preventDefault();
        upload.post(route('sip-traces.store'), {
            forceFormData: true,
            onSuccess: () => {
                upload.reset();

                if (inputRef.current) {
                    inputRef.current.value = '';
                }
            },
        });
    };

    const field = (name: keyof typeof query, label: string, type = 'text') => (
        <label className="flex flex-col gap-1 text-xs text-gray-500 dark:text-gray-400">
            {label}
            <input type={type} value={query[name]} onChange={(event) => setQuery({ ...query, [name]: event.target.value })} className={FIELD} />
        </label>
    );

    const uploadError = Object.values(upload.errors)[0];

    return (
        <AuthenticatedLayout header={<h2 className="text-xl font-semibold leading-tight text-gray-800 dark:text-gray-100">Trazas SIP</h2>}>
            <Head title="Trazas SIP" />
            <div className="py-8">
                <div className="mx-auto max-w-7xl space-y-6 px-4 sm:px-6 lg:px-8">
                    {!readOnly && (
                        <form onSubmit={submitUpload} className="rounded-lg bg-white p-6 shadow-sm dark:bg-gray-800">
                            <h3 className="font-semibold text-gray-900 dark:text-gray-100">Cargar logs SIP</h3>
                            <p className="mt-1 text-sm text-gray-500 dark:text-gray-400">
                                Archivos de texto o .gz, hasta {maxUploadMb} MB cada uno y 20 por envío.
                            </p>
                            <div className="mt-4 flex flex-wrap items-center gap-4">
                                <input
                                    ref={inputRef}
                                    type="file"
                                    multiple
                                    onChange={(event) => upload.setData('files', Array.from(event.target.files ?? []))}
                                    className="text-sm dark:text-gray-100"
                                />
                                <button disabled={upload.processing || upload.data.files.length === 0} className="rounded bg-indigo-600 px-4 py-2 text-sm text-white disabled:opacity-50">
                                    {upload.processing ? `Subiendo ${upload.progress?.percentage ?? 0}%` : 'Importar'}
                                </button>
                            </div>
                            {uploadError && <p className="mt-2 text-sm text-red-600 dark:text-red-400">{uploadError}</p>}
                        </form>
                    )}

                    <form onSubmit={search} className="flex flex-wrap items-end gap-3 rounded-lg bg-white p-4 shadow-sm dark:bg-gray-800">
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
                        {field('since', 'Desde', 'datetime-local')}
                        {field('until', 'Hasta', 'datetime-local')}
                        <button className="rounded bg-indigo-600 px-4 py-2 text-sm text-white">Buscar</button>
                        <Link href={route('sip-traces.index')} className="py-2 text-sm text-gray-500 underline dark:text-gray-400">
                            Limpiar
                        </Link>
                    </form>

                    <div className="overflow-hidden rounded-lg bg-white shadow-sm dark:bg-gray-800">
                        <div className="border-b px-6 py-3 text-sm font-semibold text-gray-800 dark:border-gray-700 dark:text-gray-100">Llamadas ({calls.total})</div>
                        <div className="overflow-x-auto">
                            <table className="min-w-full divide-y divide-gray-200 text-sm dark:divide-gray-700">
                                <thead className="bg-gray-50 text-left text-gray-500 dark:bg-gray-900/40 dark:text-gray-400">
                                    <tr>
                                        <th className="px-6 py-3">Inicio</th>
                                        <th className="px-6 py-3">Origen</th>
                                        <th className="px-6 py-3">Destino</th>
                                        <th className="px-6 py-3">Resultado</th>
                                        <th className="px-6 py-3 text-right">Mensajes</th>
                                        <th className="px-6 py-3">Call-ID</th>
                                        <th className="px-6 py-3" />
                                    </tr>
                                </thead>
                                <tbody className="divide-y divide-gray-200 dark:divide-gray-700 dark:text-gray-100">
                                    {calls.data.map((call) => (
                                        <tr key={call.id} className="hover:bg-gray-50 dark:hover:bg-gray-700">
                                            <td className="whitespace-nowrap px-6 py-3">
                                                {call.startedAt ? formatDateTime(call.startedAt, timeZone, { dateStyle: 'short', timeStyle: 'medium' }) : '—'}
                                            </td>
                                            <td className="px-6 py-3">{call.from ?? '—'}</td>
                                            <td className="px-6 py-3">{call.to ?? '—'}</td>
                                            <td className={`px-6 py-3 font-semibold ${statusClass(call.status)}`}>{call.status ?? '—'}</td>
                                            <td className="px-6 py-3 text-right">{call.messages}</td>
                                            <td className="max-w-xs truncate px-6 py-3 font-mono text-xs" title={call.callId}>
                                                {call.callId}
                                            </td>
                                            <td className="px-6 py-3 text-right">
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

                    {files.length > 0 && (
                        <div className="overflow-hidden rounded-lg bg-white shadow-sm dark:bg-gray-800">
                            <div className="border-b px-6 py-3 text-sm font-semibold text-gray-800 dark:border-gray-700 dark:text-gray-100">Últimos archivos recibidos</div>
                            <div className="overflow-x-auto">
                                <table className="min-w-full divide-y divide-gray-200 text-sm dark:divide-gray-700">
                                    <tbody className="divide-y divide-gray-200 dark:divide-gray-700 dark:text-gray-100">
                                        {files.map((file) => (
                                            <tr key={file.id}>
                                                <td className="px-6 py-3">
                                                    <p className="font-medium">{file.name}</p>
                                                    {file.failureReason && <p className="text-red-600 dark:text-red-400">{file.failureReason}</p>}
                                                </td>
                                                <td className="px-6 py-3">{file.source}</td>
                                                <td className="whitespace-nowrap px-6 py-3">{formatDateTime(file.createdAt, timeZone, { dateStyle: 'short', timeStyle: 'short' })}</td>
                                                <td className="px-6 py-3">{FILE_STATUS[file.status] ?? file.status}</td>
                                                <td className="px-6 py-3 text-right">
                                                    {file.calls} llamadas · {file.messages} mensajes
                                                </td>
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    )}
                </div>
            </div>
        </AuthenticatedLayout>
    );
}
