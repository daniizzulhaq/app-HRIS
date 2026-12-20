<?php

namespace App\Http\Controllers;

use App\Services\Activity;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;

class AuthController extends Controller
{
    public function login(Request $r)
    {
        $credentials = $r->validate(['email' => 'required|email', 'password' => 'required|string']);
        if (! Auth::attempt($credentials, $r->boolean('remember'))) {
            return back()->withErrors(['email' => 'Email atau password tidak sesuai.'])->onlyInput('email');
        }
        $r->session()->regenerate();
        Activity::log('Login', 'Akun', auth()->id());

        return redirect()->intended('/');
    }

    public function logout(Request $r)
    {
        Activity::log('Logout', 'Akun', auth()->id());
        Auth::logout();
        $r->session()->invalidate();
        $r->session()->regenerateToken();

        return redirect('/login');
    }

    public function password(Request $r)
    {
        $d = $r->validate(['current_password' => 'required|current_password', 'password' => 'required|string|min:12|confirmed']);
        $r->user()->update(['password' => Hash::make($d['password'])]);
        $r->session()->regenerate();
        Activity::log('Mengubah password', 'Akun', auth()->id());

        return back()->with('success', 'Password berhasil diperbarui.');
    }
}
