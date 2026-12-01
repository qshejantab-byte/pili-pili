<?php

namespace App\Services\Payments\Providers;

use RuntimeException;

/**
 * The provider could not be reached or answered in an unexpected way (timeout, 5xx, bad JSON). The outcome of
 * the request is unknown: nothing is concluded from it, and the attempt is checked again later.
 * Messages are written to be safe to store and show: no credentials, no tokens.
 */
final class ProviderUnavailable extends RuntimeException {}
