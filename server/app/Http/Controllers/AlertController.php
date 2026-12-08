<?php

namespace App\Http\Controllers;

use App\Enums\AlertType;
use App\Models\Alert;
use App\Models\AuditLog;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;

class AlertController extends Controller
{
    public function acknowledge(Request $request, Alert $alert): RedirectResponse
    {
        $this->authorize('approve');

        $alert->update(['acknowledged_at' => now(), 'acknowledged_by' => $request->user()->id]);
        AuditLog::record('alert.acknowledged', $alert, ['title' => $alert->title]);

        return back();
    }

    public function resolve(Request $request, Alert $alert): RedirectResponse
    {
        $this->authorize('approve');

        $alert->update(['resolved_at' => now(), 'resolved_by' => $request->user()->id]);

        $tamperTypes = [AlertType::Tamper, AlertType::PolicyMismatch];
        if ($alert->computer && in_array($alert->type, $tamperTypes, true)
            && ! Alert::open()->where('computer_id', $alert->computer_id)->whereIn('type', $tamperTypes)->exists()) {
            $alert->computer->forceFill(['tamper_detected_at' => null])->save();
        }

        AuditLog::record('alert.resolved', $alert, ['title' => $alert->title]);
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Alert resolved']);

        return back();
    }

    /** @return array<string, mixed> */
    public static function present(Alert $alert): array
    {
        return [
            'id' => $alert->id,
            'type' => $alert->type->value,
            'label' => $alert->type->label(),
            'title' => $alert->title,
            'body' => $alert->body,
            'computer_id' => $alert->computer_id,
            'created_at' => $alert->created_at?->toIso8601String(),
            'acknowledged_by' => $alert->acknowledged_at ? ($alert->acknowledger->name ?? 'Someone') : null,
        ];
    }
}
