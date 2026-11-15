<?php

namespace App\Services\Products\Drawings;

use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use Symfony\Component\Process\ExecutableFinder;
use Throwable;

/**
 * SvgRasterizer through the resvg CLI (v0.49.0, approved 2026-11-14): config('services.resvg.binary') (a command on
 * PATH or an absolute path) and .timeout. The binary is located first (a file path that exists, else a command found
 * on PATH), so a missing binary reports "not found" on every OS instead of a shell exit code. The SVG goes through
 * temp files; they are always removed.
 */
class ResvgRasterizer implements SvgRasterizer
{
    public function __construct(
        private readonly string $binary,
        private readonly int $timeout = 20,
    ) {}

    public static function fromConfig(): self
    {
        return new self((string) config('services.resvg.binary', 'resvg'), (int) config('services.resvg.timeout', 20));
    }

    /**
     * The executable to run: the configured path when it is a file, else the command found on PATH; null when missing.
     */
    public function executable(): ?string
    {
        if ($this->binary === '') {
            return null;
        }

        if (is_file($this->binary)) {
            return $this->binary;
        }

        if (str_contains($this->binary, '/') || str_contains($this->binary, '\\')) {
            return null;
        }

        return (new ExecutableFinder)->find($this->binary);
    }

    public function rasterize(string $svg, int $size = 1200): string
    {
        $executable = $this->executable() ?? throw new RasterizerUnavailable(__('products.drawings.errors.raster_missing'));
        $base = rtrim(sys_get_temp_dir(), '\/').DIRECTORY_SEPARATOR.'resvg-'.Str::random(16);
        $in = $base.'.svg';
        $out = $base.'.png';

        try {
            file_put_contents($in, $svg);

            try {
                $result = Process::timeout($this->timeout)->run([
                    $executable, '--skip-system-fonts', '-w', (string) $size, '-h', (string) $size, $in, $out,
                ]);
            } catch (Throwable) {
                throw new RasterizerUnavailable(__('products.drawings.errors.raster_missing'));
            }

            if (in_array($result->exitCode(), [127, 9009], true)) {
                throw new RasterizerUnavailable(__('products.drawings.errors.raster_missing'));
            }

            if (! $result->successful()) {
                throw new RasterizerUnavailable(__('products.drawings.errors.raster_failed', ['code' => (string) $result->exitCode()]));
            }

            $png = is_file($out) ? (string) file_get_contents($out) : '';

            if (! str_starts_with($png, "\x89PNG")) {
                throw new RasterizerUnavailable(__('products.drawings.errors.raster_failed', ['code' => '-']));
            }

            return $png;
        } finally {
            @unlink($in);
            @unlink($out);
        }
    }

    public function problem(): ?string
    {
        $executable = $this->executable();

        if ($executable === null) {
            return __('products.drawings.errors.raster_missing');
        }

        try {
            $result = Process::timeout($this->timeout)->run([$executable, '--version']);
        } catch (Throwable) {
            return __('products.drawings.errors.raster_missing');
        }

        return $result->successful() ? null : __('products.drawings.errors.raster_failed', ['code' => (string) $result->exitCode()]);
    }
}
