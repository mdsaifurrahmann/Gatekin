<?php

namespace App\Http\Controllers;

use App\Enums\StorageMode;
use App\Models\AuditLog;
use App\Models\Event;
use App\Models\Group;
use App\Models\StorageDevice;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class StorageController extends Controller
{
    public function index(): Response
    {
        $devices = StorageDevice::with(['group:id,name', 'approver:id,name'])->orderBy('name')->get();
        $approved = $devices->map(fn (StorageDevice $d) => ($d->group_id ?? 'all').':'.$d->device_id)->flip();

        return Inertia::render('storage/index', [
            'modes' => collect(StorageMode::cases())->map(fn (StorageMode $m) => ['value' => $m->value, 'label' => $m->label()]),
            'groups' => Group::withCount('computers')->orderBy('name')->get()->map(fn (Group $g) => [
                'id' => $g->id,
                'name' => $g->name,
                'storage_mode' => $g->storage_mode->value,
                'computers_count' => $g->computers_count,
            ]),
            'devices' => $devices->map(fn (StorageDevice $d) => [
                'id' => $d->id,
                'device_id' => $d->device_id,
                'name' => $d->name,
                'group' => $d->group?->name,
                'approved_by' => $d->approver?->name,
                'created_at' => $d->created_at?->toIso8601String(),
            ]),
            'events' => Event::with('computer:id,hostname,group_id')
                ->where('type', 'storage.connected')
                ->latest('occurred_at')
                ->limit(50)
                ->get()
                ->map(fn (Event $e) => [
                    'id' => $e->id,
                    'action' => $e->action,
                    'occurred_at' => $e->occurred_at->toIso8601String(),
                    'username' => $e->username,
                    'computer' => ['id' => $e->computer->id, 'hostname' => $e->computer->hostname],
                    'name' => is_string($e->data['name'] ?? null) ? $e->data['name'] : 'Unknown device',
                    'device_id' => is_string($e->data['device_id'] ?? null) ? $e->data['device_id'] : null,
                    'bus' => is_string($e->data['bus'] ?? null) ? $e->data['bus'] : null,
                    'size' => is_int($e->data['size'] ?? null) ? $e->data['size'] : null,
                    'approved' => is_string($e->data['device_id'] ?? null)
                        && ($approved->has('all:'.$e->data['device_id']) || $approved->has($e->computer->group_id.':'.$e->data['device_id'])),
                ]),
        ]);
    }

    public function update(Request $request, Group $group): RedirectResponse
    {
        $this->authorize('manage');

        $mode = StorageMode::from($request->validate(['storage_mode' => ['required', Rule::enum(StorageMode::class)]])['storage_mode']);
        $group->update(['storage_mode' => $mode]);
        AuditLog::record('storage.mode_changed', $group, ['mode' => $mode->value]);
        Inertia::flash('toast', ['type' => 'success', 'message' => "USB storage in {$group->name}: {$mode->label()}"]);

        return back();
    }

    public function store(Request $request): RedirectResponse
    {
        $this->authorize('manage');

        $request->validate([
            'event_id' => ['required', 'integer', 'exists:events,id'],
            'scope' => ['required', Rule::in(['group', 'all'])],
        ]);
        $event = Event::with('computer')->where('type', 'storage.connected')->findOrFail($request->integer('event_id'));
        $deviceId = $event->data['device_id'] ?? null;
        if (! is_string($deviceId) || $deviceId === '') {
            throw ValidationException::withMessages(['event_id' => 'This event has no device id to approve.']);
        }
        $name = is_string($event->data['name'] ?? null) ? $event->data['name'] : 'USB device';
        $groupId = $request->input('scope') === 'group' ? $event->computer->group_id : null;

        $device = StorageDevice::firstOrCreate(
            ['group_id' => $groupId, 'device_id' => $deviceId],
            ['name' => mb_substr($name, 0, 255), 'approved_by' => $request->user()->id],
        );
        AuditLog::record('storage.device_approved', $device, ['device_id' => $deviceId, 'name' => $device->name]);
        $where = $groupId === null ? 'on every computer' : "in {$event->computer->group->name}";
        Inertia::flash('toast', ['type' => 'success', 'message' => "{$device->name} is allowed {$where}"]);

        return back();
    }

    public function destroy(StorageDevice $device): RedirectResponse
    {
        $this->authorize('manage');

        $device->delete();
        AuditLog::record('storage.device_removed', null, ['device_id' => $device->device_id, 'name' => $device->name]);
        Inertia::flash('toast', ['type' => 'success', 'message' => "{$device->name} is no longer approved"]);

        return back();
    }
}
