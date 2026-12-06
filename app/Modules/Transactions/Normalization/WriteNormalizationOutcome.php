<?php

declare(strict_types=1);

namespace App\Modules\Transactions\Normalization;

use App\Modules\Ingestion\Queries\PreparedNormalizationPage;
use App\Modules\Transactions\Enums\NormalizationFailure;
use App\Modules\Transactions\Enums\ObservationOutcome;
use App\Modules\Transactions\Enums\TransactionDirection;
use App\Modules\Transactions\Enums\TransactionIdentityMode;
use App\Modules\Transactions\Models\FinancialTransaction;
use App\Modules\Transactions\Models\NormalizationExecution;
use App\Modules\Transactions\Models\TransactionSourceContract;
use App\Modules\Transactions\Money\CurrencyCatalog;
use App\Modules\Transactions\Money\Money;
use App\Modules\Transactions\Money\MoneyError;
use App\Modules\Transactions\Money\MoneyException;
use App\Modules\Transactions\Queries\AcceptedObservationHistory;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;
use PDOException;
use stdClass;

/** @internal Persists historically evaluated financial outcomes. */
final readonly class WriteNormalizationOutcome
{
    public function __construct(
        private NormalizationAuthority $authority,
        private NormalizerVersions $versions,
        private CurrencyCatalog $catalog,
        private AcceptedObservationHistory $history,
    ) {}

    public function write(NormalizationClaim $claim, PreparedRow $row): PersistedOutcome
    {
        try {
            return DB::transaction(function () use ($claim, $row): PersistedOutcome {
                [$execution, $mode] = $this->lockAuthority($claim, $row);
                $rules = $this->versions->resolve($execution->normalizer_version);
                $input = $rules->normalize($row, $mode, $execution->catalog_version);
                $existing = $this->existingOutcome($row);
                if ($existing !== null) {
                    $outcome = $this->replay($execution, $row, $rules, $input, $existing);
                } else {
                    try {
                        // The savepoint discards a newly reserved canonical row if an outcome already won.
                        $outcome = DB::transaction(fn () => $this->append($execution, $row, $rules, $input));
                    } catch (RowOutcomeCollision) {
                        $winner = $this->existingOutcome($row) ?? throw new NormalizationException;
                        $outcome = $this->replay($execution, $row, $rules, $input, $winner);
                    }
                }

                if (! $this->authority->live($claim)->exists()) {
                    throw new NormalizationException;
                }

                return $outcome;
            });
        } catch (PDOException $failure) {
            // Neither bindings nor the underlying exception may escape into diagnostic logs.
            throw NormalizationStorageException::fromDatabase($failure);
        } catch (MoneyException $failure) {
            throw new NormalizationException($failure->reason === MoneyError::CatalogUnavailable
                ? NormalizationFailure::CatalogUnavailable
                : NormalizationFailure::PreparedContract);
        }
    }

    /**
     * The checkpoint owns the transaction and deferred commit fence.
     *
     * @param  Closure(): void  $checkDeadline
     * @return array{Builder<NormalizationExecution>, NormalizationExecution, list<ObservationOutcome>}
     */
    public function appendPage(NormalizationClaim $claim, PreparedNormalizationPage $page, Closure $checkDeadline): array
    {
        if (DB::transactionLevel() === 0 || count($page->rows) > PreparedNormalizationPage::ROW_LIMIT) {
            throw new NormalizationException;
        }
        [$scope, $execution] = $this->authority->lockLive($claim);
        if ($page->expectedRowCount !== $execution->expected_row_count || $page->evaluatorVersion !== $claim->pin->evaluatorVersion
            || ($execution->input_exhausted && (! $page->exhausted || $page->rows !== []))) {
            throw new NormalizationException;
        }

        return [$scope, $execution, $this->appendPageRows($execution, $claim->pin, $page->rows, $checkDeadline)];
    }

    /**
     * @param  list<PreparedRow>  $rows
     * @param  Closure(): void  $checkDeadline
     * @return list<ObservationOutcome>
     */
    private function appendPageRows(NormalizationExecution $execution, PreparedPin $pin, array $rows, Closure $checkDeadline): array
    {
        if ($rows === []) {
            return [];
        }

        $this->verifyPageRows($execution, $pin, $rows);
        $mode = $this->identityMode($pin);
        $rules = $this->versions->resolve($execution->normalizer_version);
        $keys = [];
        $inputs = [];
        foreach ($rows as $row) {
            $checkDeadline();
            $input = $rules->normalize($row, $mode, $execution->catalog_version);
            $inputs[] = $input;
            if ($input instanceof NormalizedCandidate && $input->trustedKey !== null) {
                $keys[] = $input->trustedKey;
            }
        }

        if (count($keys) !== count(array_unique($keys, SORT_STRING))) {
            // A later row with the same key must see the earlier row's accepted values.
            $outcomes = [];
            foreach ($rows as $index => $row) {
                $checkDeadline();
                $outcomes[] = $this->append($execution, $row, $rules, $inputs[$index])->outcome;
            }

            return $outcomes;
        }

        $existing = $keys === [] ? collect() : $this->scopedTransactions($execution)
            ->whereIn('financial_transactions.stable_external_id', $keys)->get()->keyBy('stable_external_id');

        $entries = [];
        foreach ($rows as $index => $row) {
            $checkDeadline();
            $input = $inputs[$index];
            $transaction = $input->trustedKey === null ? null : $existing->get($input->trustedKey);
            [$outcome, $issues] = match (true) {
                $input instanceof RowRejection => [ObservationOutcome::Rejected, [$input->code]],
                $transaction === null => [ObservationOutcome::Materialized, []],
                default => $this->classify($execution, $row, $rules, $input, $transaction),
            };
            $entries[] = [$row, $input, $transaction?->id, $outcome, $issues];
        }

        $checkDeadline();

        return $this->insertPage($execution, $entries);
    }

    /** @param list<PreparedRow> $rows */
    private function verifyPageRows(NormalizationExecution $execution, PreparedPin $pin, array $rows): void
    {
        $expected = [];
        foreach ($rows as $row) {
            if ($row->pin != $pin) {
                throw new NormalizationException;
            }
            $expected[] = [$row->id, $row->position];
        }

        $actual = DB::table('import_rows')->where('organization_id', $pin->organizationId)
            ->where('import_batch_id', $pin->batchId)->where('processing_revision', $pin->parsingRevision)
            ->where('source_position', '>', $execution->last_source_position)
            ->orderBy('source_position')->limit(count($rows))->get(['id', 'source_position'])
            ->map(static fn (stdClass $row): array => [(int) $row->id, (int) $row->source_position])->all();
        if ($expected !== $actual) {
            throw new NormalizationException;
        }
    }

    /**
     * @param  list<array{PreparedRow, NormalizedCandidate|RowRejection, ?int, ObservationOutcome, list<string>}>  $entries
     * @return list<ObservationOutcome>
     */
    private function insertPage(NormalizationExecution $execution, array $entries): array
    {
        $materializations = count(array_filter($entries, static fn (array $entry): bool => $entry[3] === ObservationOutcome::Materialized));
        $ids = DB::selectFromWriteConnection(<<<'SQL'
            SELECT nextval(pg_get_serial_sequence('transaction_observations', 'id')) AS observation_id,
                CASE WHEN position <= ? THEN nextval(pg_get_serial_sequence('financial_transactions', 'id')) END AS transaction_id
            FROM generate_series(1, ?::integer) AS page(position) ORDER BY position
            SQL, [$materializations, count($entries)]);
        $transactions = [];
        $observations = [];
        $outcomes = [];
        foreach ($entries as $index => [$row, $input, $existingId, $outcome, $issues]) {
            $observationId = (int) $ids[$index]->observation_id;
            $transactionId = $existingId;
            if ($outcome === ObservationOutcome::Materialized && $input instanceof NormalizedCandidate) {
                $transactionId = (int) $ids[count($transactions)]->transaction_id;
                $transactions[] = ['id' => $transactionId, ...$this->transactionValues($execution, $observationId, $input),
                    'created_at' => DB::raw('CURRENT_TIMESTAMP')];
            }
            $observations[] = [
                'id' => $observationId, 'organization_id' => $execution->organization_id,
                'data_source_id' => $execution->data_source_id, 'normalization_execution_id' => $execution->id,
                'import_batch_id' => $execution->import_batch_id, 'parsing_revision' => $execution->parsing_revision,
                'import_row_id' => $row->id, 'financial_transaction_id' => $transactionId, 'outcome' => $outcome->value,
                'issue_codes' => '{'.implode(',', $issues).'}', ...$this->payload($outcome, $input),
                'recorded_at' => DB::raw('CURRENT_TIMESTAMP'),
            ];
            $outcomes[] = $outcome;
        }

        // An existing outcome or unexpected key collision must roll back the entire checkpoint.
        if ($transactions !== []) {
            DB::table('financial_transactions')->insert($transactions);
        }
        DB::table('transaction_observations')->insert($observations);

        return $outcomes;
    }

    /** @return array{NormalizationExecution, TransactionIdentityMode} */
    private function lockAuthority(NormalizationClaim $claim, PreparedRow $row): array
    {
        $pin = $claim->pin;
        $live = $this->authority->live($claim);
        if ($pin != $row->pin || $row->position < 1
            || $this->authority->lock($pin->organizationId, $claim->executionId, $claim->workRevision) === null) {
            throw new NormalizationException;
        }

        $execution = $live->first() ?? throw new NormalizationException;
        $validEvaluator = $this->authority->evaluatorVersion($execution) === $pin->evaluatorVersion;
        $validRow = DB::table('import_rows')->where('organization_id', $pin->organizationId)
            ->where('import_batch_id', $pin->batchId)->where('processing_revision', $pin->parsingRevision)
            ->where('id', $row->id)->where('source_position', $row->position)->exists();
        if (! $validEvaluator || ! $validRow) {
            throw new NormalizationException;
        }

        return [$execution, $this->identityMode($pin)];
    }

    private function identityMode(PreparedPin $pin): TransactionIdentityMode
    {
        $mode = TransactionSourceContract::query()->where('organization_id', $pin->organizationId)
            ->where('data_source_id', $pin->sourceId)->first(['identity_mode'])?->identity_mode;
        if ($mode === null || ($mode === TransactionIdentityMode::StableExternal && $pin->evaluatorVersion !== 1)) {
            throw new NormalizationException;
        }

        return $mode;
    }

    private function existingOutcome(PreparedRow $row): ?stdClass
    {
        return DB::table('transaction_observations')->where('organization_id', $row->pin->organizationId)
            ->where('import_batch_id', $row->pin->batchId)->where('parsing_revision', $row->pin->parsingRevision)
            ->where('import_row_id', $row->id)->select('*')
            ->selectRaw("to_json(issue_codes)::text as codes, to_char(occurred_at AT TIME ZONE 'UTC', 'YYYY-MM-DD\"T\"HH24:MI:SS\"Z\"') as instant")
            ->first();
    }

    private function append(NormalizationExecution $execution, PreparedRow $row, NormalizationRules $rules, NormalizedCandidate|RowRejection $input): PersistedOutcome
    {
        if ($row->position <= $execution->last_source_position) {
            throw new NormalizationException;
        }

        $transactionId = null;
        $origin = null;
        if ($input instanceof RowRejection) {
            $outcome = ObservationOutcome::Rejected;
            $issues = [$input->code];
        } else {
            $transaction = $input->trustedKey !== null ? $this->findByKey($execution, $input->trustedKey) : null;
            if ($transaction === null) {
                $origin = (int) DB::scalar("SELECT nextval(pg_get_serial_sequence('transaction_observations', 'id'))");
                $transactionId = $this->insertTransaction($execution, $origin, $input);
                if ($transactionId === null) {
                    // READ COMMITTED takes a fresh snapshot after the unique-index contender commits.
                    $transaction = $this->findByKey($execution, $input->trustedKey ?? throw new NormalizationException)
                        ?? throw new NormalizationException;
                    $origin = null;
                }
            }
            if ($transaction === null) {
                $outcome = ObservationOutcome::Materialized;
                $issues = [];
            } else {
                $transactionId = $transaction->id;
                [$outcome, $issues] = $this->classify($execution, $row, $rules, $input, $transaction);
            }
        }

        $payload = $this->payload($outcome, $input);
        $origin ??= (int) DB::scalar("SELECT nextval(pg_get_serial_sequence('transaction_observations', 'id'))");
        $id = DB::scalar(<<<'SQL'
            INSERT INTO transaction_observations (
                id, organization_id, data_source_id, normalization_execution_id, import_batch_id, parsing_revision, import_row_id,
                financial_transaction_id, outcome, issue_codes, rejected_external_id, observed_direction, occurred_at,
                utc_offset_seconds, reference, settlement_reference, description, gross_minor, fee_minor, net_minor, recorded_at
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, CURRENT_TIMESTAMP)
            ON CONFLICT (organization_id, import_batch_id, parsing_revision, import_row_id) DO NOTHING
            RETURNING id
            SQL, [
            $origin, $execution->organization_id, $execution->data_source_id, $execution->id,
            $execution->import_batch_id, $execution->parsing_revision, $row->id, $transactionId,
            $outcome->value, '{'.implode(',', $issues).'}', ...array_values($payload),
        ], false);
        if ($id === null) {
            throw new RowOutcomeCollision;
        }

        return new PersistedOutcome((int) $id, $transactionId, $outcome, $issues);
    }

    private function replay(
        NormalizationExecution $execution, PreparedRow $row, NormalizationRules $rules, NormalizedCandidate|RowRejection $input, stdClass $existing,
    ): PersistedOutcome {
        if ((int) $existing->data_source_id !== $execution->data_source_id || (int) $existing->normalization_execution_id !== $execution->id) {
            throw new NormalizationException;
        }
        $transactionId = null;
        if ($input instanceof RowRejection) {
            $outcome = ObservationOutcome::Rejected;
            $issues = [$input->code];
        } elseif ($existing->outcome === ObservationOutcome::Materialized->value) {
            $transactionId = (int) $existing->financial_transaction_id;
            $transaction = $this->scopedTransactions($execution)->where('financial_transactions.id', $transactionId)->first();
            if ($transaction === null || $transaction->created_in_execution_id !== $execution->id
                || $transaction->created_from_observation_id !== (int) $existing->id || $transaction->stable_external_id !== $input->trustedKey
                || ! $transaction->primaryAmount($this->catalog)->equals($input->facts->magnitude)
                || $transaction->transaction_date !== $input->facts->civilDate || $transaction->direction !== $input->facts->direction) {
                throw new NormalizationException;
            }
            $outcome = ObservationOutcome::Materialized;
            $issues = [];
        } else {
            $transaction = $this->findByKey($execution, $input->trustedKey ?? throw new NormalizationException)
                ?? throw new NormalizationException;
            $transactionId = $transaction->id;
            [$outcome, $issues] = $this->classify($execution, $row, $rules, $input, $transaction);
        }

        if ($existing->outcome !== $outcome->value || $existing->financial_transaction_id !== $transactionId
            || json_decode($existing->codes, true, flags: JSON_THROW_ON_ERROR) !== $issues) {
            throw new NormalizationException;
        }
        foreach ($this->payload($outcome, $input) as $column => $expected) {
            $actual = $column === 'occurred_at' ? $existing->instant : $existing->{$column};
            if ($actual !== null && str_ends_with($column, '_minor')) {
                $actual = (string) $actual;
            }
            if ($actual !== $expected) {
                throw new NormalizationException;
            }
        }

        return new PersistedOutcome((int) $existing->id, $transactionId, $outcome, $issues);
    }

    private function insertTransaction(NormalizationExecution $execution, int $origin, NormalizedCandidate $input): ?int
    {
        $id = DB::scalar(<<<'SQL'
            INSERT INTO financial_transactions (
                organization_id, data_source_id, stable_external_id, currency_code, currency_scale, amount_minor,
                direction, transaction_date, created_in_execution_id, created_from_observation_id, created_at
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, CURRENT_TIMESTAMP)
            ON CONFLICT (organization_id, data_source_id, stable_external_id) WHERE stable_external_id IS NOT NULL DO NOTHING
            RETURNING id
            SQL, array_values($this->transactionValues($execution, $origin, $input)), false);

        return $id === null ? null : (int) $id;
    }

    /** @return array<string, int|string|null> */
    private function transactionValues(NormalizationExecution $execution, int $origin, NormalizedCandidate $input): array
    {
        $facts = $input->facts;

        return [
            'organization_id' => $execution->organization_id, 'data_source_id' => $execution->data_source_id,
            'stable_external_id' => $input->trustedKey, 'currency_code' => $facts->magnitude->currencyCode(),
            'currency_scale' => $facts->magnitude->scale(), 'amount_minor' => (string) $facts->magnitude->minorUnits(),
            'direction' => $facts->direction?->value, 'transaction_date' => $facts->civilDate,
            'created_in_execution_id' => $execution->id, 'created_from_observation_id' => $origin,
        ];
    }

    private function findByKey(NormalizationExecution $execution, string $key): ?FinancialTransaction
    {
        return $this->scopedTransactions($execution)->where('financial_transactions.stable_external_id', $key)->first();
    }

    /** @return Builder<FinancialTransaction> */
    private function scopedTransactions(NormalizationExecution $execution): Builder
    {
        return FinancialTransaction::query()
            ->select('financial_transactions.*', 'e.catalog_version as creation_catalog_version')
            ->join('normalization_executions as e', fn (JoinClause $join) => $join
                ->on('e.organization_id', '=', 'financial_transactions.organization_id')
                ->on('e.data_source_id', '=', 'financial_transactions.data_source_id')->on('e.id', '=', 'financial_transactions.created_in_execution_id'))
            ->where('financial_transactions.organization_id', $execution->organization_id)
            ->where('financial_transactions.data_source_id', $execution->data_source_id);
    }

    /** @return array{ObservationOutcome, list<string>} */
    private function classify(
        NormalizationExecution $execution, PreparedRow $row, NormalizationRules $rules, NormalizedCandidate $input, FinancialTransaction $transaction,
    ): array {
        $history = $this->history->preceding($transaction, $execution, $row->position);
        if (! (clone $history)->reorder()->where('o.id', $transaction->created_from_observation_id)->exists()) {
            throw new NormalizationException;
        }

        $magnitude = $transaction->primaryAmount($this->catalog);
        $currency = $transaction->resolvedCurrency($this->catalog);
        $direction = $transaction->direction;
        if ($magnitude->isZero() && $direction === null && $input->facts->direction !== null) {
            $knownDirection = (clone $history)->whereNotNull('o.observed_direction')->first(['o.observed_direction']);
            $direction = $knownDirection === null ? null : TransactionDirection::from($knownDirection->observed_direction);
        }

        $instant = null;
        if ($input->facts->instant !== null) {
            $instant = (clone $history)->whereNotNull('o.occurred_at')
                ->selectRaw("to_char(o.occurred_at AT TIME ZONE 'UTC', 'YYYY-MM-DD\"T\"HH24:MI:SS\"Z\"') as instant")->first()?->instant;
        }

        $components = [];
        foreach ($input->facts->components as $field => $unused) {
            $column = $field.'_minor';
            $previous = (clone $history)->whereNotNull('o.'.$column)->first(['o.'.$column]);
            if ($previous !== null) {
                $components[$field] = Money::hydrate([
                    'minor_units' => (string) $previous->{$column},
                    'currency' => $magnitude->currencyCode(),
                    'scale' => $magnitude->scale(),
                ], $currency);
            }
        }

        $issues = $rules->differences(new FinancialFacts($magnitude, $transaction->transaction_date, $direction, $instant, $components), $input->facts);

        return [$issues === [] ? ObservationOutcome::Observed : ObservationOutcome::Conflict, $issues];
    }

    /** @return array{rejected_external_id:?string, observed_direction:?string, occurred_at:?string, utc_offset_seconds:?int, reference:?string,
     *   settlement_reference:?string, description:?string, gross_minor:?string, fee_minor:?string, net_minor:?string}
     */
    private function payload(ObservationOutcome $outcome, NormalizedCandidate|RowRejection $input): array
    {
        $accepted = in_array($outcome, [ObservationOutcome::Materialized, ObservationOutcome::Observed], true) && $input instanceof NormalizedCandidate ? $input : null;
        $values = array_map(static fn (Money $value): string => (string) $value->minorUnits(), $accepted?->facts->components ?? []);

        return [
            'rejected_external_id' => $input instanceof RowRejection ? $input->trustedKey : null,
            'observed_direction' => $accepted?->facts->direction?->value,
            'occurred_at' => $accepted?->facts->instant,
            'utc_offset_seconds' => $accepted?->offsetSeconds,
            'reference' => $accepted?->reference,
            'settlement_reference' => $accepted?->settlementReference,
            'description' => $accepted?->description,
            'gross_minor' => $values['gross'] ?? null,
            'fee_minor' => $values['fee'] ?? null,
            'net_minor' => $values['net'] ?? null,
        ];
    }
}
