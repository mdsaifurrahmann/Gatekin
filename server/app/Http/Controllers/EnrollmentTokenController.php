<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\EnrollmentToken;
use App\Models\Group;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;

class EnrollmentTokenController extends Controller
{
    public function store(Request $request, Group $group): RedirectResponse
    {
        $this->authorize('manage');

        $data = $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'max_uses' => ['nullable', 'integer', 'min:1'],
            'expires_in_days' => ['nullable', 'integer', 'min:1', 'max:365'],
        ]);

        [$token] = EnrollmentToken::issue($group, [
            'name' => $data['name'],
            'max_uses' => $data['max_uses'] ?? null,
            'expires_at' => isset($data['expires_in_days']) ? now()->addDays((int) $data['expires_in_days']) : null,
            'created_by' => $request->user()->id,
        ]);
        AuditLog::record('token.created', $token, ['group' => $group->name]);

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Enrollment token created']);

        return back();
    }

    public function destroy(EnrollmentToken $token): RedirectResponse
    {
        $this->authorize('manage');

        $token->update(['revoked_at' => now()]);
        AuditLog::record('token.revoked', $token);

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Enrollment token revoked']);

        return back();
    }
}
