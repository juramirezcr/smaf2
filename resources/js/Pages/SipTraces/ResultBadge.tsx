import { resultLabel } from './results';
import { statusClass } from './types';

export default function ResultBadge({ status }: { status: number | null }) {
    return (
        <span className={`whitespace-nowrap font-semibold ${statusClass(status)}`}>
            {resultLabel(status)}
            {status !== null && <span className="ml-1 font-mono text-xs font-normal">{status}</span>}
        </span>
    );
}
