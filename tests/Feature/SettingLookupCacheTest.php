<?php

namespace Tests\Feature;

use App\Models\Setting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Setting::lookup() is cached per key (DB performance review P8) and forgotten whenever the setting is saved or
 * deleted through the model.
 */
class SettingLookupCacheTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_lookup_hits_the_database_once(): void
    {
        Setting::create(['key' => 'offers.validity_days', 'value' => 14]);

        DB::enableQueryLog();
        $this->assertSame(14, Setting::lookup('offers.validity_days'));
        $this->assertSame(14, Setting::lookup('offers.validity_days'));
        $this->assertSame(14, Setting::lookup('offers.validity_days', 30));

        $this->assertCount(1, DB::getQueryLog());
    }

    public function test_a_missing_key_is_cached_as_not_set_and_returns_the_default(): void
    {
        DB::enableQueryLog();
        $this->assertSame(30, Setting::lookup('offers.validity_days', 30));
        $this->assertNull(Setting::lookup('offers.validity_days'));

        $this->assertCount(1, DB::getQueryLog());
    }

    public function test_creating_updating_and_deleting_a_setting_invalidate_its_cache(): void
    {
        $this->assertSame(30, Setting::lookup('offers.validity_days', 30));

        $setting = Setting::create(['key' => 'offers.validity_days', 'value' => 14]);
        $this->assertSame(14, Setting::lookup('offers.validity_days', 30));

        $setting->update(['value' => 21]);
        $this->assertSame(21, Setting::lookup('offers.validity_days', 30));

        Setting::updateOrCreate(['key' => 'offers.validity_days'], ['value' => 7]);
        $this->assertSame(7, Setting::lookup('offers.validity_days', 30));

        $setting->fresh()->delete();
        $this->assertSame(30, Setting::lookup('offers.validity_days', 30));
    }

    public function test_renaming_a_key_forgets_both_the_old_and_the_new_key(): void
    {
        $setting = Setting::create(['key' => 'old.key', 'value' => 'a']);
        $this->assertSame('a', Setting::lookup('old.key'));
        $this->assertNull(Setting::lookup('new.key'));

        $setting->update(['key' => 'new.key']);

        $this->assertNull(Setting::lookup('old.key'));
        $this->assertSame('a', Setting::lookup('new.key'));
    }
}
