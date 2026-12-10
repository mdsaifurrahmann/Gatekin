import { Head, Link, router, usePage } from '@inertiajs/react';
import { Trash2 } from 'lucide-react';
import { NativeSelect } from '@/components/gk/native-select';
import { EmptyState, PageHeader, Section } from '@/components/gk/page-header';
import { Pill } from '@/components/gk/pill';
import type { Tone } from '@/components/gk/pill';
import { Button } from '@/components/ui/button';
import { bytes, timeAgo } from '@/lib/format';
import { show as computerShow } from '@/routes/computers';
import { index as storageIndex } from '@/routes/storage';
import {
    store as approveDevice,
    destroy as removeDevice,
} from '@/routes/storage/devices';
import { update as updateGroup } from '@/routes/storage/groups';
import type { Auth } from '@/types';

type Mode = { value: string; label: string };

type Group = {
    id: number;
    name: string;
    storage_mode: string;
    computers_count: number;
};

type Device = {
    id: number;
    device_id: string;
    name: string;
    group: string | null;
    approved_by: string | null;
    created_at: string | null;
};

type StorageEvent = {
    id: number;
    action: 'allowed' | 'read_only' | 'blocked' | null;
    occurred_at: string;
    username: string | null;
    computer: { id: number; hostname: string };
    name: string;
    device_id: string | null;
    bus: string | null;
    size: number | null;
    approved: boolean;
};

const outcome: Record<string, { label: string; tone: Tone }> = {
    allowed: { label: 'Allowed', tone: 'allow' },
    read_only: { label: 'Read-only', tone: 'pending' },
    blocked: { label: 'Blocked', tone: 'deny' },
};

export default function StorageIndex({
    modes,
    groups,
    devices,
    events,
}: {
    modes: Mode[];
    groups: Group[];
    devices: Device[];
    events: StorageEvent[];
}) {
    const { auth } = usePage<{ auth: Auth }>().props;
    const manage = auth.can.manage;

    const approve = (event: StorageEvent, scope: 'group' | 'all') =>
        router.post(
            approveDevice().url,
            { event_id: event.id, scope },
            { preserveScroll: true },
        );

    return (
        <>
            <Head title="Storage" />
            <PageHeader
                title="Storage"
                description="Control USB drives and SD cards. Blocked devices are disconnected as soon as they are plugged in, read-only devices can be opened but not written to. Approved devices are always allowed."
            />
            <div className="space-y-6 p-6">
                <Section
                    title="Policy per group"
                    description="Changes reach computers on their next check-in."
                >
                    <ul className="divide-y">
                        {groups.map((g) => (
                            <li
                                key={g.id}
                                className="flex items-center gap-4 px-4 py-3"
                            >
                                <div className="min-w-0 flex-1">
                                    <p className="text-sm font-medium">
                                        {g.name}
                                    </p>
                                    <p className="text-xs text-muted-foreground">
                                        {g.computers_count}{' '}
                                        {g.computers_count === 1
                                            ? 'computer'
                                            : 'computers'}
                                    </p>
                                </div>
                                <NativeSelect
                                    aria-label={`USB storage for ${g.name}`}
                                    className="w-36"
                                    value={g.storage_mode}
                                    disabled={!manage}
                                    onChange={(e) =>
                                        router.put(
                                            updateGroup(g.id).url,
                                            { storage_mode: e.target.value },
                                            { preserveScroll: true },
                                        )
                                    }
                                >
                                    {modes.map((m) => (
                                        <option key={m.value} value={m.value}>
                                            {m.label}
                                        </option>
                                    ))}
                                </NativeSelect>
                            </li>
                        ))}
                    </ul>
                </Section>

                <Section
                    title="Recent devices"
                    description="Every USB drive or SD card plugged into a managed computer."
                >
                    {events.length === 0 ? (
                        <EmptyState
                            title="No devices yet"
                            description="Devices show up here when someone plugs one in."
                        />
                    ) : (
                        <ul className="divide-y">
                            {events.map((e) => {
                                const o = outcome[e.action ?? 'allowed'];

                                return (
                                    <li
                                        key={e.id}
                                        className="flex flex-wrap items-center gap-x-4 gap-y-2 px-4 py-3"
                                    >
                                        <div className="min-w-0 flex-1">
                                            <p className="truncate text-sm font-medium">
                                                {e.name}
                                                {e.size ? (
                                                    <span className="ml-2 text-xs font-normal text-muted-foreground">
                                                        {bytes(e.size)}
                                                    </span>
                                                ) : null}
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
                                                {e.username &&
                                                    ` · ${e.username}`}
                                                {' · '}
                                                {timeAgo(e.occurred_at)}
                                            </p>
                                        </div>
                                        <Pill tone={o.tone}>{o.label}</Pill>
                                        {e.approved ? (
                                            <Pill tone="allow">Approved</Pill>
                                        ) : (
                                            manage &&
                                            e.device_id && (
                                                <div className="flex gap-2">
                                                    <Button
                                                        size="sm"
                                                        variant="outline"
                                                        onClick={() =>
                                                            approve(e, 'group')
                                                        }
                                                    >
                                                        Approve for group
                                                    </Button>
                                                    <Button
                                                        size="sm"
                                                        variant="outline"
                                                        onClick={() =>
                                                            approve(e, 'all')
                                                        }
                                                    >
                                                        Approve everywhere
                                                    </Button>
                                                </div>
                                            )
                                        )}
                                    </li>
                                );
                            })}
                        </ul>
                    )}
                </Section>

                <Section
                    title="Approved devices"
                    description="Allowed in any mode. On Windows the group policy applies to all removable disks, so approvals take effect on macOS only for now."
                >
                    {devices.length === 0 ? (
                        <EmptyState title="No approved devices" />
                    ) : (
                        <ul className="divide-y">
                            {devices.map((d) => (
                                <li
                                    key={d.id}
                                    className="flex items-center gap-3 px-4 py-2.5"
                                >
                                    <div className="min-w-0 flex-1">
                                        <p className="truncate text-sm font-medium">
                                            {d.name}
                                        </p>
                                        <p className="truncate font-mono text-xs text-muted-foreground">
                                            {d.device_id}
                                        </p>
                                    </div>
                                    <span className="text-xs text-muted-foreground">
                                        {d.group ?? 'Everyone'}
                                    </span>
                                    {manage && (
                                        <Button
                                            size="icon"
                                            variant="ghost"
                                            className="size-7"
                                            aria-label={`Remove ${d.name}`}
                                            onClick={() =>
                                                router.delete(
                                                    removeDevice(d.id).url,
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
            </div>
        </>
    );
}

StorageIndex.layout = {
    breadcrumbs: [{ title: 'Storage', href: storageIndex() }],
};
