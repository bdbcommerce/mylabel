<?php

namespace Tests\Feature\PartnerApi;

use App\Enums\RegistrationStatus;
use App\Models\PartnerFeed;
use App\Models\Product;
use App\Services\PartnerApi\PartnerFeedGenerator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

/**
 * GET /api/v1/partner/products (user, 2026-10-29): Bearer token (401 unknown / revoked, 403 company suspended),
 * 1 request a minute per token, the stored file served as is with its creation time in the body, Last-Modified and
 * X-Generated-At.
 */
class PartnerApiEndpointTest extends TestCase
{
    use RefreshDatabase;

    private PartnerFeed $feed;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-10-29 06:00:07', 'Asia/Tashkent'));
        $this->feed = PartnerFeed::factory()->create();
        $this->feed->feedProducts()->create(['product_id' => Product::factory()->create(['base_price' => 250_000])->id]);
        app(PartnerFeedGenerator::class)->generate($this->feed);
        $this->token = $this->feed->issueToken(null);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        RateLimiter::clear('partner-feed:'.$this->feed->id);

        parent::tearDown();
    }

    private function fetch(?string $token = null, array $headers = []): \Illuminate\Testing\TestResponse
    {
        return $this->getJson(route('partner-api.products'), array_merge(['Authorization' => 'Bearer '.($token ?? $this->token)], $headers));
    }

    public function test_it_returns_the_stored_file_with_its_creation_time_in_the_body_and_headers(): void
    {
        $response = $this->fetch()->assertOk()
            ->assertHeader('Content-Type', 'application/json; charset=utf-8')
            ->assertHeader('X-Generated-At', '2026-10-29T06:00:07+05:00')
            ->assertHeader('Last-Modified', 'Thu, 29 Oct 2026 01:00:07 GMT')
            ->assertHeader('ETag');

        $this->assertSame($this->feed->fresh()->payload, $response->getContent());
        $response->assertJsonPath('generated_at', '2026-10-29T06:00:07+05:00')
            ->assertJsonPath('currency', 'UZS')
            ->assertJsonPath('prices_include_vat', true)
            ->assertJsonPath('products.0.price', 250000);
    }

    public function test_it_records_last_used_and_never_logs_the_token(): void
    {
        Log::spy();

        $this->fetch()->assertOk();

        $this->assertNotNull($this->feed->fresh()->token_last_used_at);
        Log::shouldNotHaveReceived('info');
        Log::shouldNotHaveReceived('warning');
        Log::shouldNotHaveReceived('error');
        $this->assertDatabaseMissing('partner_feeds', ['token_hash' => $this->token]);
        $this->assertSame(hash('sha256', $this->token), $this->feed->fresh()->token_hash);
    }

    public function test_the_file_is_not_rebuilt_when_served(): void
    {
        $before = $this->feed->fresh()->payload;
        Product::query()->update(['base_price' => 999_000]);

        $this->fetch()->assertOk();

        $this->assertSame($before, $this->feed->fresh()->payload);
    }

    public function test_unknown_missing_and_revoked_tokens_get_the_same_401(): void
    {
        $unknown = $this->fetch('mlp_'.str_repeat('x', 48))->assertUnauthorized()->assertHeader('WWW-Authenticate', 'Bearer');
        $malformed = $this->fetch('nonsense')->assertUnauthorized();
        $missing = $this->getJson(route('partner-api.products'))->assertUnauthorized();

        $this->feed->fresh()->revokeToken();
        $revoked = $this->fetch()->assertUnauthorized();

        foreach ([$malformed, $missing, $revoked] as $response) {
            $this->assertSame($unknown->json(), $response->json());
        }
    }

    public function test_a_regenerated_token_replaces_the_old_one(): void
    {
        $newToken = $this->feed->fresh()->issueToken(null);

        $this->fetch()->assertUnauthorized();
        $this->fetch($newToken)->assertOk();
    }

    public function test_a_blocked_or_unapproved_company_gets_403(): void
    {
        $this->feed->company->update(['status' => 'blocked']);
        $this->fetch()->assertForbidden()->assertJsonStructure(['message']);

        $this->feed->company->update(['status' => 'active', 'registration_status' => RegistrationStatus::Pending]);
        $this->fetch()->assertForbidden();
    }

    public function test_one_request_a_minute_per_token_then_429_with_retry_after(): void
    {
        $this->fetch()->assertOk();

        $this->fetch()->assertTooManyRequests()->assertHeader('Retry-After');

        // Another partner is not affected.
        $other = PartnerFeed::factory()->create();
        app(PartnerFeedGenerator::class)->generate($other);
        $this->fetch($other->issueToken(null))->assertOk();
        RateLimiter::clear('partner-feed:'.$other->id);

        $this->travel(61)->seconds();
        $this->fetch()->assertOk();
    }

    public function test_no_generated_file_yet_is_a_404(): void
    {
        $feed = PartnerFeed::factory()->create();
        $token = $feed->issueToken(null);

        $this->fetch($token)->assertNotFound()->assertJsonStructure(['message']);
        RateLimiter::clear('partner-feed:'.$feed->id);
    }

    public function test_a_matching_etag_gets_304(): void
    {
        $etag = $this->fetch()->headers->get('ETag');
        $this->travel(61)->seconds();

        $this->fetch(headers: ['If-None-Match' => $etag])->assertStatus(304);
    }

    public function test_the_route_is_stateless(): void
    {
        $this->fetch()->assertOk()->assertCookieMissing(config('session.cookie'));
    }
}
