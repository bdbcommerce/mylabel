<?php

namespace Tests\Feature\CustomerLink;

use App\Http\Middleware\BlockOfferEnumeration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Customer-link abuse limits: 429s carry the same privacy headers as every other /offer response, and an IP
 * that collects 20 not-found responses in an hour is blocked from /offer/* for the rest of that hour.
 */
class OfferLinkAbuseTest extends TestCase
{
    use CustomerLinkFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpCustomerLink();
    }

    public function test_a_rate_limited_view_carries_the_privacy_headers(): void
    {
        $offer = $this->sentOffer();

        for ($i = 0; $i < 30; $i++) {
            $this->get($this->linkUrl($offer))->assertOk();
        }

        $this->assertPrivacyHeaders($this->get($this->linkUrl($offer))->assertTooManyRequests());
    }

    public function test_a_rate_limited_accept_carries_the_privacy_headers(): void
    {
        $offer = $this->sentOffer();

        for ($i = 0; $i < 5; $i++) {
            $this->post($this->linkUrl($offer, '/accept'), ['customer_name' => '', 'customer_phone' => ''])->assertRedirect();
        }

        $this->assertPrivacyHeaders($this->post($this->linkUrl($offer, '/accept'), [])->assertTooManyRequests());
    }

    public function test_twenty_not_found_responses_block_the_ip_from_every_offer_link_for_the_hour(): void
    {
        $offer = $this->sentOffer();

        for ($i = 0; $i < BlockOfferEnumeration::MAX_NOT_FOUND; $i++) {
            $this->get('/offer/OFR-2026-000001-'.str_pad((string) $i, 16, 'x'))->assertNotFound();
        }

        $blocked = $this->get($this->linkUrl($offer))->assertTooManyRequests();
        $this->assertPrivacyHeaders($blocked);
        $this->assertGreaterThan(0, (int) $blocked->headers->get('Retry-After'));
        $this->get($this->linkUrl($offer, '/pdf'))->assertTooManyRequests();
        $this->post($this->linkUrl($offer, '/accept'), [])->assertTooManyRequests();

        // Other IPs are unaffected.
        $this->get($this->linkUrl($offer), ['REMOTE_ADDR' => '10.0.0.7'])->assertOk();

        // The block lasts for the rest of the hour that started with the first 404, then lifts.
        $this->travel(59)->minutes();
        $this->get($this->linkUrl($offer))->assertTooManyRequests();
        $this->travel(2)->minutes();
        $this->get($this->linkUrl($offer))->assertOk();
    }

    public function test_nineteen_not_found_responses_do_not_block(): void
    {
        $offer = $this->sentOffer();

        for ($i = 0; $i < BlockOfferEnumeration::MAX_NOT_FOUND - 1; $i++) {
            $this->get('/offer/nope-'.$i)->assertNotFound();
        }

        $this->get($this->linkUrl($offer))->assertOk();
    }

    public function test_not_found_responses_older_than_the_hour_do_not_count(): void
    {
        $offer = $this->sentOffer();

        for ($i = 0; $i < 10; $i++) {
            $this->get('/offer/nope-'.$i)->assertNotFound();
        }

        $this->travel(61)->minutes();

        for ($i = 0; $i < 10; $i++) {
            $this->get('/offer/again-'.$i)->assertNotFound();
        }

        $this->get($this->linkUrl($offer))->assertOk();
    }

    public function test_preview_bots_are_counted_like_anyone_else(): void
    {
        $offer = $this->sentOffer();
        $bot = ['User-Agent' => 'TelegramBot (like TwitterBot)'];

        for ($i = 0; $i < BlockOfferEnumeration::MAX_NOT_FOUND; $i++) {
            $this->get('/offer/nope-'.$i, $bot)->assertNotFound();
        }

        $this->get($this->linkUrl($offer), $bot)->assertTooManyRequests();
    }

    public function test_a_blocked_ip_can_still_use_the_crm(): void
    {
        for ($i = 0; $i < BlockOfferEnumeration::MAX_NOT_FOUND; $i++) {
            $this->get('/offer/nope-'.$i)->assertNotFound();
        }

        $this->get(route('crm.login'))->assertOk();
        $this->actingAs($this->operator)->get(route('crm.offers'))->assertOk();
    }

    private function assertPrivacyHeaders(TestResponse $response): void
    {
        $response->assertHeader('X-Robots-Tag', 'noindex, nofollow, noarchive')
            ->assertHeader('Referrer-Policy', 'no-referrer')
            ->assertHeader('X-Frame-Options', 'DENY');
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->assertStringContainsString("frame-ancestors 'none'", (string) $response->headers->get('Content-Security-Policy'));
    }
}
