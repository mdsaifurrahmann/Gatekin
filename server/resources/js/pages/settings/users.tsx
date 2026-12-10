import { Form, Head, router, usePage } from '@inertiajs/react';
import { ShieldCheck, Trash2 } from 'lucide-react';
import UserController from '@/actions/App/Http/Controllers/Settings/UserController';
import Heading from '@/components/heading';
import { NativeSelect } from '@/components/gk/native-select';
import { Pill } from '@/components/gk/pill';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { destroy, index, update } from '@/routes/users';

type Role = 'owner' | 'admin' | 'approver' | 'auditor';

type User = {
    id: number;
    name: string;
    email: string;
    role: Role;
    two_factor: boolean;
    created_at: string | null;
    is_me: boolean;
};

const roleInfo: Record<Role, { label: string; description: string }> = {
    owner: {
        label: 'Owner',
        description: 'Everything, including users',
    },
    admin: {
        label: 'Admin',
        description: 'Policies, groups and computers',
    },
    approver: {
        label: 'Approver',
        description: 'Approves and rejects requests',
    },
    auditor: {
        label: 'Auditor',
        description: 'Read only',
    },
};

export default function Users({
    users,
    roles,
}: {
    users: User[];
    roles: Role[];
}) {
    const { errors } = usePage<{ errors: Record<string, string> }>().props;

    return (
        <>
            <Head title="Users" />
            <div className="space-y-6">
                <Heading
                    variant="small"
                    title="Users"
                    description="People who can sign in to this cockpit. Invited people get an email to set their own password."
                />

                <Form
                    {...UserController.store.form()}
                    options={{ preserveScroll: true }}
                    resetOnSuccess
                    className="space-y-3 rounded-lg border p-4"
                >
                    {({ processing, errors: formErrors }) => (
                        <>
                            <p className="text-sm font-medium">
                                Invite someone
                            </p>
                            <div className="grid gap-2 sm:grid-cols-[1fr_1fr_9rem]">
                                <div>
                                    <Input
                                        name="name"
                                        required
                                        placeholder="Name"
                                        aria-label="Name"
                                        autoComplete="off"
                                    />
                                    <InputError
                                        className="mt-1"
                                        message={formErrors.name}
                                    />
                                </div>
                                <div>
                                    <Input
                                        name="email"
                                        type="email"
                                        required
                                        placeholder="Email"
                                        aria-label="Email"
                                        autoComplete="off"
                                    />
                                    <InputError
                                        className="mt-1"
                                        message={formErrors.email}
                                    />
                                </div>
                                <NativeSelect
                                    name="role"
                                    defaultValue="approver"
                                    aria-label="Role"
                                >
                                    {roles.map((r) => (
                                        <option key={r} value={r}>
                                            {roleInfo[r].label}
                                        </option>
                                    ))}
                                </NativeSelect>
                            </div>
                            <div className="flex items-center justify-between gap-3">
                                <p className="text-xs text-muted-foreground">
                                    {roles
                                        .map(
                                            (r) =>
                                                `${roleInfo[r].label}: ${roleInfo[r].description.toLowerCase()}`,
                                        )
                                        .join(' · ')}
                                </p>
                                <Button size="sm" disabled={processing}>
                                    Send invite
                                </Button>
                            </div>
                        </>
                    )}
                </Form>

                <InputError message={errors.role ?? errors.user} />

                <ul className="divide-y rounded-lg border">
                    {users.map((u) => (
                        <li
                            key={u.id}
                            className="flex flex-wrap items-center gap-3 px-4 py-3"
                        >
                            <div className="min-w-0 flex-1">
                                <p className="flex items-center gap-2 truncate text-sm font-medium">
                                    {u.name}
                                    {u.is_me && <Pill>You</Pill>}
                                    {u.two_factor && (
                                        <span
                                            title="Two-factor authentication is on"
                                            className="text-allow"
                                        >
                                            <ShieldCheck className="size-4" />
                                        </span>
                                    )}
                                </p>
                                <p className="truncate text-xs text-muted-foreground">
                                    {u.email}
                                </p>
                            </div>
                            <NativeSelect
                                value={u.role}
                                aria-label={`Role of ${u.name}`}
                                className="w-32"
                                onChange={(e) =>
                                    router.patch(
                                        update(u.id).url,
                                        { role: e.target.value },
                                        { preserveScroll: true },
                                    )
                                }
                            >
                                {roles.map((r) => (
                                    <option key={r} value={r}>
                                        {roleInfo[r].label}
                                    </option>
                                ))}
                            </NativeSelect>
                            <Button
                                variant="ghost"
                                size="icon"
                                className="text-muted-foreground"
                                disabled={u.is_me}
                                aria-label={`Remove ${u.name}`}
                                onClick={() => {
                                    if (
                                        window.confirm(
                                            `Remove ${u.name}? They are signed out and can no longer sign in.`,
                                        )
                                    ) {
                                        router.delete(destroy(u.id).url, {
                                            preserveScroll: true,
                                        });
                                    }
                                }}
                            >
                                <Trash2 className="size-4" />
                            </Button>
                        </li>
                    ))}
                </ul>
            </div>
        </>
    );
}

Users.layout = {
    breadcrumbs: [{ title: 'Users', href: index() }],
};
