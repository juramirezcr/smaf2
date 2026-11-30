import { Link } from '@inertiajs/react';

export default function Tabs() {
    const tabs = [
        { label: 'Dashboard', name: 'sip-traces.dashboard' },
        { label: 'Llamadas', name: 'sip-traces.index' },
        { label: 'Direcciones IP', name: 'sip-traces.ips.index' },
    ];

    return (
        <nav className="flex gap-6 border-b border-gray-200 dark:border-gray-700">
            {tabs.map((tab) => (
                <Link
                    key={tab.name}
                    href={route(tab.name)}
                    aria-current={route().current(tab.name) ? 'page' : undefined}
                    className={`-mb-px border-b-2 pb-2 text-sm font-medium ${
                        route().current(tab.name)
                            ? 'border-indigo-500 text-gray-900 dark:text-white'
                            : 'border-transparent text-gray-500 hover:text-gray-900 dark:text-gray-400 dark:hover:text-white'
                    }`}
                >
                    {tab.label}
                </Link>
            ))}
        </nav>
    );
}
