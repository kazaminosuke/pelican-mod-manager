<?php

namespace Kazaminosuke\ModManager\Exceptions;

use RuntimeException;

/**
 * Another request or job is already fetching the same upstream entry.
 *
 * This is not an upstream failure: it must not start a failure cooldown or
 * queue a second fetch, because the request that holds the lock stores the
 * result when it lands.
 */
final class SourceFetchInFlightException extends RuntimeException {}
