<?php

namespace Kazaminosuke\ModManager\Exceptions;

use RuntimeException;

/** The active worker no longer owns the reservation or mutation lease. */
final class InstalledOperationOwnershipLostException extends RuntimeException {}
