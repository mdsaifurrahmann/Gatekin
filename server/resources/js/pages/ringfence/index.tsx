import { Form, Head, Link, router, usePage } from '@inertiajs/react';
import { Trash2 } from 'lucide-react';
import RingfenceController from '@/actions/App/Http/Controllers/RingfenceController';
import InputError from '@/components/input-error';
import { NativeSelect } from '@/components/gk/native-select';
import { EmptyState, PageHeader, Section } from '@/components/gk/page-header';
import { Pill } from '@/components/gk/pill';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Checkbox } from '@/components/ui/checkbox';
import { timeAgo } from '@/lib/format';
import { show as computerShow } from '@/routes/computers';
import {
    destroy as destroyRule,
    index as ringfenceIndex,
    store as storeRule,
    update as updateRule,
} from '@/routes/ringfence';
import { destroy as destroyNetwork } from '@/routes/ringfence/network';
import type { Auth } from '@/types';

type Rule = {
    id: number;
    name: string;
    group: string | null;
    parents: string[];
    children: string[];
    enabled: boolean;
};

type NetworkBlock = {
    id: number;
    name: string;
    program: string;
    group: string | null;
};

type Preset = { slug: string; name: string; description: string };

type RingfenceEvent = {
    id: number;
    action: 'blocked' | 'allowed' | null;
    occurred_at: string;
    username: string | null;
    computer: { id: number; hostname: string };
    child: string | null;
    parent: string | null;
    rule: string | null;
};

const fileName = (path: string | null) =>
    path?.split(/[\\/]/).pop() ?? 'Unknown';

const summary = (patterns: string[]) =>
    patterns.length <= 4
        ? patterns.join(', ')
        : `${patterns.slice(0, 4).join(', ')} and ${patterns.length - 4} more`;

export default function RingfenceIndex({
    rules,
    presets,
    networkBlocks,
    groups,
    events,
}: {
    rules: Rule[];
    networkBlocks: NetworkBlock[];
    presets: Preset[];
    groups: { id: number; name: string }[];
    events: RingfenceEvent[];
}) {
    const { auth } = usePage<{ auth: Auth }>().props;
    const manage = auth.can.manage;
    const used = new Set(rules.map((r) => r.name));
    const available = presets.filter((p) => !used.has(p.name));

    return (
        <>
            <Head title="Ringfencing" />
            <PageHeader
                title="Ringfencing"
                description="Approved apps can still be abused. A ringfence stops a trusted app, such as Word, from launching certain programs, such as PowerShell. In secure mode the child is stopped at once; in other modes it is only reported."
            />
            <div className="space-y-6 p-6">
                <Section
                    title="Rules"
                    description="Patterns match the file name (winword.exe, Microsoft Word) or, when they contain a slash, the full path. * matches anything. Case is ignored."
                >
                    {rules.length === 0 ? (
                        <EmptyState
                            title="No ringfences yet"
                            description="Start with a preset below."
                        />
                    ) : (
                        <ul className="divide-y">
                            {rules.map((r) => (
                                <li
                                    key={r.id}
                                    className="flex items-start gap-4 px-4 py-3"
                                >
                                    <div className="min-w-0 flex-1 space-y-1">
                                        <p className="text-sm font-medium">
                                            {r.name}
                                            <span className="ml-2 text-xs font-normal text-muted-foreground">
                                                {r.group ?? 'All groups'}
                                            </span>
                                        </p>
                                        <p className="text-xs text-muted-foreground">
                                            <span className="text-foreground">
                                                Parents:
                                            </span>{' '}
                                            <span className="font-mono">
                                                {summary(r.parents)}
                                            </span>
                                        </p>
                                        <p className="text-xs text-muted-foreground">
                                            <span className="text-foreground">
                                                Cannot start:
                                            </span>{' '}
                                            <span className="font-mono">
                                                {summary(r.children)}
                                            </span>
                                        </p>
                                    </div>
                                    <Checkbox
                                        className="mt-0.5"
                                        checked={r.enabled}
                                        disabled={!manage}
                                        aria-label={`Turn ${r.name} ${r.enabled ? 'off' : 'on'}`}
                                        onCheckedChange={(enabled: boolean) =>
                                            router.put(
                                                updateRule(r.id).url,
                                                { enabled },
                                                { preserveScroll: true },
                                            )
                                        }
                                    />
                                    {manage && (
                                        <Button
                                            size="icon"
                                            variant="ghost"
                                            className="-mt-1 size-7"
                                            aria-label={`Remove ${r.name}`}
                                            onClick={() =>
                                                router.delete(
                                                    destroyRule(r.id).url,
                                                    { preserveScroll: true },
                                                )
                                            }
                                        >
                                            <Trash2 className="size-4" />
                                        </Button>
                                    )}
                                </li>
                            ))}
                        </ul>
                    )}
                </Section>

                {manage && available.length > 0 && (
                    <Section
                        title="Presets"
                        description="Recommended ringfences you can add with one click."
                    >
                        <ul className="divide-y">
                            {available.map((p) => (
                                <li
                                    key={p.slug}
                                    className="flex items-center gap-4 px-4 py-3"
                                >
                                    <div className="min-w-0 flex-1">
                                        <p className="text-sm font-medium">
                                            {p.name}
                                        </p>
                                        <p className="text-xs text-muted-foreground">
                                            {p.description}
                                        </p>
                                    </div>
                                    <Button
                                        size="sm"
                                        variant="outline"
                                        onClick={() =>
                                            router.post(
                                                storeRule().url,
                                                { preset: p.slug },
                                                { preserveScroll: true },
                                            )
                                        }
                                    >
                                        Add
                                    </Button>
                                </li>
                            ))}
                        </ul>
                    </Section>
                )}

                {manage && (
                    <Section
                        title="Custom ringfence"
                        description="One pattern per line or separated by commas."
                    >
                        <Form
                            {...RingfenceController.store.form()}
                            options={{ preserveScroll: true }}
                            resetOnSuccess
                            className="grid gap-4 p-4 sm:grid-cols-2"
                        >
                            {({ processing, errors }) => (
                                <>
                                    <div className="grid gap-2">
                                        <Label htmlFor="rf-name">Name</Label>
                                        <Input
                                            id="rf-name"
                                            name="name"
                                            placeholder="Slack cannot start Terminal"
                                        />
                                        <InputError message={errors.name} />
                                    </div>
                                    <div className="grid gap-2">
                                        <Label htmlFor="rf-group">
                                            Applies to
                                        </Label>
                                        <NativeSelect
                                            id="rf-group"
                                            name="group_id"
                                            defaultValue=""
                                        >
                                            <option value="">All groups</option>
                                            {groups.map((g) => (
                                                <option key={g.id} value={g.id}>
                                                    {g.name}
                                                </option>
                                            ))}
                                        </NativeSelect>
                                        <InputError message={errors.group_id} />
                                    </div>
                                    <div className="grid gap-2">
                                        <Label htmlFor="rf-parents">
                                            Parent apps
                                        </Label>
                                        <textarea
                                            id="rf-parents"
                                            name="parents"
                                            rows={4}
                                            placeholder={'slack.exe\nSlack'}
                                            className="rounded-md border border-input bg-transparent px-3 py-2 font-mono text-sm shadow-xs outline-none placeholder:text-muted-foreground focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50"
                                        />
                                        <InputError message={errors.parents} />
                                    </div>
                                    <div className="grid gap-2">
                                        <Label htmlFor="rf-children">
                                            Cannot start
                                        </Label>
                                        <textarea
                                            id="rf-children"
                                            name="children"
                                            rows={4}
                                            placeholder={'cmd.exe\nTerminal'}
                                            className="rounded-md border border-input bg-transparent px-3 py-2 font-mono text-sm shadow-xs outline-none placeholder:text-muted-foreground focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50"
                                        />
                                        <InputError message={errors.children} />
                                    </div>
                                    <div className="sm:col-span-2">
                                        <Button disabled={processing}>
                                            Add ringfence
                                        </Button>
                                    </div>
                                </>
                            )}
                        </Form>
                    </Section>
                )}

                <Section
                    title="Internet access"
                    description="Cut programs off from the network with Windows Firewall rules the agent keeps in place. Removed rules are put back and reported as tamper. Windows only: macOS needs a network extension for this."
                >
                    {networkBlocks.length === 0 ? (
                        <EmptyState title="No programs blocked" />
                    ) : (
                        <ul className="divide-y">
                            {networkBlocks.map((b) => (
                                <li
                                    key={b.id}
                                    className="flex items-center gap-3 px-4 py-2.5"
                                >
                                    <div className="min-w-0 flex-1">
                                        <p className="truncate text-sm font-medium">
                                            {b.name}
                                        </p>
                                        <p className="truncate font-mono text-xs text-muted-foreground">
                                            {b.program}
                                        </p>
                                    </div>
                                    <span className="text-xs text-muted-foreground">
                                        {b.group ?? 'All groups'}
                                    </span>
                                    {manage && (
                                        <Button
                                            size="icon"
                                            variant="ghost"
                                            className="size-7"
                                            aria-label={`Allow ${b.name} on the network`}
                                            onClick={() =>
                                                router.delete(
                                                    destroyNetwork(b.id).url,
                                                    { preserveScroll: true },
                                                )
                                            }
                                        >
                                            <Trash2 className="size-4" />
                                        </Button>
                                    )}
                                </li>
                            ))}
                        </ul>
                    )}
                    {manage && (
                        <Form
                            {...RingfenceController.blockNetwork.form()}
                            options={{ preserveScroll: true }}
                            resetOnSuccess
                            className="grid gap-3 border-t p-4 sm:grid-cols-[1fr_2fr_auto_auto] sm:items-start"
                        >
                            {({ processing, errors }) => (
                                <>
                                    <div className="grid gap-1">
                                        <Input
                                            name="name"
                                            placeholder="Name, such as Steam"
                                            aria-label="Name"
                                        />
                                        <InputError message={errors.name} />
                                    </div>
                                    <div className="grid gap-1">
                                        <Input
                                            name="program"
                                            className="font-mono"
                                            placeholder="C:\Program Files (x86)\Steam\steam.exe"
                                            aria-label="Program path"
                                        />
                                        <InputError message={errors.program} />
                                    </div>
                                    <NativeSelect
                                        name="group_id"
                                        defaultValue=""
                                        aria-label="Applies to"
                                    >
                                        <option value="">All groups</option>
                                        {groups.map((g) => (
                                            <option key={g.id} value={g.id}>
                                                {g.name}
                                            </option>
                                        ))}
                                    </NativeSelect>
                                    <Button
                                        variant="outline"
                                        disabled={processing}
                                    >
                                        Block
                                    </Button>
                                </>
                            )}
                        </Form>
                    )}
                </Section>

                <Section
                    title="Recent activity"
                    description="Children a ringfence stopped, or would have stopped outside secure mode."
                >
                    {events.length === 0 ? (
                        <EmptyState title="Nothing stopped yet" />
                    ) : (
                        <ul className="divide-y">
                            {events.map((e) => (
                                <li
                                    key={e.id}
                                    className="flex items-center gap-4 px-4 py-3"
                                >
                                    <div className="min-w-0 flex-1">
                                        <p className="truncate text-sm font-medium">
                                            {fileName(e.parent)}
                                            <span className="text-muted-foreground">
                                                {' → '}
                                            </span>
                                            {fileName(e.child)}
                                        </p>
                                        <p className="truncate text-xs text-muted-foreground">
                                            <Link
                                                href={computerShow(
                                                    e.computer.id,
                                                )}
                                                className="hover:underline"
                                            >
                                                {e.computer.hostname}
                                            </Link>
                                            {e.username && ` · ${e.username}`}
                                            {e.rule && ` · ${e.rule}`}
                                            {' · '}
                                            {timeAgo(e.occurred_at)}
                                        </p>
                                    </div>
                                    {e.action === 'blocked' ? (
                                        <Pill tone="deny">Stopped</Pill>
                                    ) : (
                                        <Pill tone="pending">Would stop</Pill>
                                    )}
                                </li>
                            ))}
                        </ul>
                    )}
                </Section>
            </div>
        </>
    );
}

RingfenceIndex.layout = {
    breadcrumbs: [{ title: 'Ringfencing', href: ringfenceIndex() }],
};
