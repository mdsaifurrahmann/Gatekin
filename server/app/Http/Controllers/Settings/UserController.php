<?php

namespace App\Http\Controllers\Settings;

use App\Enums\Role;
use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\User;
use App\Notifications\UserInvitedNotification;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class UserController extends Controller
{
    public function index(Request $request): Response
    {
        $this->authorize('manage-users');

        return Inertia::render('settings/users', [
            'users' => User::query()->orderBy('name')->get()->map(fn (User $u) => [
                'id' => $u->id,
                'name' => $u->name,
                'email' => $u->email,
                'role' => $u->role->value,
                'two_factor' => $u->two_factor_confirmed_at !== null,
                'created_at' => $u->created_at?->toIso8601String(),
                'is_me' => $u->id === $request->user()?->id,
            ]),
            'roles' => array_map(fn (Role $r) => $r->value, Role::cases()),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->authorize('manage-users');

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'lowercase', 'email', 'max:255', Rule::unique(User::class)],
            'role' => ['required', Rule::enum(Role::class)],
        ]);

        $user = User::create([
            'name' => $data['name'],
            'email' => $data['email'],
            'role' => $data['role'],
            // Unusable until they set their own from the invite link.
            'password' => Str::random(64),
        ]);
        $user->forceFill(['email_verified_at' => now()])->save();
        $user->notify(new UserInvitedNotification(Password::broker()->createToken($user), $request->user()->name));

        AuditLog::record('user.invited', $user, ['email' => $user->email, 'role' => $user->role->value]);
        Inertia::flash('toast', ['type' => 'success', 'message' => "Invited {$user->email}"]);

        return back();
    }

    public function update(Request $request, User $user): RedirectResponse
    {
        $this->authorize('manage-users');

        $data = $request->validate(['role' => ['required', Rule::enum(Role::class)]]);
        $role = Role::from($data['role']);
        if ($user->role === Role::Owner && $role !== Role::Owner) {
            $this->ensureAnotherOwner($user, 'role');
        }

        $from = $user->role;
        $user->update(['role' => $role]);
        AuditLog::record('user.role_changed', $user, ['from' => $from->value, 'to' => $role->value]);
        Inertia::flash('toast', ['type' => 'success', 'message' => "{$user->name} is now {$role->label()}"]);

        return back();
    }

    public function destroy(Request $request, User $user): RedirectResponse
    {
        $this->authorize('manage-users');

        if ($user->is($request->user())) {
            throw ValidationException::withMessages(['user' => 'You cannot remove yourself. Delete your account from Profile instead.']);
        }
        if ($user->role === Role::Owner) {
            $this->ensureAnotherOwner($user, 'user');
        }

        AuditLog::record('user.removed', $user, ['email' => $user->email, 'role' => $user->role->value]);
        $user->delete();
        DB::table('sessions')->where('user_id', $user->id)->delete();
        Inertia::flash('toast', ['type' => 'success', 'message' => "Removed {$user->email}"]);

        return back();
    }

    private function ensureAnotherOwner(User $user, string $field): void
    {
        $others = User::query()->where('role', Role::Owner)->whereKeyNot($user->id)->exists();
        if (! $others) {
            throw ValidationException::withMessages([$field => 'Gatekin needs at least one owner. Make someone else an owner first.']);
        }
    }
}
