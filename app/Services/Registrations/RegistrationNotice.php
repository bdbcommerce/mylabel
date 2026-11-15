<?php

namespace App\Services\Registrations;

use App\Models\CompanyRegistration;

/**
 * The Telegram message a person gets when their registration is reviewed, in their language. The job sends it (HTML)
 * and the Approve / Reject dialogs preview it (plain text, exactly as the person will read it).
 *
 * - Approved: the standard notice (with the Mini App button).
 * - Rejected with a staff message (reason dialog): that message alone, as written.
 * - Rejected without one (older registrations): the standard notice plus the reason, if any.
 */
class RegistrationNotice
{
    public static function localeFor(CompanyRegistration $registration): string
    {
        $user = $registration->user;

        if ($user?->locale !== null) {
            return $user->preferredLocale();
        }

        return $user?->telegramAccount?->preferredLocale() ?? $registration->telegramAccount?->preferredLocale() ?? 'uz';
    }

    /**
     * The message as HTML for sendMessage (parse_mode HTML).
     */
    public static function approvedHtml(CompanyRegistration $registration): string
    {
        return __('telegram.assistant.approved', ['name' => e(self::name($registration)), 'company' => e(self::company($registration))], self::localeFor($registration));
    }

    public static function rejectedHtml(CompanyRegistration $registration): string
    {
        $locale = self::localeFor($registration);

        if ($registration->rejection_reason_code !== null && filled($registration->rejection_reason)) {
            return e($registration->rejection_reason);
        }

        return __('telegram.assistant.rejected', ['name' => e(self::name($registration)), 'company' => e(self::company($registration))], $locale)
            .(filled($registration->rejection_reason) ? "\n\n".__('telegram.assistant.rejected_reason', ['reason' => e($registration->rejection_reason)], $locale) : '');
    }

    /**
     * What the person reads: the HTML message without tags or entities.
     */
    public static function plain(string $html): string
    {
        return html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    private static function name(CompanyRegistration $registration): string
    {
        return (string) ($registration->user?->name ?? $registration->full_name);
    }

    private static function company(CompanyRegistration $registration): string
    {
        return (string) ($registration->company?->displayName() ?? $registration->company_name ?? $registration->tax_id);
    }
}
