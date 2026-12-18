<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

class SessionController extends Controller
{
    public function login(Request $request): RedirectResponse
    {
        $data = $request->validate(['login' => 'required|string|max:100', 'password' => 'required|string|max:255']);
        if (! Auth::attempt($data + ['active' => true])) {
            throw ValidationException::withMessages(['login' => 'Проверьте логин и пароль.']);
        }
        $request->session()->regenerate();

        return to_route('home');
    }

    public function impersonate(Request $request, User $user): RedirectResponse
    {
        abort_unless($user->active && ! $user->is_admin && User::whereKey((int) $request->query('issued_by'))->where('active', true)->where('is_admin', true)->exists(), 403);
        Auth::logout();
        $request->session()->invalidate();
        Auth::login($user);
        $request->session()->regenerate();
        Log::info('Вход по ссылке', ['issued_by' => $request->query('issued_by'), 'user' => $user->id]);

        return to_route('home')->header('Referrer-Policy', 'no-referrer')->header('Cache-Control', 'no-store');
    }

    public function logout(Request $request): RedirectResponse
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return to_route('login');
    }
}
