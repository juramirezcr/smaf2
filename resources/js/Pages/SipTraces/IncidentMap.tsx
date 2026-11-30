// Contorno generado a partir de world-atlas (datos de Natural Earth, dominio público).
import world from '@/data/world.json';
import { useState } from 'react';
import { countryName } from './BlockControls';

export interface CountryIncident {
    country: string | null;
    addresses: number;
    rejected: number;
    blocked: number;
}

export default function IncidentMap({ countries }: { countries: CountryIncident[] }) {
    const [active, setActive] = useState<string | null>(null);
    const byCode = new Map(countries.map((row) => [row.country, row]));
    const largest = Math.max(1, ...countries.map((row) => row.rejected));
    const marks = world.flatMap((shape) => {
        const row = shape.code ? byCode.get(shape.code) : undefined;

        return row ? [{ ...row, x: shape.x, y: shape.y }] : [];
    });
    const describe = (row: CountryIncident) =>
        `${countryName(row.country)}: ${row.rejected.toLocaleString('es-CR')} intentos rechazados, ${row.addresses} IP desconocidas, ${row.blocked} bloqueadas`;
    const shown = active ? byCode.get(active) : undefined;

    return (
        <figure>
            <div className="flex flex-wrap items-center gap-x-4 gap-y-1 text-xs text-gray-500 dark:text-gray-400">
                <span className="flex items-center gap-1.5">
                    <span className="h-3 w-3 rounded-full bg-[#eb6834] dark:bg-[#d95926]" /> Intentos rechazados (el tamaño indica cuántos)
                </span>
                <span className="flex items-center gap-1.5">
                    <span className="h-3 w-3 rounded-full border-2 border-gray-900 dark:border-white" /> Con IP bloqueadas
                </span>
                <span className="ml-auto" aria-live="polite">
                    {shown ? describe(shown) : 'Pase sobre un punto para ver el detalle'}
                </span>
            </div>
            <svg viewBox="0 0 360 145" className="mt-2 w-full" role="img" aria-label="Mapa de incidencias y bloqueos por país">
                {world.map((shape, index) => (
                    <path key={index} d={shape.path} className="fill-gray-200 stroke-white dark:fill-gray-700 dark:stroke-gray-800" strokeWidth={0.25} />
                ))}
                {marks.map((row) => {
                    const radius = row.rejected > 0 ? 1.8 + 4.2 * Math.sqrt(row.rejected / largest) : 1.8;

                    return (
                        <g
                            key={row.country}
                            tabIndex={0}
                            aria-label={describe(row)}
                            onMouseEnter={() => setActive(row.country)}
                            onMouseLeave={() => setActive(null)}
                            onFocus={() => setActive(row.country)}
                            className="cursor-pointer outline-none"
                        >
                            <title>{describe(row)}</title>
                            <circle cx={row.x} cy={row.y} r={Math.max(radius + 2, 5)} fill="transparent" />
                            <circle cx={row.x} cy={row.y} r={radius} className="fill-[#eb6834] dark:fill-[#d95926]" fillOpacity={0.85} />
                            {row.blocked > 0 && <circle cx={row.x} cy={row.y} r={radius + 1} fill="none" strokeWidth={0.8} className="stroke-gray-900 dark:stroke-white" />}
                        </g>
                    );
                })}
            </svg>
        </figure>
    );
}
