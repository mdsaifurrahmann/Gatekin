import { Head, Link } from '@inertiajs/react';
import { OsMark } from '@/components/gk/badges';
import { HardeningMark } from '@/components/gk/hardening-mark';
import { EmptyState, PageHeader } from '@/components/gk/page-header';
import { show as computerShow } from '@/routes/computers';
import { index as hardeningIndex } from '@/routes/hardening';
import type { Computer } from '@/types';

type Check = {
    key: string;
    label: string;
    mac: string;
    windows: string;
};

type Row = Pick<Computer, 'id' | 'hostname' | 'os'> & {
    results: Record<string, boolean | null>;
    reported: boolean;
};

export default function HardeningIndex({
    checks,
    computers,
}: {
    checks: Check[];
    computers: Row[];
}) {
    const failing = (key: string) =>
        computers.filter((c) => c.results[key] === false).length;

    return (
        <>
            <Head title="Hardening" />
            <PageHeader
                title="Hardening"
                description="Operating system settings that keep allowlisting effective. Agents check them every 15 minutes and report changes."
            />
            {computers.length === 0 ? (
                <EmptyState title="No computers yet" />
            ) : (
                <div className="overflow-x-auto">
                    <table className="w-full min-w-[760px] text-sm">
                        <thead>
                            <tr className="border-b text-left text-xs text-muted-foreground">
                                <th className="px-6 py-2.5 font-medium">
                                    Computer
                                </th>
                                {checks.map((c) => (
                                    <th
                                        key={c.key}
                                        className="px-3 py-2.5 font-medium"
                                        title={`macOS: ${c.mac}. Windows: ${c.windows}.`}
                                    >
                                        {c.label}
                                        {failing(c.key) > 0 && (
                                            <span className="ml-1.5 text-deny">
                                                {failing(c.key)}
                                            </span>
                                        )}
                                    </th>
                                ))}
                            </tr>
                        </thead>
                        <tbody className="divide-y">
                            {computers.map((c) => (
                                <tr key={c.id} className="hover:bg-accent/40">
                                    <td className="px-6 py-2.5">
                                        <Link
                                            href={computerShow(c.id)}
                                            className="flex items-center gap-2.5 font-medium"
                                        >
                                            <OsMark os={c.os} />
                                            {c.hostname}
                                        </Link>
                                    </td>
                                    {c.reported ? (
                                        checks.map((check) => (
                                            <td
                                                key={check.key}
                                                className="px-3 py-2.5"
                                            >
                                                <HardeningMark
                                                    value={c.results[check.key]}
                                                />
                                            </td>
                                        ))
                                    ) : (
                                        <td
                                            colSpan={checks.length}
                                            className="px-3 py-2.5 text-xs text-muted-foreground"
                                        >
                                            Not reported yet
                                        </td>
                                    )}
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            )}
        </>
    );
}

HardeningIndex.layout = {
    breadcrumbs: [{ title: 'Hardening', href: hardeningIndex() }],
};
