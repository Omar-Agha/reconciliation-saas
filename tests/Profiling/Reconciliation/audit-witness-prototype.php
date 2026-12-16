<?php

declare(strict_types=1);

/** Emit review SQL from the existing migration so the other commit proofs are kept verbatim. */
function auditWitnessDefinition(string $variant): string
{
    if ($variant === 'replanned-exact') {
        return file_get_contents(__DIR__.'/audit-witness-replanned.sql');
    }
    if ($variant === 'replanned') {
        $orderedRead = <<<'SQL'
                        SELECT 1 FROM (
                            SELECT a.target_id, a.actor_user_id, a.target_type, a.metadata FROM audit_events a
                            WHERE a.organization_id = ($1).organization_id
                              AND a.action = 'reconciliation.match.accepted' AND a.target_id >= ($1).id::text
                            ORDER BY a.target_id
                            LIMIT 1
                        ) a WHERE a.target_id = ($1).id::text AND a.actor_user_id = ($1).actor_user_id
            SQL;
        $exactRead = <<<'SQL'
                        SELECT 1 FROM audit_events a
                        WHERE a.organization_id = ($1).organization_id
                          AND a.action = 'reconciliation.match.accepted' AND a.target_id = ($1).id::text
                          AND a.actor_user_id = ($1).actor_user_id
            SQL;
        $definition = str_replace($exactRead, $orderedRead, auditWitnessDefinition('replanned-exact'), $changed);
        if ($changed !== 1) {
            throw new RuntimeException('Expected exactly one exact-key audit read.');
        }

        return $definition;
    }
    $migration = file_get_contents(dirname(__DIR__, 3).'/database/migrations/2026_12_12_001600_commit_reconciliation_decisions.php');
    if (! preg_match('/CREATE FUNCTION require_reconciliation_financial_commit\(\).*?\$\$;/s', $migration, $function)) {
        throw new RuntimeException('Deferred financial commit function is missing from its migration.');
    }
    $definition = preg_replace('/^ {12}/m', '', $function[0]);
    $definition = preg_replace('/^CREATE FUNCTION /', 'CREATE OR REPLACE FUNCTION ', $definition);
    if ($variant === 'baseline') {
        return $definition;
    }

    $original = <<<'SQL'
                OR NOT EXISTS (SELECT 1 FROM audit_events a WHERE a.organization_id = NEW.organization_id
                    AND a.action = 'reconciliation.match.accepted' AND a.target_id = NEW.id::text
                    AND a.actor_user_id = NEW.actor_user_id
        SQL;
    $materialized = <<<'SQL'
                OR NOT EXISTS (
                    WITH witness AS MATERIALIZED (
                        SELECT a.actor_user_id, a.target_type, a.metadata FROM audit_events a
                        WHERE a.organization_id = NEW.organization_id
                          AND a.action = 'reconciliation.match.accepted' AND a.target_id = NEW.id::text
                    )
                    SELECT 1 FROM witness a WHERE a.actor_user_id = NEW.actor_user_id
        SQL;
    $ordered = <<<'SQL'
                OR NOT EXISTS (
                    SELECT 1 FROM (
                        SELECT a.target_id, a.actor_user_id, a.target_type, a.metadata FROM audit_events a
                        WHERE a.organization_id = NEW.organization_id
                          AND a.action = 'reconciliation.match.accepted' AND a.target_id >= NEW.id::text
                        ORDER BY a.target_id
                        LIMIT 1
                    ) a WHERE a.target_id = NEW.id::text AND a.actor_user_id = NEW.actor_user_id
        SQL;
    $witness = match ($variant) {
        'materialized' => $materialized,
        'ordered' => $ordered,
        default => throw new InvalidArgumentException('Expected a supported audit witness variant.'),
    };
    $definition = str_replace($original, $witness, $definition, $changed);
    if ($changed !== 1) {
        throw new RuntimeException('Expected exactly one original audit witness.');
    }

    return $definition;
}

if (realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    echo auditWitnessDefinition($argv[1] ?? '').PHP_EOL;
}
