<?php

namespace App\Services\Products\Drawings;

/**
 * Test double for SvgRasterizer: returns a fixed 4 × 4 PNG and records every call; failing() makes it throw like a
 * missing resvg binary.
 */
class FakeSvgRasterizer implements SvgRasterizer
{
    /** A valid 4 × 4 white PNG (base64), decodable by GD. */
    public const PNG_BASE64 = 'iVBORw0KGgoAAAANSUhEUgAAAAQAAAAECAIAAAAmkwkpAAAACXBIWXMAAA7EAAAOxAGVKw4bAAAAFElEQVQImWP8//8/AwwwMSAB3BwAlm4DBQNtaHsAAAAASUVORK5CYII=';

    /** @var list<string> */
    public array $rendered = [];

    public function __construct(public bool $fails = false) {}

    public function failing(): static
    {
        $this->fails = true;

        return $this;
    }

    public function rasterize(string $svg, int $size = 1200): string
    {
        if ($this->fails) {
            throw new RasterizerUnavailable('resvg not found');
        }

        $this->rendered[] = $svg;

        return self::png();
    }

    public static function png(): string
    {
        return (string) base64_decode(self::PNG_BASE64);
    }

    public function problem(): ?string
    {
        return $this->fails ? 'resvg not found' : null;
    }

    public function count(): int
    {
        return count($this->rendered);
    }
}
