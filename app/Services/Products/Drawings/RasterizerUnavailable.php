<?php

namespace App\Services\Products\Drawings;

use RuntimeException;

/**
 * The raster tool is missing or failed. The message is short and safe to show staff (no file contents or paths).
 */
class RasterizerUnavailable extends RuntimeException {}
