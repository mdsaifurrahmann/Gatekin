<?php

namespace App\Http\Controllers;

use App\Enums\AlertType;
use App\Enums\ProtectionMode;
use App\Http\Resources\ComputerSummary;
use App\Models\Alert;
use App\Models\ApprovalRequest;
use App\Models\AuditLog;
use App\Models\Computer;
use App\Models\Event;
use App\Models\Group;
use App\Models\Policy;
use App\Models\Software;
use App\Support\Hardening;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class ComputerController extends Controller
{
    public function index(Request $request): Response
    {
        $search = trim((string) $request->query('search'));
        $groupId = $request->integer('group') ?: null;

        $computers = Computer::with('group')
            ->when($search !== '', fn ($q) => $q->where(fn ($q) => $q->where('hostname', 'like', "%{$search}%")->orWhere('logged_in_user', 'like', "%{$search}%")))
            ->when($groupId, fn ($q) => $q->where('group_id', $groupId))
            ->orderBy('hostname')
            ->get()
            ->map(fn (Computer $c) => ComputerSummary::make($c));

        return Inertia::render('computers/index', [
            'computers' => $computers,
            'groups' => Group::orderBy('name')->get(['id', 'name']),
            'filters' => ['search' => $search, 'group' => $groupId],
        ]);
    }

    public function show(Request $request, Computer $computer): Response
    {
        $computer->load('group');

        return Inertia::render('computers/show', [
            'computer' => [
                ...ComputerSummary::make($computer),
                'arch' => $computer->arch,
                'last_ip' => $computer->last_ip,
                'policy_hash' => $computer->policy_hash,
                'reported_mode' => $computer->reported_mode,
                'enrolled_at' => $computer->created_at?->toIso8601String(),
                'tamper_detected_at' => $computer->tamper_detected_at?->toIso8601String(),
                'hardening' => $computer->hardening === null ? null : Hardening::results($computer->hardening),
                'uninstall_code' => $request->user()->can('manage') ? $computer->uninstallCode() : null,
            ],
            'events' => Event::where('computer_id', $computer->id)->latest('occurred_at')->limit(50)->get()
                ->map(fn (Event $e) => AuditController::presentEvent($e, false)),
            'requests' => ApprovalRequest::with(['computer.group', 'decider'])->where('computer_id', $computer->id)->latest()->limit(20)->get()
                ->map(fn (ApprovalRequest $r) => RequestController::present($r)),
            'installed' => Policy::where('computer_id', $computer->id)
                ->where('notes', Policy::INSTALLATION_NOTE)
                ->latest()
                ->limit(100)
                ->get()
                ->map(fn (Policy $p) => [
                    'id' => $p->id,
                    'name' => $p->name,
                    'sha256' => $p->value,
                    'created_at' => $p->created_at?->toIso8601String(),
                ]),
            'software' => $computer->software()->orderBy('name')->get(['name', 'version', 'publisher', 'first_seen_at'])
                ->map(fn (Software $s) => [
                    'name' => $s->name,
                    'version' => $s->version,
                    'publisher' => $s->publisher,
                    'first_seen_at' => $s->first_seen_at->toIso8601String(),
                ]),
            'groups' => Group::orderBy('name')->get(['id', 'name']),
        ]);
    }

    public function update(Request $request, Computer $computer): RedirectResponse
    {
        $this->authorize('manage');

        $data = $request->validate([
            'group_id' => ['sometimes', 'exists:groups,id'],
            'mode' => ['sometimes', 'nullable', Rule::enum(ProtectionMode::class)],
            'minutes' => ['nullable', 'integer', 'min:5', 'max:1440'],
            'clear_tamper' => ['sometimes', 'boolean'],
        ]);

        if (array_key_exists('group_id', $data)) {
            $computer->group_id = (int) $data['group_id'];
        }

        if (array_key_exists('mode', $data)) {
            $computer->mode = $data['mode'] ? ProtectionMode::from($data['mode']) : null;
            $computer->mode_until = $data['mode'] && isset($data['minutes']) ? now()->addMinutes((int) $data['minutes']) : null;
        }

        if ($data['clear_tamper'] ?? false) {
            $computer->tamper_detected_at = null;
            Alert::resolveKey(AlertType::Tamper->value."-{$computer->id}");
            Alert::resolveKey(AlertType::PolicyMismatch->value."-{$computer->id}");
        }

        $changes = $computer->getDirty();
        $computer->save();
        AuditLog::record('computer.updated', $computer, array_map(fn ($v) => $v instanceof \BackedEnum ? $v->value : (string) $v, $changes));

        Inertia::flash('toast', ['type' => 'success', 'message' => "{$computer->hostname} updated"]);

        return back();
    }

    public function destroy(Computer $computer): RedirectResponse
    {
        $this->authorize('manage');

        $computer->delete();
        AuditLog::record('computer.removed', $computer);

        Inertia::flash('toast', ['type' => 'success', 'message' => "{$computer->hostname} removed"]);

        return to_route('computers.index');
    }

    public function unlock(Request $request, Computer $computer): RedirectResponse
    {
        $this->authorize('manage');

        $data = $request->validate([
            'challenge' => ['required', 'string', 'regex:/^\s*[A-Za-z0-9]{4}-?[A-Za-z0-9]{4}\s*$/'],
            'minutes' => ['required', 'integer', Rule::in(Computer::UNLOCK_MINUTES)],
            'reason' => ['required', 'string', 'max:255'],
        ], ['challenge.regex' => 'Enter the 8-character challenge the computer shows, such as K7QF-2M9X.']);

        $challenge = strtoupper(trim($data['challenge']));
        $minutes = $request->integer('minutes');
        $response = $computer->unlockResponse($challenge, $minutes);

        AuditLog::record('computer.unlock_issued', $computer, [
            'challenge' => $challenge,
            'minutes' => (string) $minutes,
            'reason' => $data['reason'],
        ]);
        Inertia::flash('unlock', ['code' => $response, 'minutes' => $minutes, 'challenge' => $challenge]);

        return back();
    }
}
