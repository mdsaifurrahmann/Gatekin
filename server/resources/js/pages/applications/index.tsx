import { Head, router, usePage } from '@inertiajs/react';
import { PageHeader, Section } from '@/components/gk/page-header';
import { Pill } from '@/components/gk/pill';
import { Button } from '@/components/ui/button';
import { index as applicationsIndex, update } from '@/routes/applications';
import type { Auth } from '@/types';

type App = {
    slug: string;
    name: string;
    category: string;
    publishers: string[];
    allowed: boolean;
    computers: number;
};

export default function Applications({ apps }: { apps: App[] }) {
    const { auth } = usePage<{ auth: Auth }>().props;
    const categories = [...new Set(apps.map((a) => a.category))];

    return (
        <>
            <Head title="Applications" />
            <PageHeader
                title="Applications"
                description="Well-known apps from the community catalog. Allowing one trusts its publisher everywhere, so every version and update runs without a request. Apps from the same publisher share one rule."
            />
            <div className="space-y-6 p-6">
                {categories.map((category) => (
                    <Section key={category} title={category}>
                        <ul className="divide-y">
                            {apps
                                .filter((a) => a.category === category)
                                .map((a) => (
                                    <li
                                        key={a.slug}
                                        className="flex items-center gap-4 px-4 py-3"
                                    >
                                        <div className="min-w-0 flex-1">
                                            <p className="text-sm font-medium">
                                                {a.name}
                                            </p>
                                            <p className="truncate text-xs text-muted-foreground">
                                                {a.publishers.join(' · ')}
                                                {a.computers > 0 &&
                                                    ` · on ${a.computers} ${a.computers === 1 ? 'computer' : 'computers'}`}
                                            </p>
                                        </div>
                                        {a.allowed && (
                                            <Pill tone="allow">
                                                Allowed everywhere
                                            </Pill>
                                        )}
                                        {auth.can.manage && (
                                            <Button
                                                size="sm"
                                                variant={
                                                    a.allowed
                                                        ? 'outline'
                                                        : 'default'
                                                }
                                                className="w-20"
                                                onClick={() =>
                                                    router.put(
                                                        update(a.slug).url,
                                                        { allowed: !a.allowed },
                                                        {
                                                            preserveScroll: true,
                                                        },
                                                    )
                                                }
                                            >
                                                {a.allowed ? 'Remove' : 'Allow'}
                                            </Button>
                                        )}
                                    </li>
                                ))}
                        </ul>
                    </Section>
                ))}
            </div>
        </>
    );
}

Applications.layout = {
    breadcrumbs: [{ title: 'Applications', href: applicationsIndex() }],
};
