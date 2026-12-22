<?php

namespace Tests\Feature;

use App\Models\FullscriptToken;
use Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;

class FullscriptStatusTest extends TestCase
{
    use RefreshDatabase;

    public function test_status_endpoint_does_not_expose_tokens(): void
    {
        $this->withoutVite();

        FullscriptToken::create([
            'id' => 1,
            'access_token' => 'secret-access-token',
            'refresh_token' => 'secret-refresh-token',
            'expires_at' => now()->addHour(),
        ]);

        config(['shopify.store_domain' => 'configured-store.myshopify.com']);

        $response = $this->withSession([
            'shopify.authenticated' => true,
            'shopify.shop_domain' => 'configured-store.myshopify.com',
        ])
            ->get('/fullscript/status');

        $response->assertOk()
            ->assertViewHas('connected', true)
            ->assertDontSee('secret-access-token')
            ->assertDontSee('secret-refresh-token');
    }
}
