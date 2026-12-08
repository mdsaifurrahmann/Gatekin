import { Check, Minus, X } from 'lucide-react';

export function HardeningMark({ value }: { value: boolean | null }) {
    if (value === null) {
        return (
            <Minus
                className="size-4 text-muted-foreground"
                aria-label="Unknown"
            />
        );
    }

    return value ? (
        <Check className="size-4 text-allow" aria-label="Pass" />
    ) : (
        <X className="size-4 text-deny" aria-label="Fail" />
    );
}
