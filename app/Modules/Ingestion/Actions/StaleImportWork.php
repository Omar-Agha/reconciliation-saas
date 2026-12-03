<?php

declare(strict_types=1);

namespace App\Modules\Ingestion\Actions;

use RuntimeException;

final class StaleImportWork extends RuntimeException {}
