import { Head, Link, router } from '@inertiajs/react';
import { Search } from 'lucide-react';
import { useEffect, useState } from 'react';
import { ModeBadge, OsMark, StatusBadge } from '@/components/gk/badges';
import { NativeSelect } from '@/components/gk/native-select';
import { EmptyState, PageHeader } from '@/components/gk/page-header';
import { Input } from '@/components/ui/input';
import { osLabel, timeAgo } from '@/lib/format';
import { index as computersIndex, show } from '@/routes/computers';
import { index as groupsIndex } from '@/routes/groups';
import type { Computer, Option } from '@/types';

type Props = {
    computers: Computer[];
    groups: Option[];
    filters: { search: string; group: number | null };
};

export default function Computers({ computers, groups, filters }: Props) {
    const [search, setSearch] = useState(filters.search);

    useEffect(() => {
        if (search === filters.search) {
            return;
        }

        const timer = setTimeout(() => {
            router.get(
                computersIndex().url,
                {
                    search: search || undefined,
                    group: filters.group ?? undefined,
                },
                { preserveState: true, replace: true },
            );
        }, 250);

        return () => clearTimeout(timer);
    }, [search, filters.search, filters.group]);

    return (
        <>
            <Head title="Computers" />
            <PageHeader
                title="Computers"
                description={`${computers.length} enrolled. Open one to change its mode, move it to another group, or see what ran on it.`}
            />

            <div className="flex flex-col gap-3 border-b px-6 py-3 sm:flex-row">
                <div className="relative sm:w-72">
                    <Search className="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-muted-foreground" />
                    <Input
                        value={search}
                        onChange={(e) => setSearch(e.target.value)}
                        placeholder="Search hostname or user"
                        className="pl-9"
                        aria-label="Search computers"
                    />
                </div>
                <NativeSelect
                    className="sm:w-56"
                    aria-label="Filter by group"
                    value={filters.group ?? ''}
                    onChange={(e) =>
                        router.get(
                            computersIndex().url,
                            {
                                search: search || undefined,
                                group: e.target.value || undefined,
                            },
                            { preserveState: true },
                        )
                    }
                >
                    <option value="">All groups</option>
                    {groups.map((g) => (
                        <option key={g.id} value={g.id}>
                            {g.name}
                        </option>
                    ))}
                </NativeSelect>
            </div>

            {computers.length === 0 ? (
                <EmptyState
                    title={
                        filters.search || filters.group
                            ? 'No computers match'
                            : 'No computers enrolled yet'
                    }
                    description="Install the agent from a group's install command."
                >
                    <Link
                        href={groupsIndex()}
                        className="text-sm font-medium text-brand underline-offset-4 hover:underline"
                    >
                        Go to groups
                    </Link>
                </EmptyState>
            ) : (
                <div className="overflow-x-auto">
                    <table className="w-full min-w-[760px] text-sm">
                        <thead>
                            <tr className="border-b text-left text-xs text-muted-foreground">
                                <th className="px-6 py-2.5 font-medium">
                                    Computer
                                </th>
                                <th className="px-3 py-2.5 font-medium">
                                    Group
                                </th>
                                <th className="px-3 py-2.5 font-medium">
                                    Mode
                                </th>
                                <th className="px-3 py-2.5 font-medium">
                                    Status
                                </th>
                                <th className="px-3 py-2.5 font-medium">
                                    User
                                </th>
                                <th className="px-6 py-2.5 text-right font-medium">
                                    Last seen
                                </th>
                            </tr>
                        </thead>
                        <tbody className="divide-y">
                            {computers.map((c) => (
                                <tr
                                    key={c.id}
                                    className="cursor-pointer transition-colors hover:bg-accent/40"
                                    onClick={() => router.visit(show(c.id))}
                                >
                                    <td className="px-6 py-2.5">
                                        <Link
                                            href={show(c.id)}
                                            className="flex items-center gap-2.5"
                                            onClick={(e) => e.stopPropagation()}
                                        >
                                            <OsMark os={c.os} />
                                            <span className="font-medium">
                                                {c.hostname}
                                            </span>
                                            <span className="hidden text-xs text-muted-foreground xl:inline">
                                                {osLabel[c.os]} {c.os_version}
                                            </span>
                                        </Link>
                                    </td>
                                    <td className="px-3 py-2.5 text-muted-foreground">
                                        {c.group.name}
                                    </td>
                                    <td className="px-3 py-2.5">
                                        <ModeBadge mode={c.mode} />
                                    </td>
                                    <td className="px-3 py-2.5">
                                        <StatusBadge status={c.status} />
                                    </td>
                                    <td className="px-3 py-2.5 text-muted-foreground">
                                        {c.logged_in_user ?? '-'}
                                    </td>
                                    <td className="px-6 py-2.5 text-right whitespace-nowrap text-muted-foreground">
                                        {timeAgo(c.last_seen_at)}
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            )}
        </>
    );
}

Computers.layout = {
    breadcrumbs: [{ title: 'Computers', href: computersIndex() }],
};
