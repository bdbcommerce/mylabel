<?php

namespace App\Services\SupplierInvoices;

use App\Enums\SupplierInvoiceParseState;
use App\Enums\SupplierInvoiceStatus;
use App\Models\SupplierInvoice;
use App\Models\User;
use App\Services\Telegram\BotApi;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The login bot's short replies in the intake group (user G, 2026-11-21), in the group language (the CRM default,
 * uz), as a reply to the file message. Never an amount or a bank detail: invoice number, supplier name and what
 * happened. A reply that can't be delivered is logged, never retried.
 */
class IntakeReplies
{
    public function __construct(private BotApi $bot) {}

    /**
     * After a reading: "Read: SINV-…, supplier X — approved automatically / waits for approval / needs review / not an
     * invoice / duplicate of …", or "couldn't read".
     */
    public function result(SupplierInvoice $invoice): void
    {
        $invoice->loadMissing(['company' => fn ($query) => $query->withTrashed(), 'duplicateOf', 'files']);
        $file = $invoice->files->first();

        if ($file === null) {
            return;
        }

        $locale = self::locale();
        $outcome = match (true) {
            $invoice->parse_state === SupplierInvoiceParseState::Failed => __('supplier_invoices.intake.outcome.unreadable', [], $locale),
            $invoice->parse_state === SupplierInvoiceParseState::NotInvoice => __('supplier_invoices.intake.outcome.not_invoice', [], $locale),
            $invoice->duplicateOf !== null => __('supplier_invoices.intake.outcome.duplicate', ['number' => e($invoice->duplicateOf->number)], $locale),
            $invoice->status === SupplierInvoiceStatus::Approved && $invoice->auto_approved => __('supplier_invoices.intake.outcome.auto_approved', [], $locale),
            $invoice->status === SupplierInvoiceStatus::Matched => __('supplier_invoices.intake.outcome.waits_approval', [], $locale),
            default => __('supplier_invoices.intake.outcome.needs_review', [], $locale),
        };
        $supplier = $invoice->company?->displayName() ?? $invoice->supplier_name_read ?? __('supplier_invoices.intake.unknown_supplier', [], $locale);

        $this->send((int) $file->telegram_chat_id, (int) $file->telegram_message_id, __('supplier_invoices.intake.read', [
            'number' => e($invoice->number),
            'supplier' => e(mb_substr($supplier, 0, 120)),
            'outcome' => $outcome,
        ], $locale), $invoice->id);
    }

    /**
     * A short notice about a file that wasn't taken (duplicate, format, size, limit).
     *
     * @param  array<string, string>  $params
     */
    public function notice(int $chatId, int $messageId, string $key, array $params = []): void
    {
        $this->send($chatId, $messageId, __("supplier_invoices.intake.{$key}", array_map('e', $params), self::locale()));
    }

    /**
     * A file came to a group while TELEGRAM_INVOICE_GROUP_ID is empty: every admin with Telegram is told once (in
     * their language) that intake is off, with that group's chat id to configure it.
     */
    public function notifyUnconfigured(int $chatId, ?string $title): void
    {
        if (! Cache::add('supplier-invoices:intake-unconfigured-notified', true, now()->addYears(10))) {
            return;
        }

        foreach (User::role('admin')->whereNotNull('telegram_chat_id')->get() as $admin) {
            $locale = $admin->preferredLocale();

            try {
                $this->bot->sendMessage((int) $admin->telegram_chat_id, __('supplier_invoices.intake.unconfigured', [
                    'chat_id' => (string) $chatId,
                    'title' => e(mb_substr((string) $title, 0, 120) ?: '—'),
                ], $locale));
            } catch (Throwable $exception) {
                Log::warning('Invoice intake notice not delivered.', ['user_id' => $admin->id, 'error' => $exception->getMessage()]);
            }
        }
    }

    public static function locale(): string
    {
        return (string) config('crm.default_locale', 'uz');
    }

    private function send(int $chatId, int $messageId, string $text, ?string $invoiceId = null): void
    {
        try {
            $this->bot->replyTo($chatId, $messageId, $text);
        } catch (Throwable $exception) {
            Log::warning('Invoice intake reply not delivered.', ['supplier_invoice_id' => $invoiceId, 'chat_id' => $chatId, 'error' => $exception->getMessage()]);
        }
    }
}
