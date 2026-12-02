<?php

namespace App\Http\Controllers;

use App\Drive\Drive;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Auth\Events\Registered;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password as PasswordRule;

final class AccountController
{
    public function register(Request $request)
    {
        $request->merge(['email' => Str::lower(trim((string) $request->input('email')))]);
        $data = $request->validate(['name' => 'required|string|max:120', 'email' => 'required|email|max:255|unique:users', 'password' => ['required', 'string', 'max:72', PasswordRule::min(8)]]);
        $user = User::create(['name' => trim($data['name']), 'email' => $data['email'], 'password' => Hash::make($data['password'])]);
        if (config('app.env') !== 'local' && config('app.env') !== 'testing') {
            event(new Registered($user));
        }
        Auth::login($user);
        $request->session()->regenerate();
        return response()->json($this->profile($request), 201);
    }

    public function login(Request $request): array
    {
        $data = $request->validate(['email' => 'required|email', 'password' => 'required|string|max:72']);
        $data['email'] = Str::lower(trim($data['email']));
        abort_unless(Auth::attempt($data), 422, 'Неверная почта или пароль.');
        $request->session()->regenerate();
        return $this->profile($request);
    }

    public function logout(Request $request)
    {
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
        return response()->noContent();
    }

    public function profile(Request $request): array
    {
        $user = $request->user();
        return [
            'name' => $user->name, 'email' => $user->email, 'is_admin' => (bool) $user->is_admin,
            'verified' => (bool) $user->email_verified_at, 'verification_required' => !app()->environment('local', 'testing'),
            'storage' => config('drive.driver'),
            'quota' => null,
            'used' => (int) Drive::nodes($user->id)->sum('size'),
        ];
    }

    public function update(Request $request): array
    {
        $request->user()->update($request->validate(['name' => 'required|string|max:120']));
        return $this->profile($request);
    }

    public function forgot(Request $request): array
    {
        $data = $request->validate(['email' => 'required|email']);
        Password::sendResetLink(['email' => Str::lower($data['email'])]);
        return ['sent' => true];
    }

    public function reset(Request $request): array
    {
        $data = $request->validate(['email' => 'required|email', 'token' => 'required|string', 'password' => ['required', 'string', 'max:72', PasswordRule::min(8)]]);
        $status = Password::reset($data, function (User $user, string $password) {
            $user->forceFill(['password' => Hash::make($password), 'remember_token' => Str::random(60)])->save();
            \Illuminate\Support\Facades\DB::table('sessions')->where('user_id', $user->id)->delete();
            event(new \Illuminate\Auth\Events\PasswordReset($user));
        });
        abort_unless($status === Password::PASSWORD_RESET, 422, 'Ссылка недействительна или истекла.');
        return ['reset' => true];
    }
}
