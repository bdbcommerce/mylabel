<?php

namespace Tests\Feature\Drawings;

use App\Services\Products\Drawings\RasterizerUnavailable;
use App\Services\Products\Drawings\ResvgRasterizer;
use App\Services\Products\Drawings\SvgRasterizer;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Process;
use Tests\TestCase;

/**
 * The resvg CLI adapter (S11b, v0.49.0): the binary is located first (a missing file = "not found" on every OS), the
 * command line, and every failure as a short RasterizerUnavailable. The real binary is never run: a placeholder file
 * stands in for it and Process is faked.
 */
class ResvgRasterizerTest extends TestCase
{
    private string $binary;

    protected function setUp(): void
    {
        parent::setUp();

        $this->binary = tempnam(sys_get_temp_dir(), 'resvg-bin-');
    }

    protected function tearDown(): void
    {
        @unlink($this->binary);

        parent::tearDown();
    }

    public function test_the_app_binds_the_resvg_adapter_from_config(): void
    {
        $this->app->forgetInstance(SvgRasterizer::class);
        config(['services.resvg.binary' => 'D:\\tools\\resvg.exe', 'services.resvg.timeout' => 7]);

        $this->assertInstanceOf(ResvgRasterizer::class, $this->app->make(SvgRasterizer::class));
    }

    public function test_it_runs_resvg_with_the_size_and_returns_the_png(): void
    {
        Process::fake(function (PendingProcess $process) {
            $command = $process->command;
            file_put_contents(end($command), "\x89PNG fake");

            return Process::result();
        });

        $png = (new ResvgRasterizer($this->binary, 9))->rasterize('<svg xmlns="http://www.w3.org/2000/svg"/>');

        $this->assertSame("\x89PNG fake", $png);
        Process::assertRan(function (PendingProcess $process): bool {
            $command = $process->command;

            return $command[0] === $this->binary
                && array_slice($command, 1, 5) === ['--skip-system-fonts', '-w', '1200', '-h', '1200']
                && str_ends_with($command[6], '.svg') && str_ends_with($command[7], '.png')
                && $process->timeout === 9;
        });
    }

    public function test_temp_files_are_removed_after_the_run(): void
    {
        $paths = [];
        Process::fake(function (PendingProcess $process) use (&$paths) {
            $paths = array_slice($process->command, -2);
            file_put_contents($paths[1], "\x89PNG");

            return Process::result();
        });

        (new ResvgRasterizer($this->binary))->rasterize('<svg/>');

        $this->assertFileDoesNotExist($paths[0]);
        $this->assertFileDoesNotExist($paths[1]);
    }

    public function test_a_missing_binary_is_reported_as_not_found_without_running_anything(): void
    {
        Process::fake();

        foreach (['/secret/path/resvg', 'D:\\secret\\resvg.exe', 'resvg-not-installed-anywhere', ''] as $binary) {
            try {
                (new ResvgRasterizer($binary))->rasterize('<svg/>');
                $this->fail("No exception for [{$binary}].");
            } catch (RasterizerUnavailable $exception) {
                $this->assertSame(__('products.drawings.errors.raster_missing'), $exception->getMessage());
                $this->assertStringNotContainsString('secret', $exception->getMessage());
            }

            $this->assertSame(__('products.drawings.errors.raster_missing'), (new ResvgRasterizer($binary))->problem());
        }

        Process::assertNothingRan();
    }

    public function test_a_shell_not_found_exit_code_is_also_not_found(): void
    {
        Process::fake(fn () => Process::result(exitCode: 127, errorOutput: 'resvg: command not found'));

        $this->expectExceptionMessage(__('products.drawings.errors.raster_missing'));
        (new ResvgRasterizer($this->binary))->rasterize('<svg/>');
    }

    public function test_a_failing_run_or_a_non_png_output_is_refused(): void
    {
        Process::fake(fn () => Process::result(exitCode: 2, errorOutput: 'bad svg'));

        try {
            (new ResvgRasterizer($this->binary))->rasterize('<svg/>');
            $this->fail('No exception.');
        } catch (RasterizerUnavailable $exception) {
            $this->assertSame(__('products.drawings.errors.raster_failed', ['code' => '2']), $exception->getMessage());
        }

        Process::fake(fn () => Process::result());
        $this->expectException(RasterizerUnavailable::class);
        (new ResvgRasterizer($this->binary))->rasterize('<svg/>');
    }

    public function test_the_precheck_runs_version(): void
    {
        Process::fake(['*--version*' => Process::result('resvg 0.49.0')]);
        $this->assertNull((new ResvgRasterizer($this->binary))->problem());
        Process::assertRan(fn (PendingProcess $process): bool => $process->command === [$this->binary, '--version']);

        Process::fake(fn () => Process::result(exitCode: 1));
        $this->assertSame(__('products.drawings.errors.raster_failed', ['code' => '1']), (new ResvgRasterizer($this->binary))->problem());
    }
}
