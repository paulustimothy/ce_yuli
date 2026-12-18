<?php

namespace Tests\Feature;

use App\Models\Setting;
use App\Models\User;
use Filament\Auth\MultiFactor\App\AppAuthentication;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ProductionHardeningTest extends TestCase
{
    use RefreshDatabase;

    public function test_security_headers_are_present_without_csp(): void
    {
        $response = $this->get('/admin/login');
        $response->assertStatus(200);
        $response->assertHeader('X-Frame-Options', 'SAMEORIGIN');
        $response->assertHeader('X-Content-Type-Options', 'nosniff');
        $response->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin');
        $this->assertFalse($response->headers->has('Content-Security-Policy'));
    }

    public function test_forwarded_https_is_used_for_panel_asset_urls(): void
    {
        $response = $this->withHeader('X-Forwarded-Proto', 'https')->get('/admin/login');

        $response->assertStatus(200);
        $response->assertSee('https://localhost', false);
    }

    public function test_owner_profile_and_optional_two_factor_authentication_work(): void
    {
        Setting::current();

        $owner = User::create([
            'name' => 'Owner',
            'email' => 'owner@toko.local',
            'password' => 'Owner12345!',
            'role' => 'owner',
        ]);

        // Owner without 2FA can still access panel directly
        $this->actingAs($owner)->get('/admin')->assertStatus(200);
        $this->actingAs($owner)->get('/admin/profile')->assertStatus(200);

        /** @var AppAuthentication $provider */
        $provider = app(AppAuthentication::class);
        $this->assertFalse($provider->isEnabled($owner));

        $secret = $provider->generateSecret();
        $provider->saveSecret($owner, $secret);
        $provider->saveRecoveryCodes($owner, $provider->generateRecoveryCodes());

        $owner->refresh();
        $this->assertTrue($provider->isEnabled($owner));

        $code = $provider->getCurrentCode($owner);
        $this->assertTrue($provider->verifyCode($code, $secret));
    }
}
