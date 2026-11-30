import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { formatDateTime, useTimezone } from '@/lib/datetime';
import { Head, Link, router, usePage } from '@inertiajs/react';
import { useEffect, useState, type FormEvent } from 'react';
import { BlockButton, EnforcementWarning, KindBadge, countryName, type Address, type Block } from './BlockControls';
import Tabs from './Tabs';

interface Props {
    window: number;
    search: string;
    addresses: Address[];
    blocks: Block[];
    blocklistSeconds: number | null;
    autoBlock: { failures: number; minutes: number; hours: number };
}

const WINDOWS = [
    { value: 15, label: '15 min' },
    { value: 60, label: '1 hora' },
    { value: 360, label: '6 horas' },
    { value: 1440, label: '24 horas' },
];

const CARD = 'overflow-hidden rounded-lg bg-white shadow-sm dark:bg-gray-800';
const number = (value: number) => value.toLocaleString('es-CR');

export default function SipAddresses({ window: minutes, search, addresses, blocks, blocklistSeconds, autoBlock }: Props) {
    const timeZone = useTimezone();
    const errors = usePage().props.errors as Record<string, string>;
    const [ip, setIp] = useState(search);

    useEffect(() => {
        const interval = setInterval(() => router.reload({ only: ['addresses', 'blocks', 'blocklistSeconds'] }), 30000);

        return () => clearInterval(interval);
    }, []);

    const visit = (params: Record<string, string | number>) =>
        router.get(route('sip-traces.ips.index'), Object.fromEntries(Object.entries(params).filter(([, value]) => value !== '')), { preserveState: true });

    const submit = (event: FormEvent) => {
        event.preventDefault();
        visit({ window: minutes, ip });
    };

    return (
        <AuthenticatedLayout header={<h2 className="text-xl font-semibold leading-tight text-gray-800 dark:text-gray-100">Trazas SIP</h2>}>
            <Head title="Direcciones IP" />
            <div className="py-8">
                <div className="mx-auto max-w-7xl space-y-5 px-4 text-gray-900 dark:text-gray-100 sm:px-6 lg:px-8">
                    <Tabs />
                    <EnforcementWarning seconds={blocklistSeconds} />
                    {autoBlock.failures > 0 && (
                        <p className="text-sm text-gray-500 dark:text-gray-400">
                            Bloqueo automático: {autoBlock.failures} llamadas fallidas a un mismo destino en {autoBlock.minutes} min bloquean la IP por {autoBlock.hours} h.
                            Nunca a clientes, registros válidos ni IP propias.
                        </p>
                    )}
                    {errors.ip && <p className="text-sm text-red-600 dark:text-red-400">{errors.ip}</p>}

                    <form onSubmit={submit} className="flex flex-wrap items-center gap-2">
                        {WINDOWS.map(({ value, label }) => (
                            <button
                                key={value}
                                type="button"
                                aria-pressed={minutes === value}
                                onClick={() => visit({ window: value, ip })}
                                className={`rounded px-3 py-1.5 text-sm font-medium ${
                                    minutes === value
                                        ? 'bg-indigo-600 text-white'
                                        : 'border border-gray-300 bg-white text-gray-700 hover:bg-gray-50 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-300 dark:hover:bg-gray-700'
                                }`}
                            >
                                {label}
                            </button>
                        ))}
                        <input
                            value={ip}
                            onChange={(event) => setIp(event.target.value.replace(/[^0-9.]/g, ''))}
                            placeholder="Buscar IP"
                            aria-label="Buscar IP"
                            className="ml-auto rounded-md border-gray-300 text-sm dark:border-gray-600 dark:bg-gray-700 dark:text-gray-100"
                        />
                        <button className="rounded bg-indigo-600 px-4 py-2 text-sm text-white">Buscar</button>
                    </form>

                    <div className={CARD}>
                        <div className="overflow-x-auto">
                            <table className="min-w-full divide-y divide-gray-200 text-sm dark:divide-gray-700">
                                <thead className="bg-gray-50 text-left text-gray-500 dark:bg-gray-900/40 dark:text-gray-400">
                                    <tr>
                                        <th className="px-4 py-3">IP de origen</th>
                                        <th className="px-4 py-3">País</th>
                                        <th className="px-4 py-3">Tipo</th>
                                        <th className="px-4 py-3 text-right">Llamadas</th>
                                        <th className="px-4 py-3 text-right">Contestadas</th>
                                        <th className="px-4 py-3 text-right">Cuenta inválida</th>
                                        <th className="px-4 py-3 text-right">Registros rechazados</th>
                                        <th className="px-4 py-3 text-right">Llamadas rechazadas</th>
                                        <th className="px-4 py-3" />
                                    </tr>
                                </thead>
                                <tbody className="divide-y divide-gray-200 dark:divide-gray-700">
                                    {addresses.map((address) => (
                                        <tr key={address.ip}>
                                            <td className="px-4 py-2 font-mono">
                                                <Link href={route('sip-traces.ips.show', address.ip)} className="text-indigo-600 hover:underline dark:text-indigo-400">
                                                    {address.ip}
                                                </Link>
                                            </td>
                                            <td className="px-4 py-2">{countryName(address.country)}</td>
                                            <td className="px-4 py-2">
                                                <KindBadge address={address} />
                                            </td>
                                            <td className="px-4 py-2 text-right tabular-nums">{number(address.calls)}</td>
                                            <td className="px-4 py-2 text-right tabular-nums">{number(address.answered)}</td>
                                            <td className={`px-4 py-2 text-right tabular-nums ${address.invalidAccount > 0 ? 'font-semibold text-red-600 dark:text-red-400' : ''}`}>
                                                {number(address.invalidAccount)}
                                            </td>
                                            <td className="px-4 py-2 text-right tabular-nums">{number(address.registerFailed)}</td>
                                            <td className="px-4 py-2 text-right tabular-nums">{number(address.callRejected)}</td>
                                            <td className="whitespace-nowrap px-4 py-2 text-right">
                                                <BlockButton address={address} />
                                            </td>
                                        </tr>
                                    ))}
                                    {addresses.length === 0 && (
                                        <tr>
                                            <td colSpan={9} className="px-4 py-8 text-center text-gray-500 dark:text-gray-400">
                                                Sin actividad por IP en este período.
                                            </td>
                                        </tr>
                                    )}
                                </tbody>
                            </table>
                        </div>
                    </div>

                    <div className={`${CARD} p-5`}>
                        <h3 className="font-semibold">Bloqueos vigentes ({blocks.length})</h3>
                        <ul className="mt-2 divide-y divide-gray-200 text-sm dark:divide-gray-700">
                            {blocks.map((block) => (
                                <li key={`${block.ip}-${block.createdAt}`} className="flex flex-wrap items-center justify-between gap-2 py-2">
                                    <Link href={route('sip-traces.ips.show', block.ip)} className="font-mono text-indigo-600 hover:underline dark:text-indigo-400">
                                        {block.ip}
                                    </Link>
                                    <span className="text-gray-500 dark:text-gray-400">
                                        {block.by} · {block.reason} · vence {formatDateTime(block.expiresAt, timeZone, { dateStyle: 'short', timeStyle: 'short' })}
                                    </span>
                                </li>
                            ))}
                            {blocks.length === 0 && <li className="py-2 text-gray-500 dark:text-gray-400">Ninguno.</li>}
                        </ul>
                    </div>
                </div>
            </div>
        </AuthenticatedLayout>
    );
}
