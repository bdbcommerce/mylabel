<?php

namespace App\Services\Products\Drawings;

/**
 * Turns an SVG document into PNG bytes (S11b). Production: ResvgRasterizer (resvg CLI); tests: FakeSvgRasterizer.
 */
interface SvgRasterizer
{
    /**
     * PNG bytes of $svg rendered at $size × $size px.
     *
     * @throws RasterizerUnavailable when the tool is missing or fails
     */
    public function rasterize(string $svg, int $size = 1200): string;

    /**
     * Null when the tool is ready, else a short reason (for products:redraw's precheck).
     */
    public function problem(): ?string;
}
