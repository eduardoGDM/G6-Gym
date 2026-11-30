<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

class AuthController extends Controller
{
	private const MAX_LOGIN_ATTEMPTS = 5;
	private const LOGIN_DECAY_SECONDS = 60;

	public function login(Request $request)
	{
		$request->validate([
			'email' => 'required|email',
			'password' => 'required',
			'remember' => 'sometimes|boolean',
		]);

		// Só e-mail e senha vão para Auth::attempt: "remember" é opção, não credencial.
		$credentials = $request->only('email', 'password');

		$throttleKey = Str::lower($credentials['email']) . '|' . $request->ip();

		if (RateLimiter::tooManyAttempts($throttleKey, self::MAX_LOGIN_ATTEMPTS)) {
			return response()->json([
				'message' => 'Muitas tentativas de login. Tente novamente em ' . RateLimiter::availableIn($throttleKey) . ' segundos.'
			], 429);
		}

		// "Lembrar-me": o Laravel grava o cookie remember_web_* (longa duração), que
		// reautentica o usuário quando a sessão de SESSION_LIFETIME minutos expira.
		if (!Auth::attempt($credentials, $request->boolean('remember'))) {
			RateLimiter::hit($throttleKey, self::LOGIN_DECAY_SECONDS);

			return response()->json([
				'message' => 'Credenciais inválidas'
			], 401);
		}

		RateLimiter::clear($throttleKey);

		$request->session()->regenerate();

		$user = Auth::user();

		if (!$user->is_active) {
			Auth::guard('web')->logout();
			$request->session()->invalidate();
			$request->session()->regenerateToken();

			return response()->json([
				'message' => 'Sua conta encontra-se desativada. Entre em contato com o administrador da plataforma.'
			], 403);
		}

		return response()->json([
			'user' => $user,
			'message' => 'Login realizado com sucesso'
		]);
	}

	public function logout(Request $request)
	{
		Auth::guard('web')->logout();

		$request->session()->invalidate();
		$request->session()->regenerateToken();

		return response()->json([
			'message' => 'Logout realizado com sucesso'
		]);
	}

	public function me(Request $request)
	{
		$user = $request->user();

		// O front usa a permissão de autogestão de treinos para montar menu e rotas.
		if ($user->isStudent()) {
			$user->load('studentProfile:id,user_id,trainer_id,can_manage_workouts');
		}

		return response()->json($user);
	}
}
