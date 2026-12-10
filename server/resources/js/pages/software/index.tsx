import { Form, Head, Link, router, usePage } from '@inertiajs/react';
import { Search } from 'lucide-react';
import { useEffect, useState } from 'react';
import SoftwareController from '@/actions/App/Http/Controllers/SoftwareController';
import { OsMark } from '@/components/gk/badges';
import { EmptyState, PageHeader, Section } from '@/components/gk/page-header';
import { Pill } from '@/components/gk/pill';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { timeAgo } from '@/lib/format';
import { cn } from '@/lib/utils';
import { show as computerShow } from '@/routes/computers';
import { index as softwareIndex } from '@/routes/software';
import type { Auth, Computer } from '@/types';

type VersionSummary = {
    newest: string | null;
    minimum: string | null;
    behind: number;
    below_minimum: number;
};

type App = VersionSummary & {
    name: string;
    publisher: string | null;
    computers: number;
    versions: number;
};

type Install = {
    computer: Pick<Computer, 'id' | 'hostname' | 'os'>;
    version: string | null;
    status: 'behind' | 'below_minimum' | null;
    path: string | null;
    first_seen_at: string;
};

type Change = {
    id: number;
    type: 'install.detected' | 'install.updated' | 'install.removed';
    name: string | null;
    version: string | null;
    previous_version: string | null;
    approved?: boolean | null;
    path: string | null;
    occurred_at: string;
    computer: Pick<Computer, 'id' | 'hostname'> | null;
};

const changeLabel: Record<Change['type'], string> = {
    'install.detected': 'Installed',
    'install.updated': 'Updated',
    'install.removed': 'Removed',
};

const changeTone: Record<Change['type'], 'allow' | 'info' | 'neutral'> = {
    'install.detected': 'allow',
    'install.updated': 'info',
    'install.removed': 'neutral',
};

type Props = {
    apps: App[];
    installs: Install[];
    selected: VersionSummary | null;
    changes: Change[];
    filters: { search: string; name: string };
    reporting: number;
};

export default function SoftwareIndex({
    apps,
    installs,
    selected,
    changes,
    filters,
    reporting,
}: Props) {
    const { auth } = usePage<{ auth: Auth }>().props;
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
                                        <td className="tabular px-3 py-2.5 text-right whitespace-nowrap text-muted-foreground">
                                            {a.below_minimum > 0 ? (
                                                <Pill
                                                    tone="deny"
                                                    className="mr-2"
                                                >
                                                    {a.below_minimum} outdated
                                                </Pill>
                                            ) : (
                                                a.behind > 0 && (
                                                    <Pill
                                                        tone="pending"
                                                        className="mr-2"
                                                    >
                                                        {a.behind} behind
                                                    </Pill>
                                                )
                                            )}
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
                                description={`Installed on ${installs.length} ${installs.length === 1 ? 'computer' : 'computers'}${selected?.newest ? ` · newest ${selected.newest}` : ''}`}
                            >
                                {auth.can.manage && (
                                    <Form
                                        key={filters.name}
                                        {...SoftwareController.minimum.form()}
                                        options={{ preserveScroll: true }}
                                        className="flex flex-wrap items-start gap-2 border-b px-4 py-3"
                                    >
                                        {({ processing, errors }) => (
                                            <>
                                                <input
                                                    type="hidden"
                                                    name="name"
                                                    value={filters.name}
                                                />
                                                <div className="min-w-40 flex-1">
                                                    <Input
                                                        name="min_version"
                                                        defaultValue={
                                                            selected?.minimum ??
                                                            ''
                                                        }
                                                        placeholder="Minimum version"
                                                        aria-label="Minimum version"
                                                        className="font-mono"
                                                    />
                                                    <InputError
                                                        className="mt-1"
                                                        message={
                                                            errors.min_version
                                                        }
                                                    />
                                                </div>
                                                <Button
                                                    size="sm"
                                                    variant="outline"
                                                    className="h-9"
                                                    disabled={processing}
                                                >
                                                    Save
                                                </Button>
                                            </>
                                        )}
                                    </Form>
                                )}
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
                                                {i.status && (
                                                    <Pill
                                                        tone={
                                                            i.status ===
                                                            'below_minimum'
                                                                ? 'deny'
                                                                : 'pending'
                                                        }
                                                    >
                                                        {i.status ===
                                                        'below_minimum'
                                                            ? 'Outdated'
                                                            : 'Behind'}
                                                    </Pill>
                                                )}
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
            {changes.length > 0 && (
                <div className="border-t p-6">
                    <Section
                        title="Recent changes"
                        description={
                            filters.name
                                ? `Installs, updates and removals of ${filters.name}`
                                : 'Every install, update and removal, whether or not the app was allowed to run'
                        }
                    >
                        <ul className="divide-y">
                            {changes.map((c) => (
                                <li
                                    key={c.id}
                                    className="flex items-center gap-3 px-4 py-2.5"
                                >
                                    <Pill
                                        tone={changeTone[c.type]}
                                        className="w-[4.5rem] justify-center"
                                    >
                                        {changeLabel[c.type]}
                                    </Pill>
                                    <div className="min-w-0 flex-1">
                                        <p className="truncate text-sm font-medium">
                                            {c.name ?? '-'}
                                            <span className="ml-2 font-mono text-xs font-normal text-muted-foreground">
                                                {c.previous_version
                                                    ? `${c.previous_version} → ${c.version ?? '?'}`
                                                    : c.version}
                                            </span>
                                            {c.approved === false && (
                                                <Pill
                                                    tone="deny"
                                                    className="ml-2 align-middle"
                                                >
                                                    Not approved
                                                </Pill>
                                            )}
                                        </p>
                                        <p
                                            className="hidden truncate text-xs text-muted-foreground sm:block"
                                            title={c.path ?? undefined}
                                        >
                                            {c.path ?? ''}
                                        </p>
                                        <p className="truncate text-xs text-muted-foreground sm:hidden">
                                            {c.computer?.hostname} ·{' '}
                                            {timeAgo(c.occurred_at)}
                                        </p>
                                    </div>
                                    {c.computer && (
                                        <Link
                                            href={computerShow(c.computer.id)}
                                            className="hidden text-sm whitespace-nowrap hover:underline sm:block"
                                        >
                                            {c.computer.hostname}
                                        </Link>
                                    )}
                                    <span className="tabular hidden w-24 text-right text-xs whitespace-nowrap text-muted-foreground sm:block">
                                        {timeAgo(c.occurred_at)}
                                    </span>
                                </li>
                            ))}
                        </ul>
                    </Section>
                </div>
            )}
        </>
    );
}

SoftwareIndex.layout = {
    breadcrumbs: [{ title: 'Software', href: softwareIndex() }],
};
