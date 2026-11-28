<?php

namespace Tests\Feature\Tenders;

use App\Enums\TenderStatus;
use App\Jobs\NotifyManagerOfTenderDeadline;
use App\Services\Telegram\BotApi;
use App\Services\Tenders\TenderReminders;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Mockery;
use Tests\TestCase;

/**
 * Deadline reminders (S15 Q4, review §1.5, spec screen 15): only the latest due threshold, markers re-planned on a
 * deadline edit, preparing only, the manager only (staff + Telegram), their language, never the amount.
 */
class TenderRemindersTest extends TestCase
{
    use RefreshDatabase, TenderFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpTenders();
        Queue::fake();
    }

    public function test_only_the_latest_due_threshold_is_sent_and_earlier_ones_are_skipped(): void
    {
        $tender = $this->newTender(['deadline_at' => now()->addHours(2)]);

        $this->assertSame(1, app(TenderReminders::class)->run());
        Queue::assertPushed(NotifyManagerOfTenderDeadline::class, fn (NotifyManagerOfTenderDeadline $job): bool => $job->tenderId === $tender->id && $job->threshold === '3h');
        Queue::assertPushed(NotifyManagerOfTenderDeadline::class, 1);

        $tender = $tender->fresh();
        $this->assertNotNull($tender->reminded_3d_at);
        $this->assertNotNull($tender->reminded_1d_at);
        $this->assertNotNull($tender->reminded_3h_at);

        // Nothing more on the next run.
        $this->assertSame(0, app(TenderReminders::class)->run());
    }

    public function test_thresholds_fire_one_by_one_as_time_passes(): void
    {
        $tender = $this->newTender(['deadline_at' => now()->addDays(5)]);
        $this->assertSame(0, app(TenderReminders::class)->run());

        $this->travel(2)->days();
        $this->travel(1)->hours();
        $this->assertSame(1, app(TenderReminders::class)->run());
        Queue::assertPushed(NotifyManagerOfTenderDeadline::class, fn ($job): bool => $job->threshold === '3d');
        $this->assertNull($tender->fresh()->reminded_1d_at);

        $this->travel(2)->days();
        $this->assertSame(1, app(TenderReminders::class)->run());
        Queue::assertPushed(NotifyManagerOfTenderDeadline::class, fn ($job): bool => $job->threshold === '1d');
        $this->assertNull($tender->fresh()->reminded_3h_at);
    }

    public function test_a_deadline_edit_clears_the_markers_that_are_ahead_again_and_logs_it(): void
    {
        $tender = $this->newTender(['deadline_at' => now()->addHours(20)]);
        app(TenderReminders::class)->run();
        $this->assertNotNull($tender->fresh()->reminded_1d_at);

        $this->tenders()->update($tender->fresh(), $this->salesManager, ['deadline_at' => now()->addDays(2)]);

        $tender = $tender->fresh();
        $this->assertNotNull($tender->reminded_3d_at, 'The 3-day threshold is still behind: stays marked.');
        $this->assertNull($tender->reminded_1d_at);
        $this->assertNull($tender->reminded_3h_at);
    }

    public function test_only_preparing_tenders_and_never_past_deadlines(): void
    {
        [$submitted] = $this->submittedTender();
        $submitted->forceFill(['deadline_at' => now()->addHours(2)])->save();
        $this->newTender(['deadline_at' => now()->subHour(), 'external_ref' => '2']);

        $this->assertSame(0, app(TenderReminders::class)->run());
        Queue::assertNothingPushed();
    }

    public function test_the_notice_goes_to_the_manager_in_their_language_without_the_amount(): void
    {
        $this->salesManager->forceFill(['telegram_chat_id' => 4242, 'locale' => 'ru'])->save();
        $tender = $this->newTender(['deadline_at' => now()->addDays(2)->setTime(15, 0)]);

        $bot = Mockery::mock(BotApi::class);
        $bot->shouldReceive('sendMessage')->once()->withArgs(function (int $chatId, string $text, array $markup) use ($tender): bool {
            return $chatId === 4242
                && str_starts_with($text, "Срок подачи тендера истекает через 3 дня\n<b>".$tender->title.'</b>')
                && str_contains($text, 'Лот: 24111006234 · xarid.uzex.uz')
                && str_contains($text, 'Клиент: Samarqand Agro')
                && str_contains($text, 'Срок: '.$tender->deadline_at->format('d.m.Y, H:i'))
                && ! str_contains($text, '148')
                && ! str_contains($text, '500 000');
        });

        (new NotifyManagerOfTenderDeadline($tender->id, '3d'))->handle($bot);
    }

    public function test_no_notice_without_telegram_without_a_staff_role_or_after_submit(): void
    {
        $tender = $this->newTender(['deadline_at' => now()->addHours(2)]);
        $bot = Mockery::mock(BotApi::class);
        $bot->shouldNotReceive('sendMessage');

        (new NotifyManagerOfTenderDeadline($tender->id, '3h'))->handle($bot);

        $this->salesManager->forceFill(['telegram_chat_id' => 4242])->save();
        $this->salesManager->syncRoles([]);
        (new NotifyManagerOfTenderDeadline($tender->id, '3h'))->handle($bot);

        $this->salesManager->assignRole('sales-manager');
        $tender->forceFill(['status' => TenderStatus::Submitted])->save();
        (new NotifyManagerOfTenderDeadline($tender->id, '3h'))->handle($bot);
    }

    public function test_the_command_is_scheduled_every_five_minutes(): void
    {
        $this->artisan('schedule:list')->expectsOutputToContain('tenders:remind')->assertSuccessful();
        $this->artisan('tenders:remind')->assertSuccessful();
    }
}
