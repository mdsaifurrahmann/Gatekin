import { Head, router } from '@inertiajs/react';
import { BellOff, BellRing } from 'lucide-react';
import { useEffect, useState } from 'react';
import Heading from '@/components/heading';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Label } from '@/components/ui/label';
import {
    edit,
    subscribe,
    test,
    unsubscribe,
    update,
} from '@/routes/notifications';

type Props = {
    notifyEmail: boolean;
    canApprove: boolean;
    push: { configured: boolean; publicKey: string | null; devices: number };
};

type PushState =
    | 'loading'
    | 'unsupported'
    | 'unconfigured'
    | 'denied'
    | 'off'
    | 'on';

function urlBase64ToUint8Array(value: string): Uint8Array<ArrayBuffer> {
    const padded = (value + '='.repeat((4 - (value.length % 4)) % 4))
        .replace(/-/g, '+')
        .replace(/_/g, '/');
    const raw = atob(padded);
    const bytes = new Uint8Array(new ArrayBuffer(raw.length));

    for (let i = 0; i < raw.length; i++) {
        bytes[i] = raw.charCodeAt(i);
    }

    return bytes;
}

function pushSupported() {
    return (
        typeof window !== 'undefined' &&
        window.isSecureContext &&
        'serviceWorker' in navigator &&
        'PushManager' in window &&
        'Notification' in window
    );
}

async function currentSubscription() {
    const registration = await navigator.serviceWorker.getRegistration('/');

    return (await registration?.pushManager.getSubscription()) ?? null;
}

function BrowserPush({ push }: { push: Props['push'] }) {
    const [state, setState] = useState<PushState>('loading');
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState<string | null>(null);

    useEffect(() => {
        if (!pushSupported()) {
            setState('unsupported');

            return;
        }

        if (!push.configured || !push.publicKey) {
            setState('unconfigured');

            return;
        }

        if (Notification.permission === 'denied') {
            setState('denied');

            return;
        }

        void currentSubscription().then((s) => setState(s ? 'on' : 'off'));
    }, [push.configured, push.publicKey]);

    const turnOn = async () => {
        if (!push.publicKey) {
            return;
        }

        setBusy(true);
        setError(null);

        try {
            const permission = await Notification.requestPermission();

            if (permission !== 'granted') {
                setState(permission === 'denied' ? 'denied' : 'off');

                return;
            }

            const registration = await navigator.serviceWorker.register(
                '/sw.js',
                { scope: '/' },
            );
            await navigator.serviceWorker.ready;
            const subscription = await registration.pushManager.subscribe({
                userVisibleOnly: true,
                applicationServerKey: urlBase64ToUint8Array(push.publicKey),
            });
            const json = subscription.toJSON();
            const encodings = (
                PushManager as unknown as {
                    supportedContentEncodings?: string[];
                }
            ).supportedContentEncodings ?? ['aesgcm'];

            router.post(
                subscribe().url,
                {
                    endpoint: json.endpoint ?? '',
                    keys: json.keys ?? {},
                    content_encoding: encodings.includes('aes128gcm')
                        ? 'aes128gcm'
                        : 'aesgcm',
                },
                {
                    preserveScroll: true,
                    onSuccess: () => setState('on'),
                    onFinish: () => setBusy(false),
                },
            );
        } catch {
            setError(
                'The browser could not turn on notifications. Try again, or use another browser.',
            );
            setBusy(false);
        }
    };

    const turnOff = async () => {
        setBusy(true);
        const subscription = await currentSubscription();
        const endpoint = subscription?.endpoint;
        await subscription?.unsubscribe();

        if (!endpoint) {
            setState('off');
            setBusy(false);

            return;
        }

        router.delete(unsubscribe().url, {
            data: { endpoint },
            preserveScroll: true,
            onSuccess: () => setState('off'),
            onFinish: () => setBusy(false),
        });
    };

    const message: Record<PushState, string> = {
        loading: 'Checking this browser…',
        unsupported:
            'This browser does not support push notifications. On iPhone and iPad, add Gatekin to the Home Screen first.',
        unconfigured:
            'Push notifications are not set up on this server yet. An admin can enable them with php artisan gatekin:vapid.',
        denied: 'Notifications are blocked for this site. Allow them in the browser’s site settings, then reload this page.',
        off: 'Get a notification on this device the moment someone asks for software, even when Gatekin is not open.',
        on: 'This device gets a notification for every new request.',
    };

    return (
        <div className="space-y-3 rounded-lg border p-4">
            <div className="flex items-start justify-between gap-4">
                <div className="space-y-1">
                    <p className="text-sm font-medium">This browser</p>
                    <p className="text-sm text-muted-foreground">
                        {message[state]}
                    </p>
                </div>
                {state === 'on' ? (
                    <BellRing className="mt-0.5 size-4 shrink-0 text-allow" />
                ) : (
                    <BellOff className="mt-0.5 size-4 shrink-0 text-muted-foreground" />
                )}
            </div>
            {error && <p className="text-sm text-deny">{error}</p>}
            {(state === 'off' || state === 'on') && (
                <div className="flex flex-wrap items-center gap-2">
                    {state === 'off' ? (
                        <Button size="sm" onClick={turnOn} disabled={busy}>
                            Turn on for this device
                        </Button>
                    ) : (
                        <>
                            <Button
                                size="sm"
                                variant="outline"
                                disabled={busy}
                                onClick={() =>
                                    router.post(
                                        test().url,
                                        {},
                                        { preserveScroll: true },
                                    )
                                }
                            >
                                Send a test
                            </Button>
                            <Button
                                size="sm"
                                variant="ghost"
                                onClick={turnOff}
                                disabled={busy}
                            >
                                Turn off
                            </Button>
                        </>
                    )}
                    <span className="ml-auto text-xs text-muted-foreground">
                        {push.devices === 1
                            ? '1 device subscribed'
                            : `${push.devices} devices subscribed`}
                    </span>
                </div>
            )}
        </div>
    );
}

export default function Notifications({
    notifyEmail,
    canApprove,
    push,
}: Props) {
    return (
        <>
            <Head title="Notification settings" />

            <h1 className="sr-only">Notification settings</h1>

            <div className="space-y-6">
                <Heading
                    variant="small"
                    title="Notifications"
                    description="Choose how Gatekin tells you that someone is waiting for approval"
                />

                {!canApprove && (
                    <p className="rounded-md bg-info-soft px-3 py-2 text-sm text-info">
                        Your role cannot approve requests, so you do not get
                        request notifications.
                    </p>
                )}

                <div className="flex items-start gap-3 rounded-lg border p-4">
                    <Checkbox
                        id="notify_email"
                        checked={notifyEmail}
                        disabled={!canApprove}
                        onCheckedChange={(checked) =>
                            router.patch(
                                update().url,
                                { notify_email: checked === true },
                                { preserveScroll: true },
                            )
                        }
                    />
                    <div className="space-y-1">
                        <Label htmlFor="notify_email">Email</Label>
                        <p className="text-sm text-muted-foreground">
                            Send me an email for every new approval request.
                        </p>
                    </div>
                </div>

                {canApprove && <BrowserPush push={push} />}
            </div>
        </>
    );
}

Notifications.layout = {
    breadcrumbs: [{ title: 'Notification settings', href: edit() }],
};
