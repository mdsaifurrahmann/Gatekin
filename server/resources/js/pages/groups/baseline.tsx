import { Head, router, usePage } from '@inertiajs/react';
import { ShieldCheck } from 'lucide-react';
import { useMemo, useState } from 'react';
import BaselineController from '@/actions/App/Http/Controllers/BaselineController';
import { ModeBadge } from '@/components/gk/badges';
import { EmptyState, PageHeader, Section } from '@/components/gk/page-header';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { shortHash, timeAgo } from '@/lib/format';
import { index as groupsIndex } from '@/routes/groups';
import type { Auth } from '@/types';

type Item = {
    key: string;
    matcher: 'publisher' | 'sha256';
    value: string;
    name: string;
    apps: string[];
    more_apps: number;
    path: string | null;
    computers: number;
    launches: number;
    last_seen_at: string | null;
};

type Props = {
    group: {
        id: number;
        name: string;
        mode: 'learning' | 'monitor' | 'secure';
        learning_until: string | null;
        computers_count: number;
    };
    items: Item[];
};

export default function Baseline({ group, items }: Props) {
    const { auth } = usePage<{ auth: Auth }>().props;
    const [selected, setSelected] = useState<Set<string>>(
        () =>
            new Set(
                items
                    .filter((i) => i.matcher === 'publisher')
                    .map((i) => i.key),
            ),
    );
    const [processing, setProcessing] = useState(false);
    const chosen = useMemo(
        () => items.filter((i) => selected.has(i.key)),
        [items, selected],
    );

    const toggle = (key: string) =>
        setSelected((s) => {
            const next = new Set(s);

            if (next.has(key)) {
                next.delete(key);
            } else {
                next.add(key);
            }

            return next;
        });

    const submit = (secure: boolean) =>
        router.post(
            BaselineController.store(group.id).url,
            {
                secure,
                items: chosen.map(({ matcher, value, name }) => ({
                    matcher,
                    value,
                    name,
                })),
            },
            {
                preserveScroll: true,
                onStart: () => setProcessing(true),
                onFinish: () => setProcessing(false),
            },
        );

    const allChecked = items.length > 0 && selected.size === items.length;

    return (
        <>
            <Head title={`${group.name} baseline`} />
            <PageHeader
                title={`${group.name} baseline`}
                description={
                    <>
                        Everything computers in this group ran while learning.
                        Untick anything that should stay blocked, like games or
                        cracked tools, then allow the rest.
                        {group.mode === 'learning' &&
                            group.learning_until &&
                            ` Learning ends ${timeAgo(group.learning_until).toLowerCase()}.`}
                    </>
                }
                actions={<ModeBadge mode={group.mode} />}
            />
            <div className="space-y-4 p-6">
                <Section
                    title={`${items.length} apps not yet allowed`}
                    description={`Seen on ${group.computers_count} computer${group.computers_count === 1 ? '' : 's'}. Signed apps are allowed by developer so updates keep working. Unsigned files start unticked.`}
                    actions={
                        items.length > 0 && (
                            <label className="flex shrink-0 items-center gap-2 text-xs whitespace-nowrap text-muted-foreground">
                                <Checkbox
                                    checked={allChecked}
                                    onCheckedChange={(v) =>
                                        setSelected(
                                            v
                                                ? new Set(
                                                      items.map((i) => i.key),
                                                  )
                                                : new Set(),
                                        )
                                    }
                                />
                                Select all
                            </label>
                        )
                    }
                >
                    {items.length === 0 ? (
                        <EmptyState
                            title="Nothing to review"
                            description="Every app seen in this group is already allowed. Leave the group learning a little longer, or switch it to secure."
                        />
                    ) : (
                        <ul className="divide-y">
                            {items.map((item) => (
                                <li key={item.key}>
                                    <label className="flex cursor-pointer items-start gap-3 px-4 py-3 hover:bg-muted/40">
                                        <Checkbox
                                            className="mt-0.5"
                                            checked={selected.has(item.key)}
                                            onCheckedChange={() =>
                                                toggle(item.key)
                                            }
                                        />
                                        <div className="min-w-0 flex-1 space-y-0.5">
                                            <p className="truncate text-sm font-medium">
                                                {item.matcher === 'publisher'
                                                    ? `${item.apps.join(', ')}${item.more_apps ? ` and ${item.more_apps} more` : ''}`
                                                    : item.apps[0]}
                                            </p>
                                            <p className="truncate text-xs text-muted-foreground">
                                                {item.matcher === 'publisher'
                                                    ? `Signed by ${item.value} · allows all their apps`
                                                    : `Unsigned · ${shortHash(item.value)} · ${item.path ?? ''}`}
                                            </p>
                                        </div>
                                        <div className="tabular shrink-0 text-right text-xs text-muted-foreground">
                                            <p>
                                                {item.computers} computer
                                                {item.computers === 1
                                                    ? ''
                                                    : 's'}
                                            </p>
                                            <p>{timeAgo(item.last_seen_at)}</p>
                                        </div>
                                    </label>
                                </li>
                            ))}
                        </ul>
                    )}
                </Section>

                {auth.can.manage && (
                    <div className="flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
                        <Button
                            variant="outline"
                            disabled={processing || chosen.length === 0}
                            onClick={() => submit(false)}
                        >
                            Allow {chosen.length} selected
                        </Button>
                        {group.mode !== 'secure' && (
                            <Button
                                disabled={processing}
                                onClick={() => submit(true)}
                            >
                                <ShieldCheck />
                                {chosen.length > 0
                                    ? `Allow ${chosen.length} and switch to secure`
                                    : 'Switch to secure'}
                            </Button>
                        )}
                    </div>
                )}
            </div>
        </>
    );
}

Baseline.layout = (props: Props) => ({
    breadcrumbs: [
        { title: 'Groups', href: groupsIndex() },
        {
            title: `${props.group.name} baseline`,
            href: BaselineController.show(props.group.id),
        },
    ],
});
