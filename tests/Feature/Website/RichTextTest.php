<?php

namespace Tests\Feature\Website;

use App\Services\Website\RichText;
use Tests\TestCase;

/**
 * The server allowlist for post and page text (S6): only p h2 h3 strong em ul ol li blockquote a[href] img[src alt]
 * figure figcaption br survive; links are limited to shop paths, http(s), mailto and tel (external ones get
 * rel/target); pictures only from our public disk under website/.
 */
class RichTextTest extends TestCase
{
    private function clean(string $html): string
    {
        return app(RichText::class)->sanitize($html);
    }

    public function test_allowlisted_tags_are_kept_and_attributes_dropped(): void
    {
        $html = $this->clean('<h2 class="x" style="color:red">Title</h2><p><strong>Bold</strong> <em>it</em><br>line</p><ul><li>a</li></ul><ol><li>b</li></ol><blockquote><p>q</p></blockquote>');

        $this->assertSame('<h2>Title</h2><p><strong>Bold</strong> <em>it</em><br>line</p><ul><li>a</li></ul><ol><li>b</li></ol><blockquote><p>q</p></blockquote>', $html);
    }

    public function test_scripts_iframes_styles_and_unknown_tags_are_removed(): void
    {
        $html = $this->clean('<p onclick="x()">Hi<script>alert(1)</script></p><iframe src="https://evil.test"></iframe><style>p{}</style><h1>Big</h1><div><span>kept text</span></div>');

        $this->assertStringNotContainsString('script', $html);
        $this->assertStringNotContainsString('iframe', $html);
        $this->assertStringNotContainsString('onclick', $html);
        $this->assertStringNotContainsString('<h1', $html);
        $this->assertStringNotContainsString('<div', $html);
        $this->assertStringContainsString('kept text', $html);
    }

    public function test_links_keep_only_allowed_schemes_and_external_ones_open_in_a_new_tab(): void
    {
        $html = $this->clean('<p><a href="/catalog/labels" target="_top">shop</a> <a href="https://zebra.com/x">zebra</a> <a href="mailto:a@b.uz">mail</a> <a href="tel:+998901234567">tel</a> <a href="javascript:alert(1)">js</a> <a href="//evil.test">proto</a> <a href="ftp://x.test">ftp</a></p>');

        $this->assertStringContainsString('<a href="/catalog/labels">shop</a>', $html);
        $this->assertStringContainsString('<a href="https://zebra.com/x" rel="noopener nofollow" target="_blank">zebra</a>', $html);
        $this->assertStringContainsString('<a href="mailto:a@b.uz">mail</a>', $html);
        $this->assertStringContainsString('<a href="tel:+998901234567">tel</a>', $html);
        $this->assertStringNotContainsString('javascript', $html);
        $this->assertStringNotContainsString('evil.test', $html);
        $this->assertStringNotContainsString('ftp:', $html);
        $this->assertStringContainsString('js', $html);
    }

    public function test_links_to_our_own_site_stay_in_the_same_tab(): void
    {
        $html = $this->clean('<p><a href="'.url('/catalog/labels').'">own</a></p>');

        $this->assertStringNotContainsString('target=', $html);
    }

    public function test_only_pictures_from_our_disk_are_kept_and_stored_as_paths(): void
    {
        $own = url('/storage/website/posts/3/a.jpg');
        $html = $this->clean('<figure><img src="'.$own.'" alt="Ribbon" class="x"><figcaption>Cap</figcaption></figure><figure><img src="https://evil.test/a.jpg" alt="x"></figure><p><img src="/storage/products/1/a.jpg"><img src="/storage/website/../secret.jpg"></p>');

        $this->assertStringContainsString('<figure><img src="/storage/website/posts/3/a.jpg" alt="Ribbon"><figcaption>Cap</figcaption></figure>', $html);
        $this->assertStringNotContainsString('evil.test', $html);
        $this->assertStringNotContainsString('products/1', $html);
        $this->assertStringNotContainsString('secret', $html);
        $this->assertSame(1, substr_count($html, '<figure>'), 'a figure left without a picture is dropped');
    }

    public function test_a_decorative_picture_keeps_an_empty_alt(): void
    {
        $html = $this->clean('<figure><img src="/storage/website/pages/1/x.png"></figure>');

        $this->assertSame('<figure><img src="/storage/website/pages/1/x.png" alt=""></figure>', $html);
    }

    public function test_empty_editor_output_counts_as_no_text(): void
    {
        $this->assertSame('', $this->clean('<p></p><p> &nbsp; </p>'));
        $this->assertFalse(RichText::hasContent('<p></p>'));
        $this->assertTrue(RichText::hasContent('<p>a</p>'));
        $this->assertTrue(RichText::hasContent('<figure><img src="/storage/website/x.png" alt=""></figure>'));
    }

    public function test_words_reading_time_and_excerpt(): void
    {
        $html = '<p>'.str_repeat('soʻz ', 450).'</p><p>second</p>';

        $this->assertSame(451, RichText::wordCount($html));
        $this->assertSame(3, RichText::readingMinutes($html));
        $this->assertSame(1, RichText::readingMinutes('<p>bir</p>'));

        $excerpt = RichText::excerpt('<p>Omborimizga Zebra ZD421t printerlarining yangi partiyasi keldi.</p><p>Ikkinchi</p>', 30);
        $this->assertStringEndsWith('…', $excerpt);
        $this->assertLessThanOrEqual(30, mb_strlen($excerpt));
        $this->assertStringNotContainsString('Ikkinchi', $excerpt);
    }
}
