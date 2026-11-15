<?php

namespace App\Models\Concerns;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;

/**
 * Per-language rows of a post or page (S6): one row per locale in `{model}_translations`, `is_complete` (title and
 * text) kept by the translation model on save. A language that isn't complete is hidden on the shop in that language.
 *
 * @property-read Collection<int, Model> $translations
 */
trait HasWebsiteTranslations
{
    /**
     * The row of a language from the loaded translations (null when that language has none).
     */
    public function translation(string $locale): ?Model
    {
        return $this->translations->firstWhere('locale', $locale);
    }

    public function isCompleteIn(string $locale): bool
    {
        return (bool) $this->translation($locale)?->is_complete;
    }

    /**
     * The uz title (the CRM's name for the record), else the first title in any language.
     */
    public function displayTitle(): string
    {
        $title = $this->translation(config('crm.default_locale'))?->title
            ?? $this->translations->first(fn (Model $translation): bool => filled($translation->title))?->title;

        return (string) $title;
    }

    /**
     * Completeness of every CRM language: complete (title + text), partial (something typed) or empty.
     *
     * @return array<string, string>
     */
    public function languageStates(): array
    {
        $states = [];

        foreach (config('crm.locales') as $locale) {
            $translation = $this->translation($locale);
            $states[$locale] = match (true) {
                $translation === null => 'empty',
                (bool) $translation->is_complete => 'complete',
                filled($translation->title) || filled(strip_tags((string) $translation->body)) => 'partial',
                default => 'empty',
            };
        }

        return $states;
    }

    /**
     * Keep records with a complete translation in this language.
     *
     * @param  Builder<static>  $query
     */
    public function scopeCompleteIn(Builder $query, string $locale): void
    {
        $query->whereHas('translations', fn (Builder $translation) => $translation->where('locale', $locale)->where('is_complete', true));
    }
}
