<?php

declare(strict_types=1);

namespace App\Modules\Ingestion\Validation;

/**
 * @phpstan-type SourceCell array{column:int,type:string,value:?string,style?:int}
 * @phpstan-type Diagnostic array{code:string,severity:string,field:?string,column:?int}
 */
interface FinancialRowEvaluator
{
    /** @param array<string,int> $bindings @param array<string,mixed> $settings */
    public function __construct(array $bindings, array $settings);

    /**
     * @param  list<SourceCell>  $cells
     * @return array{values:array<string,mixed>,issues:list<Diagnostic>,errors:int,warnings:int}
     */
    public function interpret(array $cells, bool $isRepeatedId = false): array;
}
