import type { ReactNode } from 'react';
import { cn } from '@/lib/utils';

const tones = {
    allow: 'bg-allow-soft text-allow',
    deny: 'bg-deny-soft text-deny',
    pending: 'bg-pending-soft text-pending',
    info: 'bg-info-soft text-info',
    brand: 'bg-brand-soft text-brand',
    neutral: 'bg-muted text-muted-foreground',
} as const;

export type Tone = keyof typeof tones;

export function Pill({
    tone = 'neutral',
    dot = false,
    className,
    children,
}: {
    tone?: Tone;
    dot?: boolean;
    className?: string;
    children: ReactNode;
}) {
    return (
        <span
            className={cn(
                'inline-flex h-5 shrink-0 items-center gap-1.5 rounded-full px-2 text-[11px] font-medium whitespace-nowrap',
                tones[tone],
                className,
            )}
        >
            {dot && (
                <span
                    className="size-1.5 rounded-full bg-current"
                    aria-hidden
                />
            )}
            {children}
        </span>
    );
}
