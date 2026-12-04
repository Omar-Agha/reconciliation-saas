<?php

declare(strict_types=1);

namespace App\Modules\Transactions\Normalization;

use InvalidArgumentException;

final readonly class SourceIdentityBasis
{
    public function __construct(public string $namespace, public string $identifierMeaning, public string $lifetime)
    {
        foreach ([$namespace, $identifierMeaning, $lifetime] as $statement) {
            if (! mb_check_encoding($statement, 'UTF-8') || ! preg_match('/\S/u', $statement)
                || preg_match('/[\x00-\x1f\x7f]/', $statement) || strlen($statement) > 600) {
                throw new InvalidArgumentException('invalid_identity_basis');
            }
        }
    }

    public function encode(): string
    {
        $basis = json_encode([
            'namespace' => $this->namespace,
            'identifier_meaning' => $this->identifierMeaning,
            'lifetime' => $this->lifetime,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        if (strlen($basis) > 2048) {
            throw new InvalidArgumentException('invalid_identity_basis');
        }

        return $basis;
    }
}
