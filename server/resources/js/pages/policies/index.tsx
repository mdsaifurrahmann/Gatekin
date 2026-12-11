import { Form, Head, router, usePage } from '@inertiajs/react';
import { Plus, Trash2 } from 'lucide-react';
import { useState } from 'react';
import PolicyController from '@/actions/App/Http/Controllers/PolicyController';
import { NativeSelect } from '@/components/gk/native-select';
import { EmptyState, PageHeader, Section } from '@/components/gk/page-header';
import { Pill } from '@/components/gk/pill';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogClose,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogTitle,
    DialogTrigger,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { dateTime, shortHash } from '@/lib/format';
import { cn } from '@/lib/utils';
import {
    destroy,
    index as policiesIndex,
    wdac as wdacUpdate,
} from '@/routes/policies';
import { update as updatePreset } from '@/routes/presets';
import type { Auth, Scope } from '@/types';

type Policy = {
    id: number;
    name: string;
    scope: Scope;
    target: string | null;
    matcher: 'sha256' | 'publisher' | 'path';
    value: string;
    signer: string | null;
    effect: 'allow' | 'deny' | 'elevate';
    priority: number;
    expires_at: string | null;
    expired: boolean;
    notes: string | null;
    created_by: string | null;
};

type Preset = {
    key: string;
    name: string;
    description: string;
    rules: number;
    enabled: boolean;
};

type Props = {
    policies: Policy[];
    presets: Preset[];
    groups: { id: number; name: string; wdac_mode: string }[];
    wdacModes: { value: string; label: string }[];
    computers: { id: number; hostname: string }[];
};

const scopeTitle: Record<Scope, string> = {
    computer: 'Computer rules',
    group: 'Group rules',
    global: 'Global rules',
};
const scopeHelp: Record<Scope, string> = {
    computer:
        'Checked first. Usually created by approving a request for one computer.',
    group: 'Apply to every computer in a group.',
    global: 'Apply everywhere. Checked last.',
};

const matcherHelp = {
    sha256: 'Exact file. Safest, but a new version needs a new rule.',
    publisher:
        'Everything signed by a developer: Team ID on macOS, certificate subject on Windows.',
    path: 'Files at a path. Combine with a publisher so copies elsewhere do not match.',
};

function CreateRule({
    groups,
    computers,
}: Pick<Props, 'groups' | 'computers'>) {
    const [open, setOpen] = useState(false);
    const [scope, setScope] = useState<Scope>('global');
    const [matcher, setMatcher] = useState<keyof typeof matcherHelp>('sha256');

    return (
        <Dialog open={open} onOpenChange={setOpen}>
            <DialogTrigger asChild>
                <Button size="sm">
                    <Plus /> New rule
                </Button>
            </DialogTrigger>
            <DialogContent className="sm:max-w-lg">
                <DialogTitle>New rule</DialogTitle>
                <DialogDescription>
                    The first matching rule decides. Computer rules beat group
                    rules, group rules beat global ones.
                </DialogDescription>
                <Form
                    {...PolicyController.store.form()}
                    options={{ preserveScroll: true }}
                    onSuccess={() => setOpen(false)}
                    className="space-y-4"
                    resetOnSuccess
                >
                    {({ processing, errors }) => (
                        <>
                            <div className="grid gap-2">
                                <Label htmlFor="name">Name</Label>
                                <Input
                                    id="name"
                                    name="name"
                                    required
                                    placeholder="Google Chrome"
                                />
                                <InputError message={errors.name} />
                            </div>
                            <div className="grid grid-cols-2 gap-3">
                                <div className="grid gap-2">
                                    <Label htmlFor="effect">Effect</Label>
                                    <NativeSelect
                                        id="effect"
                                        name="effect"
                                        defaultValue="allow"
                                    >
                                        <option value="allow">Allow</option>
                                        <option value="deny">Deny</option>
                                        <option value="elevate">
                                            Allow as admin
                                        </option>
                                    </NativeSelect>
                                </div>
                                <div className="grid gap-2">
                                    <Label htmlFor="scope">Applies to</Label>
                                    <NativeSelect
                                        id="scope"
                                        name="scope"
                                        value={scope}
                                        onChange={(e) =>
                                            setScope(e.target.value as Scope)
                                        }
                                    >
                                        <option value="global">Everyone</option>
                                        <option value="group">A group</option>
                                        <option value="computer">
                                            A computer
                                        </option>
                                    </NativeSelect>
                                </div>
                            </div>
                            {scope === 'group' && (
                                <div className="grid gap-2">
                                    <Label htmlFor="group_id">Group</Label>
                                    <NativeSelect
                                        id="group_id"
                                        name="group_id"
                                        required
                                    >
                                        {groups.map((g) => (
                                            <option key={g.id} value={g.id}>
                                                {g.name}
                                            </option>
                                        ))}
                                    </NativeSelect>
                                    <InputError message={errors.group_id} />
                                </div>
                            )}
                            {scope === 'computer' && (
                                <div className="grid gap-2">
                                    <Label htmlFor="computer_id">
                                        Computer
                                    </Label>
                                    <NativeSelect
                                        id="computer_id"
                                        name="computer_id"
                                        required
                                    >
                                        {computers.map((c) => (
                                            <option key={c.id} value={c.id}>
                                                {c.hostname}
                                            </option>
                                        ))}
                                    </NativeSelect>
                                    <InputError message={errors.computer_id} />
                                </div>
                            )}
                            <div className="grid gap-2">
                                <Label htmlFor="matcher">Match by</Label>
                                <NativeSelect
                                    id="matcher"
                                    name="matcher"
                                    value={matcher}
                                    onChange={(e) =>
                                        setMatcher(
                                            e.target
                                                .value as keyof typeof matcherHelp,
                                        )
                                    }
                                >
                                    <option value="sha256">
                                        File hash (SHA-256)
                                    </option>
                                    <option value="publisher">Publisher</option>
                                    <option value="path">Path</option>
                                </NativeSelect>
                                <p className="text-xs text-muted-foreground">
                                    {matcherHelp[matcher]}
                                </p>
                            </div>
                            <div className="grid gap-2">
                                <Label htmlFor="value">
                                    {matcher === 'sha256'
                                        ? 'SHA-256'
                                        : matcher === 'publisher'
                                          ? 'Publisher'
                                          : 'Path pattern'}
                                </Label>
                                <Input
                                    id="value"
                                    name="value"
                                    required
                                    className="font-mono text-xs"
                                    placeholder={
                                        matcher === 'sha256'
                                            ? '64 hex characters'
                                            : matcher === 'publisher'
                                              ? 'EQHXZ8M8AV or Google LLC'
                                              : '/Applications/Slack.app/**'
                                    }
                                />
                                <InputError message={errors.value} />
                            </div>
                            {matcher === 'path' && (
                                <div className="grid gap-2">
                                    <Label htmlFor="signer">
                                        Required publisher (recommended)
                                    </Label>
                                    <Input
                                        id="signer"
                                        name="signer"
                                        className="font-mono text-xs"
                                        placeholder="BQR82RBBHL"
                                    />
                                </div>
                            )}
                            <div className="grid grid-cols-2 gap-3">
                                <div className="grid gap-2">
                                    <Label htmlFor="priority">Priority</Label>
                                    <Input
                                        id="priority"
                                        name="priority"
                                        type="number"
                                        min={1}
                                        max={1000}
                                        defaultValue={100}
                                    />
                                    <InputError message={errors.priority} />
                                </div>
                                <div className="grid gap-2">
                                    <Label htmlFor="expires_at">
                                        Expires (required for admin, at most 30
                                        days)
                                    </Label>
                                    <Input
                                        id="expires_at"
                                        name="expires_at"
                                        type="datetime-local"
                                    />
                                    <InputError message={errors.expires_at} />
                                </div>
                            </div>
                            <DialogFooter>
                                <DialogClose asChild>
                                    <Button variant="outline" type="button">
                                        Cancel
                                    </Button>
                                </DialogClose>
                                <Button type="submit" disabled={processing}>
                                    Create rule
                                </Button>
                            </DialogFooter>
                        </>
                    )}
                </Form>
            </DialogContent>
        </Dialog>
    );
}

function Presets({
    presets,
    canManage,
}: {
    presets: Preset[];
    canManage: boolean;
}) {
    return (
        <Section
            title="Risky software presets"
            description="Block whole categories everywhere and alert the team when someone tries one. An approved request still wins for that computer or group."
        >
            <ul className="divide-y">
                {presets.map((p) => (
                    <li
                        key={p.key}
                        className="flex items-center gap-4 px-4 py-3"
                    >
                        <div className="min-w-0 flex-1">
                            <p className="text-sm font-medium">{p.name}</p>
                            <p className="text-xs text-muted-foreground">
                                {p.description} {p.rules} rules.
                            </p>
                        </div>
                        {p.enabled && <Pill tone="deny">Blocking</Pill>}
                        {canManage && (
                            <Button
                                size="sm"
                                variant={p.enabled ? 'outline' : 'default'}
                                className="w-20"
                                onClick={() =>
                                    router.put(
                                        updatePreset(p.key).url,
                                        { enabled: !p.enabled },
                                        { preserveScroll: true },
                                    )
                                }
                            >
                                {p.enabled ? 'Turn off' : 'Turn on'}
                            </Button>
                        )}
                    </li>
                ))}
            </ul>
        </Section>
    );
}

export default function Policies({
    policies,
    presets,
    groups,
    wdacModes,
    computers,
}: Props) {
    const { auth } = usePage<{ auth: Auth }>().props;
    const scopes: Scope[] = ['computer', 'group', 'global'];

    return (
        <>
            <Head title="Policies" />
            <PageHeader
                title="Policies"
                description="Everything not allowed here is blocked in secure mode. Most rules come from approved requests, so you rarely need to write one by hand."
                actions={
                    auth.can.manage && (
                        <CreateRule groups={groups} computers={computers} />
                    )
                }
            />
            <div className="space-y-6 p-6">
                <Presets presets={presets} canManage={auth.can.manage} />
                <Section
                    title="Windows App Control"
                    description="Adds Windows' own App Control (WDAC) under the agent on Windows 11. Windows and Microsoft-signed code plus the files your rules approved are allowed. Start with Audit and check for wdac events before you enforce."
                >
                    <ul className="divide-y">
                        {groups.map((g) => (
                            <li
                                key={g.id}
                                className="flex items-center gap-4 px-4 py-3"
                            >
                                <p className="min-w-0 flex-1 text-sm font-medium">
                                    {g.name}
                                </p>
                                <NativeSelect
                                    aria-label={`Windows App Control for ${g.name}`}
                                    className="w-36"
                                    value={g.wdac_mode}
                                    disabled={!auth.can.manage}
                                    onChange={(e) =>
                                        router.put(
                                            wdacUpdate(g.id).url,
                                            { wdac_mode: e.target.value },
                                            { preserveScroll: true },
                                        )
                                    }
                                >
                                    {wdacModes.map((m) => (
                                        <option key={m.value} value={m.value}>
                                            {m.label}
                                        </option>
                                    ))}
                                </NativeSelect>
                            </li>
                        ))}
                    </ul>
                </Section>
                {scopes.map((scope) => {
                    const rules = policies.filter((p) => p.scope === scope);

                    return (
                        <Section
                            key={scope}
                            title={scopeTitle[scope]}
                            description={scopeHelp[scope]}
                        >
                            {rules.length === 0 ? (
                                <EmptyState title="No rules" />
                            ) : (
                                <div className="overflow-x-auto">
                                    <table className="w-full min-w-[720px] text-sm">
                                        <thead>
                                            <tr className="border-b text-left text-xs text-muted-foreground">
                                                <th className="w-16 px-4 py-2.5 font-medium">
                                                    Effect
                                                </th>
                                                <th className="px-3 py-2.5 font-medium">
                                                    Rule
                                                </th>
                                                {scope !== 'global' && (
                                                    <th className="px-3 py-2.5 font-medium">
                                                        Target
                                                    </th>
                                                )}
                                                <th className="px-3 py-2.5 font-medium">
                                                    Match
                                                </th>
                                                <th className="px-3 py-2.5 font-medium">
                                                    Expires
                                                </th>
                                                <th className="w-12 px-4 py-2.5" />
                                            </tr>
                                        </thead>
                                        <tbody className="divide-y">
                                            {rules.map((p) => (
                                                <tr
                                                    key={p.id}
                                                    className={cn(
                                                        p.expired &&
                                                            'opacity-50',
                                                    )}
                                                >
                                                    <td className="px-4 py-2.5">
                                                        <Pill
                                                            tone={
                                                                p.effect ===
                                                                'deny'
                                                                    ? 'deny'
                                                                    : p.effect ===
                                                                        'elevate'
                                                                      ? 'pending'
                                                                      : 'allow'
                                                            }
                                                            className="capitalize"
                                                        >
                                                            {p.effect ===
                                                            'elevate'
                                                                ? 'Admin'
                                                                : p.effect}
                                                        </Pill>
                                                    </td>
                                                    <td className="w-full max-w-0 px-3 py-2.5">
                                                        <p className="truncate font-medium">
                                                            {p.name}
                                                        </p>
                                                        {p.notes && (
                                                            <p className="truncate text-xs text-muted-foreground">
                                                                {p.notes}
                                                            </p>
                                                        )}
                                                    </td>
                                                    {scope !== 'global' && (
                                                        <td className="px-3 py-2.5 whitespace-nowrap text-muted-foreground">
                                                            {p.target}
                                                        </td>
                                                    )}
                                                    <td className="px-3 py-2.5 whitespace-nowrap">
                                                        <span className="mr-1.5 text-xs text-muted-foreground">
                                                            {p.matcher}
                                                        </span>
                                                        <span
                                                            className="font-mono text-xs"
                                                            title={p.value}
                                                        >
                                                            {p.matcher ===
                                                            'sha256'
                                                                ? shortHash(
                                                                      p.value,
                                                                  )
                                                                : p.value}
                                                        </span>
                                                    </td>
                                                    <td className="px-3 py-2.5 whitespace-nowrap text-muted-foreground">
                                                        {p.expires_at
                                                            ? p.expired
                                                                ? 'Expired'
                                                                : dateTime(
                                                                      p.expires_at,
                                                                  )
                                                            : 'Never'}
                                                    </td>
                                                    <td className="px-4 py-2.5 text-right">
                                                        {auth.can.manage && (
                                                            <button
                                                                type="button"
                                                                aria-label={`Delete ${p.name}`}
                                                                className="text-muted-foreground transition-colors hover:text-deny"
                                                                onClick={() => {
                                                                    if (
                                                                        window.confirm(
                                                                            `Delete the rule "${p.name}"? Computers stop allowing it at their next sync.`,
                                                                        )
                                                                    ) {
                                                                        router.delete(
                                                                            destroy(
                                                                                p.id,
                                                                            )
                                                                                .url,
                                                                            {
                                                                                preserveScroll: true,
                                                                            },
                                                                        );
                                                                    }
                                                                }}
                                                            >
                                                                <Trash2 className="size-4" />
                                                            </button>
                                                        )}
                                                    </td>
                                                </tr>
                                            ))}
                                        </tbody>
                                    </table>
                                </div>
                            )}
                        </Section>
                    );
                })}
            </div>
        </>
    );
}

Policies.layout = {
    breadcrumbs: [{ title: 'Policies', href: policiesIndex() }],
};
