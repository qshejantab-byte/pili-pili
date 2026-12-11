<?php

namespace App\Services\Printing;

use App\Models\Device;

/**
 * The device the current request comes from (from its X-Pili-Device header), so its own print settings apply.
 * Null for requests without a known device: the print station, tests, an old browser tab.
 */
final class CurrentDevice
{
    public ?Device $device = null;
}
