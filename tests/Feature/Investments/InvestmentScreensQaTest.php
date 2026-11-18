<?php

namespace Tests\Feature\Investments;

use App\Enums\AttachmentKind;
use App\Livewire\Crm\Investments\Settlement;
use App\Models\InvestmentSettlement;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * QA (S12b Part C): the settlement page's source-file upload through Livewire (a real browser got a 500 on the
 * upload's update request).
 */
class InvestmentScreensQaTest extends TestCase
{
    use RefreshDatabase;

    public function test_finance_uploads_the_settlement_source_file_on_the_settlement_page(): void
    {
        $this->withoutVite();
        $this->seed(RolePermissionSeeder::class);
        Storage::fake('local');
        $finance = User::factory()->create()->assignRole('finance');
        $settlement = InvestmentSettlement::factory()->create();

        Livewire::actingAs($finance)->test(Settlement::class, ['agreement' => $settlement->agreement, 'settlement' => $settlement])
            ->set('sourceFile', UploadedFile::fake()->create('foyda.pdf', 100, 'application/pdf'))
            ->assertOk()
            ->call('saveSourceFile')
            ->assertOk();

        $this->assertSame(1, $settlement->attachments()->where('kind', AttachmentKind::SettlementSource)->count());
    }
}
