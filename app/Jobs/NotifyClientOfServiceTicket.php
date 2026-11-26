<?php

namespace App\Jobs;

use App\Enums\DocumentHistoryEvent;
use App\Enums\ServiceNotice;
use App\Enums\ServiceTicketStatus;
use App\Enums\TelegramMessageDirection;
use App\Enums\TelegramSource;
use App\Models\ServiceTicket;
use App\Models\User;
use App\Services\Documents\OfferDocument;
use App\Services\Documents\StatusRecorder;
use App\Services\Telegram\ConversationRecorder;
use App\Services\Telegram\TelegramBots;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Tells a ticket's contact in Telegram (assistant bot), in their language (S14 Q10, spec §5): #1 received (or the
 * visit booked), #2 the estimate waiting for approval (with the amount; approval is still recorded by staff), #3 ready
 * for pickup. Ids only. Skipped when the ticket moved on meanwhile or the contact has no Telegram; the outcome is a
 * history row on the ticket (sent / failed). A failure never touches the ticket.
 */
class NotifyClientOfServiceTicket implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /**
     * @var list<int>
     */
    public array $backoff = [60, 300, 900];

    public function __construct(public string $ticketId, public string $notice) {}

    public function handle(ConversationRecorder $recorder, StatusRecorder $history): void
    {
        $ticket = ServiceTicket::query()->with(['contact.telegramAccount', 'equipment.product'])->find($this->ticketId);
        $notice = ServiceNotice::tryFrom($this->notice);
        $contact = $ticket?->contact;

        if ($ticket === null || $notice === null || ! $this->stillDue($ticket, $notice)) {
            return;
        }

        if ($contact === null || ! $contact->hasTelegram()) {
            $history->event($ticket, $ticket->status, DocumentHistoryEvent::NoticeSkipped, null, null, null, ['notice' => $notice->value]);

            return;
        }

        $text = self::text($ticket, $notice, $contact);

        try {
            $sent = TelegramBots::assistant()->sendMessage((int) $contact->telegram_chat_id, $text);
        } catch (RequestException $exception) {
            if (in_array($exception->response->status(), [400, 403], true)) {
                Log::warning('Service ticket notice not delivered: Telegram refused the chat.', ['ticket' => $ticket->id, 'status' => $exception->response->status()]);
                $history->event($ticket, $ticket->status, DocumentHistoryEvent::NoticeFailed, null, null, null, ['notice' => $notice->value]);

                return;
            }

            throw $exception;
        }

        if ($sent !== null) {
            $conversation = $recorder->conversation(TelegramSource::Bot, (int) $contact->telegram_chat_id, $contact->telegramAccount);
            $recorder->record($conversation, $sent, TelegramMessageDirection::Out, sentByBot: true);
        }

        $history->event($ticket, $ticket->status, DocumentHistoryEvent::NoticeSent, null, null, null, ['notice' => $notice->value]);
    }

    /**
     * The message in the contact's language (HTML, values escaped).
     */
    public static function text(ServiceTicket $ticket, ServiceNotice $notice, User $contact): string
    {
        $locale = $contact->preferredLocale();
        $unit = $ticket->equipment === null ? null : trim($ticket->equipment->displayName().' ('.$ticket->equipment->serial_number.')');

        return match ($notice) {
            ServiceNotice::Received => $ticket->isOnSite()
                ? __('service.telegram.visit_booked', [
                    'number' => e($ticket->number),
                    'date' => e($ticket->scheduled_at?->copy()->setTimezone((string) config('app.timezone'))->format('d.m.Y H:i') ?? '—'),
                    'address' => e($ticket->site_address_text ?? '—'),
                ], $locale)
                : __('service.telegram.received', ['number' => e($ticket->number), 'unit' => e($unit ?? '—')], $locale),
            ServiceNotice::Estimate => __('service.telegram.estimate', [
                'number' => e($ticket->number),
                'amount' => OfferDocument::money((float) $ticket->estimate_total),
            ], $locale),
            ServiceNotice::Ready => __('service.telegram.ready', ['number' => e($ticket->number)], $locale),
        };
    }

    /**
     * A notice that no longer fits the ticket (e.g. the estimate was approved before the queue ran) is dropped.
     */
    private function stillDue(ServiceTicket $ticket, ServiceNotice $notice): bool
    {
        return match ($notice) {
            ServiceNotice::Received => $ticket->status !== ServiceTicketStatus::Cancelled,
            ServiceNotice::Estimate => $ticket->status === ServiceTicketStatus::AwaitingApproval,
            ServiceNotice::Ready => $ticket->status === ServiceTicketStatus::Ready,
        };
    }

    public function failed(?Throwable $exception): void
    {
        Log::warning('Service ticket notice failed after retries.', ['ticket' => $this->ticketId, 'error' => $exception?->getMessage()]);
    }
}
