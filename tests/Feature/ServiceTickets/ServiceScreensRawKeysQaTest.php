<?php

namespace Tests\Feature\ServiceTickets;

use App\Livewire\Crm\Service\Equipment\Index as EquipmentIndex;
use App\Livewire\Crm\Service\Tickets\Create;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\App;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * QA (S14 Part B retest): the create page's technician select and the equipment list's last-ticket line must not
 * show raw translation keys in any language.
 */
class ServiceScreensRawKeysQaTest extends TestCase
{
    use RefreshDatabase, ServiceFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpService();
    }

    public function test_create_page_and_equipment_list_show_no_raw_service_ui_keys(): void
    {
        $this->openRepair();

        foreach (['uz', 'ru', 'en'] as $locale) {
            App::setLocale($locale);

            $create = Livewire::actingAs($this->admin)->test(Create::class)->html();
            $this->assertDoesNotMatchRegularExpression('/service_ui\.[a-z_]+\.[a-z_.]+/', $create, "create page ({$locale})");

            $equipment = Livewire::actingAs($this->admin)->test(EquipmentIndex::class)->html();
            $this->assertDoesNotMatchRegularExpression('/service_ui\.[a-z_]+\.[a-z_.]+/', $equipment, "equipment list ({$locale})");
        }
    }
}
