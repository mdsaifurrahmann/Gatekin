import { Head, Link, router, usePage } from '@inertiajs/react';
import { useState } from 'react';
import {
    ModeBadge,
    OsMark,
    RequestBadge,
    StatusBadge,
} from '@/components/gk/badges';
import { BreakGlass } from '@/components/gk/break-glass';
import { CopyField } from '@/components/gk/copy-field';
import { EventTable } from '@/components/gk/event-table';
import { HardeningMark } from '@/components/gk/hardening-mark';
import { NativeSelect } from '@/components/gk/native-select';
import { EmptyState, PageHeader, Section } from '@/components/gk/page-header';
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
import { dateTime, modeLabel, osLabel, shortHash, timeAgo } from '@/lib/format';
import {
    destroy,
    index as computersIndex,
    show,
    update,
} from '@/routes/computers';
import { destroy as destroyPolicy } from '@/routes/policies';
import { index as requestsIndex } from '@/routes/requests';
import type {
    AgentEvent,
    ApprovalRequest,
    Auth,
    Computer,
    Mode,
    Option,
} from '@/types';

type Detail = Computer & {
    arch: string | null;
    last_ip: string | null;
    policy_hash: string | null;
    reported_mode: string | null;
    enrolled_at: string | null;
    tamper_detected_at: string | null;
    uninstall_code: string | null;
    hardening: Record<string, boolean | null> | null;
};

type Props = {
    computer: Detail;
    events: AgentEvent[];
    requests: ApprovalRequest[];
    installed: Installed[];
    software: InstalledSoftware[];
    groups: Option[];
};

type InstalledSoftware = {
    name: string;
    version: string | null;
    publisher: string | null;
    first_seen_at: string;
};

type Installed = {
    id: number;
    name: string;
    sha256: string;
    created_at: string | null;
};

const hardeningLabel: Record<string, string> = {
    firewall: 'Firewall',
    disk_encryption: 'Disk encryption',
    app_protection: 'Gatekeeper or SmartScreen',
    system_integrity: 'SIP or Defender',
    user_is_admin: 'Standard user (not admin)',
};

const modeHelp: Record<Mode, string> = {
    learning: 'Allows everything and records it, to build the baseline.',
    monitor: 'Allows everything but records what would have been blocked.',
    secure: 'Blocks anything that is not approved. The normal state.',
    installation: 'Temporarily allows new software for an admin-led install.',
};

function ModeControl({
    computer,
    canManage,
}: {
    computer: Detail;
    canManage: boolean;
}) {
    const [mode, setMode] = useState<string>(computer.mode_override ?? '');
    const [minutes, setMinutes] = useState('30');
    const temporary = mode === 'installation' || mode === 'monitor';

    const save = () =>
        router.patch(
            update(computer.id).url,
            {
                mode: mode || null,
                minutes: mode && temporary ? Number(minutes) : null,
            },
            { preserveScroll: true },
        );

    return (
        <div className="space-y-3 p-4">
            <div className="flex items-center justify-between gap-3">
                <div>
                    <p className="text-sm font-medium">Effective mode</p>
                    <p className="text-xs text-muted-foreground">
                        {modeHelp[computer.mode]}
                    </p>
                </div>
                <ModeBadge mode={computer.mode} />
            </div>
            {computer.mode_until && (
                <p className="rounded-md bg-pending-soft px-3 py-2 text-xs text-pending">
                    Returns to the group mode{' '}
                    {timeAgo(computer.mode_until).toLowerCase()}.
                </p>
            )}
            {canManage && (
                <div className="flex flex-wrap items-end gap-2 border-t pt-3">
                    <label className="grid flex-1 gap-1.5 text-xs text-muted-foreground">
                        Override
                        <NativeSelect
                            value={mode}
                            onChange={(e) => setMode(e.target.value)}
                            aria-label="Mode override"
                        >
                            <option value="">
                                Follow group ({computer.group.name})
                            </option>
                            {(Object.keys(modeLabel) as Mode[]).map((m) => (
                                <option key={m} value={m}>
                                    {modeLabel[m]}
                                </option>
                            ))}
                        </NativeSelect>
                    </label>
                    {temporary && (
                        <label className="grid w-32 gap-1.5 text-xs text-muted-foreground">
                            For
                            <NativeSelect
                                value={minutes}
                                onChange={(e) => setMinutes(e.target.value)}
                                aria-label="Duration"
                            >
                                <option value="15">15 minutes</option>
                                <option value="30">30 minutes</option>
                                <option value="60">1 hour</option>
                                <option value="240">4 hours</option>
                            </NativeSelect>
                        </label>
                    )}
                    <Button
                        size="sm"
                        variant="outline"
                        className="h-9"
                        onClick={save}
                        disabled={
                            mode === (computer.mode_override ?? '') &&
                            !temporary
                        }
                    >
                        Apply
                    </Button>
                </div>
            )}
        </div>
    );
}

function SoftwareList({ software }: { software: InstalledSoftware[] }) {
    const [all, setAll] = useState(false);
    const shown = all ? software : software.slice(0, 8);

    return (
        <Section
            title="Installed software"
            description={
                software.length
                    ? `${software.length} ${software.length === 1 ? 'application' : 'applications'}`
                    : undefined
            }
        >
            {software.length === 0 ? (
                <EmptyState
                    title="No inventory yet"
                    description="The agent sends its list of installed apps after it syncs."
                />
            ) : (
                <>
                    <ul className="divide-y">
                        {shown.map((s) => (
                            <li
                                key={`${s.name}-${s.version}`}
                                className="flex items-center gap-3 px-4 py-2.5"
                            >
                                <div className="min-w-0 flex-1">
                                    <p className="truncate text-sm font-medium">
                                        {s.name}
                                    </p>
                                    {s.publisher && (
                                        <p className="truncate text-xs text-muted-foreground">
                                            {s.publisher}
                                        </p>
                                    )}
                                </div>
                                <span className="font-mono text-xs text-muted-foreground">
                                    {s.version ?? '-'}
                                </span>
                            </li>
                        ))}
                    </ul>
                    {software.length > 8 && (
                        <button
                            type="button"
                            onClick={() => setAll(!all)}
                            className="w-full border-t px-4 py-2.5 text-left text-xs font-medium text-muted-foreground hover:text-foreground"
                        >
                            {all ? 'Show fewer' : `Show all ${software.length}`}
                        </button>
                    )}
                </>
            )}
        </Section>
    );
}

export default function ComputerShow({
    computer,
    events,
    requests,
    installed,
    software,
    groups,
}: Props) {
    const { auth } = usePage<{ auth: Auth }>().props;

    const facts: [string, React.ReactNode][] = [
        [
            'Operating system',
            `${osLabel[computer.os]} ${computer.os_version ?? ''} ${computer.arch ?? ''}`,
        ],
        ['Agent version', computer.agent_version ?? '-'],
        ['Signed-in user', computer.logged_in_user ?? '-'],
        [
            'Last seen',
            computer.last_seen_at
                ? `${timeAgo(computer.last_seen_at)} from ${computer.last_ip ?? 'unknown IP'}`
                : 'Never',
        ],
        ['Enrolled', dateTime(computer.enrolled_at)],
        [
            'Policy',
            computer.policy_hash ? (
                <span className="font-mono text-xs">
                    {shortHash(computer.policy_hash)}
                </span>
            ) : (
                'Not synced'
            ),
        ],
        [
            'Device ID',
            <span className="font-mono text-xs break-all">
                {computer.uuid}
            </span>,
        ],
    ];

    return (
        <>
            <Head title={computer.hostname} />
            <PageHeader
                title={computer.hostname}
                description={
                    <span className="flex flex-wrap items-center gap-2">
                        <OsMark os={computer.os} />
                        <StatusBadge status={computer.status} />
                        <span>in {computer.group.name}</span>
                    </span>
                }
                actions={
                    auth.can.manage && (
                        <Dialog>
                            <DialogTrigger asChild>
                                <Button variant="outline" size="sm">
                                    Remove
                                </Button>
                            </DialogTrigger>
                            <DialogContent>
                                <DialogTitle>
                                    Remove {computer.hostname}?
                                </DialogTitle>
                                <DialogDescription>
                                    The computer disappears from the cockpit and
                                    its agent can no longer sync. Uninstall the
                                    agent on the computer as well, otherwise it
                                    keeps enforcing its last policy.
                                </DialogDescription>
                                <DialogFooter>
                                    <DialogClose asChild>
                                        <Button variant="outline">
                                            Cancel
                                        </Button>
                                    </DialogClose>
                                    <Button
                                        variant="destructive"
                                        onClick={() =>
                                            router.delete(
                                                destroy(computer.id).url,
                                            )
                                        }
                                    >
                                        Remove computer
                                    </Button>
                                </DialogFooter>
                            </DialogContent>
                        </Dialog>
                    )
                }
            />

            <div className="grid gap-6 p-6 xl:grid-cols-[minmax(0,1fr)_340px]">
                <div className="min-w-0 space-y-6">
                    {computer.tamper_detected_at && (
                        <div className="flex flex-wrap items-center justify-between gap-3 rounded-lg border border-deny/30 bg-deny-soft px-4 py-3">
                            <div>
                                <p className="text-sm font-medium text-deny">
                                    Tamper alert
                                </p>
                                <p className="text-xs text-deny/80">
                                    Someone tried to stop or modify the agent{' '}
                                    {timeAgo(
                                        computer.tamper_detected_at,
                                    ).toLowerCase()}
                                    . Check the events below.
                                </p>
                            </div>
                            {auth.can.manage && (
                                <Button
                                    size="sm"
                                    variant="outline"
                                    onClick={() =>
                                        router.patch(
                                            update(computer.id).url,
                                            { clear_tamper: true },
                                            { preserveScroll: true },
                                        )
                                    }
                                >
                                    Mark as reviewed
                                </Button>
                            )}
                        </div>
                    )}

                    <Section
                        title="Recent activity"
                        description="Last 50 events from this computer"
                    >
                        {events.length === 0 ? (
                            <EmptyState
                                title="No events yet"
                                description="Events appear after the agent's first sync."
                            />
                        ) : (
                            <EventTable events={events} showComputer={false} />
                        )}
                    </Section>

                    {installed.length > 0 && (
                        <Section
                            title="Installed in installation mode"
                            description={`${installed.length} ${installed.length === 1 ? 'file was' : 'files were'} allowed on this computer only. Remove anything that should not stay.`}
                        >
                            <ul className="divide-y">
                                {installed.map((p) => (
                                    <li
                                        key={p.id}
                                        className="flex items-center gap-3 px-4 py-2.5"
                                    >
                                        <div className="min-w-0 flex-1">
                                            <p className="truncate text-sm font-medium">
                                                {p.name}
                                            </p>
                                            <p className="truncate text-xs text-muted-foreground">
                                                <span className="font-mono">
                                                    {shortHash(p.sha256)}
                                                </span>
                                                {p.created_at &&
                                                    ` · ${timeAgo(p.created_at)}`}
                                            </p>
                                        </div>
                                        {auth.can.manage && (
                                            <Button
                                                size="sm"
                                                variant="ghost"
                                                onClick={() =>
                                                    router.delete(
                                                        destroyPolicy(p.id).url,
                                                        {
                                                            preserveScroll: true,
                                                        },
                                                    )
                                                }
                                            >
                                                Remove
                                            </Button>
                                        )}
                                    </li>
                                ))}
                            </ul>
                        </Section>
                    )}

                    <SoftwareList software={software} />

                    <Section title="Requests">
                        {requests.length === 0 ? (
                            <EmptyState title="No requests from this computer" />
                        ) : (
                            <ul className="divide-y">
                                {requests.map((r) => (
                                    <li key={r.id}>
                                        <Link
                                            href={requestsIndex({
                                                query: {
                                                    status: r.status,
                                                    selected: r.id,
                                                },
                                            })}
                                            className="flex items-center gap-3 px-4 py-2.5 hover:bg-accent/40"
                                        >
                                            <div className="min-w-0 flex-1">
                                                <p className="truncate text-sm font-medium">
                                                    {r.file_name}
                                                </p>
                                                <p className="truncate text-xs text-muted-foreground">
                                                    {r.username} ·{' '}
                                                    {timeAgo(r.created_at)}
                                                </p>
                                            </div>
                                            <RequestBadge status={r.status} />
                                        </Link>
                                    </li>
                                ))}
                            </ul>
                        )}
                    </Section>
                </div>

                <div className="space-y-6">
                    <Section title="Protection">
                        <ModeControl
                            computer={computer}
                            canManage={auth.can.manage}
                        />
                    </Section>

                    {computer.hardening && (
                        <Section title="Hardening">
                            <dl className="divide-y text-sm">
                                {Object.entries(hardeningLabel).map(
                                    ([key, label]) => (
                                        <div
                                            key={key}
                                            className="flex items-center justify-between px-4 py-2.5"
                                        >
                                            <dt className="text-muted-foreground">
                                                {label}
                                            </dt>
                                            <dd>
                                                <HardeningMark
                                                    value={
                                                        computer.hardening?.[
                                                            key
                                                        ] ?? null
                                                    }
                                                />
                                            </dd>
                                        </div>
                                    ),
                                )}
                            </dl>
                        </Section>
                    )}

                    <Section title="Details">
                        <dl className="divide-y text-sm">
                            {facts.map(([label, value]) => (
                                <div
                                    key={label}
                                    className="grid grid-cols-[120px_minmax(0,1fr)] gap-3 px-4 py-2.5"
                                >
                                    <dt className="text-muted-foreground">
                                        {label}
                                    </dt>
                                    <dd className="min-w-0">{value}</dd>
                                </div>
                            ))}
                        </dl>
                        {auth.can.manage && (
                            <div className="border-t p-4">
                                <label className="grid gap-1.5 text-xs text-muted-foreground">
                                    Group
                                    <NativeSelect
                                        aria-label="Move to group"
                                        value={computer.group.id}
                                        onChange={(e) =>
                                            router.patch(
                                                update(computer.id).url,
                                                {
                                                    group_id: Number(
                                                        e.target.value,
                                                    ),
                                                },
                                                { preserveScroll: true },
                                            )
                                        }
                                    >
                                        {groups.map((g) => (
                                            <option key={g.id} value={g.id}>
                                                {g.name}
                                            </option>
                                        ))}
                                    </NativeSelect>
                                </label>
                            </div>
                        )}
                    </Section>

                    {auth.can.manage && (
                        <BreakGlass computerId={computer.id} os={computer.os} />
                    )}

                    {computer.uninstall_code && (
                        <Section title="Uninstall">
                            <div className="space-y-2 p-4">
                                <p className="text-xs text-muted-foreground">
                                    Run this on the computer as an administrator
                                    to remove the agent.
                                </p>
                                <CopyField
                                    value={
                                        computer.os === 'windows'
                                            ? `& "C:\\Program Files\\Gatekin\\gatekin.exe" uninstall --code ${computer.uninstall_code}`
                                            : `sudo /Library/Gatekin/bin/gatekin uninstall --code ${computer.uninstall_code}`
                                    }
                                    label="uninstall command"
                                />
                            </div>
                        </Section>
                    )}
                </div>
            </div>
        </>
    );
}

ComputerShow.layout = (props: Props) => ({
    breadcrumbs: [
        { title: 'Computers', href: computersIndex() },
        {
            title: props.computer.hostname,
            href: show(props.computer.id),
        },
    ],
});
