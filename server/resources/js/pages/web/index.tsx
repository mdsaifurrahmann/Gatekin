import { Form, Head, Link, router, usePage } from '@inertiajs/react';
import { Trash2 } from 'lucide-react';
import WebController from '@/actions/App/Http/Controllers/WebController';
import { NativeSelect } from '@/components/gk/native-select';
import { EmptyState, PageHeader, Section } from '@/components/gk/page-header';
import { Pill } from '@/components/gk/pill';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { timeAgo } from '@/lib/format';
import { show as computerShow } from '@/routes/computers';
import { index as webIndex } from '@/routes/web';
import { update as updateCategory } from '@/routes/web/categories';
import { destroy as destroyRule } from '@/routes/web/rules';
import type { Auth } from '@/types';

type Category = {
    slug: string;
    name: string;
    description: string;
    count: number;
};

type Rule = {
    id: number;
    domain: string;
    effect: 'allow' | 'deny';
    group: string | null;
};

type Group = { id: number; name: string };

type Block = {
    id: number;
    domain: string | null;
    query: string | null;
    username: string | null;
    occurred_at: string;
    computer: { id: number; hostname: string };
};

export default function WebIndex({
    categories,
    groups,
    enabled,
    rules,
    blocks,
}: {
    categories: Category[];
    groups: Group[];
    enabled: string[];
    rules: Rule[];
    blocks: Block[];
}) {
    const { auth } = usePage<{ auth: Auth }>().props;
    const on = new Set(enabled);
    const columns: { id: number | null; name: string }[] = [
        { id: null, name: 'Everyone' },
        ...groups,
    ];

    const toggle = (slug: string, groupId: number | null, value: boolean) =>
        router.put(
            updateCategory(slug).url,
            { group_id: groupId, enabled: value },
            { preserveScroll: true },
        );

    return (
        <>
            <Head title="Web" />
            <PageHeader
                title="Web"
                description="Block websites on managed computers. Agents write the list into the hosts file, put it back if someone edits it, and turn off DNS-over-HTTPS in Chrome, Edge and Firefox so browsers respect it."
            />
            <div className="space-y-6 p-6">
                <Section
                    title="Categories"
                    description="Curated domain lists. Blocking for Everyone covers every group."
                >
                    <div className="overflow-x-auto">
                        <table className="w-full text-sm">
                            <thead>
                                <tr className="border-b text-left text-xs text-muted-foreground">
                                    <th className="px-4 py-2.5 font-medium">
                                        Category
                                    </th>
                                    {columns.map((c) => (
                                        <th
                                            key={c.id ?? 'all'}
                                            className="w-28 px-3 py-2.5 text-center font-medium"
                                        >
                                            {c.name}
                                        </th>
                                    ))}
                                </tr>
                            </thead>
                            <tbody className="divide-y">
                                {categories.map((cat) => {
                                    const everyone = on.has(`all:${cat.slug}`);

                                    return (
                                        <tr key={cat.slug}>
                                            <td className="px-4 py-3">
                                                <p className="font-medium">
                                                    {cat.name}
                                                </p>
                                                <p className="text-xs text-muted-foreground">
                                                    {cat.description}{' '}
                                                    {cat.count} domains.
                                                </p>
                                            </td>
                                            {columns.map((c) => {
                                                const own = on.has(
                                                    `${c.id ?? 'all'}:${cat.slug}`,
                                                );
                                                const inherited =
                                                    c.id !== null && everyone;

                                                return (
                                                    <td
                                                        key={c.id ?? 'all'}
                                                        className="px-3 py-3 text-center"
                                                    >
                                                        <Checkbox
                                                            aria-label={`Block ${cat.name} for ${c.name}`}
                                                            title={
                                                                inherited
                                                                    ? 'Blocked for everyone'
                                                                    : undefined
                                                            }
                                                            checked={
                                                                own || inherited
                                                            }
                                                            disabled={
                                                                !auth.can
                                                                    .manage ||
                                                                inherited
                                                            }
                                                            onCheckedChange={(
                                                                v,
                                                            ) =>
                                                                toggle(
                                                                    cat.slug,
                                                                    c.id,
                                                                    v === true,
                                                                )
                                                            }
                                                        />
                                                    </td>
                                                );
                                            })}
                                        </tr>
                                    );
                                })}
                            </tbody>
                        </table>
                    </div>
                </Section>

                <Section
                    title="Custom domains"
                    description="Block extra sites, or allow a site that a category blocks. Subdomains other than www need their own entry."
                >
                    {auth.can.manage && (
                        <Form
                            {...WebController.store.form()}
                            options={{ preserveScroll: true }}
                            resetOnSuccess={['domain']}
                            className="flex flex-wrap items-start gap-2 border-b px-4 py-3"
                        >
                            {({ processing, errors }) => (
                                <>
                                    <div className="min-w-56 flex-1">
                                        <Input
                                            name="domain"
                                            required
                                            placeholder="example.com"
                                            aria-label="Domain"
                                        />
                                        <InputError
                                            className="mt-1"
                                            message={errors.domain}
                                        />
                                    </div>
                                    <NativeSelect
                                        name="effect"
                                        defaultValue="deny"
                                        aria-label="Effect"
                                        className="w-28"
                                    >
                                        <option value="deny">Block</option>
                                        <option value="allow">Allow</option>
                                    </NativeSelect>
                                    <NativeSelect
                                        name="group_id"
                                        defaultValue=""
                                        aria-label="Applies to"
                                        className="w-40"
                                    >
                                        <option value="">Everyone</option>
                                        {groups.map((g) => (
                                            <option key={g.id} value={g.id}>
                                                {g.name}
                                            </option>
                                        ))}
                                    </NativeSelect>
                                    <Button disabled={processing}>Add</Button>
                                </>
                            )}
                        </Form>
                    )}
                    {rules.length === 0 ? (
                        <EmptyState title="No custom domains" />
                    ) : (
                        <ul className="divide-y">
                            {rules.map((r) => (
                                <li
                                    key={r.id}
                                    className="flex items-center gap-3 px-4 py-2.5"
                                >
                                    <span className="min-w-0 flex-1 truncate font-mono text-sm">
                                        {r.domain}
                                    </span>
                                    <span className="text-xs text-muted-foreground">
                                        {r.group ?? 'Everyone'}
                                    </span>
                                    <Pill
                                        tone={
                                            r.effect === 'deny'
                                                ? 'deny'
                                                : 'allow'
                                        }
                                        className="w-14 justify-center"
                                    >
                                        {r.effect === 'deny'
                                            ? 'Block'
                                            : 'Allow'}
                                    </Pill>
                                    {auth.can.manage && (
                                        <Button
                                            size="icon"
                                            variant="ghost"
                                            className="size-7"
                                            aria-label={`Remove ${r.domain}`}
                                            onClick={() =>
                                                router.delete(
                                                    destroyRule(r.id).url,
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

                <Section
                    title="Recent blocks"
                    description="Lookups the agent's DNS resolver refused. Repeats from one computer are counted once a minute."
                >
                    {blocks.length === 0 ? (
                        <EmptyState
                            title="Nothing blocked yet"
                            description="Blocked lookups show up here as soon as an agent refuses one."
                        />
                    ) : (
                        <ul className="divide-y">
                            {blocks.map((b) => (
                                <li
                                    key={b.id}
                                    className="flex items-center gap-3 px-4 py-2.5"
                                >
                                    <div className="min-w-0 flex-1">
                                        <p className="truncate text-sm font-medium">
                                            {b.query ?? b.domain}
                                        </p>
                                        <p className="truncate text-xs text-muted-foreground">
                                            {b.query !== b.domain &&
                                                `Matches ${b.domain} · `}
                                            <Link
                                                href={computerShow(
                                                    b.computer.id,
                                                )}
                                                className="hover:underline"
                                            >
                                                {b.computer.hostname}
                                            </Link>
                                            {b.username && ` · ${b.username}`}
                                        </p>
                                    </div>
                                    <span className="tabular text-xs whitespace-nowrap text-muted-foreground">
                                        {timeAgo(b.occurred_at)}
                                    </span>
                                </li>
                            ))}
                        </ul>
                    )}
                </Section>
            </div>
        </>
    );
}

WebIndex.layout = {
    breadcrumbs: [{ title: 'Web', href: webIndex() }],
};
