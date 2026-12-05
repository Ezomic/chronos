<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Portal\IdPortalClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class IdPortalClientTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Config::set('services.thijssensoftware.base_url', 'https://id.example.test');
        Config::set('services.thijssensoftware.client_id', 'client-id');
        Config::set('services.thijssensoftware.client_secret', 'client-secret');
        Config::set('services.thijssensoftware.slug', 'chronos');
    }

    public function test_a_failure_is_not_retried_for_a_minute(): void
    {
        $user = User::factory()->create();
        Http::fake(['*/oauth/token' => Http::response([], 503)]);

        app(IdPortalClient::class)->appsFor($user);
        app(IdPortalClient::class)->appsFor($user);

        Http::assertSentCount(1);

        $this->travel(61)->seconds();
        app(IdPortalClient::class)->appsFor($user);

        Http::assertSentCount(2);
    }

    public function test_a_page_asks_id_once_for_both_portal_props(): void
    {
        Http::fake([
            '*/oauth/token' => Http::response(['access_token' => 'token', 'expires_in' => 600]),
            '*/api/portal/apps' => Http::response(['applications' => [], 'categories' => []], 500),
        ]);

        $this->actingAs(User::factory()->create())->get(route('dashboard'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('portalApps', [])->where('portalCategories', []));

        Http::assertSentCount(2);
    }

    public function test_a_timeout_does_not_break_the_page(): void
    {
        Http::fake(fn () => throw new ConnectionException('cURL error 28: Operation timed out'));

        $this->actingAs(User::factory()->create())->get(route('dashboard'))->assertOk();
    }
}
