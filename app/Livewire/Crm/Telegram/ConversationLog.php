<?php

namespace App\Livewire\Crm\Telegram;

use App\Enums\LeadStatus;
use App\Enums\RegistrationStatus;
use App\Enums\TelegramMessageDirection;
use App\Models\CompanyRegistration;
use App\Models\DocumentStatusHistory;
use App\Models\Lead;
use App\Models\TelegramAccount;
use App\Models\TelegramMessage;
use App\Services\Telegram\UnreadMessages;
use Carbon\CarbonInterface;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * The read-only conversation timeline (telegram-intake mockup, screen 2), shared by the conversation page and the lead
 * page. It shows the messages of one or more conversations of a Telegram person, oldest at the top, the latest 50
 * first ("Show earlier messages" adds 50), with Main profile / Bot tags, and system events in between: registration
 * submitted / approved / rejected, lead converted or lost.
 *
 * Unread is per staff user (user, 2026-10-23): the read markers are taken when the log opens, so the "New messages"
 * divider stays put while the page is open, and the conversations are then marked read (also on each poll).
 */
class ConversationLog extends Component
{
    public const PAGE_SIZE = 50;

    /**
     * @var list<int>
     */
    #[Locked]
    public array $conversationIds = [];

    #[Locked]
    public ?int $accountId = null;

    #[Locked]
    public ?int $leadId = null;

    /**
     * Read markers when the log opened (conversation id => last read message id).
     *
     * @var array<int, int>
     */
    #[Locked]
    public array $markers = [];

    public int $limit = self::PAGE_SIZE;

    /**
     * @param  list<int>  $conversationIds
     */
    public function mount(array $conversationIds, ?int $accountId = null, ?int $leadId = null): void
    {
        $this->authorize('telegram-conversations.view');

        $this->conversationIds = array_values(array_map('intval', $conversationIds));
        $this->accountId = $accountId;
        $this->leadId = $leadId;

        $unread = app(UnreadMessages::class);
        $this->markers = $unread->markers(auth()->user(), $this->conversationIds);
        $unread->markRead(auth()->user(), $this->conversationIds);
    }

    public function showEarlier(): void
    {
        $this->authorize('telegram-conversations.view');

        $this->limit += self::PAGE_SIZE;
        unset($this->messages, $this->entries);
    }

    /**
     * Poll: pick up new messages and keep them read for this viewer (the divider stays where it was).
     */
    public function refreshLog(): void
    {
        $this->authorize('telegram-conversations.view');

        app(UnreadMessages::class)->markRead(auth()->user(), $this->conversationIds);
        unset($this->messages, $this->entries, $this->hasEarlier);
    }

    /**
     * The latest $limit messages, oldest first.
     *
     * @return Collection<int, TelegramMessage>
     */
    #[Computed]
    public function messages(): Collection
    {
        return TelegramMessage::query()
            ->whereIn('telegram_conversation_id', $this->conversationIds)
            ->orderByDesc('sent_at')
            ->orderByDesc('id')
            ->limit($this->limit)
            ->get()
            ->reverse()
            ->values();
    }

    #[Computed]
    public function hasEarlier(): bool
    {
        return TelegramMessage::whereIn('telegram_conversation_id', $this->conversationIds)->count() > $this->limit;
    }

    #[Computed]
    public function account(): ?TelegramAccount
    {
        return $this->accountId !== null ? TelegramAccount::find($this->accountId) : null;
    }

    /**
     * Messages and system events in time order. While earlier messages are hidden, older events are hidden too.
     *
     * @return Collection<int, array{kind: string, at: CarbonInterface|null, message?: TelegramMessage, text?: string, tone?: string, key: string}>
     */
    #[Computed]
    public function entries(): Collection
    {
        $messages = $this->messages;
        $since = $this->hasEarlier ? $messages->first()?->sent_at : null;

        $entries = $messages->map(fn (TelegramMessage $message): array => [
            'kind' => 'message', 'at' => $message->sent_at, 'message' => $message, 'key' => 'm'.$message->id,
        ]);

        $events = $this->events()->filter(fn (array $event): bool => $since === null || ($event['at'] !== null && $event['at']->greaterThanOrEqualTo($since)));

        return $entries->concat($events)
            ->sortBy(fn (array $entry): string => ($entry['at']?->format('Y-m-d H:i:s.u') ?? '').($entry['kind'] === 'event' ? '1' : '0'))
            ->values();
    }

    /**
     * The first unread incoming message shown (above the viewer's marker when the log opened).
     */
    #[Computed]
    public function dividerMessageId(): ?int
    {
        return $this->messages->first(fn (TelegramMessage $message): bool => $message->direction === TelegramMessageDirection::In
            && $message->id > ($this->markers[$message->telegram_conversation_id] ?? 0))?->id;
    }

    /**
     * @return Collection<int, array{kind: string, at: CarbonInterface|null, text: string, tone: string, key: string}>
     */
    private function events(): Collection
    {
        $events = collect();

        if ($this->accountId !== null) {
            $registrations = CompanyRegistration::query()
                ->where('telegram_account_id', $this->accountId)
                ->with(['statusHistory.user', 'company'])
                ->get();

            foreach ($registrations as $registration) {
                $company = $registration->company?->legal_name ?? $registration->company_name ?? $registration->tax_id;

                foreach ($registration->statusHistory as $entry) {
                    $status = RegistrationStatus::tryFrom($entry->to_status);
                    $text = match (true) {
                        $entry->from_status === null && $status === RegistrationStatus::Pending => __('telegram.crm.conversations.events.registration_submitted', ['company' => $company]),
                        $status === RegistrationStatus::Approved => __('telegram.crm.conversations.events.registration_approved', ['company' => $company, 'name' => $entry->user?->name ?? '—']),
                        $status === RegistrationStatus::Rejected => __('telegram.crm.conversations.events.registration_rejected', ['company' => $company, 'name' => $entry->user?->name ?? '—'])
                            .(filled($entry->comment) ? ' '.__('telegram.crm.conversations.events.reason', ['reason' => $entry->comment]) : ''),
                        default => null,
                    };

                    if ($text !== null) {
                        $events->push($this->event($entry, $text, $status?->tone() ?? 'muted'));
                    }
                }
            }
        }

        $leadId = $this->leadId ?? $this->account?->lead_id;

        if ($leadId !== null) {
            $lead = Lead::withTrashed()->with('statusHistory.user')->find($leadId);

            foreach ($lead?->statusHistory ?? [] as $entry) {
                $status = LeadStatus::tryFrom($entry->to_status);
                $text = match (true) {
                    $entry->event !== null => null,
                    $status === LeadStatus::Converted => __('telegram.crm.conversations.events.lead_converted', ['company' => $entry->comment ?? '—']),
                    $status === LeadStatus::Lost => __('telegram.crm.conversations.events.lead_lost', ['name' => $entry->user?->name ?? '—'])
                        .(filled($entry->comment) ? ' '.__('telegram.crm.conversations.events.reason', ['reason' => $entry->comment]) : ''),
                    default => null,
                };

                if ($text !== null) {
                    $events->push($this->event($entry, $text, $status->tone()));
                }
            }
        }

        return $events;
    }

    /**
     * @return array{kind: string, at: CarbonInterface|null, text: string, tone: string, key: string}
     */
    private function event(DocumentStatusHistory $entry, string $text, string $tone): array
    {
        return ['kind' => 'event', 'at' => $entry->created_at, 'text' => $text, 'tone' => $tone, 'key' => 'e'.$entry->id];
    }

    public function render(): View
    {
        return view('livewire.crm.telegram.conversation-log');
    }
}
