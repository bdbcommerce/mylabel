<?php

namespace Tests\Feature\Crm;

use App\Models\User;
use Database\Seeders\DevStaffSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Mechanisms\HandleRequests\EndpointResolver;
use Tests\TestCase;

class DevAutoLoginTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->seed([RolePermissionSeeder::class, DevStaffSeeder::class]);

        $this->admin = User::factory()->create(['email' => 'test@example.com']);
        $this->admin->assignRole('admin');
    }

    private function enableDevAutoLogin(string $environment = 'local'): void
    {
        $this->app->detectEnvironment(fn () => $environment);
        config(['crm.dev_autologin' => true]);
    }

    public function test_guest_is_auto_logged_in_as_the_dev_admin_when_enabled(): void
    {
        $this->enableDevAutoLogin();

        $this->get(route('crm.users'))->assertOk();

        $this->assertAuthenticatedAs($this->admin);
    }

    public function test_flag_is_ignored_outside_the_local_environment(): void
    {
        $this->enableDevAutoLogin('production');

        $this->get(route('crm.dashboard'))->assertRedirect(route('crm.login'));

        $this->assertGuest();
    }

    public function test_local_environment_without_the_flag_still_requires_login(): void
    {
        $this->app->detectEnvironment(fn () => 'local');

        $this->get(route('crm.dashboard'))->assertRedirect(route('crm.login'));
    }

    public function test_role_switch_logs_in_as_that_role_and_its_gates_apply(): void
    {
        $this->enableDevAutoLogin();
        $this->withoutMiddleware(PreventRequestForgery::class);

        $this->post(route('crm.dev.role', 'operator'))->assertRedirect(route('crm.dashboard'));

        $this->assertAuthenticatedAs(User::where('email', 'operator@example.com')->first());
        $this->get(route('crm.orders'))->assertOk();
        $this->get(route('crm.users'))->assertForbidden();
    }

    public function test_role_switch_is_unavailable_when_dev_mode_is_off(): void
    {
        $this->actingAs($this->admin)
            ->post(route('crm.dev.role', 'operator'))
            ->assertNotFound();

        $this->assertAuthenticatedAs($this->admin);
    }

    public function test_dev_role_switcher_is_only_rendered_in_dev_mode(): void
    {
        $this->actingAs($this->admin)->get(route('crm.dashboard'))->assertDontSee('id="dev-role"', false);

        $this->enableDevAutoLogin();

        $this->get(route('crm.dashboard'))->assertSee('id="dev-role"', false);
    }

    /**
     * A Livewire update request carrying components first rendered on these page paths (the snapshot's memo.path).
     * The checksum is fake: only the middleware's decision matters, Livewire refuses the payload afterwards.
     */
    private function postLivewireUpdate(string ...$paths): void
    {
        $this->withoutMiddleware(PreventRequestForgery::class);

        $components = array_map(fn (string $path): array => [
            'snapshot' => json_encode(['data' => [], 'memo' => ['id' => 'abc', 'name' => 'some.component', 'path' => $path, 'method' => 'GET'], 'checksum' => 'fake']),
            'updates' => [],
            'calls' => [],
        ], $paths);

        $this->postJson(EndpointResolver::updatePath(), ['components' => $components], ['X-Livewire' => '1']);
    }

    public function test_a_livewire_request_from_a_crm_page_signs_the_dev_user_in(): void
    {
        $this->enableDevAutoLogin();

        $this->postLivewireUpdate('crm/categories');

        $this->assertAuthenticatedAs($this->admin);
    }

    public function test_a_livewire_request_from_a_shop_page_stays_a_guest(): void
    {
        $this->enableDevAutoLogin();

        $this->postLivewireUpdate('catalog/scanners');

        $this->assertGuest();
    }

    public function test_a_livewire_request_mixing_shop_and_crm_components_stays_a_guest(): void
    {
        $this->enableDevAutoLogin();

        $this->postLivewireUpdate('crm/orders', '/');

        $this->assertGuest();
    }

    public function test_a_livewire_request_without_components_or_with_a_look_alike_path_stays_a_guest(): void
    {
        $this->enableDevAutoLogin();

        $this->postLivewireUpdate();
        $this->assertGuest();

        $this->postLivewireUpdate('crm-lookalike/page');
        $this->assertGuest();
    }

    public function test_storefront_pages_stay_guest_pages(): void
    {
        $this->enableDevAutoLogin();

        $this->get(route('shop.home'))->assertOk();

        $this->assertGuest();
    }
}
