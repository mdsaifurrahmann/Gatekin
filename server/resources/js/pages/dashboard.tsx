import { Head, Link } from '@inertiajs/react';
import { ArrowUpRight } from 'lucide-react';
import { ModeBadge, OsMark, StatusBadge } from '@/components/gk/badges';
import { EmptyState, PageHeader, Section } from '@/components/gk/page-header';
import { fileName, shortHash, timeAgo } from '@/lib/format';
import { dashboard } from '@/routes';
import { show as computerShow } from '@/routes/computers';
import { index as groupsIndex } from '@/routes/groups';
import { index as requestsIndex } from '@/routes/requests';
import type { ApprovalRequest, Computer } from '@/types';

type Props = {
    stats: {
        computers: number;
        online: number;
        secure: number;
        pending: number;
        blocked_24h: number;
    };
    timeline: { hour: string; blocked: number }[];
    topBlocked: {
        sha256: string;
        path: string;
        hits: number;
        computers: number;
    }[];
    pending: ApprovalRequest[];
    attention: Computer[];
};

function Stat({
    label,
    value,
    hint,
    href,
}: {
    label: string;
    value: number | string;
    hint?: string;
    href?: string;
}) {
    const body = (
        <>
            <p className="text-xs font-medium text-muted-foreground">{label}</p>
            <p className="tabular mt-2 text-3xl font-semibold tracking-tight">
                {value}
            </p>
            {hint && (
                <p className="mt-1 text-xs text-muted-foreground">{hint}</p>
            )}
        </>
    );

    return href ? (
        <Link
            href={href}
            className="group relative rounded-lg border bg-card p-4 transition-colors hover:bg-accent/40"
        >
            {body}
            <ArrowUpRight className="absolute top-4 right-4 size-4 text-muted-foreground opacity-0 transition-opacity group-hover:opacity-100" />
        </Link>
    ) : (
        <div className="rounded-lg border bg-card p-4">{body}</div>
    );
}

function BlockedChart({ timeline }: { timeline: Props['timeline'] }) {
    const max = Math.max(1, ...timeline.map((t) => t.blocked));
    const total = timeline.reduce((sum, t) => sum + t.blocked, 0);

    return (
        <div className="px-4 pt-4 pb-3">
            <div
                className="flex h-36 items-end gap-[3px]"
                role="img"
                aria-label={`${total} blocked launches in the last 24 hours`}
            >
                {timeline.map((t) => (
                    <div
                        key={t.hour}
                        className="group relative flex h-full flex-1 items-end"
                    >
                        <div
                            className="w-full rounded-[2px] bg-deny/80 transition-colors group-hover:bg-deny"
                            style={{
                                height: `${t.blocked === 0 ? 2 : Math.max(6, (t.blocked / max) * 100)}%`,
                                opacity: t.blocked === 0 ? 0.25 : 1,
                            }}
                        />
                        <div className="pointer-events-none absolute bottom-full left-1/2 z-10 mb-1.5 -translate-x-1/2 rounded border bg-popover px-2 py-1 text-[11px] whitespace-nowrap opacity-0 shadow-sm transition-opacity group-hover:opacity-100">
                            <span className="tabular font-medium">
                                {t.blocked}
                            </span>{' '}
                            at{' '}
                            {new Date(t.hour).toLocaleTimeString('en', {
                                hour: 'numeric',
                            })}
                        </div>
                    </div>
                ))}
            </div>
            <div className="mt-2 flex justify-between font-mono text-[10px] text-muted-foreground">
                <span>24h ago</span>
                <span>12h ago</span>
                <span>Now</span>
            </div>
        </div>
    );
}

export default function Dashboard({
    stats,
    timeline,
    topBlocked,
    pending,
    attention,
}: Props) {
    const coverage = stats.computers
        ? Math.round((stats.secure / stats.computers) * 100)
        : 0;

    return (
        <>
            <Head title="Overview" />
            <PageHeader
                title="Overview"
                description="What Gatekin blocked, who is waiting for you, and which computers need a look."
            />

            <div className="space-y-6 p-6">
                {stats.computers === 0 ? (
                    <Section>
                        <EmptyState
                            title="No computers yet"
                            description="Create a group, copy its install command, and run it on the first computer. It starts in learning mode, so nothing breaks."
                        >
                            <Link
                                href={groupsIndex()}
                                className="mt-2 text-sm font-medium text-brand underline-offset-4 hover:underline"
                            >
                                Add your first computer
                            </Link>
                        </EmptyState>
                    </Section>
                ) : null}

                <div className="grid grid-cols-2 gap-3 lg:grid-cols-4">
                    <Stat
                        label="Pending requests"
                        value={stats.pending}
                        hint={
                            stats.pending
                                ? 'Waiting for a decision'
                                : 'Inbox is clear'
                        }
                        href={requestsIndex().url}
                    />
                    <Stat
                        label="Blocked in 24 hours"
                        value={stats.blocked_24h}
                        hint="Launches and installs stopped"
                    />
                    <Stat
                        label="Computers online"
                        value={`${stats.online}/${stats.computers}`}
                        hint="Reported in the last 5 minutes"
                    />
                    <Stat
                        label="In secure mode"
                        value={`${coverage}%`}
                        hint={`${stats.secure} of ${stats.computers} enforce default deny`}
                    />
                </div>

                <div className="grid gap-6 xl:grid-cols-[minmax(0,1.6fr)_minmax(0,1fr)]">
                    <Section
                        title="Blocked launches"
                        description="Per hour, last 24 hours"
                    >
                        <BlockedChart timeline={timeline} />
                    </Section>

                    <Section
                        title="Waiting for approval"
                        actions={
                            <Link
                                href={requestsIndex()}
                                className="text-xs font-medium text-muted-foreground hover:text-foreground"
                            >
                                Open inbox
                            </Link>
                        }
                    >
                        {pending.length === 0 ? (
                            <EmptyState
                                title="Nothing waiting"
                                description="New requests from workers show up here."
                            />
                        ) : (
                            <ul className="divide-y">
                                {pending.map((r) => (
                                    <li key={r.id}>
                                        <Link
                                            href={requestsIndex({
                                                query: { selected: r.id },
                                            })}
                                            className="flex items-center gap-3 px-4 py-2.5 hover:bg-accent/40"
                                        >
                                            <div className="min-w-0 flex-1">
                                                <p className="truncate text-sm font-medium">
                                                    {r.file_name}
                                                </p>
                                                <p className="truncate text-xs text-muted-foreground">
                                                    {r.username ??
                                                        'Unknown user'}{' '}
                                                    on {r.computer.hostname}
                                                </p>
                                            </div>
                                            <span className="shrink-0 text-xs text-muted-foreground">
                                                {timeAgo(r.created_at)}
                                            </span>
                                        </Link>
                                    </li>
                                ))}
                            </ul>
                        )}
                    </Section>
                </div>

                <div className="grid gap-6 xl:grid-cols-2">
                    <Section title="Most blocked" description="Last 24 hours">
                        {topBlocked.length === 0 ? (
                            <EmptyState title="Nothing blocked today" />
                        ) : (
                            <table className="w-full text-sm">
                                <tbody className="divide-y">
                                    {topBlocked.map((b) => (
                                        <tr key={b.sha256}>
                                            <td className="w-full max-w-0 px-4 py-2.5">
                                                <p className="truncate font-medium">
                                                    {fileName(b.path)}
                                                </p>
                                                <p className="truncate font-mono text-[11px] text-muted-foreground">
                                                    {shortHash(b.sha256)}
                                                </p>
                                            </td>
                                            <td className="tabular w-28 px-4 py-2.5 text-right text-xs whitespace-nowrap text-muted-foreground">
                                                {b.computers}{' '}
                                                {b.computers === 1
                                                    ? 'computer'
                                                    : 'computers'}
                                            </td>
                                            <td className="tabular w-16 px-4 py-2.5 text-right font-medium">
                                                {b.hits}
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        )}
                    </Section>

                    <Section
                        title="Needs attention"
                        description="Offline or tamper alerts"
                    >
                        {attention.length === 0 ? (
                            <EmptyState title="Every computer is reporting" />
                        ) : (
                            <ul className="divide-y">
                                {attention.map((c) => (
                                    <li key={c.id}>
                                        <Link
                                            href={computerShow(c.id)}
                                            className="flex items-center gap-3 px-4 py-2.5 hover:bg-accent/40"
                                        >
                                            <OsMark os={c.os} />
                                            <div className="min-w-0 flex-1">
                                                <p className="truncate text-sm font-medium">
                                                    {c.hostname}
                                                </p>
                                                <p className="truncate text-xs text-muted-foreground">
                                                    {c.group.name} · last seen{' '}
                                                    {timeAgo(
                                                        c.last_seen_at,
                                                    ).toLowerCase()}
                                                </p>
                                            </div>
                                            <ModeBadge mode={c.mode} />
                                            <StatusBadge status={c.status} />
                                        </Link>
                                    </li>
                                ))}
                            </ul>
                        )}
                    </Section>
                </div>
            </div>
        </>
    );
}

Dashboard.layout = {
    breadcrumbs: [{ title: 'Overview', href: dashboard() }],
};
