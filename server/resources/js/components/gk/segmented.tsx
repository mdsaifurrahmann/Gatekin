import { cn } from '@/lib/utils';

export function Segmented<T extends string>({
    value,
    onChange,
    options,
    name,
    size = 'md',
}: {
    value: T;
    onChange: (value: T) => void;
    options: { value: T; label: string }[];
    name: string;
    size?: 'sm' | 'md';
}) {
    return (
        <div
            role="radiogroup"
            aria-label={name}
            className="inline-flex rounded-md border bg-muted/60 p-0.5"
        >
            {options.map((option) => (
                <button
                    key={option.value}
                    type="button"
                    role="radio"
                    aria-checked={value === option.value}
                    onClick={() => onChange(option.value)}
                    className={cn(
                        'rounded-[5px] font-medium whitespace-nowrap text-muted-foreground transition-colors hover:text-foreground focus-visible:ring-2 focus-visible:ring-ring/50 focus-visible:outline-none',
                        size === 'sm'
                            ? 'h-6 px-2 text-xs'
                            : 'h-7 px-2.5 text-xs',
                        value === option.value &&
                            'bg-background text-foreground shadow-[0_1px_2px_rgba(0,0,0,0.06)] ring-1 ring-border',
                    )}
                >
                    {option.label}
                </button>
            ))}
        </div>
    );
}
