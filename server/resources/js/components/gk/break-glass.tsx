import { Form, router } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import { CopyField } from '@/components/gk/copy-field';
import { NativeSelect } from '@/components/gk/native-select';
import { Section } from '@/components/gk/page-header';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { unlock } from '@/routes/computers';

type Issued = { code: string; minutes: number; challenge: string };

const lengths = [15, 30, 60, 120, 240];

function label(minutes: number): string {
    return minutes < 60
        ? `${minutes} minutes`
        : `${minutes / 60} ${minutes === 60 ? 'hour' : 'hours'}`;
}

/**
 * Offline emergency unlock: the computer shows a challenge, IT enters it here
 * and reads back the response. Every response issued is audited.
 */
export function BreakGlass({
    computerId,
    os,
}: {
    computerId: number;
    os: string;
}) {
    const [issued, setIssued] = useState<Issued | null>(null);

    useEffect(
        () =>
            router.on('flash', (event) => {
                const data = (event as CustomEvent).detail?.flash?.unlock as
                    | Issued
                    | undefined;

                if (data) {
                    setIssued(data);
                }
            }),
        [],
    );

    const command =
        os === 'windows'
            ? '& "C:\\Program Files\\Gatekin\\gatekin.exe" unlock'
            : 'sudo /Library/Gatekin/bin/gatekin unlock';

    return (
        <Section title="Emergency unlock">
            <div className="space-y-4 p-4">
                <p className="text-xs text-muted-foreground">
                    For when the computer is offline and someone must run an app
                    now. They run this command and read you the challenge it
                    prints. Apps then run without approval for the time you
                    choose, and every launch is still logged.
                </p>
                <CopyField value={command} label="unlock command" />
                <Form
                    {...unlock.form(computerId)}
                    options={{ preserveScroll: true }}
                    resetOnSuccess
                    className="space-y-3"
                >
                    {({ processing, errors }) => (
                        <>
                            <div className="grid grid-cols-[1fr_auto] gap-2">
                                <div className="grid gap-1.5">
                                    <Label htmlFor="challenge">Challenge</Label>
                                    <Input
                                        id="challenge"
                                        name="challenge"
                                        required
                                        placeholder="K7QF-2M9X"
                                        autoComplete="off"
                                        className="font-mono uppercase"
                                    />
                                </div>
                                <div className="grid gap-1.5">
                                    <Label htmlFor="minutes">Unlock for</Label>
                                    <NativeSelect
                                        id="minutes"
                                        name="minutes"
                                        defaultValue="30"
                                        className="w-32"
                                    >
                                        {lengths.map((m) => (
                                            <option key={m} value={m}>
                                                {label(m)}
                                            </option>
                                        ))}
                                    </NativeSelect>
                                </div>
                            </div>
                            <InputError message={errors.challenge} />
                            <div className="grid gap-1.5">
                                <Label htmlFor="reason">Reason</Label>
                                <Input
                                    id="reason"
                                    name="reason"
                                    required
                                    placeholder="Client demo, no network on site"
                                />
                                <InputError message={errors.reason} />
                            </div>
                            <Button
                                variant="outline"
                                size="sm"
                                disabled={processing}
                            >
                                Get response
                            </Button>
                        </>
                    )}
                </Form>
                {issued && (
                    <div className="space-y-1.5 rounded-md border bg-muted/40 p-3">
                        <p className="text-xs text-muted-foreground">
                            Response for {issued.challenge}, unlocks for{' '}
                            {label(issued.minutes)}. Read it back or send:
                        </p>
                        <CopyField
                            value={`${command} --code ${issued.code}`}
                            label="unlock response"
                        />
                    </div>
                )}
            </div>
        </Section>
    );
}
