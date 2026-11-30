<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Tests\TestCase;

/**
 * "Lembrar-me" no login da SPA (/api/auth/login): com a opção marcada o
 * Laravel grava o cookie remember_web_*, que mantém o usuário logado depois
 * que a sessão (SESSION_LIFETIME) expira. Sem a opção, nada de cookie longo.
 */
class ApiLoginRememberTest extends TestCase
{
	use RefreshDatabase;

	/** Origem da SPA: faz o Sanctum tratar a requisição como stateful (com sessão). */
	private const SPA_HEADERS = ['Referer' => 'http://localhost:5173', 'Accept' => 'application/json'];

	private function rememberCookieName(): string
	{
		return Auth::guard('web')->getRecallerName();
	}

	public function test_login_with_remember_sets_long_lived_remember_cookie(): void
	{
		$user = User::factory()->create(['role' => 'student']);

		$response = $this->withHeaders(self::SPA_HEADERS)->post('/api/auth/login', [
			'email' => $user->email,
			'password' => 'password',
			'remember' => true,
		]);

		$response->assertOk();
		$this->assertAuthenticatedAs($user);
		$response->assertCookie($this->rememberCookieName());

		$cookie = collect($response->headers->getCookies())
			->first(fn ($cookie) => $cookie->getName() === $this->rememberCookieName());

		// Bem além da sessão de 2h: o cookie sobrevive à expiração da sessão.
		$this->assertGreaterThan(now()->addDays(30)->getTimestamp(), $cookie->getExpiresTime());
		$this->assertNotNull($user->fresh()->remember_token);
	}

	public function test_login_without_remember_does_not_set_remember_cookie(): void
	{
		$user = User::factory()->create(['role' => 'student']);

		$response = $this->withHeaders(self::SPA_HEADERS)->post('/api/auth/login', [
			'email' => $user->email,
			'password' => 'password',
		]);

		$response->assertOk();
		$this->assertAuthenticatedAs($user);
		$response->assertCookieMissing($this->rememberCookieName());
	}

	public function test_remember_false_does_not_set_remember_cookie(): void
	{
		$user = User::factory()->create(['role' => 'student']);

		$this->withHeaders(self::SPA_HEADERS)->post('/api/auth/login', [
			'email' => $user->email,
			'password' => 'password',
			'remember' => false,
		])
			->assertOk()
			->assertCookieMissing($this->rememberCookieName());
	}

	public function test_remember_must_be_boolean(): void
	{
		$user = User::factory()->create(['role' => 'student']);

		$this->withHeaders(self::SPA_HEADERS)->post('/api/auth/login', [
			'email' => $user->email,
			'password' => 'password',
			'remember' => 'talvez',
		])
			->assertStatus(422)
			->assertJsonValidationErrors('remember');

		$this->assertGuest();
	}

	public function test_invalid_password_with_remember_still_fails(): void
	{
		$user = User::factory()->create(['role' => 'student']);

		$this->withHeaders(self::SPA_HEADERS)->post('/api/auth/login', [
			'email' => $user->email,
			'password' => 'senha-errada',
			'remember' => true,
		])
			->assertStatus(401)
			->assertCookieMissing($this->rememberCookieName());

		$this->assertGuest();
	}
}
