<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * Sends signed-in users without TOTP or a passkey to Security until they add
 * one, so a stolen password alone can't approve software.
 */
class RequireTwoFactor
{
    /** Routes a user without 2FA can still reach. */
    private const ALLOWED = [
        'security.edit', 'user-password.update', 'logout', 'password.confirm', 'password.confirm.store',
        'two-factor.*', 'passkey.*', 'well-known.passkeys', 'password.confirmation', 'profile.*', 'appearance.edit', 'verification.*',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! config('gatekin.require_two_factor')
            || ! $user instanceof User
            || $request->routeIs(...self::ALLOWED)
            || $user->two_factor_confirmed_at !== null
            || $user->passkeys()->exists()) {
            return $next($request);
        }

        Inertia::flash('toast', ['type' => 'info', 'message' => 'Turn on two-factor authentication or add a passkey to continue.']);

        return redirect()->route('security.edit');
    }
}
