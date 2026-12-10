import { Head, router, usePage } from '@inertiajs/react';
import { EmptyState, PageHeader, Section } from '@/components/gk/page-header';
import { Pill } from '@/components/gk/pill';
import { Button } from '@/components/ui/button';
import { bytes, dateTime, shortHash } from '@/lib/format';
import { index as releasesIndex, update } from '@/routes/releases';
import type { Auth } from '@/types';

type Release = {
    id: number;
    version: string;
    platform: string;
    sha256: string;
    size: number;
    active: boolean;
    created_at: string | null;
    computers: number;
};

const platformLabel: Record<string, string> = {
    'macos-aarch64': 'macOS (Apple silicon)',
    'macos-x86_64': 'macOS (Intel)',
    'windows-x86_64': 'Windows (x64)',
};

export default function ReleasesIndex({
    releases,
    keyConfigured,
}: {
    releases: Release[];
    keyConfigured: boolean;
}) {
    const { auth } = usePage<{ auth: Auth }>().props;

    return (
        <>
            <Head title="Agent releases" />
            <PageHeader
                title="Agent releases"
                description="Agents update themselves to the newest active release for their platform. Each binary is signed with the release key, verified by the agent before it is installed, and rolled back if it does not check in within a minute."
            />
            <div className="space-y-6 p-6">
                {!keyConfigured && (
                    <p className="rounded-lg border border-pending/40 bg-pending-soft px-4 py-3 text-sm text-pending">
                        GATEKIN_RELEASE_PUBLIC_KEY is not set, so new releases
                        cannot be published. Run php artisan gatekin:release-key
                        where you build agents.
                    </p>
                )}
                <Section
                    title="Releases"
                    description="Publish with php artisan gatekin:release <binary> --agent-version=… --platform=… --signature=…"
                >
                    {releases.length === 0 ? (
                        <EmptyState
                            title="No releases yet"
                            description="Agents stay on the version they were installed with."
                        />
                    ) : (
                        <ul className="divide-y">
                            {releases.map((r) => (
                                <li
                                    key={r.id}
                                    className="flex flex-wrap items-center gap-x-4 gap-y-2 px-4 py-3"
                                >
                                    <div className="min-w-0 flex-1">
                                        <p className="text-sm font-medium">
                                            {r.version}
                                            <span className="ml-2 font-normal text-muted-foreground">
                                                {platformLabel[r.platform] ??
                                                    r.platform}
                                            </span>
                                        </p>
                                        <p className="truncate text-xs text-muted-foreground">
                                            {bytes(r.size)} ·{' '}
                                            <span className="font-mono">
                                                {shortHash(r.sha256)}
                                            </span>{' '}
                                            · {dateTime(r.created_at)}
                                            {r.computers > 0 &&
                                                ` · running on ${r.computers} ${r.computers === 1 ? 'computer' : 'computers'}`}
                                        </p>
                                    </div>
                                    <Pill tone={r.active ? 'allow' : 'neutral'}>
                                        {r.active ? 'Rolling out' : 'Paused'}
                                    </Pill>
                                    {auth.can.manage && (
                                        <Button
                                            size="sm"
                                            variant="outline"
                                            className="w-20"
                                            onClick={() =>
                                                router.patch(
                                                    update(r.id).url,
                                                    { active: !r.active },
                                                    { preserveScroll: true },
                                                )
                                            }
                                        >
                                            {r.active ? 'Pause' : 'Resume'}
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

ReleasesIndex.layout = {
    breadcrumbs: [{ title: 'Agent releases', href: releasesIndex() }],
};
