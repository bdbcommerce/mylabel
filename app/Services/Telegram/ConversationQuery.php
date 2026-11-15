<?php

namespace App\Services\Telegram;

use App\Enums\TelegramSource;
use App\Models\Company;
use App\Models\CompanyUser;
use App\Models\Lead;
use App\Models\TelegramAccount;
use App\Models\TelegramConversation;
use App\Models\TelegramMessage;
use App\Models\User;
use App\Services\Search\SearchTerm;
use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;

/**
 * Read-only Telegram conversations for the CRM (user, 2026-10-21: no replying from the CRM yet). Lists are newest
 * activity first, with the person, their lead/user and the last message eager-loaded.
 */
class ConversationQuery
{
    /**
     * @return Builder<TelegramConversation>
     */
    public function all(?TelegramSource $source = null, ?string $search = null): Builder
    {
        $query = $this->base();

        if ($source !== null) {
            $query->where('source', $source);
        }

        if (SearchTerm::isLongEnough($search)) {
            $this->search($query, SearchTerm::clean($search));
        }

        return $query;
    }

    /**
     * Search from 3 characters (SearchTerm spellings, LIKE wildcards escaped) in the person's Telegram name,
     *
     * @username and verified phone, the linked CRM user's name, and the message texts. Each part is an id subquery
     * (telegram_account_id / id IN …), so the outer query keeps its last_message_at order and indexes; the message
     * text match is a scan of telegram_messages, bounded by the 3-character minimum.
     *
     * @param  Builder<TelegramConversation>  $query
     */
    private function search(Builder $query, string $term): void
    {

        $digits = preg_replace('/\D+/', '', $term);

        $accounts = TelegramAccount::query()->select('id')->where(function (Builder $account) use ($term, $digits): void {
            SearchTerm::apply($account, $term, function (Builder $account, string $variant): void {
                SearchTerm::like($account, 'first_name', $variant);
                SearchTerm::like($account, 'last_name', $variant, or: true);
                SearchTerm::like($account, 'username', ltrim($variant, '@'), or: true);
            });

            if (strlen((string) $digits) >= SearchTerm::MIN_LENGTH) {
                $account->orWhere(fn (Builder $account) => SearchTerm::like($account, 'phone', (string) $digits));
            }

            $account->orWhereIn('user_id', User::query()->select('id')->where(fn (Builder $user) => SearchTerm::apply(
                $user,
                $term,
                fn (Builder $user, string $variant) => SearchTerm::like($user, 'name', $variant),
            )));
        });

        $messages = TelegramMessage::query()->select('telegram_conversation_id')->where(fn (Builder $message) => SearchTerm::apply(
            $message,
            $term,
            fn (Builder $message, string $variant) => SearchTerm::like($message, 'text', $variant),
        ));

        $query->where(fn (Builder $query) => $query
            ->whereIn('telegram_account_id', $accounts)
            ->orWhereIn('telegram_conversations.id', $messages));
    }

    /**
     * @return Builder<TelegramConversation>
     */
    public function forLead(Lead $lead): Builder
    {
        return $this->base()->whereHas('account', fn (Builder $account) => $account->where('lead_id', $lead->id));
    }

    /**
     * @return Builder<TelegramConversation>
     */
    public function forUser(User $user): Builder
    {
        return $this->base()->whereHas('account', fn (Builder $account) => $account->where('user_id', $user->id));
    }

    /**
     * Conversations of every contact of the company, pending contacts included.
     *
     * @return Builder<TelegramConversation>
     */
    public function forCompany(Company $company): Builder
    {
        return $this->base()->whereHas('account', fn (Builder $account) => $account->whereIn(
            'user_id',
            CompanyUser::query()->select('user_id')->where('company_id', $company->id),
        ));
    }

    /**
     * @param  Builder<TelegramConversation>  $query
     * @return LengthAwarePaginator<int, TelegramConversation>
     */
    public function paginate(Builder $query, int $perPage = 25): LengthAwarePaginator
    {
        return $query->paginate($perPage);
    }

    /**
     * A conversation's messages, newest first (cursor pages for "load older").
     *
     * @return CursorPaginator<int, TelegramMessage>
     */
    public function messages(TelegramConversation $conversation, int $perPage = 50): CursorPaginator
    {
        return $conversation->messages()->orderByDesc('sent_at')->orderByDesc('id')->cursorPaginate($perPage);
    }

    /**
     * @return Builder<TelegramConversation>
     */
    private function base(): Builder
    {
        return TelegramConversation::query()
            ->with(['account.user', 'account.lead', 'businessConnection'])
            ->addSelect([
                'last_message_text' => TelegramMessage::query()
                    ->select('text')
                    ->whereColumn('telegram_conversation_id', 'telegram_conversations.id')
                    ->orderByDesc('sent_at')
                    ->orderByDesc('id')
                    ->limit(1),
                'last_message_type' => TelegramMessage::query()
                    ->select('type')
                    ->whereColumn('telegram_conversation_id', 'telegram_conversations.id')
                    ->orderByDesc('sent_at')
                    ->orderByDesc('id')
                    ->limit(1),
            ])
            ->orderByDesc('last_message_at')
            ->orderByDesc('id');
    }
}
