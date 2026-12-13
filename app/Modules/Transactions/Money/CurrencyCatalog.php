<?php

declare(strict_types=1);

namespace App\Modules\Transactions\Money;

use App\Modules\Transactions\PreparedCivilDate;
use LogicException;

/**
 * @phpstan-type CurrencyPeriod array{from: string, until: ?string, scale: int}
 */
final readonly class CurrencyCatalog
{
    private const EDITIONS = [CurrencyCatalogV1::EDITION => CurrencyCatalogV1::PERIODS];

    /** @var array<int, array<string, list<CurrencyPeriod>>> */
    private array $editions;

    /** @param array<int, array<string, list<CurrencyPeriod>>> $additionalEditions Trusted test edition definitions */
    public function __construct(array $additionalEditions = [], public int $currentEdition = CurrencyCatalogV1::EDITION)
    {
        if (array_intersect_key(self::EDITIONS, $additionalEditions) !== []) {
            throw new LogicException('Published currency catalog editions cannot be overridden.');
        }

        $this->editions = self::EDITIONS + $additionalEditions;
    }

    public function supports(int $edition): bool
    {
        return isset($this->editions[$edition]);
    }

    public function supportsCode(string $code): bool
    {
        foreach ($this->editions as $edition) {
            if (isset($edition[$code])) {
                return true;
            }
        }

        return false;
    }

    /** @return list<string> */
    public function supportedCodes(): array
    {
        $codes = [];
        foreach ($this->editions as $edition) {
            $codes += $edition;
        }
        $codes = array_keys($codes);
        sort($codes);

        return $codes;
    }

    public function resolve(int $edition, string $code, string $civilDate): ResolvedCurrency
    {
        if ($edition < 1) {
            throw new MoneyException(MoneyError::InvalidCatalogEdition);
        }
        $currencies = $this->editions[$edition] ?? throw new MoneyException(MoneyError::CatalogUnavailable);

        if (! preg_match('/\A[A-Z]{3}\z/', $code)) {
            throw new MoneyException(MoneyError::InvalidCurrency);
        }
        PreparedCivilDate::validate($civilDate);

        $periods = $currencies[$code] ?? throw new MoneyException(MoneyError::UnsupportedCurrency);
        foreach ($periods as $period) {
            if ($civilDate >= $period['from'] && ($period['until'] === null || $civilDate < $period['until'])) {
                return new ResolvedCurrency($code, $period['scale'], $edition);
            }
        }

        throw new MoneyException(MoneyError::UnsupportedCurrencyHistory);
    }
}
