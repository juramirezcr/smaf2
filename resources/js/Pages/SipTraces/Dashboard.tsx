import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { useTimezone } from '@/lib/datetime';
import { Head, Link, router } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import { countryName } from './BlockControls';
import IncidentMap from './IncidentMap';
import ResultBadge from './ResultBadge';
import Tabs from './Tabs';

interface Point {
    time: string;
    answered: number;
    other: number;
}

interface Props {
    window: number;
    incidents: {
        blocked: number;
        addresses: number;
        countries: { country: string | null; addresses: number; rejected: number; blocked: number }[];
    };
    stats: {
        bucketMinutes: number;
        series: Point[];
        results: { status: number | null; total: number }[];
        withAccount: number;
        accounts: { account: string; customer: string | null; total: number; answered: number; failed: number }[];
        failedDestinations: { to: string; total: number }[];
        generatedAt: string;
    };
}

const WINDOWS = [
    { value: 15, label: '15 min' },
    { value: 60, label: '1 hora' },
    { value: 360, label: '6 horas' },
    { value: 1440, label: '24 horas' },
];

// Colores de serie validados para daltonismo y contraste en claro y oscuro.
const ANSWERED = 'bg-[#2a78d6] dark:bg-[#3987e5]';
const OTHER = 'bg-[#eb6834] dark:bg-[#d95926]';

const number = (value: number) => value.toLocaleString('es-CR');
const percent = (part: number, total: number) => (total === 0 ? '—' : `${((part * 100) / total).toLocaleString('es-CR', { maximumFractionDigits: 1 })} %`);

const CARD = 'rounded-lg bg-white p-5 shadow-sm dark:bg-gray-800';
const MUTED = 'text-xs text-gray-500 dark:text-gray-400';

export default function SipDashboard({ window: minutes, stats, incidents }: Props) {
    const timeZone = useTimezone();
    const [active, setActive] = useState<number | null>(null);
    const [asTable, setAsTable] = useState(false);

    useEffect(() => {
        const interval = setInterval(() => router.reload({ only: ['stats', 'incidents'] }), 30000);

        return () => clearInterval(interval);
    }, []);

    const clock = (iso: string) => new Date(iso).toLocaleTimeString('es-CR', { timeZone, hour: '2-digit', minute: '2-digit', hour12: false });
    const total = stats.results.reduce((sum, row) => sum + row.total, 0);
    const sum = (match: (status: number | null) => boolean) => stats.results.filter((row) => match(row.status)).reduce((acc, row) => acc + row.total, 0);
    const answered = sum((status) => status !== null && status >= 200 && status < 300);
    const failed = sum((status) => status !== null && status >= 300);
    const pending = sum((status) => status === null);
    const peak = Math.max(1, ...stats.series.map((point) => point.answered + point.other));
    const largest = Math.max(1, ...stats.results.map((row) => row.total));
    const point = active === null ? null : stats.series[active];

    const callsLink = (extra: Record<string, string | number>) => route('sip-traces.index', { window: minutes, ...extra });

    const tiles: [string, string, string][] = [
        ['Llamadas', number(total), `${number(Math.round(total / minutes))} por minuto`],
        ['Contestadas (ASR)', percent(answered, total), number(answered)],
        ['Fallidas', percent(failed, total), number(failed)],
        ['Sin respuesta final', number(pending), 'en curso o incompletas'],
    ];

    return (
        <AuthenticatedLayout header={<h2 className="text-xl font-semibold leading-tight text-gray-800 dark:text-gray-100">Trazas SIP</h2>}>
            <Head title="Dashboard SIP" />
            <div className="py-8">
                <div className="mx-auto max-w-7xl space-y-5 px-4 text-gray-900 dark:text-gray-100 sm:px-6 lg:px-8">
                    <Tabs />

                    <div className="flex flex-wrap items-center gap-2">
                        {WINDOWS.map(({ value, label }) => (
                            <button
                                key={value}
                                type="button"
                                aria-pressed={minutes === value}
                                onClick={() => router.get(route('sip-traces.dashboard'), { window: value })}
                                className={`rounded px-3 py-1.5 text-sm font-medium ${
                                    minutes === value
                                        ? 'bg-indigo-600 text-white'
                                        : 'border border-gray-300 bg-white text-gray-700 hover:bg-gray-50 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-300 dark:hover:bg-gray-700'
                                }`}
                            >
                                {label}
                            </button>
                        ))}
                        <span className={`ml-auto ${MUTED}`}>Calculado a las {clock(stats.generatedAt)}</span>
                    </div>

                    <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                        {tiles.map(([label, value, detail]) => (
                            <div key={label} className={CARD}>
                                <p className={MUTED}>{label}</p>
                                <p className="mt-1 text-3xl font-semibold">{value}</p>
                                <p className={`mt-1 ${MUTED}`}>{detail}</p>
                            </div>
                        ))}
                    </div>

                    <section className={CARD}>
                        <div className="flex flex-wrap items-center gap-x-5 gap-y-2">
                            <h3 className="font-semibold">Llamadas cada {stats.bucketMinutes} min</h3>
                            <span className={`flex items-center gap-1.5 ${MUTED}`}>
                                <span className={`h-3 w-3 rounded-sm ${ANSWERED}`} /> Contestadas
                            </span>
                            <span className={`flex items-center gap-1.5 ${MUTED}`}>
                                <span className={`h-3 w-3 rounded-sm ${OTHER}`} /> No contestadas
                            </span>
                            <button type="button" onClick={() => setAsTable(!asTable)} className="ml-auto text-xs text-indigo-600 underline dark:text-indigo-400">
                                {asTable ? 'Ver gráfico' : 'Ver tabla'}
                            </button>
                        </div>

                        {asTable ? (
                            <div className="mt-3 max-h-72 overflow-auto">
                                <table className="w-full text-sm">
                                    <thead className={`text-left ${MUTED}`}>
                                        <tr>
                                            <th>Hora</th>
                                            <th className="text-right">Contestadas</th>
                                            <th className="text-right">No contestadas</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        {stats.series.map((row) => (
                                            <tr key={row.time}>
                                                <td>{clock(row.time)}</td>
                                                <td className="text-right tabular-nums">{number(row.answered)}</td>
                                                <td className="text-right tabular-nums">{number(row.other)}</td>
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            </div>
                        ) : (
                            <>
                                <p className={`mt-3 h-4 ${MUTED}`} aria-live="polite">
                                    {point
                                        ? `${clock(point.time)} · ${number(point.answered)} contestadas · ${number(point.other)} no contestadas`
                                        : `Máximo del período: ${number(peak)} llamadas`}
                                </p>
                                <div className="mt-2 flex h-48 items-end gap-0.5 border-b border-gray-300 dark:border-gray-600" onMouseLeave={() => setActive(null)}>
                                    {stats.series.map((row, index) => (
                                        <div
                                            key={row.time}
                                            tabIndex={0}
                                            aria-label={`${clock(row.time)}: ${row.answered} contestadas, ${row.other} no contestadas`}
                                            onMouseEnter={() => setActive(index)}
                                            onFocus={() => setActive(index)}
                                            className={`flex h-full min-w-0 flex-1 flex-col justify-end gap-0.5 ${active === index ? 'bg-gray-100 dark:bg-gray-700' : ''}`}
                                        >
                                            {row.other > 0 && <div className={`rounded-t ${OTHER}`} style={{ height: `${(row.other * 100) / peak}%` }} />}
                                            {row.answered > 0 && <div className={`${row.other === 0 ? 'rounded-t' : ''} ${ANSWERED}`} style={{ height: `${(row.answered * 100) / peak}%` }} />}
                                        </div>
                                    ))}
                                </div>
                                <div className={`mt-1 flex justify-between ${MUTED}`}>
                                    <span>{stats.series.length > 0 && clock(stats.series[0].time)}</span>
                                    <span>{stats.series.length > 0 && clock(stats.series[stats.series.length - 1].time)}</span>
                                </div>
                            </>
                        )}
                    </section>

                    <div className="grid gap-5 lg:grid-cols-2">
                        <section className={CARD}>
                            <h3 className="font-semibold">Resultados</h3>
                            <ul className="mt-3 space-y-2 text-sm">
                                {stats.results.slice(0, 12).map((row) => (
                                    <li key={row.status ?? 'none'}>
                                        <Link
                                            href={callsLink(row.status === null ? { status: 'pending' } : { code: row.status })}
                                            className="block rounded px-1 py-0.5 hover:bg-gray-50 dark:hover:bg-gray-700"
                                        >
                                            <div className="flex justify-between gap-2">
                                                <ResultBadge status={row.status} />
                                                <span className="tabular-nums">
                                                    {number(row.total)} <span className={MUTED}>{percent(row.total, total)}</span>
                                                </span>
                                            </div>
                                            <div className="mt-1 h-1.5 rounded bg-gray-400 dark:bg-gray-500" style={{ width: `${(row.total * 100) / largest}%` }} />
                                        </Link>
                                    </li>
                                ))}
                                {total === 0 && <li className={MUTED}>Sin llamadas en este período.</li>}
                            </ul>
                        </section>

                        <section className={CARD}>
                            <h3 className="font-semibold">Destinos con más fallos</h3>
                            <table className="mt-3 w-full text-sm">
                                <tbody className="divide-y divide-gray-200 dark:divide-gray-700">
                                    {stats.failedDestinations.map((row) => (
                                        <tr key={row.to}>
                                            <td className="py-1.5">
                                                <Link href={callsLink({ to: row.to, status: 'failed' })} className="text-indigo-600 hover:underline dark:text-indigo-400">
                                                    {row.to}
                                                </Link>
                                            </td>
                                            <td className="py-1.5 text-right tabular-nums">{number(row.total)}</td>
                                        </tr>
                                    ))}
                                    {stats.failedDestinations.length === 0 && (
                                        <tr>
                                            <td className={MUTED}>Sin llamadas fallidas.</td>
                                        </tr>
                                    )}
                                </tbody>
                            </table>
                        </section>
                    </div>

                    <section className={`overflow-x-auto ${CARD}`}>
                        <div className="flex flex-wrap items-baseline gap-3">
                            <h3 className="font-semibold">Incidencias y bloqueos por país</h3>
                            <span className={MUTED}>
                                {number(incidents.addresses)} IP desconocidas con rechazos · {number(incidents.blocked)} bloqueadas ahora
                            </span>
                            <Link href={route('sip-traces.ips.index', { window: minutes })} className="ml-auto text-xs text-indigo-600 underline dark:text-indigo-400">
                                Ver direcciones IP
                            </Link>
                        </div>
                        <div className="mt-3">
                            <IncidentMap countries={incidents.countries} />
                        </div>
                        <table className="mt-3 w-full text-sm">
                            <thead className={`text-left ${MUTED}`}>
                                <tr>
                                    <th className="py-1">País</th>
                                    <th className="text-right">IP con rechazos</th>
                                    <th className="text-right">Intentos rechazados</th>
                                    <th className="text-right">IP bloqueadas</th>
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-gray-200 dark:divide-gray-700">
                                {incidents.countries.slice(0, 12).map((row) => (
                                    <tr key={row.country ?? 'none'}>
                                        <td className="py-1.5">{countryName(row.country)}</td>
                                        <td className="text-right tabular-nums">{number(row.addresses)}</td>
                                        <td className="text-right tabular-nums">{number(row.rejected)}</td>
                                        <td className="text-right tabular-nums">{number(row.blocked)}</td>
                                    </tr>
                                ))}
                                {incidents.countries.length === 0 && (
                                    <tr>
                                        <td colSpan={4} className={`py-2 ${MUTED}`}>
                                            Sin incidencias en este período.
                                        </td>
                                    </tr>
                                )}
                            </tbody>
                        </table>
                        <p className={`mt-3 ${MUTED}`}>
                            País de las IP:{' '}
                            <a href="https://db-ip.com" target="_blank" rel="noreferrer" className="underline">
                                IP Geolocation by DB-IP
                            </a>{' '}
                            (CC BY 4.0).
                        </p>
                    </section>

                    <section className={`overflow-x-auto ${CARD}`}>
                        <div className="flex flex-wrap items-baseline gap-3">
                            <h3 className="font-semibold">Cuentas con más llamadas</h3>
                            <span className={MUTED}>Cuenta identificada en {percent(stats.withAccount, total)} de las llamadas</span>
                        </div>
                        <table className="mt-3 w-full text-sm">
                            <thead className={`text-left ${MUTED}`}>
                                <tr>
                                    <th className="py-1">Cuenta</th>
                                    <th>Customer</th>
                                    <th className="text-right">Llamadas</th>
                                    <th className="text-right">ASR</th>
                                    <th className="text-right">Fallidas</th>
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-gray-200 dark:divide-gray-700">
                                {stats.accounts.map((row) => (
                                    <tr key={row.account}>
                                        <td className="py-1.5">
                                            <Link href={callsLink({ account: row.account })} className="text-indigo-600 hover:underline dark:text-indigo-400">
                                                {row.account}
                                            </Link>
                                        </td>
                                        <td>{row.customer ?? '—'}</td>
                                        <td className="text-right tabular-nums">{number(row.total)}</td>
                                        <td className="text-right tabular-nums">{percent(row.answered, row.total)}</td>
                                        <td className="text-right tabular-nums">{number(row.failed)}</td>
                                    </tr>
                                ))}
                                {stats.accounts.length === 0 && (
                                    <tr>
                                        <td colSpan={5} className={`py-2 ${MUTED}`}>
                                            Todavía no hay llamadas con cuenta identificada.
                                        </td>
                                    </tr>
                                )}
                            </tbody>
                        </table>
                    </section>
                </div>
            </div>
        </AuthenticatedLayout>
    );
}
