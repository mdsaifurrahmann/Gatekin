import { Head, Link, router } from '@inertiajs/react';
import { Search } from 'lucide-react';
import { useEffect, useState } from 'react';
import { OsMark } from '@/components/gk/badges';
import { EmptyState, PageHeader, Section } from '@/components/gk/page-header';
import { Input } from '@/components/ui/input';
import { timeAgo } from '@/lib/format';
import { cn } from '@/lib/utils';
import { show as computerShow } from '@/routes/computers';
import { index as softwareIndex } from '@/routes/software';
import type { Computer } from '@/types';

type App = {
    name: string;
    publisher: string | null;
    computers: number;
    versions: number;
};

type Install = {
    computer: Pick<Computer, 'id' | 'hostname' | 'os'>;
    version: string | null;
    path: string | null;
    first_seen_at: string;
};

type Props = {
    apps: App[];
    installs: Install[];
    filters: { search: string; name: string };
    reporting: number;
};

export default function SoftwareIndex({
    apps,
    installs,
    filters,
    reporting,
}: Props) {
    const [search, setSearch] = useState(filters.search);

    const visit = (query: { search?: string; name?: string }) =>
        router.get(
            softwareIndex().url,
            {
                search: query.search || undefined,
                name: query.name || undefined,
            },
            { preserveState: true, preserveScroll: true, replace: true },
        );

    useEffect(() => {
        if (search === filters.search) {
            return;
        }

        const timer = setTimeout(() => visit({ search }), 250);

        return () => clearTimeout(timer);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [search, filters.search]);

    return (
        <>
            <Head title="Software" />
            <PageHeader
                title="Software"
                description={`Installed applications reported by ${reporting} ${reporting === 1 ? 'computer' : 'computers'}. Agents send their list daily and whenever it changes.`}
            />

            <div className="border-b px-6 py-3">
                <div className="relative sm:w-72">
                    <Search className="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-muted-foreground" />
                    <Input
                        value={search}
                        onChange={(e) => setSearch(e.target.value)}
                        placeholder="Search app or publisher"
                        className="pl-9"
                        aria-label="Search software"
                    />
                </div>
            </div>

            {apps.length === 0 ? (
                <EmptyState
                    title={
                        filters.search
                            ? 'No software matches'
                            : 'No inventory yet'
                    }
                    description="Inventory appears a few minutes after an agent syncs."
                />
            ) : (
                <div className="grid xl:grid-cols-[minmax(0,1fr)_420px]">
                    <div className="overflow-x-auto">
                        <table className="w-full min-w-[560px] text-sm">
                            <thead>
                                <tr className="border-b text-left text-xs text-muted-foreground">
                                    <th className="px-6 py-2.5 font-medium">
                                        Application
                                    </th>
                                    <th className="px-3 py-2.5 font-medium">
                                        Publisher
                                    </th>
                                    <th className="px-3 py-2.5 text-right font-medium">
                                        Versions
                                    </th>
                                    <th className="px-6 py-2.5 text-right font-medium">
                                        Computers
                                    </th>
                                </tr>
                            </thead>
                            <tbody className="divide-y">
                                {apps.map((a) => (
                                    <tr
                                        key={a.name}
                                        className={cn(
                                            'cursor-pointer transition-colors hover:bg-accent/40',
                                            filters.name === a.name &&
                                                'bg-accent/60',
                                        )}
                                        onClick={() =>
                                            visit({
                                                search: filters.search,
                                                name:
                                                    filters.name === a.name
                                                        ? ''
                                                        : a.name,
                                            })
                                        }
                                    >
                                        <td className="px-6 py-2.5 font-medium">
                                            {a.name}
                                        </td>
                                        <td className="px-3 py-2.5 text-muted-foreground">
                                            {a.publisher ?? '-'}
                                        </td>
                                        <td className="tabular px-3 py-2.5 text-right text-muted-foreground">
                                            {a.versions}
                                        </td>
                                        <td className="tabular px-6 py-2.5 text-right">
                                            {a.computers}
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>

                    {filters.name && (
                        <div className="border-t p-6 xl:border-t-0 xl:border-l">
                            <Section
                                title={filters.name}
                                description={`Installed on ${installs.length} ${installs.length === 1 ? 'computer' : 'computers'}`}
                            >
                                <ul className="divide-y">
                                    {installs.map((i) => (
                                        <li key={i.computer.id}>
                                            <Link
                                                href={computerShow(
                                                    i.computer.id,
                                                )}
                                                className="flex items-center gap-3 px-4 py-2.5 hover:bg-accent/40"
                                            >
                                                <OsMark os={i.computer.os} />
                                                <div className="min-w-0 flex-1">
                                                    <p className="truncate text-sm font-medium">
                                                        {i.computer.hostname}
                                                    </p>
                                                    <p className="truncate text-xs text-muted-foreground">
                                                        First seen{' '}
                                                        {timeAgo(
                                                            i.first_seen_at,
                                                        ).toLowerCase()}
                                                    </p>
                                                </div>
                                                <span className="font-mono text-xs text-muted-foreground">
                                                    {i.version ?? '-'}
                                                </span>
                                            </Link>
                                        </li>
                                    ))}
                                </ul>
                            </Section>
                        </div>
                    )}
                </div>
            )}
        </>
    );
}

SoftwareIndex.layout = {
    breadcrumbs: [{ title: 'Software', href: softwareIndex() }],
};
