<?php

namespace Tests\Feature\CustomerLink;

use App\Enums\CompanyStatus;
use App\Enums\OfferStatus;
use App\Models\DocumentStatusHistory;
use App\Models\Offer;
use App\Services\Documents\OfferDocument;
use App\Services\Documents\OfferPublicLink;
use App\Services\Documents\OfferWorkflow;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\RateLimiter;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PublicOfferLinkTest extends TestCase
{
    use CustomerLinkFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpCustomerLink();
    }

    public function test_a_sent_offer_shows_the_document_in_its_language_with_print_pdf_and_accept(): void
    {
        $offer = $this->sentOffer();

        $this->assertSame('ru', $offer->language, 'defaults to the recipient contact language');

        $this->get($this->linkUrl($offer))
            ->assertOk()
            ->assertSee(['Коммерческое предложение', $offer->number, '"SAMARQAND AGRO INVEST" MChJ', 'Картридж HP 59A', 'Принять предложение', 'Скачать PDF', 'Печать'])
            ->assertSee('Aziza Karimova')
            ->assertSee('+998 90 123 45 67')
            ->assertDontSee('+998 97 777 77 77')
            ->assertSee('в т.ч. НДС 12%')
            ->assertDontSee('lang="uz"', false);
    }

    public function test_the_page_never_shows_internal_data(): void
    {
        $offer = $this->draftOffer(['notes' => 'Secret internal note']);
        $offer = app(OfferWorkflow::class)->send($offer, $this->operator)->fresh();

        $this->get($this->linkUrl($offer))
            ->assertOk()
            ->assertDontSee(['Secret internal note', $offer->id, '/crm/', $offer->priceType->name, 'wire:'], false);
    }

    public function test_only_the_code_is_checked_not_the_readable_number(): void
    {
        $offer = $this->sentOffer();

        $this->get('/offer/ANYTHING-'.$offer->public_code)->assertOk()->assertSee($offer->number);
        $this->get('/offer/'.$offer->public_code)->assertOk();
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function notFoundCases(): array
    {
        return [
            'unknown code' => ['unknown'],
            'malformed code' => ['malformed'],
            'link off (Public unticked)' => ['off'],
            'regenerated (old code)' => ['regenerated'],
            'draft not yet sent' => ['draft'],
            'archived draft' => ['archived'],
            'deleted draft' => ['deleted'],
        ];
    }

    #[DataProvider('notFoundCases')]
    public function test_every_link_that_does_not_open_gets_the_same_404(string $case): void
    {
        $url = match ($case) {
            'unknown' => '/offer/OFR-2026-000001-'.str_repeat('a', 16),
            'malformed' => '/offer/OFR-2026-000001-short',
            'off' => (function (): string {
                $offer = $this->sentOffer();
                app(OfferPublicLink::class)->disable($offer);

                return $this->linkUrl($offer);
            })(),
            'regenerated' => (function (): string {
                $offer = $this->sentOffer();
                $old = $this->linkUrl($offer);
                app(OfferPublicLink::class)->regenerate($offer);

                return $old;
            })(),
            'draft' => $this->linkUrl(app(OfferPublicLink::class)->enable($this->draftOffer())),
            'archived' => (function (): string {
                $offer = app(OfferPublicLink::class)->enable($this->draftOffer());
                $offer->forceFill(['archived_at' => now()])->save();

                return $this->linkUrl($offer);
            })(),
            'deleted' => (function (): string {
                $offer = app(OfferPublicLink::class)->enable($this->draftOffer());
                $offer->delete();

                return $this->linkUrl($offer);
            })(),
        };

        $reference = $this->get('/offer/OFR-2026-000001-'.str_repeat('z', 16));
        $response = $this->get($url);

        $response->assertNotFound()->assertSee(__('offer_document.not_found.title'))->assertDontSee('og:title', false);
        $this->assertSame($reference->getContent(), $response->getContent());
    }

    public function test_every_response_carries_the_privacy_headers(): void
    {
        $offer = $this->sentOffer();

        foreach ([$this->linkUrl($offer), $this->linkUrl($offer, '/pdf'), '/offer/nope'] as $url) {
            $response = $this->get($url);
            $response->assertHeader('X-Robots-Tag', 'noindex, nofollow, noarchive')
                ->assertHeader('Referrer-Policy', 'no-referrer')
                ->assertHeader('X-Frame-Options', 'DENY');
            $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'), $url);
            $this->assertStringContainsString("frame-ancestors 'none'", $response->headers->get('Content-Security-Policy'));
        }

        $this->get($this->linkUrl($offer))->assertSee('<meta name="robots" content="noindex, nofollow, noarchive">', false);
    }

    public function test_robots_txt_disallows_offer_links(): void
    {
        $this->assertStringContainsString('Disallow: /offer/', file_get_contents(public_path('robots.txt')));
    }

    public function test_link_preview_tags_are_in_the_offer_language_and_never_show_the_total(): void
    {
        $offer = $this->sentOffer(['language' => 'uz']);
        $total = OfferDocument::money($offer->total);

        $response = $this->get($this->linkUrl($offer), ['User-Agent' => 'TelegramBot (like TwitterBot)'])->assertOk();

        $response->assertSee('<meta property="og:title" content="Tijorat taklifi № '.$offer->number.'">', false)
            ->assertSee('<meta property="og:site_name" content="MYLABEL TRADE">', false)
            ->assertSee('<meta property="og:locale" content="uz_UZ">', false)
            ->assertSee('<meta property="og:url" content="'.url($this->linkUrl($offer)).'">', false)
            ->assertSee('name="twitter:card"', false);

        preg_match('/<meta property="og:description" content="([^"]*)"/', $response->getContent(), $match);
        $this->assertStringContainsString('1 ta mahsulot', html_entity_decode($match[1]));
        $this->assertStringNotContainsString($total, html_entity_decode($match[1]));
    }

    public function test_preview_bots_trigger_nothing_and_are_not_rate_limited(): void
    {
        $offer = $this->sentOffer();
        $historyRows = DocumentStatusHistory::count();

        for ($i = 0; $i < 35; $i++) {
            $this->get($this->linkUrl($offer), ['User-Agent' => 'WhatsApp/2.23.20.0'])->assertOk();
        }

        $this->assertSame($historyRows, DocumentStatusHistory::count());
        $this->assertSame(OfferStatus::Sent, $offer->fresh()->status);
    }

    public function test_views_are_rate_limited_per_ip(): void
    {
        $offer = $this->sentOffer();

        for ($i = 0; $i < 30; $i++) {
            $this->get($this->linkUrl($offer))->assertOk();
        }

        $this->get($this->linkUrl($offer))->assertTooManyRequests();
        $this->get($this->linkUrl($offer), ['REMOTE_ADDR' => '10.0.0.9'])->assertOk();
    }

    public function test_pdf_downloads_are_rate_limited_per_ip(): void
    {
        $offer = $this->sentOffer();
        RateLimiter::clear('offer-pdf');

        for ($i = 0; $i < 10; $i++) {
            $this->get($this->linkUrl($offer, '/pdf'))->assertOk();
        }

        $this->get($this->linkUrl($offer, '/pdf'))->assertTooManyRequests();
    }

    public function test_closed_offers_show_only_a_notice_with_the_date_and_manager(): void
    {
        $accepted = $this->sentOffer();
        app(OfferWorkflow::class)->accept($accepted, $this->operator);

        $this->get($this->linkUrl($accepted))->assertOk()
            ->assertSee('Это предложение принято')
            ->assertSee('Aziza Karimova')
            ->assertDontSee(['Картридж HP 59A', 'Принять предложение', OfferDocument::money($accepted->total)])
            ->assertSee('<meta property="og:description" content="Коммерческое предложение № '.$accepted->number.' · больше не действует">', false);

        $rejected = $this->sentOffer(['language' => 'en']);
        app(OfferWorkflow::class)->reject($rejected, $this->operator, 'Too expensive');
        $this->get($this->linkUrl($rejected))->assertOk()->assertSee('This offer is no longer available')->assertDontSee('Too expensive');

        $overdue = $this->sentOffer(['language' => 'en']);
        Offer::whereKey($overdue->id)->update(['valid_until' => today()->subDay()]);
        $this->get($this->linkUrl($overdue))->assertOk()->assertSee('This offer has expired');
        $this->get($this->linkUrl($overdue, '/pdf'))->assertNotFound();

        $blocked = $this->sentOffer(['language' => 'en']);
        $this->company->update(['status' => CompanyStatus::Blocked]);
        $this->get($this->linkUrl($blocked))->assertOk()->assertSee('This offer is no longer available')->assertDontSee(['Blocked', 'blocked']);
    }

    public function test_signed_in_staff_see_a_banner_and_no_accept(): void
    {
        $offer = $this->sentOffer();

        $this->actingAs($this->operator)->get($this->linkUrl($offer))
            ->assertOk()
            ->assertSee(__('offer_document.page_ui.staff_banner', [], 'ru'))
            ->assertDontSee(['href="?accept=1#accept"', '<dialog id="accept"'], false);
    }

    public function test_public_pages_use_their_own_short_session_cookie(): void
    {
        $offer = $this->sentOffer();

        $response = $this->get($this->linkUrl($offer));

        $cookie = collect($response->headers->getCookies())->first(fn ($cookie) => $cookie->getName() === 'offer_session');
        $this->assertNotNull($cookie);
        $this->assertSame('/offer', $cookie->getPath());
        $this->assertLessThanOrEqual(now()->addMinutes(121)->getTimestamp(), $cookie->getExpiresTime());
    }
}
