<?php

declare(strict_types=1);

namespace App\Modules\Reconciliation\Queries;

final readonly class ReconciliationReport
{
    /**
     * @param  array<string, array{records:int,primary_minor:string,discrepancies:int,signed_delta_minor:string,absolute_delta_minor:string}>  $outcomes
     * @param list<array{side:string,currency:string,scale:int,admitted:int,accepted:int,unresolved:int,primary_minor:string,
     *     accepted_minor:string,unresolved_minor:string,discrepancies:int,signed_delta_minor:string,absolute_delta_minor:string}> $units
     */
    public function __construct(public RunDetails $run, public array $outcomes, public array $units) {}
}
