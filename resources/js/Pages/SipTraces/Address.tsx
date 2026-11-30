import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { formatDateTime, useTimezone } from '@/lib/datetime';
import { Head, Link, usePage } from '@inertiajs/react';
import { BlockButton, EnforcementWarning, KindBadge, Owner, countryName, type Address, type Block } from './BlockControls';
import ResultBadge from './ResultBadge';
import Tabs from './Tabs';

interface Props {
    address: Address;
    rejectedAccounts: string[];
    calls: { id: number; from: string | null; to: string | null; account: string | null; status: number | null; startedAt: string | null }[];
    messages: { time: string | null; direction: 'sent' | 'received'; summary: string; raw: string }[];
    history: Block[];
    blocklistSeconds: number | null;
}

const CARD = 'rounded-lg bg-white p-5 shadow-sm dark:bg-gray-800';
const MUTED = 'text-xs text-gray-500 dark:text-gray-400';

export default function SipAddress({ address, rejectedAccounts, calls, messages, history, blocklistSeconds }: Props) {
    const timeZone = useTimezone();
    const errors = usePage().props.errors as Record<string, string>;
    const time = (iso: string | null) => (iso ? formatDateTime(iso, timeZone, { dateStyle: 'short', timeStyle: 'medium' }) : '—');

    const stats: [string, number][] = [
        ['Llamadas', address.calls],
        ['Contestadas', address.answered],
        ['Sin autorización', address.unauthorized],
        ['Cuenta inválida', address.invalidAccount],
        ['Reto sin respuesta', address.unanswered],
        ['Registros aceptados', address.registerOk],
        ['Registros rechazados', address.registerFailed],
        ['Llamadas rechazadas', address.callRejected],
    ];

    return (
        <AuthenticatedLayout header={<h2 className="text-xl font-semibold leading-tight text-gray-800 dark:text-gray-100">Trazas SIP</h2>}>
            <Head title={`IP ${address.ip}`} />
            <div className="py-8">
                <div className="mx-auto max-w-7xl space-y-5 px-4 text-gray-900 dark:text-gray-100 sm:px-6 lg:px-8">
                    <Tabs />
                    <EnforcementWarning seconds={blocklistSeconds} />
                    {errors.ip && <p className="text-sm text-red-600 dark:text-red-400">{errors.ip}</p>}

                    <section className={CARD}>
                        <div className="flex flex-wrap items-center gap-3">
                            <h3 className="font-mono text-lg font-semibold">{address.ip}</h3>
                            <span className="text-sm">{countryName(address.country)}</span>
                            <KindBadge address={address} />
                            <span className="ml-auto">
                                <BlockButton address={address} />
                            </span>
                        </div>
                        <div className="mt-2 text-sm">
                            <p className={MUTED}>Cliente / cuenta</p>
                            <Owner address={address} />
                        </div>
                        <p className={`mt-2 ${MUTED}`}>Actividad de todo el período que se conserva.</p>
                        <dl className="mt-4 grid gap-3 text-sm sm:grid-cols-3 lg:grid-cols-6">
                            {stats.map(([label, value]) => (
                                <div key={label}>
                                    <dt className={MUTED}>{label}</dt>
                                    <dd className="text-xl font-semibold">{value.toLocaleString('es-CR')}</dd>
                                </div>
                            ))}
                        </dl>
                        {rejectedAccounts.length > 0 && (
                            <div className="mt-4">
                                <p className={MUTED}>Cuentas con las que intentó y fue rechazada</p>
                                <p className="mt-1 break-all font-mono text-xs">{rejectedAccounts.join(', ')}</p>
                            </div>
                        )}
                    </section>

                    <section className={`overflow-x-auto ${CARD}`}>
                        <h3 className="font-semibold">Últimas llamadas</h3>
                        <table className="mt-3 w-full text-sm">
                            <tbody className="divide-y divide-gray-200 dark:divide-gray-700">
                                {calls.map((call) => (
                                    <tr key={call.id}>
                                        <td className="whitespace-nowrap py-1.5">{time(call.startedAt)}</td>
                                        <td>{call.account ?? '—'}</td>
                                        <td>{call.from ?? '—'}</td>
                                        <td>{call.to ?? '—'}</td>
                                        <td>
                                            <ResultBadge status={call.status} />
                                        </td>
                                        <td className="text-right">
                                            <Link href={route('sip-traces.show', call.id)} className="text-indigo-600 hover:underline dark:text-indigo-400">
                                                Ver traza
                                            </Link>
                                        </td>
                                    </tr>
                                ))}
                                {calls.length === 0 && (
                                    <tr>
                                        <td className={MUTED}>Sin llamadas de esta IP.</td>
                                    </tr>
                                )}
                            </tbody>
                        </table>
                    </section>

                    <section className={CARD}>
                        <h3 className="font-semibold">Mensajes SIP con esta IP</h3>
                        <p className={MUTED}>De sus 5 llamadas más recientes, el más nuevo primero. Los registros (REGISTER) no se guardan.</p>
                        <div className="mt-3 max-h-[60vh] divide-y divide-gray-200 overflow-auto dark:divide-gray-700">
                            {messages.map((message, index) => (
                                <details key={index} className="py-1.5 text-sm">
                                    <summary className="cursor-pointer">
                                        <span className="font-mono text-xs">{time(message.time)}</span>{' '}
                                        <span className={MUTED}>{message.direction === 'sent' ? 'Enviado a la IP' : 'Recibido de la IP'}</span>{' '}
                                        <span className="font-semibold">{message.summary}</span>
                                    </summary>
                                    <pre className="mt-1 whitespace-pre-wrap break-all font-mono text-xs">{message.raw}</pre>
                                </details>
                            ))}
                            {messages.length === 0 && <p className={MUTED}>No hay mensajes de llamadas con esta IP.</p>}
                        </div>
                    </section>

                    {history.length > 0 && (
                        <section className={CARD}>
                            <h3 className="font-semibold">Historial de bloqueos</h3>
                            <ul className="mt-2 text-sm">
                                {history.map((block) => (
                                    <li key={block.createdAt} className="py-1">
                                        {time(block.createdAt)} · {block.by} · {block.reason} ·{' '}
                                        {block.releasedAt ? `desbloqueada por ${block.releasedBy ?? '—'} el ${time(block.releasedAt)}` : block.expiresAt
                                              ? `vence ${time(block.expiresAt)}`
                                              : 'permanente'}
                                    </li>
                                ))}
                            </ul>
                        </section>
                    )}
                </div>
            </div>
        </AuthenticatedLayout>
    );
}
