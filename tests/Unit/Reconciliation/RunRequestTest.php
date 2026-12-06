<?php

declare(strict_types=1);

use App\Modules\Reconciliation\Policy\ReconciliationPurpose;
use App\Modules\Reconciliation\Runs\HistoricalAvailabilityUnavailable;
use App\Modules\Reconciliation\Runs\RevisionZeroAvailability;
use App\Modules\Reconciliation\Runs\RunRequest;

it('canonically hashes only exact supplied run intent and accepts 366 inclusive days', function (): void {
    $left = new RunRequest(1, '2028-01-01', '2028-12-31', '2026-10-09', '2026-10-10', 'USD', 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa');
    $same = RunRequest::fromInput([
        'right_through' => '2026-10-10', 'left_from' => '2028-01-01', 'configuration_id' => 1,
        'right_from' => '2026-10-09', 'left_through' => '2028-12-31', 'currency_code' => 'USD',
        'request_uuid' => 'BBBBBBBB-BBBB-4BBB-8BBB-BBBBBBBBBBBB',
    ]);
    $other = new RunRequest(1, '2028-01-01', '2028-12-31', '2026-10-09', '2026-10-09', 'USD', $left->requestUuid);

    expect($left->fingerprint())->toBe($same->fingerprint())->not->toBe($other->fingerprint())
        ->and($same->requestUuid)->toBe('bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb');
});

it('treats revision zero as unclaimed and fails closed at any other revision including an empty page', function (): void {
    $availability = new RevisionZeroAvailability;
    expect($availability->claimed(5, ReconciliationPurpose::ProviderSettlement, 0, [1, 2]))->toBe([])
        ->and(fn () => $availability->claimed(5, ReconciliationPurpose::ProviderSettlement, 1, []))
        ->toThrow(HistoricalAvailabilityUnavailable::class);
});
