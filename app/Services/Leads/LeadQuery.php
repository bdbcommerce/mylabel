<?php

namespace App\Services\Leads;

use App\Enums\LeadSource;
use App\Enums\LeadStatus;
use App\Models\Lead;
use App\Models\TelegramAccount;
use App\Models\TelegramConversation;
use App\Models\TelegramMessage;
use App\Models\User;
use App\Services\Search\SearchTerm;
use App\Services\Telegram\ConversationQuery;
use App\Services\Telegram\UnreadMessages;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * The Leads list and its sidebar badge (telegram-intake mockup screen 1). Leads the viewer may see (Lead::visibleTo),
 * newest activity first: the person's last Telegram message, else when the lead was created.
 *
 * Per-row Telegram data (last message + channel, unread count for this viewer) is loaded for one page at a time in
 * two queries over the page's conversations (telegramDetails), so the list has no N+1.
 */
class LeadQuery
{
    /**
     * Correlated: the latest message time over the lead's Telegram conversations.
     */
    private const LAST_ACTIVITY_SQL = '(select max(c.last_message_at) from telegram_conversations c inner join telegram_accounts a on a.id = c.telegram_account_id where a.lead_id = leads.id)';

    /**
     * @param  array{status?: string, unassigned?: bool, mine?: bool, unread?: bool, search?: ?string}  $filters
     * @return Builder<Lead>
     */
    public function list(User $user, array $filters = []): Builder
    {
        $query = Lead::query()
            ->visibleTo($user)
            ->with(['manager:id,name', 'telegramAccount'])
            ->select('leads.*')
            ->selectRaw(self::LAST_ACTIVITY_SQL.' as last_activity_at')
            ->orderByRaw('coalesce('.self::LAST_ACTIVITY_SQL.', leads.created_at) desc')
            ->orderByDesc('leads.id');

        if (($status = LeadStatus::tryFrom((string) ($filters['status'] ?? ''))) !== null) {
            $query->where('leads.status', $status);
        }

        if ($filters['unassigned'] ?? false) {
            $query->whereNull('leads.manager_id');
        }

        if ($filters['mine'] ?? false) {
            $query->where('leads.manager_id', $user->id);
        }

        if ($filters['unread'] ?? false) {
            $this->withUnread($query, $user);
        }

        if (SearchTerm::isLongEnough($filters['search'] ?? null)) {
            $this->search($query, SearchTerm::clean($filters['search']));
        }

        return $query;
    }

    /**
     * Sidebar badge: new unassigned Telegram and shop form (S5) leads (someone should take them) plus the viewer's own leads with unread
     * messages, among the leads they may see. One count query.
     */
    public function badgeCount(User $user): int
    {
        return Lead::query()
            ->visibleTo($user)
            ->where(function (Builder $query) use ($user): void {
                $query->where(fn (Builder $query) => $query
                    ->whereNull('leads.manager_id')
                    ->where('leads.status', LeadStatus::New)
                    ->where(fn (Builder $query) => $query
                        ->whereIn('leads.source', [LeadSource::TelegramMainProfile, LeadSource::Telegram])
                        ->orWhereNotNull('leads.kind')))
                    ->orWhere(fn (Builder $query) => $this->withUnread($query->where('leads.manager_id', $user->id), $user));
            })
            ->count();
    }

    /**
     * Last message (text, type, channel, time) and unread count per lead id, for one page of leads.
     *
     * @param  Collection<int, Lead>  $leads
     * @return array<int, array{text: ?string, type: ?string, source: ?string, unread: int}>
     */
    public function telegramDetails(Collection $leads, User $user): array
    {
        $accountIds = $leads->pluck('telegramAccount.id')->filter()->values()->all();

        if ($accountIds === []) {
            return [];
        }

        $conversations = app(UnreadMessages::class)->withUnreadCount(
            app(ConversationQuery::class)->all()->whereIn('telegram_conversations.telegram_account_id', $accountIds)->withoutEagerLoads(),
            $user,
        )->get();

        $leadIdByAccount = $leads->filter(fn (Lead $lead) => $lead->telegramAccount !== null)->mapWithKeys(fn (Lead $lead) => [$lead->telegramAccount->id => $lead->id]);

        return $conversations->groupBy('telegram_account_id')->mapWithKeys(function (Collection $chats, int $accountId) use ($leadIdByAccount): array {
            $latest = $chats->sortByDesc('last_message_at')->first();

            return [$leadIdByAccount[$accountId] => [
                'text' => $latest->last_message_text,
                'type' => $latest->last_message_type,
                'source' => $latest->source->value,
                'unread' => (int) $chats->sum('unread_count'),
            ]];
        })->all();
    }

    /**
     * Leads whose Telegram person has a conversation with unread incoming messages for the user.
     *
     * @param  Builder<Lead>  $query
     * @return Builder<Lead>
     */
    private function withUnread(Builder $query, User $user): Builder
    {
        return $query->whereExists(fn ($exists) => $exists->selectRaw('1')
            ->from('telegram_accounts as ua')
            ->join('telegram_conversations as uc', 'uc.telegram_account_id', '=', 'ua.id')
            ->whereColumn('ua.lead_id', 'leads.id')
            ->whereNotNull('uc.last_inbound_message_id')
            ->whereRaw('uc.last_inbound_message_id > coalesce((select r.last_read_message_id from telegram_conversation_reads r where r.telegram_conversation_id = uc.id and r.user_id = ?), 0)', [$user->id]));
    }

    /**
     * Name, company, phone (lead or verified Telegram phone), @username, Telegram names, and message text. The top-bar
     * search (S9) leaves the message text out ($withMessages false): it finds people, not conversations; it matches
     * phones only for a phone-like term ($withPhones, CrmSearch::looksLikePhone()).
     *
     * @param  Builder<Lead>  $query
     */
    public function search(Builder $query, string $term, bool $withMessages = true, bool $withPhones = true): void
    {
        $digits = $withPhones ? (string) preg_replace('/\D+/', '', $term) : '';

        $accounts = TelegramAccount::query()->select('lead_id')->whereNotNull('lead_id')->where(function (Builder $account) use ($term, $digits): void {
            SearchTerm::apply($account, $term, function (Builder $account, string $variant): void {
                SearchTerm::like($account, 'first_name', $variant);
                SearchTerm::like($account, 'last_name', $variant, or: true);
                SearchTerm::like($account, 'username', ltrim($variant, '@'), or: true);
            });

            if (strlen($digits) >= SearchTerm::MIN_LENGTH) {
                $account->orWhere(fn (Builder $account) => SearchTerm::like($account, 'phone', $digits));
            }
        });

        $messageAccounts = TelegramConversation::query()->select('telegram_account_id')->whereIn('id', TelegramMessage::query()
            ->select('telegram_conversation_id')
            ->where(fn (Builder $message) => SearchTerm::apply($message, $term, fn (Builder $message, string $variant) => SearchTerm::like($message, 'text', $variant))));

        $query->where(function (Builder $query) use ($term, $digits, $accounts, $messageAccounts, $withMessages): void {
            SearchTerm::apply($query, $term, function (Builder $query, string $variant): void {
                SearchTerm::like($query, 'leads.name', $variant);
                SearchTerm::like($query, 'leads.company_name', $variant, or: true);
            });

            if (strlen($digits) >= SearchTerm::MIN_LENGTH) {
                $query->orWhere(fn (Builder $query) => SearchTerm::like($query, 'leads.contact_phone', $digits));
            }

            $query->orWhereIn('leads.id', $accounts);

            if ($withMessages) {
                $query->orWhereIn('leads.id', TelegramAccount::query()->select('lead_id')->whereNotNull('lead_id')->whereIn('id', $messageAccounts));
            }
        });
    }
}
