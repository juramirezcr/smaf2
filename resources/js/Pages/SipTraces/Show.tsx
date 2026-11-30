import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { formatDateTime, useTimezone } from '@/lib/datetime';
import { Head, Link } from '@inertiajs/react';
import { useRef, useState } from 'react';
import { resultLabel } from './results';
import { statusClass, type SipCall, type SipMessage } from './types';

const COLUMN = 220;
const ROW = 46;
const TIME_COLUMN = 110;

/** Color de la flecha según el tipo de mensaje, como en los visores de trazas SIP. */
function arrowClass(message: SipMessage): string {
    if (message.status === null) {
        return message.method === 'BYE' || message.method === 'CANCEL' ? 'text-orange-600 dark:text-orange-400' : 'text-indigo-600 dark:text-indigo-400';
    }

    if (message.status < 200) {
        return 'text-gray-500 dark:text-gray-400';
    }

    return statusClass(message.status);
}

function clockTime(iso: string | null, timeZone: string): string {
    if (!iso) {
        return '—';
    }

    const time = new Date(iso).toLocaleTimeString('es-CR', { timeZone, hour12: false });

    return `${time}.${iso.slice(20, 23)}`;
}

export default function SipTraceShow({ call, messages }: { call: SipCall; messages: SipMessage[] }) {
    const timeZone = useTimezone();
    const [selected, setSelected] = useState<number | null>(messages[0]?.id ?? null);
    const rawRefs = useRef(new Map<number, HTMLElement>());

    // Participantes en el orden en que aparecen en la señalización.
    const nodes = [...new Set(messages.flatMap((message) => [message.source, message.destination]))];
    const legs = [...new Set(messages.map((message) => message.callId))];
    const width = TIME_COLUMN + nodes.length * COLUMN;
    const x = (node: string) => TIME_COLUMN + nodes.indexOf(node) * COLUMN + COLUMN / 2;

    const select = (id: number) => {
        setSelected(id);
        rawRefs.current.get(id)?.scrollIntoView({ block: 'nearest', behavior: 'smooth' });
    };

    const download = () => {
        const text = messages.map((m) => `${m.time ?? ''}  ${m.source} -> ${m.destination}\n${m.raw}\n`).join('\n');
        const link = document.createElement('a');
        link.href = URL.createObjectURL(new Blob([text], { type: 'text/plain' }));
        link.download = `traza-${call.callId.replace(/[^A-Za-z0-9._-]/g, '_')}.txt`;
        link.click();
        URL.revokeObjectURL(link.href);
    };

    const summary: [string, string][] = [
        ['Cuenta de origen', [call.account, call.customer].filter(Boolean).join(' · ') || '—'],
        ['Origen', call.from ?? '—'],
        ['Destino', call.to ?? '—'],
        ['Inicio', call.startedAt ? formatDateTime(call.startedAt, timeZone, { dateStyle: 'short', timeStyle: 'medium' }) : '—'],
        ['Resultado', call.status === null ? resultLabel(null) : `${call.status} · ${resultLabel(call.status)}`],
        ['Call-ID', legs.join(', ') || call.callId],
        ['H323-Conf-ID', call.confId ?? '—'],
    ];

    return (
        <AuthenticatedLayout header={<h2 className="text-xl font-semibold leading-tight text-gray-800 dark:text-gray-100">Traza de llamada</h2>}>
            <Head title="Traza de llamada" />
            <div className="py-8">
                <div className="mx-auto max-w-7xl space-y-4 px-4 sm:px-6 lg:px-8">
                    <div className="flex items-center justify-between">
                        <Link href={route('sip-traces.index')} className="text-sm text-indigo-600 hover:underline dark:text-indigo-400">
                            ← Volver a las llamadas
                        </Link>
                        <button onClick={download} className="rounded border border-gray-300 px-3 py-1.5 text-sm text-gray-700 hover:bg-gray-50 dark:border-gray-600 dark:text-gray-200 dark:hover:bg-gray-700">
                            Descargar texto
                        </button>
                    </div>

                    <dl className="grid gap-3 rounded-lg bg-white p-4 text-sm shadow-sm dark:bg-gray-800 sm:grid-cols-2 lg:grid-cols-3">
                        {summary.map(([label, value]) => (
                            <div key={label} className="min-w-0">
                                <dt className="text-xs text-gray-500 dark:text-gray-400">{label}</dt>
                                <dd className="break-all font-medium text-gray-900 dark:text-gray-100">{value}</dd>
                            </div>
                        ))}
                    </dl>

                    <div className="max-h-[60vh] overflow-auto rounded-lg bg-white shadow-sm dark:bg-gray-800">
                        <svg width={width} height={44} className="sticky top-0 z-10 block bg-white dark:bg-gray-800">
                            {nodes.map((node) => (
                                <g key={node}>
                                    <rect x={x(node) - COLUMN / 2 + 8} y={8} width={COLUMN - 16} height={28} rx={6} className="fill-gray-100 stroke-gray-300 dark:fill-gray-700 dark:stroke-gray-600" />
                                    <text x={x(node)} y={27} textAnchor="middle" className="fill-gray-800 text-xs font-semibold dark:fill-gray-100">
                                        {node}
                                    </text>
                                </g>
                            ))}
                        </svg>
                        <svg width={width} height={messages.length * ROW + 16} className="block">
                            {nodes.map((node) => (
                                <line key={node} x1={x(node)} x2={x(node)} y1={0} y2={messages.length * ROW + 16} strokeDasharray="4 4" className="stroke-gray-300 dark:stroke-gray-600" />
                            ))}
                            {messages.map((message, index) => {
                                const y = index * ROW + 30;
                                const from = x(message.source);
                                const to = x(message.destination);
                                const self = from === to;
                                const direction = to >= from ? 1 : -1;
                                const label = message.status === null ? message.summary : `${message.summary} (${message.method})`;

                                return (
                                    <g
                                        key={message.id}
                                        role="button"
                                        tabIndex={0}
                                        aria-label={`${label}, de ${message.source} a ${message.destination}`}
                                        onClick={() => select(message.id)}
                                        onKeyDown={(event) => event.key === 'Enter' && select(message.id)}
                                        className={`cursor-pointer outline-none ${arrowClass(message)}`}
                                    >
                                        <rect x={0} y={y - 26} width={width} height={ROW} className={selected === message.id ? 'fill-indigo-500/15' : 'fill-transparent hover:fill-gray-500/10'} />
                                        <text x={8} y={y + 4} className="fill-gray-500 font-mono text-[11px] dark:fill-gray-400">
                                            {clockTime(message.time, timeZone)}
                                        </text>
                                        {self ? (
                                            <path d={`M${from},${y - 8} h28 v12 h-22`} fill="none" stroke="currentColor" strokeWidth={1.5} />
                                        ) : (
                                            <line x1={from} x2={to - direction * 7} y1={y} y2={y} stroke="currentColor" strokeWidth={1.5} strokeDasharray={message.status === null ? undefined : '6 3'} />
                                        )}
                                        <path
                                            d={self ? `M${from},${y + 4} l8,-4 v8 z` : `M${to},${y} l${-direction * 9},-4.5 v9 z`}
                                            fill="currentColor"
                                        />
                                        <text x={self ? from + 36 : (from + to) / 2} y={y - 7} textAnchor={self ? 'start' : 'middle'} fill="currentColor" className="text-xs font-medium">
                                            {label}
                                        </text>
                                    </g>
                                );
                            })}
                        </svg>
                    </div>

                    <div className="max-h-[60vh] overflow-auto rounded-lg bg-white shadow-sm dark:bg-gray-800">
                        {messages.map((message) => (
                            <section
                                key={message.id}
                                ref={(element) => {
                                    if (element) {
                                        rawRefs.current.set(message.id, element);
                                    }
                                }}
                                onClick={() => setSelected(message.id)}
                                className={`border-b border-gray-200 px-4 py-3 dark:border-gray-700 ${selected === message.id ? 'bg-indigo-50 dark:bg-indigo-900/30' : ''}`}
                            >
                                <p className={`text-xs font-semibold ${arrowClass(message)}`}>
                                    {clockTime(message.time, timeZone)} · {message.source} → {message.destination}
                                </p>
                                <pre className="mt-1 whitespace-pre-wrap break-all font-mono text-xs text-gray-800 dark:text-gray-200">{message.raw}</pre>
                            </section>
                        ))}
                    </div>
                </div>
            </div>
        </AuthenticatedLayout>
    );
}
