<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\SecurityEvents;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password as PasswordRule;

class AuthController extends Controller
{
    public function __construct(private AuditLogger $audit, private SecurityEvents $events) {}

    public function login(Request $request): JsonResponse
    {
        $data = $request->validate([
            'login' => ['required', 'string', 'max:255'],
            'password' => ['required', 'string', 'max:255'],
            'remember' => ['sometimes', 'boolean'],
        ]);

        $login = Str::lower(trim($data['login']));
        $ip = $request->ip();
        $userKey = 'login:'.sha1($login.'|'.$ip);
        $ipKey = 'login-ip:'.$ip;

        if (RateLimiter::tooManyAttempts($userKey, 5) || RateLimiter::tooManyAttempts($ipKey, 30)) {
            $seconds = max(RateLimiter::availableIn($userKey), RateLimiter::availableIn($ipKey));
            $this->audit->record('auth.login_throttled', ['actor' => null, 'new' => ['login_hash' => substr(sha1($login), 0, 12)]]);

            return response()->json([
                'code' => 'too_many_attempts',
                'message' => 'Too many sign-in attempts. Please wait and try again.',
                'retry_after' => $seconds,
            ], 429)->header('Retry-After', (string) $seconds);
        }

        $user = User::query()->where('email', $login)->orWhere('username', $login)->first();

        // Always run one hash comparison so response time does not reveal whether the account exists.
        $hash = $user?->password ?? '$2y$12$sXyrPwQ5peXKo92kSRZAA.1Ub./0zYPE4I3pSIW6v2CeEGQ.do3J6';
        $valid = Hash::check($data['password'], $hash) && $user && $user->is_active && ($user->status ?? 'active') === 'active';

        if (! $valid) {
            RateLimiter::hit($userKey, 60);
            RateLimiter::hit($ipKey, 60);
            // Only a hash fragment of the identifier is kept (people sometimes type a password into this field).
            $this->audit->record('auth.login_failed', ['actor' => null, 'new' => ['login_hash' => substr(sha1($login), 0, 12)]]);
            $this->events->record('failed', $user && $user->is_active ? $user : null, $request, ['login_hash' => substr(sha1($login), 0, 12)]);

            return response()->json(['code' => 'invalid_credentials', 'message' => 'The credentials are not valid.'], 401);
        }

        RateLimiter::clear($userKey);
        Auth::login($user, (bool) ($data['remember'] ?? false));
        $request->session()->regenerate();

        $user->forceFill(['last_login_at' => now(), 'last_login_ip' => $ip, 'last_activity_at' => now()])->save();
        $this->audit->record('auth.login', ['actor' => $user->id, 'subject_type' => 'user', 'subject_id' => $user->uuid]);
        $this->events->record('login', $user, $request);

        return response()->json(['ok' => true, 'must_change_password' => (bool) $user->must_change_password]);
    }

    public function logout(Request $request): JsonResponse
    {
        $user = Auth::user();
        if ($user) {
            $this->audit->record('auth.logout', ['actor' => $user->id, 'subject_type' => 'user', 'subject_id' => $user->uuid]);
            $this->events->record('logout', $user, $request);
        }
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->json(['ok' => true]);
    }

    public function forgotPassword(Request $request): JsonResponse
    {
        $data = $request->validate(['email' => ['required', 'email', 'max:255']]);

        // Never pretend: recovery needs a real mail transport.
        if (! config('lsit.mail_configured')) {
            return response()->json([
                'code' => 'mail_not_configured',
                'message' => 'Password recovery by email is not available because email delivery is not configured. Contact your administrator.',
            ], 503);
        }

        $key = 'forgot:'.sha1(Str::lower($data['email']).'|'.$request->ip());
        if (RateLimiter::tooManyAttempts($key, 3)) {
            return response()->json(['code' => 'too_many_attempts', 'message' => 'Please wait before trying again.'], 429);
        }
        RateLimiter::hit($key, 300);

        Password::sendResetLink(['email' => Str::lower($data['email'])]);
        $this->audit->record('auth.password_reset_requested', ['actor' => null, 'new' => ['email_hash' => substr(sha1(Str::lower($data['email'])), 0, 12)]]);

        // Same answer whether or not the address exists.
        return response()->json(['ok' => true, 'message' => 'If the account exists, a reset link has been sent.']);
    }

    public function resetPassword(Request $request): JsonResponse
    {
        $data = $request->validate([
            'token' => ['required', 'string'],
            'email' => ['required', 'email'],
            'password' => ['required', 'confirmed', PasswordRule::min(12)->letters()->mixedCase()->numbers()],
        ]);

        $status = Password::reset(
            ['email' => Str::lower($data['email']), 'token' => $data['token'], 'password' => $data['password'], 'password_confirmation' => $request->input('password_confirmation')],
            function (User $user, string $password) {
                $user->forceFill(['password' => $password, 'remember_token' => Str::random(60), 'must_change_password' => false, 'password_changed_at' => now()])->save();
                DB::table('sessions')->where('user_id', $user->id)->delete();
                $this->events->record('password_reset', $user);
                $this->audit->record('auth.password_reset', ['actor' => $user->id, 'subject_type' => 'user', 'subject_id' => $user->uuid]);
            }
        );

        if ($status !== Password::PASSWORD_RESET) {
            return response()->json(['code' => 'invalid_token', 'message' => 'This reset link is invalid or has expired.'], 422);
        }

        return response()->json(['ok' => true]);
    }

    public function changePassword(Request $request): JsonResponse
    {
        $data = $request->validate([
            'current_password' => ['required', 'string'],
            'password' => ['required', 'confirmed', PasswordRule::min(12)->letters()->mixedCase()->numbers()],
        ]);

        $user = $request->user();
        if (! Hash::check($data['current_password'], $user->password)) {
            return response()->json(['code' => 'invalid_credentials', 'message' => 'The current password is not correct.'], 422);
        }

        if (Hash::check($data['password'], $user->password)) {
            return response()->json(['code' => 'password_reuse', 'message' => 'Choose a password different from the current one.'], 422);
        }
        $user->forceFill(['password' => $data['password'], 'remember_token' => Str::random(60), 'must_change_password' => false, 'password_changed_at' => now()])->save();
        $this->events->record('password_changed', $user, $request);
        if (config('session.driver') === 'database') {
            DB::table('sessions')->where('user_id', $user->id)->where('id', '!=', $request->session()->getId())->delete();
        }
        $this->audit->record('auth.password_changed', ['actor' => $user->id, 'subject_type' => 'user', 'subject_id' => $user->uuid]);

        return response()->json(['ok' => true]);
    }
}
