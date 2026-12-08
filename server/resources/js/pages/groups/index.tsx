import { Form, Head, Link, router, usePage } from '@inertiajs/react';
import { Plus } from 'lucide-react';
import { useState } from 'react';
import BaselineController from '@/actions/App/Http/Controllers/BaselineController';
import GroupController from '@/actions/App/Http/Controllers/GroupController';
import { Pill } from '@/components/gk/pill';
import { CopyField } from '@/components/gk/copy-field';
import { EmptyState, PageHeader, Section } from '@/components/gk/page-header';
import { Segmented } from '@/components/gk/segmented';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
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
import { timeAgo } from '@/lib/format';
import {
    destroy as destroyGroup,
    index as groupsIndex,
    update,
} from '@/routes/groups';
import { store as storeToken } from '@/routes/groups/tokens';
import { destroy as revokeToken } from '@/routes/tokens';
import type { Auth } from '@/types';

type Token = {
    id: number;
    name: string;
    prefix: string;
    token: string | null;
    uses: number;
    max_uses: number | null;
    expires_at: string | null;
    usable: boolean;
};

type Group = {
    id: number;
    name: string;
    description: string | null;
    mode: 'learning' | 'monitor' | 'secure';
    learning_until: string | null;
    auto_approve_catalog: boolean;
    computers_count: number;
    tokens: Token[];
};

type Props = { groups: Group[]; serverUrl: string };

export function installCommands(serverUrl: string, token: string) {
    return {
        macos: `curl -fsSL ${serverUrl}/install/macos.sh | sudo sh -s -- --server ${serverUrl} --token ${token}`,
        windows: `& ([scriptblock]::Create((irm ${serverUrl}/install/windows.ps1))) -Server ${serverUrl} -Token ${token}`,
    };
}

function InstallPanel({
    token,
    serverUrl,
}: {
    token: Token;
    serverUrl: string;
}) {
    const [os, setOs] = useState<'macos' | 'windows'>('macos');

    if (!token.token) {
        return (
            <p className="text-xs text-muted-foreground">
                Only admins can see install commands.
            </p>
        );
    }

    const commands = installCommands(serverUrl, token.token);

    return (
        <div className="space-y-2">
            <div className="flex items-center justify-between gap-2">
                <Segmented
                    name="Operating system"
                    size="sm"
                    value={os}
                    onChange={setOs}
                    options={[
                        { value: 'macos', label: 'macOS' },
                        { value: 'windows', label: 'Windows' },
                    ]}
                />
                <span className="text-[11px] text-muted-foreground">
                    {os === 'macos'
                        ? 'Run in Terminal'
                        : 'Run in PowerShell as Administrator'}
                </span>
            </div>
            <CopyField value={commands[os]} label={`${os} install command`} />
        </div>
    );
}

function GroupCard({
    group,
    serverUrl,
    canManage,
}: {
    group: Group;
    serverUrl: string;
    canManage: boolean;
}) {
    const primary = group.tokens.find((t) => t.usable) ?? null;

    return (
        <Section
            title={group.name}
            description={`${group.computers_count} ${group.computers_count === 1 ? 'computer' : 'computers'}${group.description ? ` · ${group.description}` : ''}`}
            actions={
                canManage ? (
                    <Segmented
                        name={`${group.name} mode`}
                        size="sm"
                        value={group.mode}
                        onChange={(mode) =>
                            router.patch(
                                update(group.id).url,
                                { mode },
                                { preserveScroll: true },
                            )
                        }
                        options={[
                            { value: 'learning', label: 'Learning' },
                            { value: 'monitor', label: 'Monitor' },
                            { value: 'secure', label: 'Secure' },
                        ]}
                    />
                ) : (
                    <Pill
                        tone={group.mode === 'secure' ? 'brand' : 'info'}
                        className="capitalize"
                    >
                        {group.mode}
                    </Pill>
                )
            }
        >
            <div className="space-y-4 p-4">
                {group.mode === 'learning' && group.learning_until && (
                    <p className="rounded-md bg-info-soft px-3 py-2 text-xs text-info">
                        Learning until{' '}
                        {new Date(group.learning_until).toLocaleDateString(
                            'en',
                            { dateStyle: 'medium' },
                        )}
                        , then switches to secure mode automatically (
                        {timeAgo(group.learning_until).toLowerCase()}).
                    </p>
                )}

                {canManage && (
                    <label className="flex items-start gap-2.5 text-sm">
                        <Checkbox
                            className="mt-0.5"
                            checked={group.auto_approve_catalog}
                            onCheckedChange={(checked) =>
                                router.patch(
                                    update(group.id).url,
                                    { auto_approve_catalog: checked === true },
                                    { preserveScroll: true },
                                )
                            }
                        />
                        <span>
                            Approve catalog apps automatically
                            <span className="block text-xs text-muted-foreground">
                                Requests for apps signed by a publisher in the
                                Applications catalog are allowed for this group
                                without waiting for IT, unless VirusTotal flags
                                them.
                            </span>
                        </span>
                    </label>
                )}

                {group.computers_count > 0 && (
                    <Link
                        href={BaselineController.show(group.id)}
                        className="block text-xs font-medium text-primary hover:underline"
                    >
                        Review learned apps
                    </Link>
                )}

                {primary ? (
                    <InstallPanel token={primary} serverUrl={serverUrl} />
                ) : (
                    <p className="text-sm text-muted-foreground">
                        No active enrollment token. Create one to add computers.
                    </p>
                )}

                {canManage && (
                    <div className="space-y-2 border-t pt-3">
                        <div className="flex items-center justify-between">
                            <p className="text-xs font-medium text-muted-foreground">
                                Enrollment tokens
                            </p>
                            <Button
                                variant="ghost"
                                size="sm"
                                className="h-7 text-xs"
                                onClick={() =>
                                    router.post(
                                        storeToken(group.id).url,
                                        {
                                            name: `Token ${group.tokens.length + 1}`,
                                        },
                                        { preserveScroll: true },
                                    )
                                }
                            >
                                <Plus className="size-3.5" /> New token
                            </Button>
                        </div>
                        <ul className="divide-y rounded-md border">
                            {group.tokens.map((t) => (
                                <li
                                    key={t.id}
                                    className="flex items-center gap-3 px-3 py-2 text-xs"
                                >
                                    <span className="font-mono">
                                        {t.prefix}…
                                    </span>
                                    <span className="text-muted-foreground">
                                        {t.name}
                                    </span>
                                    <span className="tabular ml-auto text-muted-foreground">
                                        {t.uses}
                                        {t.max_uses
                                            ? `/${t.max_uses}`
                                            : ''}{' '}
                                        used
                                    </span>
                                    <button
                                        type="button"
                                        className="font-medium text-deny hover:underline"
                                        onClick={() =>
                                            router.delete(
                                                revokeToken(t.id).url,
                                                { preserveScroll: true },
                                            )
                                        }
                                    >
                                        Revoke
                                    </button>
                                </li>
                            ))}
                        </ul>
                        {group.computers_count === 0 && (
                            <button
                                type="button"
                                className="text-xs text-muted-foreground hover:text-deny"
                                onClick={() =>
                                    router.delete(destroyGroup(group.id).url, {
                                        preserveScroll: true,
                                    })
                                }
                            >
                                Delete empty group
                            </button>
                        )}
                    </div>
                )}
            </div>
        </Section>
    );
}

function CreateGroup() {
    const [open, setOpen] = useState(false);

    return (
        <Dialog open={open} onOpenChange={setOpen}>
            <DialogTrigger asChild>
                <Button size="sm">
                    <Plus /> New group
                </Button>
            </DialogTrigger>
            <DialogContent>
                <DialogTitle>New group</DialogTitle>
                <DialogDescription>
                    Groups share a mode, policies and an install command. New
                    groups start in learning mode for 7 days, then switch to
                    secure.
                </DialogDescription>
                <Form
                    {...GroupController.store.form()}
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
                                    autoFocus
                                    placeholder="Finance team"
                                />
                                <InputError message={errors.name} />
                            </div>
                            <div className="grid gap-2">
                                <Label htmlFor="description">
                                    Description (optional)
                                </Label>
                                <Input
                                    id="description"
                                    name="description"
                                    placeholder="Laptops on the 3rd floor"
                                />
                                <InputError message={errors.description} />
                            </div>
                            <DialogFooter>
                                <DialogClose asChild>
                                    <Button variant="outline" type="button">
                                        Cancel
                                    </Button>
                                </DialogClose>
                                <Button type="submit" disabled={processing}>
                                    Create group
                                </Button>
                            </DialogFooter>
                        </>
                    )}
                </Form>
            </DialogContent>
        </Dialog>
    );
}

export default function Groups({ groups, serverUrl }: Props) {
    const { auth } = usePage<{ auth: Auth }>().props;

    return (
        <>
            <Head title="Groups" />
            <PageHeader
                title="Groups"
                description="Run a group's install command on a computer to enroll it. Switch the group to secure once its learning period looks right."
                actions={auth.can.manage && <CreateGroup />}
            />
            <div className="p-6">
                {groups.length === 0 ? (
                    <Section>
                        <EmptyState
                            title="No groups yet"
                            description="Create a group for each team or office, then install the agent with its command."
                        />
                    </Section>
                ) : (
                    <div className="grid gap-6 xl:grid-cols-2">
                        {groups.map((g) => (
                            <GroupCard
                                key={g.id}
                                group={g}
                                serverUrl={serverUrl}
                                canManage={auth.can.manage}
                            />
                        ))}
                    </div>
                )}
            </div>
        </>
    );
}

Groups.layout = {
    breadcrumbs: [{ title: 'Groups', href: groupsIndex() }],
};
