<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RegistrationIsOpen
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->routeIs('register', 'register.store') && User::query()->exists()) {
            return redirect()->route('login');
        }

        return $next($request);
    }
}
