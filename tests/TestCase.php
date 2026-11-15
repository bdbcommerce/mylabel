<?php

namespace Tests;

use App\Services\Products\Drawings\FakeSvgRasterizer;
use App\Services\Products\Drawings\SvgRasterizer;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Tests never call the resvg binary (S11b): the drawing job rasterises through a recording fake.
        $this->app->instance(SvgRasterizer::class, new FakeSvgRasterizer);
    }
}
