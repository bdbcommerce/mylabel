<?php

namespace Database\Factories;

use App\Models\OfferTemplate;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<OfferTemplate>
 */
class OfferTemplateFactory extends Factory
{
    /**
     * Complete uz/ru/en texts of a standard commercial offer.
     *
     * @var array<string, array<string, string>>
     */
    public const STANDARD_TEXTS = [
        'uz' => [
            'title' => 'Tijorat taklifi',
            'intro' => 'Hurmatli hamkor! Soʻrovingizga javoban quyidagi tovarlar va xizmatlarni yetkazib berishni taklif qilamiz. Narxlar QQS bilan koʻrsatilgan.',
            'payment_terms' => '100% oldindan toʻlov, hisob-faktura sanasidan boshlab 5 bank kuni ichida.',
            'delivery' => 'Toʻlovdan keyin 3–5 ish kuni. Toshkent shahri boʻylab yetkazib berish bepul.',
            'warranty' => 'Skaner, TSD va printerlar uchun 12 oy; etiketka va ribbonlar uchun — sifat kafolati.',
            'footer' => 'Hamkorligingiz uchun rahmat!',
            'position' => 'Direktor',
        ],
        'ru' => [
            'title' => 'Коммерческое предложение',
            'intro' => 'Уважаемые партнёры! В ответ на ваш запрос предлагаем поставку следующих товаров и услуг. Цены указаны с учётом НДС.',
            'payment_terms' => '100% предоплата в течение 5 банковских дней с даты счёта-фактуры.',
            'delivery' => '3–5 рабочих дней после оплаты. Доставка по Ташкенту бесплатно.',
            'warranty' => '12 месяцев на сканеры, ТСД и принтеры; на этикетки и риббоны — гарантия качества.',
            'footer' => 'Благодарим за сотрудничество!',
            'position' => 'Директор',
        ],
        'en' => [
            'title' => 'Commercial offer',
            'intro' => 'Dear partner, in response to your request we are pleased to offer the following goods and services. Prices include VAT.',
            'payment_terms' => '100% prepayment within 5 banking days of the invoice date.',
            'delivery' => '3–5 working days after payment. Free delivery within Tashkent.',
            'warranty' => '12 months for scanners, mobile computers and printers; labels and ribbons carry a quality guarantee.',
            'footer' => 'Thank you for your business!',
            'position' => 'Director',
        ],
    ];

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => 'Standart '.fake()->unique()->numberBetween(1, 9999),
            'accent_color' => OfferTemplate::DEFAULT_ACCENT,
            'signatory_name' => 'Rustam Aliyev',
            'texts' => self::STANDARD_TEXTS,
            'columns' => OfferTemplate::COLUMNS,
            'is_default' => false,
            'is_active' => true,
        ];
    }

    public function asDefault(): static
    {
        return $this->state(fn (array $attributes): array => ['is_default' => true]);
    }

    public function inactive(): static
    {
        return $this->state(fn (array $attributes): array => ['is_active' => false]);
    }

    /**
     * Only these languages have texts (the others are empty).
     *
     * @param  list<string>  $locales
     */
    public function onlyLanguages(array $locales): static
    {
        return $this->state(fn (array $attributes): array => [
            'texts' => array_intersect_key(self::STANDARD_TEXTS, array_flip($locales)),
        ]);
    }
}
