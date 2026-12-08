import { Pill } from '@/components/gk/pill';
import type { Tone } from '@/components/gk/pill';
import { modeLabel } from '@/lib/format';
import type { ComputerStatus, Mode, RequestStatus } from '@/types';

const statusTone: Record<ComputerStatus, Tone> = {
    online: 'allow',
    offline: 'neutral',
    tamper: 'deny',
};
const statusLabel: Record<ComputerStatus, string> = {
    online: 'Online',
    offline: 'Offline',
    tamper: 'Tamper alert',
};

export function StatusBadge({ status }: { status: ComputerStatus }) {
    return (
        <Pill tone={statusTone[status]} dot>
            {statusLabel[status]}
        </Pill>
    );
}

const modeTone: Record<Mode, Tone> = {
    secure: 'brand',
    learning: 'info',
    monitor: 'pending',
    installation: 'pending',
};

export function ModeBadge({ mode }: { mode: Mode }) {
    return <Pill tone={modeTone[mode]}>{modeLabel[mode]}</Pill>;
}

const requestTone: Record<RequestStatus, Tone> = {
    pending: 'pending',
    approved: 'allow',
    rejected: 'deny',
};

export function RequestBadge({ status }: { status: RequestStatus }) {
    return (
        <Pill tone={requestTone[status]} className="capitalize">
            {status}
        </Pill>
    );
}

export function ActionBadge({ action }: { action: string | null }) {
    if (!action) {
        return <span className="text-muted-foreground">-</span>;
    }

    const tone: Tone =
        action === 'blocked' ? 'deny' : action === 'allowed' ? 'allow' : 'info';

    return (
        <Pill tone={tone} className="capitalize">
            {action}
        </Pill>
    );
}

export function OsMark({ os }: { os: 'macos' | 'windows' }) {
    return (
        <span className="inline-flex h-5 items-center rounded border px-1.5 font-mono text-[10px] tracking-wide text-muted-foreground uppercase">
            {os === 'macos' ? 'mac' : 'win'}
        </span>
    );
}
