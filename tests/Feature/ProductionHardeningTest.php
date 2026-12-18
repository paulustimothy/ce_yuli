<?php

namespace Tests\Feature;

use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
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
        $this->assertFalse($response->headers->has('Strict-Transport-Security'));
        $this->assertFalse($response->headers->has('Content-Security-Policy'));
    }

    public function test_forwarded_https_is_used_for_panel_asset_urls(): void
    {
        $response = $this->withHeader('X-Forwarded-Proto', 'https')->get('/admin/login');

        $response->assertStatus(200);
        $response->assertSee('https://localhost', false);
        $response->assertHeader('Strict-Transport-Security', 'max-age=31536000');
    }

    public function test_owner_can_access_the_profile_page(): void
    {
        Setting::current();

        $owner = User::create([
            'name' => 'Owner',
            'email' => 'owner@toko.local',
            'password' => 'Owner12345!',
            'role' => 'owner',
        ]);

        $this->actingAs($owner)->get('/admin')->assertStatus(200);
        $this->actingAs($owner)->get('/admin/profile')->assertStatus(200);
    }

    public function test_user_table_does_not_store_mfa_secrets(): void
    {
        $this->assertFalse(Schema::hasColumn('users', 'app_authentication_secret'));
        $this->assertFalse(Schema::hasColumn('users', 'app_authentication_recovery_codes'));
    }
}
