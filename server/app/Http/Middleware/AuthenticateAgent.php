<?php

namespace App\Http\Middleware;

use App\Models\Computer;
use App\Support\AgentSignature;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

class AuthenticateAgent
{
    /** Failed attempts allowed per IP per minute; successful requests never count. */
    public const MAX_FAILURES = 60;

    public function handle(Request $request, Closure $next): Response
    {
        $limiterKey = 'agent-auth-failures:'.$request->ip();
        if (RateLimiter::tooManyAttempts($limiterKey, self::MAX_FAILURES)) {
            return response()->json(['error' => 'too_many_failures'], 429, [
                'Retry-After' => (string) RateLimiter::availableIn($limiterKey),
            ]);
        }

        $response = $this->authenticate($request, $next);
        if ($response->getStatusCode() === 401) {
            RateLimiter::hit($limiterKey, 60);
        }

        return $response;
    }

    private function authenticate(Request $request, Closure $next): Response
    {
        $device = (string) $request->header('X-Gatekin-Device');
        $timestamp = (string) $request->header('X-Gatekin-Timestamp');
        $nonce = (string) $request->header('X-Gatekin-Nonce');
        $signature = (string) $request->header('X-Gatekin-Signature');
        $skew = (int) config('gatekin.clock_skew');

        if ($device === '' || ! ctype_digit($timestamp) || strlen($nonce) < 16 || $signature === '') {
            return $this->reject('missing_signature');
        }

        if (abs(time() - (int) $timestamp) > $skew) {
            return $this->reject('clock_skew');
        }

        $computer = Computer::with('group')->where('uuid', $device)->first();

        if ($computer === null) {
            return $this->reject('unknown_device');
        }

        $path = (string) parse_url($request->getRequestUri(), PHP_URL_PATH);
        $expected = AgentSignature::sign($computer->secret, $request->method(), $path, $timestamp, $nonce, $request->getContent());

        if (! hash_equals($expected, strtolower($signature))) {
            return $this->reject('bad_signature');
        }

        if (! Cache::add("agent-nonce:{$computer->id}:{$nonce}", true, $skew * 2)) {
            return $this->reject('replayed_nonce');
        }

        $request->attributes->set('computer', $computer);

        return $next($request);
    }

    private function reject(string $code): Response
    {
        return response()->json(['error' => $code], 401);
    }
}
