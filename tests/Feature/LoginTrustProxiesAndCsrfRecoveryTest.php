<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Session\TokenMismatchException;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class LoginTrustProxiesAndCsrfRecoveryTest extends TestCase
{
    use RefreshDatabase;

    public function test_trust_proxies_detects_https_behind_reverse_proxy_and_sets_secure_session_cookie(): void
    {
        config(['session.secure' => true]);

        $response = $this->withServerVariables([
            'REMOTE_ADDR' => '10.0.0.15',
            'HTTP_X_FORWARDED_PROTO' => 'https',
            'HTTP_X_FORWARDED_HOST' => 'crm.laleen.qa',
            'HTTP_X_FORWARDED_PORT' => '443',
            'HTTP_X_FORWARDED_FOR' => '198.51.100.42',
        ])->get('/login');

        $response->assertOk()
            ->assertSee('action="https://crm.laleen.qa/login"', false);

        $this->assertTrue(request()->isSecure(), 'TrustProxies(*) must mark X-Forwarded-Proto=https requests as secure.');
        $this->assertSame('https', request()->getScheme());
        $this->assertStringContainsString('no-store', strtolower((string) $response->headers->get('Cache-Control')));

        $sessionCookieName = (string) config('session.cookie');
        $sessionCookie = collect($response->headers->getCookies())
            ->first(fn ($cookie) => $cookie->getName() === $sessionCookieName);

        $this->assertNotNull($sessionCookie, 'Session cookie must be issued on GET /login.');
        $this->assertTrue($sessionCookie->isSecure(), 'Session cookie must carry Secure flag when behind HTTPS proxy.');
    }

    public function test_token_mismatch_on_web_login_redirects_to_login_with_fresh_csrf_token_and_flash_message(): void
    {
        $user = User::factory()->create([
            'name' => 'Mobile Tester',
            'email' => 'mobile.login@laleen.qa',
            'password' => Hash::make('SecretPass123!'),
            'role' => 'admin',
            'is_active' => true,
        ]);

        // Load /login to establish an initial session & CSRF token
        $initial = $this->get('/login')->assertOk();
        $oldToken = session()->token();
        $this->assertNotEmpty($oldToken);

        // Register a web route that throws a real TokenMismatchException (matching ValidateCsrfToken in production)
        Route::middleware('web')->post('/_test/csrf-mismatch-login', function () {
            throw new TokenMismatchException('CSRF token mismatch.');
        });

        // 1. Standard browser form POST hitting TokenMismatchException redirects cleanly to /login (NO 419 page)
        $response = $this->post('/_test/csrf-mismatch-login', [
            '_token' => 'stale-mobile-token',
            'email' => $user->email,
            'password' => 'SecretPass123!',
        ]);

        $response->assertRedirect(route('login'))
            ->assertSessionHas('status', 'Your session expired. Please sign in again.');

        $freshToken = session()->token();
        $this->assertNotEmpty($freshToken);
        $this->assertNotSame($oldToken, $freshToken, 'CSRF token must be regenerated on 419 recovery redirect.');

        // 2. Following redirect to /login renders the flash message, preserves email, and never leaks password
        $loginPage = $this->get(route('login'))->assertOk();
        $loginPage->assertSee('Your session expired. Please sign in again.')
            ->assertSee($user->email)
            ->assertDontSee('SecretPass123!')
            ->assertSee('name="_token" value="' . $freshToken . '"', false);

        // 3. Signing in with the freshly regenerated CSRF token succeeds normally
        $this->post(route('login'), [
            '_token' => $freshToken,
            'email' => $user->email,
            'password' => 'SecretPass123!',
        ])->assertRedirect();

        $this->assertAuthenticatedAs($user);
    }

    public function test_token_mismatch_on_real_login_post_when_csrf_middleware_enforced_redirects_instead_of_419(): void
    {
        $this->get('/login')->assertOk();
        $oldToken = session()->token();

        // Force Laravel's built-in ValidateCsrfToken middleware to run exactly as in production
        $originalEnv = $this->app['env'];
        $this->app['env'] = 'production';

        try {
            $response = $this->post('/login', [
                '_token' => 'expired-safari-bfcache-token',
                'email' => 'owner@laleen.qa',
                'password' => 'does-not-matter',
            ]);
        } finally {
            $this->app['env'] = $originalEnv;
        }

        $response->assertRedirect(route('login'))
            ->assertSessionHas('status', 'Your session expired. Please sign in again.');

        $this->assertNotSame($oldToken, session()->token());
    }

    public function test_token_mismatch_on_json_requests_still_returns_419_for_ajax_csrf_recovery(): void
    {
        Route::middleware('web')->post('/_test/csrf-mismatch-json', function () {
            throw new TokenMismatchException('CSRF token mismatch.');
        });

        $this->postJson('/_test/csrf-mismatch-json', ['foo' => 'bar'])
            ->assertStatus(419);
    }
}
