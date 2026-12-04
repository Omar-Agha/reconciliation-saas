<?php

declare(strict_types=1);

namespace App\Modules\Transactions\Normalization;

use RuntimeException;

/** @internal Rolls back the local savepoint before checking the exact winning row. */
final class RowOutcomeCollision extends RuntimeException {}
