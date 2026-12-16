<?php

declare(strict_types=1);

namespace Tests\Fixtures\Exceptions;

use App\Modules\Reconciliation\Queries\RunDetails;
use Illuminate\Support\Facades\DB;
use Tests\Fixtures\Reconciliation\ApplyFixture;
use Tests\Fixtures\Reconciliation\RunFixture;

final readonly class OrdersAndStripe
{
    public function __construct(public RunFixture $fixture) {}

    public static function create(): self
    {
        $fixture = RunFixture::create(stableRight: true);
        $fixture->left->fixture->source->update(['name' => 'Orders']);
        $fixture->right->fixture->source->update(['name' => 'Stripe']);
        $fixture->publish($fixture->left->prepare(<<<'CSV'
            2026-09-17,100.00,USD,ORD001,REF001,,,,,,C
            2026-09-17,200.00,USD,ORD002,REF002,,,,,,C
            2026-09-18,300.00,USD,ORD003,REF003,,,,,,C
            2026-09-19,400.00,USD,ORD004,REF004,,,,,,C
            2026-09-19,500.00,USD,ORD005,REF005,,,,,,C

            CSV));
        $fixture->publish($fixture->right->prepare(<<<'CSV'
            2026-09-17,100.00,USD,PAY001,REF001,,,,,,C
            2026-09-17,195.00,USD,PAY002,REF002,,,,,,C
            2026-09-18,300.00,USD,PAY003,REF003,,,,,,C
            2026-09-18,300.00,USD,PAY004,REF003,,,,,,C
            2026-09-19,600.00,USD,PAY005,REF006,,,,,,C
            2026-09-19,500.00,USD,PAY006,REF005,,,,,,C

            CSV));

        return new self($fixture);
    }

    public function run(): RunDetails
    {
        return ApplyFixture::completed($this->fixture, ApplyFixture::applied($this->fixture, ApplyFixture::evaluated($this->fixture)));
    }

    public function id(string $external): int
    {
        return (int) DB::table('financial_transactions')->where('organization_id', $this->fixture->organizationId)
            ->where('stable_external_id', $external)->soleValue('id');
    }

    public function dispute(): void
    {
        $this->fixture->publish($this->fixture->right->prepare("2026-09-17,101.00,USD,PAY001,REF001,,,,,,C\n"));
    }
}
