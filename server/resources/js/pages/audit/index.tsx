import { Head, Link, router } from '@inertiajs/react';
import { Download, Search } from 'lucide-react';
import { useEffect, useState } from 'react';
import { EventTable } from '@/components/gk/event-table';
import { NativeSelect } from '@/components/gk/native-select';
import { EmptyState, PageHeader } from '@/components/gk/page-header';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { dateTime } from '@/lib/format';
import { cn } from '@/lib/utils';
import {
    exportMethod as exportAudit,
    index as auditIndex,
} from '@/routes/audit';
import type { AgentEvent, Paginated } from '@/types';

type Log = {
    id: number;
    action: string;
    user: string;
    subject: string | null;
    data: Record<string, unknown> | null;
    ip: string | null;
    created_at: string;
};

type Props = {
    tab: 'endpoint' | 'admin';
    filters: { search?: string; action?: string; type?: string };
    events: Paginated<AgentEvent> | null;
    logs: Paginated<Log> | null;
};

function Pager({ page }: { page: Paginated<unknown> }) {
    if (page.last_page <= 1) {
        return null;
    }

    return (
        <div className="flex items-center justify-between border-t px-6 py-3 text-xs text-muted-foreground">
            <span className="tabular">
                Page {page.current_page} of {page.last_page} ·{' '}
                {page.total.toLocaleString()} entries
            </span>
            <div className="flex gap-2">
                <Button
                    variant="outline"
                    size="sm"
                    disabled={!page.prev_page_url}
                    onClick={() =>
                        page.prev_page_url &&
                        router.get(
                            page.prev_page_url,
                            {},
                            { preserveScroll: true },
                        )
                    }
                >
                    Previous
                </Button>
                <Button
                    variant="outline"
                    size="sm"
                    disabled={!page.next_page_url}
                    onClick={() =>
                        page.next_page_url &&
                        router.get(
                            page.next_page_url,
                            {},
                            { preserveScroll: true },
                        )
                    }
                >
                    Next
                </Button>
            </div>
        </div>
    );
}

export default function Audit({ tab, filters, events, logs }: Props) {
    const [search, setSearch] = useState(filters.search ?? '');
    const query = (patch: Record<string, string | undefined>) => ({
        ...filters,
        search: search || undefined,
        ...patch,
    });

    useEffect(() => {
        if (search === (filters.search ?? '')) {
            return;
        }

        const timer = setTimeout(
            () =>
                router.get(auditIndex().url, query({}), {
                    preserveState: true,
                    replace: true,
                }),
            300,
        );

        return () => clearTimeout(timer);
    });

    return (
        <>
            <Head title="Audit log" />
            <PageHeader
                title="Audit log"
                description="Every decision the agents made and every change an admin made, in one place."
                actions={
                    tab === 'endpoint' && (
                        <Button variant="outline" size="sm" asChild>
                            <a href={exportAudit({ query: query({}) }).url}>
                                <Download /> Export CSV
                            </a>
                        </Button>
                    )
                }
            />

            <div className="flex gap-1 border-b px-6">
                {(['endpoint', 'admin'] as const).map((t) => (
                    <Link
                        key={t}
                        href={auditIndex({ query: { tab: t } })}
                        className={cn(
                            '-mb-px border-b-2 px-3 py-2.5 text-sm font-medium transition-colors',
                            tab === t
                                ? 'border-foreground text-foreground'
                                : 'border-transparent text-muted-foreground hover:text-foreground',
                        )}
                    >
                        {t === 'endpoint'
                            ? 'Computer activity'
                            : 'Admin activity'}
                    </Link>
                ))}
            </div>

            {tab === 'endpoint' && events && (
                <>
                    <div className="flex flex-col gap-3 border-b px-6 py-3 sm:flex-row">
                        <div className="relative sm:w-80">
                            <Search className="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-muted-foreground" />
                            <Input
                                value={search}
                                onChange={(e) => setSearch(e.target.value)}
                                placeholder="File, user, hostname or SHA-256"
                                className="pl-9"
                                aria-label="Search events"
                            />
                        </div>
                        <NativeSelect
                            className="sm:w-44"
                            aria-label="Filter by result"
                            value={filters.action ?? ''}
                            onChange={(e) =>
                                router.get(
                                    auditIndex().url,
                                    query({
                                        action: e.target.value || undefined,
                                    }),
                                    { preserveState: true },
                                )
                            }
                        >
                            <option value="">All results</option>
                            <option value="blocked">Blocked</option>
                            <option value="allowed">Allowed</option>
                            <option value="learned">Learned</option>
                            <option value="detected">Detected</option>
                        </NativeSelect>
                    </div>
                    {events.data.length === 0 ? (
                        <EmptyState title="No events match" />
                    ) : (
                        <EventTable events={events.data} />
                    )}
                    <Pager page={events} />
                </>
            )}

            {tab === 'admin' && logs && (
                <>
                    {logs.data.length === 0 ? (
                        <EmptyState title="No admin activity yet" />
                    ) : (
                        <div className="overflow-x-auto">
                            <table className="w-full min-w-[720px] text-sm">
                                <thead>
                                    <tr className="border-b text-left text-xs text-muted-foreground">
                                        <th className="px-6 py-2.5 font-medium">
                                            When
                                        </th>
                                        <th className="px-3 py-2.5 font-medium">
                                            Who
                                        </th>
                                        <th className="px-3 py-2.5 font-medium">
                                            Action
                                        </th>
                                        <th className="px-3 py-2.5 font-medium">
                                            Subject
                                        </th>
                                        <th className="px-6 py-2.5 font-medium">
                                            Details
                                        </th>
                                    </tr>
                                </thead>
                                <tbody className="divide-y">
                                    {logs.data.map((l) => (
                                        <tr key={l.id} className="align-top">
                                            <td className="tabular px-6 py-2.5 whitespace-nowrap text-muted-foreground">
                                                {dateTime(l.created_at)}
                                            </td>
                                            <td className="px-3 py-2.5 whitespace-nowrap">
                                                {l.user}
                                            </td>
                                            <td className="px-3 py-2.5 font-mono text-xs whitespace-nowrap">
                                                {l.action}
                                            </td>
                                            <td className="px-3 py-2.5 whitespace-nowrap text-muted-foreground">
                                                {l.subject ?? '-'}
                                            </td>
                                            <td className="w-full max-w-0 px-6 py-2.5">
                                                <p
                                                    className="truncate font-mono text-xs text-muted-foreground"
                                                    title={
                                                        l.data
                                                            ? JSON.stringify(
                                                                  l.data,
                                                              )
                                                            : undefined
                                                    }
                                                >
                                                    {l.data
                                                        ? Object.entries(l.data)
                                                              .map(
                                                                  ([k, v]) =>
                                                                      `${k}=${String(v)}`,
                                                              )
                                                              .join('  ')
                                                        : '-'}
                                                </p>
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    )}
                    <Pager page={logs} />
                </>
            )}
        </>
    );
}

Audit.layout = {
    breadcrumbs: [{ title: 'Audit log', href: auditIndex() }],
};
