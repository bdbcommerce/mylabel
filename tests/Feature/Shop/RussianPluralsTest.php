<?php

namespace Tests\Feature\Shop;

use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Russian plurals from 21 up (user, 2026-10-31): 21 "товар", 22 "товара", 25 / 111 "товаров". The strings list the three
 * forms without ranges (Laravel picks one by the ru plural rule) and keep their {0} / {1} special cases LAST, because
 * Laravel drops the conditions and counts every segment when no condition matches.
 */
class RussianPluralsTest extends TestCase
{
    /**
     * @return array<string, array{0: string, 1: array<int, string>}>
     */
    public static function strings(): array
    {
        return [
            'products_count' => ['shop.products_count', [
                0 => 'Нет товаров', 1 => '1 товар', 2 => '2 товара', 5 => '5 товаров', 11 => '11 товаров',
                21 => '21 товар', 22 => '22 товара', 25 => '25 товаров', 111 => '111 товаров',
            ]],
            'filters.show' => ['shop.filters.show', [
                0 => 'Нет подходящих товаров', 1 => 'Показать 1 товар', 2 => 'Показать 2 товара', 5 => 'Показать 5 товаров',
                11 => 'Показать 11 товаров', 21 => 'Показать 21 товар', 22 => 'Показать 22 товара', 25 => 'Показать 25 товаров',
                111 => 'Показать 111 товаров',
            ]],
            'product.months' => ['shop.product.months', [
                1 => '1 месяц', 2 => '2 месяца', 5 => '5 месяцев', 11 => '11 месяцев', 21 => '21 месяц', 22 => '22 месяца',
                25 => '25 месяцев', 111 => '111 месяцев',
            ]],
            'compare_page.intro' => ['shop.compare_page.intro', [
                1 => '1 товар.', 2 => '2 товара рядом.', 5 => '5 товаров рядом.', 11 => '11 товаров рядом.', 21 => '21 товар рядом.',
                22 => '22 товара рядом.', 25 => '25 товаров рядом.', 111 => '111 товаров рядом.',
            ]],
            'offer days_left' => ['offer_document.page_ui.days_left', [
                0 => 'сегодня последний день', 1 => 'ещё 1 день', 2 => 'ещё 2 дня', 5 => 'ещё 5 дней', 11 => 'ещё 11 дней',
                21 => 'ещё 21 день', 22 => 'ещё 22 дня', 25 => 'ещё 25 дней', 111 => 'ещё 111 дней',
            ]],
        ];
    }

    /**
     * @param  array<int, string>  $expected
     */
    #[DataProvider('strings')]
    public function test_russian_plural_forms(string $key, array $expected): void
    {
        foreach ($expected as $count => $text) {
            $this->assertStringStartsWith($text, trans_choice($key, $count, ['count' => $count], 'ru'), "{$key} for {$count}");
        }
    }

    public function test_no_russian_shop_string_uses_an_open_ended_five_plus_range(): void
    {
        foreach (['shop', 'offer_document'] as $file) {
            $this->assertStringNotContainsString('[5,*]', file_get_contents(lang_path("ru/{$file}.php")), "lang/ru/{$file}.php");
        }
    }
}
