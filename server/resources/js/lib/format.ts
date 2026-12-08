const relative = new Intl.RelativeTimeFormat('en', { numeric: 'auto' });

export function timeAgo(iso: string | null | undefined): string {
    if (!iso) {
        return 'Never';
    }

    const seconds = Math.round((new Date(iso).getTime() - Date.now()) / 1000);
    const abs = Math.abs(seconds);

    if (abs < 45) {
        return seconds <= 0 ? 'Just now' : 'In a moment';
    }

    const units: [Intl.RelativeTimeFormatUnit, number][] = [
        ['minute', 60],
        ['hour', 3600],
        ['day', 86400],
        ['week', 604800],
        ['month', 2592000],
        ['year', 31536000],
    ];

    let unit: Intl.RelativeTimeFormatUnit = 'minute';
    let size = 60;

    for (const [u, s] of units) {
        if (abs >= s) {
            unit = u;
            size = s;
        }
    }

    return relative.format(Math.round(seconds / size), unit);
}

export function dateTime(iso: string | null | undefined): string {
    if (!iso) {
        return '';
    }

    return new Date(iso).toLocaleString('en', {
        dateStyle: 'medium',
        timeStyle: 'short',
    });
}

export function shortHash(hash: string | null | undefined): string {
    return hash ? `${hash.slice(0, 8)}…${hash.slice(-6)}` : '';
}

export function fileName(path: string | null | undefined): string {
    return path ? (path.split(/[\\/]/).pop() ?? path) : '';
}

export const osLabel = { macos: 'macOS', windows: 'Windows' } as const;

export const modeLabel = {
    learning: 'Learning',
    monitor: 'Monitor only',
    secure: 'Secure',
    installation: 'Installation',
} as const;

export const durationLabel = {
    '1h': '1 hour',
    '1d': '1 day',
    '7d': '7 days',
    always: 'Always',
} as const;

export const scopeLabel = {
    computer: 'This computer',
    group: 'Its group',
    global: 'Everyone',
} as const;
