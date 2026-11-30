import { formatDateTime, useTimezone } from '@/lib/datetime';
import type { SyncStatus } from './types';

// El agente envía cada minuto: pasados varios sin nada, algo se detuvo.
const STALE_SECONDS = 300;

function duration(ms: number | null): string {
    if (ms === null) {
        return '—';
    }

    return ms < 1000 ? `${ms} ms` : `${(ms / 1000).toLocaleString('es-CR', { maximumFractionDigits: 1 })} s`;
}

function size(bytes: number): string {
    return bytes < 1048576 ? `${Math.ceil(bytes / 1024)} KB` : `${(bytes / 1048576).toLocaleString('es-CR', { maximumFractionDigits: 1 })} MB`;
}

function ago(seconds: number): string {
    if (seconds < 60) {
        return `hace ${seconds} s`;
    }

    return seconds < 3600 ? `hace ${Math.floor(seconds / 60)} min` : `hace ${Math.floor(seconds / 3600)} h`;
}

export default function SyncPanel({ sync }: { sync: SyncStatus }) {
    const timeZone = useTimezone();
    const { current, last, queued, secondsSinceReceived } = sync;

    const [label, tone] =
        queued > 0
            ? ['Sincronizando', 'bg-blue-100 text-blue-800 dark:bg-blue-900/40 dark:text-blue-300']
            : secondsSinceReceived === null
              ? ['Esperando el primer archivo', 'bg-gray-100 text-gray-700 dark:bg-gray-700 dark:text-gray-300']
              : secondsSinceReceived > STALE_SECONDS
                ? ['Sin datos recientes', 'bg-amber-100 text-amber-800 dark:bg-amber-900/40 dark:text-amber-300']
                : ['Al día', 'bg-emerald-100 text-emerald-800 dark:bg-emerald-900/40 dark:text-emerald-300'];

    const stats: [string, string][] = last
        ? [
              ['Procesado', last.processedAt ? formatDateTime(last.processedAt, timeZone, { dateStyle: 'short', timeStyle: 'medium' }) : '—'],
              ['Tiempo de procesamiento', duration(last.durationMs)],
              ['Llamadas', last.calls.toLocaleString('es-CR')],
              ['Mensajes', last.messages.toLocaleString('es-CR')],
              ['Tamaño comprimido', size(last.sizeBytes)],
          ]
        : [];

    return (
        <section className="rounded-lg bg-white p-6 shadow-sm dark:bg-gray-800">
            <div className="flex flex-wrap items-center gap-3">
                <h3 className="font-semibold text-gray-900 dark:text-gray-100">Sincronización de logs SIP</h3>
                <span className={`rounded-full px-3 py-0.5 text-xs font-semibold ${tone}`}>{label}</span>
                {secondsSinceReceived !== null && <span className="text-xs text-gray-500 dark:text-gray-400">Último archivo recibido {ago(secondsSinceReceived)}</span>}
            </div>

            {current && (
                <div className="mt-4">
                    <div className="flex flex-wrap justify-between gap-2 text-xs text-gray-600 dark:text-gray-300">
                        <span className="break-all">
                            {current.status === 'processing' ? 'Procesando' : 'En cola'}: {current.name}
                            {queued > 1 && ` · ${queued - 1} más en espera`}
                        </span>
                        <span>{current.progress}%</span>
                    </div>
                    <div
                        role="progressbar"
                        aria-label="Avance del archivo en proceso"
                        aria-valuemin={0}
                        aria-valuemax={100}
                        aria-valuenow={current.progress}
                        className="mt-1 h-2 overflow-hidden rounded-full bg-gray-200 dark:bg-gray-700"
                    >
                        <div className="h-full animate-pulse rounded-full bg-blue-600 transition-all" style={{ width: `${Math.max(current.progress, 3)}%` }} />
                    </div>
                </div>
            )}

            {last ? (
                <div className="mt-4">
                    <p className="text-xs text-gray-500 dark:text-gray-400">Último archivo procesado</p>
                    <p className="break-all text-sm font-medium text-gray-900 dark:text-gray-100">
                        {last.name} <span className="font-normal text-gray-500 dark:text-gray-400">· {last.source}</span>
                    </p>
                    {last.failureReason && <p className="mt-1 text-sm text-red-600 dark:text-red-400">Falló: {last.failureReason}</p>}
                    <dl className="mt-3 grid gap-3 text-sm sm:grid-cols-3 lg:grid-cols-5">
                        {stats.map(([name, value]) => (
                            <div key={name}>
                                <dt className="text-xs text-gray-500 dark:text-gray-400">{name}</dt>
                                <dd className="font-semibold text-gray-900 dark:text-gray-100">{value}</dd>
                            </div>
                        ))}
                    </dl>
                </div>
            ) : (
                <p className="mt-4 text-sm text-gray-500 dark:text-gray-400">Todavía no se ha procesado ningún archivo.</p>
            )}
        </section>
    );
}
