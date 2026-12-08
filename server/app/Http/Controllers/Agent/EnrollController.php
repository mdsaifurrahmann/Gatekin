<?php

namespace App\Http\Controllers\Agent;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Computer;
use App\Models\EnrollmentToken;
use App\Support\PolicySigner;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class EnrollController extends Controller
{
    public function __invoke(Request $request, PolicySigner $signer): JsonResponse
    {
        $data = $request->validate([
            'token' => ['required', 'string', 'max:128'],
            'hostname' => ['required', 'string', 'max:255'],
            'os' => ['required', 'in:macos,windows'],
            'os_version' => ['nullable', 'string', 'max:64'],
            'arch' => ['nullable', 'string', 'max:16'],
            'agent_version' => ['nullable', 'string', 'max:32'],
        ]);

        $token = EnrollmentToken::findUsable($data['token']);

        if ($token === null) {
            return response()->json(['error' => 'invalid_token'], 403);
        }

        $secret = bin2hex(random_bytes(32));

        $computer = DB::transaction(function () use ($token, $data, $secret, $request) {
            $token->increment('uses');

            return Computer::create([
                'uuid' => (string) Str::uuid(),
                'group_id' => $token->group_id,
                'hostname' => $data['hostname'],
                'os' => $data['os'],
                'os_version' => $data['os_version'] ?? null,
                'arch' => $data['arch'] ?? null,
                'agent_version' => $data['agent_version'] ?? null,
                'secret' => $secret,
                'last_ip' => $request->ip(),
                'last_seen_at' => now(),
            ]);
        });

        AuditLog::record('computer.enrolled', $computer, ['token' => $token->token_prefix]);

        return response()->json([
            'device_id' => $computer->uuid,
            'device_secret' => $secret,
            'public_key' => base64_encode($signer->publicKey()),
            'poll_interval' => config('gatekin.poll_interval'),
        ], 201);
    }
}
