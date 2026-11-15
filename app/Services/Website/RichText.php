<?php

namespace App\Services\Website;

use Dom\Element;
use Dom\HTMLDocument;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HtmlSanitizer\HtmlSanitizer;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerConfig;

/**
 * Post and page text (S6): the HTML the Tiptap editor sends, cleaned to an allowlist on every save (the editor's own
 * schema cleans pastes first, but the server never trusts it).
 *
 * Kept: p h2 h3 strong em ul ol li blockquote a[href] img[src alt] figure figcaption br. Nothing else: no classes,
 * styles, iframes or scripts (symfony/html-sanitizer). Then a second pass:
 * - a: only /… (a shop path), https://, http://, mailto: and tel:; any other link is unwrapped to its text. Links to
 *   other sites get rel="noopener nofollow" target="_blank".
 * - img: only files on our public disk under website/ (src stored as the path, e.g. /storage/website/posts/3/x.jpg);
 *   any other picture is dropped, and so is a figure left without one. alt is always present ("" = decorative).
 */
class RichText
{
    public const MAX_INPUT_LENGTH = 1_000_000;

    public const WORDS_PER_MINUTE = 200;

    private const ALLOWED = [
        'p' => [], 'h2' => [], 'h3' => [], 'strong' => [], 'em' => [], 'ul' => [], 'ol' => [], 'li' => [],
        'blockquote' => [], 'a' => ['href'], 'img' => ['src', 'alt'], 'figure' => [], 'figcaption' => [], 'br' => [],
    ];

    /** @var list<string> */
    private const UNWRAPPED = [
        'div', 'span', 'section', 'article', 'header', 'footer', 'main', 'aside', 'font', 'u', 's', 'strike', 'small',
        'big', 'sup', 'sub', 'mark', 'code', 'pre', 'abbr', 'cite', 'q', 'del', 'ins', 'center', 'label',
        'table', 'thead', 'tbody', 'tfoot', 'tr', 'td', 'th', 'caption', 'dl', 'dt', 'dd', 'picture',
    ];

    private ?HtmlSanitizer $sanitizer = null;

    public function sanitize(?string $html): string
    {
        $html = trim((string) $html);

        if ($html === '') {
            return '';
        }

        // Pasted markup: keep the meaning of <b>/<i>/<h1>/<h4-6> as the allowed tags before the allowlist runs.
        $html = preg_replace(
            ['~<(/?)b(\s[^>]*)?>~i', '~<(/?)i(\s[^>]*)?>~i', '~<(/?)h1(\s[^>]*)?>~i', '~<(/?)h[4-6](\s[^>]*)?>~i'],
            ['<$1strong>', '<$1em>', '<$1h2>', '<$1h3>'],
            $html,
        ) ?? $html;

        $clean = $this->sanitizer()->sanitize($html);

        $document = HTMLDocument::createFromString('<!DOCTYPE html><html><body>'.$clean.'</body></html>', LIBXML_NOERROR);
        $body = $document->body;

        foreach ($body->querySelectorAll('a') as $link) {
            $this->cleanLink($link);
        }

        foreach ($body->querySelectorAll('img') as $image) {
            $this->cleanImage($image);
        }

        foreach ($body->querySelectorAll('figure') as $figure) {
            if ($figure->querySelector('img') === null) {
                $figure->remove();
            }
        }

        $result = trim($body->innerHTML);

        return self::hasContent($result) ? $result : '';
    }

    /**
     * Whether the HTML holds any text or a picture (an editor's empty "<p></p>" doesn't).
     */
    public static function hasContent(?string $html): bool
    {
        $html = (string) $html;

        return str_contains($html, '<img') || trim(html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5), " \t\n\r\0\x0B\u{00A0}") !== '';
    }

    public static function wordCount(?string $html): int
    {
        $text = self::plainText($html);

        return $text === '' ? 0 : count(preg_split('/\s+/u', $text) ?: []);
    }

    /**
     * Reading time for the shop article page: at least one minute.
     */
    public static function readingMinutes(?string $html): int
    {
        return max(1, (int) ceil(self::wordCount($html) / self::WORDS_PER_MINUTE));
    }

    /**
     * The start of the first paragraph as plain text, cut at a word boundary (cards without a summary).
     */
    public static function excerpt(?string $html, int $limit): string
    {
        $first = preg_match('/<p[^>]*>(.*?)<\/p>/su', (string) $html, $match) === 1 ? $match[1] : (string) $html;
        $text = self::plainText($first);

        if (mb_strlen($text) <= $limit) {
            return $text;
        }

        $cut = mb_substr($text, 0, $limit - 1);
        $space = mb_strrpos($cut, ' ');

        return rtrim($space !== false && $space > $limit / 2 ? mb_substr($cut, 0, $space) : $cut, ' ,.;:').'…';
    }

    public static function plainText(?string $html): string
    {
        $text = html_entity_decode(strip_tags(preg_replace('/<(br|\/p|\/li|\/h[23]|\/blockquote|\/figcaption)[^>]*>/i', ' $0', (string) $html) ?? ''), ENT_QUOTES | ENT_HTML5);

        return trim(preg_replace('/\s+/u', ' ', $text) ?? '');
    }

    /**
     * The path prefix of our public-disk URLs, e.g. "/storage/".
     */
    public static function storagePathPrefix(): string
    {
        return rtrim((string) parse_url(Storage::disk('public')->url('x'), PHP_URL_PATH), 'x');
    }

    private function cleanLink(Element $link): void
    {
        $href = trim((string) $link->getAttribute('href'));

        if (! self::isAllowedHref($href)) {
            $link->replaceWith(...iterator_to_array($link->childNodes));

            return;
        }

        $link->setAttribute('href', $href);

        if (self::isExternal($href)) {
            $link->setAttribute('rel', 'noopener nofollow');
            $link->setAttribute('target', '_blank');
        }
    }

    private function cleanImage(Element $image): void
    {
        $path = self::ownImagePath((string) $image->getAttribute('src'));

        if ($path === null) {
            $image->remove();

            return;
        }

        $image->setAttribute('src', $path);
        $image->setAttribute('alt', trim((string) $image->getAttribute('alt')));
    }

    /**
     * Only a shop path (/…, not //…), https://, http://, mailto: or tel:.
     */
    public static function isAllowedHref(string $href): bool
    {
        return preg_match('~^(/(?!/)|https?://[^\s/]|mailto:|tel:)~i', $href) === 1;
    }

    public static function isExternal(string $href): bool
    {
        if (preg_match('~^https?://~i', $href) !== 1) {
            return false;
        }

        return ! in_array(strtolower((string) parse_url($href, PHP_URL_HOST)), self::ownHosts(), true);
    }

    /**
     * The path of a picture on our public disk under website/, or null for anything else.
     */
    public static function ownImagePath(string $src): ?string
    {
        $src = trim($src);
        $parts = parse_url($src);

        if ($parts === false || ! isset($parts['path'])) {
            return null;
        }

        if (isset($parts['scheme']) || isset($parts['host'])) {
            if (! in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)
                || ! in_array(strtolower($parts['host'] ?? ''), self::ownHosts(), true)) {
                return null;
            }
        }

        $path = $parts['path'];
        $prefix = self::storagePathPrefix().'website/';

        if (! str_starts_with($path, $prefix) || str_contains($path, '..')) {
            return null;
        }

        return $path;
    }

    /**
     * @return list<string>
     */
    private static function ownHosts(): array
    {
        return array_values(array_unique(array_filter([
            strtolower((string) parse_url((string) config('app.url'), PHP_URL_HOST)),
            strtolower((string) parse_url(Storage::disk('public')->url('x'), PHP_URL_HOST)),
        ])));
    }

    private function sanitizer(): HtmlSanitizer
    {
        if ($this->sanitizer !== null) {
            return $this->sanitizer;
        }

        $config = (new HtmlSanitizerConfig)
            ->allowLinkSchemes(['http', 'https', 'mailto', 'tel'])
            ->allowRelativeLinks()
            ->allowMediaSchemes(['http', 'https'])
            ->allowRelativeMedias()
            ->withMaxInputLength(self::MAX_INPUT_LENGTH);

        foreach (self::ALLOWED as $element => $attributes) {
            $config = $config->allowElement($element, $attributes);
        }

        // Wrappers dropped but their text kept (anything else not allowed is removed with its content).
        foreach (self::UNWRAPPED as $element) {
            $config = $config->blockElement($element);
        }

        return $this->sanitizer = new HtmlSanitizer($config);
    }
}
