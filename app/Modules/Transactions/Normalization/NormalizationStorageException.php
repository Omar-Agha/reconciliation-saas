<?php

declare(strict_types=1);

namespace App\Modules\Transactions\Normalization;

use PDOException;
use RuntimeException;

final class NormalizationStorageException extends RuntimeException
{
    public function __construct(public readonly string $sqlState)
    {
        parent::__construct('transaction_storage_failure');
    }

    public function retryable(): bool
    {
        return str_starts_with($this->sqlState, '08') || in_array($this->sqlState, [
            '40001', '40P01', '55P03', '57014', '57P01', '57P02', '57P03', '53300',
        ], true);
    }

    public static function fromDatabase(PDOException $failure): self
    {
        // Laravel's nested transaction wrapper can omit an alphanumeric SQLSTATE.
        for ($cause = $failure; $cause !== null; $cause = $cause->getPrevious()) {
            if ($cause instanceof PDOException) {
                $state = $cause->errorInfo[0] ?? (string) $cause->getCode();
                if (preg_match('/\A[0-9A-Z]{5}\z/', $state) && $state !== '00000') {
                    return new self($state);
                }
            }
        }

        return new self('unknown');
    }
}
