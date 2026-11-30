export interface SipCall {
    id: number;
    callId: string;
    confId: string | null;
    account: string | null;
    customer: string | null;
    from: string | null;
    to: string | null;
    startedAt: string | null;
    endedAt: string | null;
    status: number | null;
    messages: number;
}

export interface SipMessage {
    id: number;
    time: string | null;
    source: string;
    destination: string;
    method: string;
    status: number | null;
    summary: string;
    callId: string;
    raw: string;
}

export interface SipLogFile {
    id: number;
    name: string;
    source: string;
    status: string;
    progress: number;
    messages: number;
    calls: number;
    sizeBytes: number;
    durationMs: number | null;
    receivedAt: string;
    processedAt: string | null;
    failureReason: string | null;
}

export interface SyncStatus {
    queued: number;
    current: SipLogFile | null;
    last: SipLogFile | null;
    secondsSinceReceived: number | null;
}

export function statusClass(status: number | null): string {
    if (status === null) {
        return 'text-gray-500 dark:text-gray-400';
    }

    if (status < 300) {
        return 'text-emerald-600 dark:text-emerald-400';
    }

    return status < 400 ? 'text-amber-600 dark:text-amber-400' : 'text-red-600 dark:text-red-400';
}
