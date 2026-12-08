<?php

namespace App\Http\Controllers;

use App\Enums\PolicyEffect;
use App\Enums\PolicyScope;
use App\Models\AuditLog;
use App\Models\Policy;
use App\Support\Presets;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;

class PresetController extends Controller
{
    public function update(Request $request, string $preset): RedirectResponse
    {
        $this->authorize('manage');

        $definition = Presets::all()[$preset] ?? abort(404);
        $enabled = $request->validate(['enabled' => ['required', 'boolean']])['enabled'];

        Policy::where('preset', $preset)->delete();

        if ($enabled) {
            foreach ($definition['rules'] as $rule) {
                Policy::create([
                    'name' => $rule['name'],
                    'scope' => PolicyScope::Global,
                    'matcher' => $rule['matcher'],
                    'value' => $rule['value'],
                    'effect' => PolicyEffect::Deny,
                    'priority' => 10,
                    'notes' => "Preset: {$definition['name']}",
                    'preset' => $preset,
                    'created_by' => $request->user()->id,
                ]);
            }
        }

        AuditLog::record($enabled ? 'preset.enabled' : 'preset.disabled', null, ['preset' => $preset]);
        Inertia::flash('toast', ['type' => 'success', 'message' => ($enabled ? 'Blocking ' : 'Stopped blocking ').strtolower($definition['name'])]);

        return back();
    }
}
