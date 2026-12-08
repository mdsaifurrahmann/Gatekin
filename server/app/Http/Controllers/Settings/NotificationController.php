<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Models\PushSubscription;
use App\Notifications\TestPushNotification;
use App\Support\PushSender;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

class NotificationController extends Controller
{
    public function edit(Request $request, PushSender $sender): Response
    {
        $user = $request->user();

        return Inertia::render('settings/notifications', [
            'notifyEmail' => $user->notify_email,
            'canApprove' => $user->can('approve'),
            'push' => [
                'configured' => $sender->isConfigured(),
                'publicKey' => config('gatekin.vapid.public_key'),
                'devices' => $user->pushSubscriptions()->count(),
            ],
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $data = $request->validate(['notify_email' => ['required', 'boolean']]);
        $request->user()->update($data);

        Inertia::flash('toast', ['type' => 'success', 'message' => $data['notify_email'] ? 'Email notifications on' : 'Email notifications off']);

        return back();
    }

    public function subscribe(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'endpoint' => ['required', 'url:https', 'max:2048'],
            'keys.p256dh' => ['required', 'string', 'max:255'],
            'keys.auth' => ['required', 'string', 'max:255'],
            'content_encoding' => ['nullable', 'in:aesgcm,aes128gcm'],
        ]);

        PushSubscription::updateOrCreate(['endpoint_hash' => PushSubscription::hashEndpoint($data['endpoint'])], [
            'user_id' => $request->user()->id,
            'endpoint' => $data['endpoint'],
            'public_key' => $data['keys']['p256dh'],
            'auth_token' => $data['keys']['auth'],
            'content_encoding' => $data['content_encoding'] ?? 'aes128gcm',
            'user_agent' => Str::limit((string) $request->userAgent(), 250, ''),
        ]);

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Browser notifications on for this device']);

        return back();
    }

    public function unsubscribe(Request $request): RedirectResponse
    {
        $data = $request->validate(['endpoint' => ['required', 'string', 'max:2048']]);

        $request->user()->pushSubscriptions()->where('endpoint_hash', PushSubscription::hashEndpoint($data['endpoint']))->delete();

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Browser notifications off for this device']);

        return back();
    }

    public function test(Request $request): RedirectResponse
    {
        $request->user()->notifyNow(new TestPushNotification);

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Test notification sent']);

        return back();
    }
}
