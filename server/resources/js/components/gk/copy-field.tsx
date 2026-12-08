import { Check, Copy } from 'lucide-react';
import { useClipboard } from '@/hooks/use-clipboard';

export function CopyField({ value, label }: { value: string; label: string }) {
    const [copiedText, copy] = useClipboard();
    const copied = copiedText === value;

    return (
        <div className="group relative rounded-md border bg-muted/40">
            <pre className="overflow-x-auto px-3 py-2.5 pr-11 font-mono text-[12px] leading-relaxed break-all whitespace-pre-wrap">
                {value}
            </pre>
            <button
                type="button"
                onClick={() => void copy(value)}
                aria-label={`Copy ${label}`}
                className="absolute top-2 right-2 inline-flex size-7 items-center justify-center rounded-md border bg-background text-muted-foreground transition-colors hover:text-foreground"
            >
                {copied ? (
                    <Check className="size-3.5 text-allow" />
                ) : (
                    <Copy className="size-3.5" />
                )}
            </button>
        </div>
    );
}
