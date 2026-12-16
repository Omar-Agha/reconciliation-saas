<?php

declare(strict_types=1);

namespace App\Modules\Exceptions;

use App\Models\User;
use App\Modules\Audit\Enums\AuditAction;
use App\Modules\Audit\RecordAuditEvent;
use App\Modules\Reconciliation\Queries\CustomerFindings;
use App\Modules\Reconciliation\Queries\FinancialResults;
use App\Modules\Reconciliation\Queries\InvestigationEvidence;
use App\Modules\Reconciliation\Queries\Runs;
use App\Modules\Reconciliation\Runs\RunSide;
use App\Modules\Tenancy\Enums\OrganizationPermission;
use App\Modules\Tenancy\Models\Organization;
use App\Modules\Tenancy\Models\OrganizationMembership;
use App\Modules\Transactions\Queries\CurrentParticipantEvidence;
use App\Modules\Transactions\Queries\SourcePublicationGuard;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use PDOException;
use stdClass;

final readonly class ReviewCases
{
    public function __construct(
        private InvestigationAccess $access,
        private Runs $runs,
        private CustomerFindings $findings,
        private FinancialResults $results,
        private InvestigationEvidence $evidence,
        private SourcePublicationGuard $publication,
        private RecordAuditEvent $audit,
    ) {}

    /** @return array{case:int,version:int,occurrence:int} */
    public function finding(User $actor, int $membership, string $uuid, int $run, RunSide $side, int $transaction, ?int $version = null): array
    {
        return $this->write($actor, $membership, $uuid, ['finding', $run, $side->value, $transaction, $version],
            function (Organization $org, OrganizationMembership $member, string $digest) use ($actor, $uuid, $run, $side, $transaction, $version): array {
                $report = $this->results->report($actor, $run);
                abort_if($report === null, 404);
                $subject = ReviewSubject::finding($report->run, $side, $this->findings->find($actor, $run, $side, $transaction));
                abort_if($subject === null, 404);
                $keys = ['run_id' => $run, 'anchor_id' => $subject->left ?? $subject->right];

                return $this->attach($org, $member, $uuid, $digest, $subject, $keys, [
                    'counterpart_id' => $subject->kind === 'pair' ? $subject->right : null,
                ], $version);
            });
    }

    /** @return array{case:int,version:int,occurrence:int} */
    public function match(User $actor, int $membership, string $uuid, int $match, ?int $version = null): array
    {
        return $this->write($actor, $membership, $uuid, ['match', $match, $version],
            function (Organization $org, OrganizationMembership $member, string $digest) use ($actor, $uuid, $match, $version): array {
                $run = $this->runs->find($actor, $this->evidence->matchRun($actor, $match));
                $this->publication->lockPair($actor, $run->left['sourceId'], $run->right['sourceId']);
                $revision = $this->evidence->revision($actor, $run, lock: true);
                $decision = $this->results->decisions($actor, $run->id, $match - 1, 1, current: true)[0] ?? null;
                abort_unless($decision?->id === $match && $decision->leftCurrentCutoff !== null && $decision->rightCurrentCutoff !== null
                    && $decision->leftCurrent !== null && $decision->rightCurrent !== null, 404);
                $subject = new ReviewSubject($run, 'match', $decision->left, $decision->right, $match);
                $keys = ['left_cutoff' => $decision->leftCurrentCutoff, 'right_cutoff' => $decision->rightCurrentCutoff, 'allocation_revision' => $revision];

                return $this->attach($org, $member, $uuid, $digest, $subject, $keys, [
                    'run_id' => $run->id, 'match_id' => $match,
                    'evidence' => json_encode([
                        'left' => $this->checked($decision->leftCurrent),
                        'right' => $this->checked($decision->rightCurrent),
                    ], JSON_THROW_ON_ERROR),
                ], $version);
            });
    }

    /**
     * @param  array{assignee?:?int,classification?:?string,note?:?string,reason?:?string,explanation?:?string,decision?:?int}  $input
     * @return array{case:int,version:int,occurrence:int}
     */
    public function work(User $actor, int $membership, string $uuid, int $caseId, int $version, int $occurrenceId, ReviewAction $action, array $input = []): array
    {
        $assignee = $input['assignee'] ?? null;
        $classification = $input['classification'] ?? null;
        $note = trim($input['note'] ?? '');
        $reason = $input['reason'] ?? null;
        $explanation = trim($input['explanation'] ?? '');
        $decision = $input['decision'] ?? null;
        $input = compact('assignee', 'classification', 'note', 'reason', 'explanation', 'decision');
        Validator::make($input, [
            'assignee' => ['nullable', 'integer', 'min:1'],
            'classification' => ['nullable', 'in:'.implode(',', array_column(Classification::cases(), 'value'))],
            'note' => [$action === ReviewAction::Note ? 'required' : 'prohibited', 'string', 'max:2000'],
            'reason' => match ($action) {
                ReviewAction::Resolve => ['required', 'in:no_action,explained,addressed'],
                ReviewAction::Reopen => ['required', 'in:new_evidence,reconsider'],
                default => ['prohibited'],
            },
            'explanation' => [in_array($action, [ReviewAction::Resolve, ReviewAction::Reopen], true) ? 'required' : 'nullable', 'string', 'max:500'],
            'decision' => [$action === ReviewAction::Resolve && $reason === 'addressed' ? 'required' : 'prohibited', 'nullable', 'integer', 'min:1'],
        ])->validate();
        abort_if(in_array($action, [ReviewAction::Start, ReviewAction::Attach], true), 422);

        return $this->write($actor, $membership, $uuid, [$action->value, $caseId, $version, $occurrenceId, $input],
            function (Organization $org, OrganizationMembership $member, string $digest) use ($actor, $uuid, $caseId, $version, $occurrenceId, $action, $input): array {
                $scope = ExceptionCase::query()->where('organization_id', $org->id)->whereKey($caseId);
                $occurrence = DB::table('exception_occurrences')->where('organization_id', $org->id)
                    ->where('case_id', $caseId)->where('id', $occurrenceId)->firstOrFail();
                $revision = null;
                if ($input['decision'] !== null) {
                    $revision = $this->evidence->revision($actor, $this->runs->find($actor, $occurrence->run_id), lock: true);
                }
                $case = $scope->lockForUpdate()->firstOrFail();
                if (($replay = $this->replay($member, $uuid, $digest)) !== null) {
                    return $replay;
                }
                abort_unless($version === $case->version, 409, __('exceptions.stale'));
                $before = $this->state($case);
                $reason = $input['reason'];
                $this->transition($case, $action);
                if ($action === ReviewAction::Assign) {
                    $assignee = $input['assignee'] === null ? null : OrganizationMembership::query()
                        ->where('organization_id', $org->id)->where('id', $input['assignee'])->with('user')->firstOrFail();
                    abort_if($assignee !== null && (! $assignee->user->hasVerifiedEmail()
                        || ! $assignee->role->allows(OrganizationPermission::InvestigateExceptions)
                        || ! $assignee->role->allows(OrganizationPermission::ViewFinancialRecords)), 422, __('exceptions.invalid_assignee'));
                    $case->assignee_membership_id = $assignee?->id;
                    $case->assignee_user_id = $assignee?->user_id;
                    $reason = 'assignment_changed';
                }
                if ($action === ReviewAction::Classify) {
                    abort_if($input['classification'] === null, 422);
                    $case->classification = Classification::from($input['classification']);
                    $reason = 'classification_changed';
                }
                if (($action === ReviewAction::Assign && $before['assignee'] !== $case->assignee_membership_id && $before['assignee'] !== null)
                    || ($action === ReviewAction::Classify && (($before['classification'] !== null && $before['classification'] !== $input['classification'])
                        || $case->classification === Classification::Other))) {
                    abort_if($input['explanation'] === '', 422, __('exceptions.reason_required'));
                }
                if ($input['decision'] !== null) {
                    $run = $this->runs->find($actor, $occurrence->run_id);
                    $ids = array_values(array_filter([$case->left_transaction_id, $case->right_transaction_id]));
                    $claims = $this->evidence->allocations($actor, $run, $ids);
                    abort_unless(count($claims) === count($ids) && array_values(array_unique($claims)) === [$input['decision']]
                        && $case->match_id !== $input['decision'], 409, __('exceptions.decision_unavailable'));
                }

                return $this->record($org, $member, $uuid, $digest, $case, $occurrence, $action, $before, $reason,
                    $input['explanation'] === '' ? null : $input['explanation'], $input['note'] === '' ? null : $input['note'], $input['decision'], $revision);
            }, $action === ReviewAction::Assign ? $assignee : null);
    }

    private function transition(ExceptionCase $case, ReviewAction $action): void
    {
        $status = $case->status;
        abort_unless(match ($action) {
            ReviewAction::Acknowledge => $status === CaseStatus::Open,
            ReviewAction::Resolve => $status === CaseStatus::Investigating,
            ReviewAction::Reopen => $status === CaseStatus::Resolved,
            default => $status !== CaseStatus::Resolved,
        }, 409, __('exceptions.stale'));
        $case->status = match ($action) {
            ReviewAction::Acknowledge => CaseStatus::Investigating,
            ReviewAction::Resolve => CaseStatus::Resolved,
            ReviewAction::Reopen => CaseStatus::Open,
            default => $status,
        };
        if ($action === ReviewAction::Reopen) {
            $case->assignee_membership_id = null;
            $case->assignee_user_id = null;
        }
    }

    /**
     * @param  array<string,int>  $keys
     * @param  array<string,int|string|null>  $fields
     * @return array{case:int,version:int,occurrence:int}
     */
    private function attach(
        Organization $org, OrganizationMembership $member, string $uuid, string $digest, ReviewSubject $subject,
        array $keys, array $fields, ?int $version,
    ): array {
        $scope = ExceptionCase::query()->where($subject->key());
        if ($version === null) {
            $created = DB::table('exception_cases')->insertOrIgnore($subject->key() + ['status' => 'open', 'version' => 1]) === 1;
        } else {
            $created = false;
        }
        $case = $scope->lockForUpdate()->firstOrFail();
        if (($replay = $this->replay($member, $uuid, $digest)) !== null) {
            return $replay;
        }
        $occurrences = DB::table('exception_occurrences')->where('organization_id', $org->id)->where('case_id', $case->id);
        $existing = (clone $occurrences)->where($keys)->first();
        if ($existing !== null || (! $created && $version === null)) {
            $existing ??= $occurrences->orderByDesc('id')->firstOrFail();

            return ['case' => $case->id, 'version' => $case->version, 'occurrence' => $existing->id];
        }
        abort_unless($created || ($case->version === $version && $case->status !== CaseStatus::Resolved), 409, __('exceptions.stale'));
        $id = DB::table('exception_occurrences')->insertGetId($keys + $fields + ['organization_id' => $org->id, 'case_id' => $case->id]);
        $occurrence = $occurrences->where('id', $id)->firstOrFail();

        return $this->record($org, $member, $uuid, $digest, $case, $occurrence,
            $created ? ReviewAction::Start : ReviewAction::Attach, $created ? [] : $this->state($case));
    }

    /** @return array{status:string,assignee:?int,classification:?string} */
    private function state(ExceptionCase $case): array
    {
        return ['status' => $case->status->value, 'assignee' => $case->assignee_membership_id, 'classification' => $case->classification?->value];
    }

    /** @return array<string,int|string|list<string>|null> */
    private function checked(CurrentParticipantEvidence $evidence): array
    {
        return [
            'holds' => array_column($evidence->holds, 'value'),
            'reference_state' => $evidence->referenceState->value,
            'reference_observation_id' => $evidence->referenceObservationId,
            'other_reference_observation_id' => $evidence->otherReferenceObservationId,
            'conflict_id' => $evidence->conflictObservationId,
            'rejection_id' => $evidence->rejectionObservationId,
        ];
    }

    /**
     * @param  array<string,int|string|null>  $before
     * @return array{case:int,version:int,occurrence:int}
     */
    private function record(
        Organization $org, OrganizationMembership $member, string $uuid, string $digest, ExceptionCase $case,
        stdClass $occurrence, ReviewAction $action, array $before, ?string $reason = null, ?string $explanation = null,
        ?string $note = null, ?int $decision = null, ?int $revision = null,
    ): array {
        if ($action !== ReviewAction::Start) {
            $case->version++;
            $case->setAttribute('activity_at', DB::scalar('SELECT clock_timestamp()'));
            $case->save();
        }
        $activity = DB::table('exception_activities')->insertGetId([
            'organization_id' => $org->id, 'case_id' => $case->id, 'occurrence_id' => $occurrence->id,
            'version' => $case->version, 'action' => $action->value, 'actor_user_id' => $member->user_id,
            'membership_id' => $member->id, 'actor_role' => $member->role->value,
            'request_uuid' => $uuid, 'request_digest' => $digest, 'reason_code' => $reason, 'explanation' => $explanation, 'note' => $note,
            'changes' => json_encode(['before' => (object) $before, 'after' => $this->state($case)], JSON_THROW_ON_ERROR),
            'decision_id' => $decision, 'checked_revision' => $revision,
        ]);
        $this->audit->execute(AuditAction::ExceptionActivity, (new ExceptionActivity)->forceFill(['id' => $activity]), $member->user, $org, [
            'case_id' => $case->id, 'occurrence_id' => $occurrence->id, 'version' => $case->version,
            'operation' => $action->value, 'membership_id' => $member->id, 'role' => $member->role->value,
            'reason_code' => $reason, 'run_id' => $occurrence->run_id, 'match_id' => $decision ?? $occurrence->match_id,
        ]);

        return ['case' => $case->id, 'version' => $case->version, 'occurrence' => $occurrence->id];
    }

    /** @return ?array{case:int,version:int,occurrence:int} */
    private function replay(OrganizationMembership $member, string $uuid, string $digest): ?array
    {
        $receipt = DB::table('exception_activities')->where('organization_id', $member->organization_id)
            ->where('actor_user_id', $member->user_id)->where('request_uuid', $uuid)->first();
        if ($receipt === null) {
            return null;
        }
        abort_unless($receipt->membership_id === $member->id && hash_equals($receipt->request_digest, $digest), 409, __('exceptions.intent_conflict'));

        return ['case' => $receipt->case_id, 'version' => $receipt->version, 'occurrence' => $receipt->occurrence_id];
    }

    /**
     * @param  list<mixed>  $intent
     * @param  Closure(Organization,OrganizationMembership,string):array{case:int,version:int,occurrence:int}  $operation
     * @return array{case:int,version:int,occurrence:int}
     */
    private function write(User $actor, int $membership, string $uuid, array $intent, Closure $operation, ?int $assignee = null): array
    {
        abort_unless(Str::isUuid($uuid), 422);
        $uuid = strtolower($uuid);
        $member = $this->access->member($actor);
        if ($member->id !== $membership) {
            throw new AuthorizationException;
        }
        $digest = hash('sha256', json_encode([1, $member->id, ...$intent], JSON_THROW_ON_ERROR));

        try {
            return DB::transaction(function () use ($actor, $member, $uuid, $digest, $operation, $assignee): array {
                DB::statement("SET LOCAL lock_timeout = '500ms'");
                DB::statement("SET LOCAL statement_timeout = '3s'");
                $org = Organization::query()->sharedLock()->findOrFail($member->organization_id);
                $users = [$actor->id];
                if ($assignee !== null) {
                    $target = OrganizationMembership::query()->where('organization_id', $org->id)->whereKey($assignee)->firstOrFail();
                    $users[] = $target->user_id;
                }
                User::query()->whereIntegerInRaw('id', $users)->orderBy('id')->sharedLock()->get(['id']);
                $current = $this->access->member($actor);
                if ($current->id !== $member->id) {
                    throw new AuthorizationException;
                }

                return $this->replay($current, $uuid, $digest) ?? $operation($org, $current, $digest);
            });
        } catch (PDOException $error) {
            if ($error->getCode() === '23505') {
                $replay = $this->replay($this->access->member($actor), $uuid, $digest);
                if ($replay !== null) {
                    return $replay;
                }
            }
            // Avoid including case notes or evidence in database exception messages.
            abort_if(in_array($error->getCode(), ['55P03', '40P01', '40001', '57014', '23505'], true), 409, __('exceptions.retry'));
            abort(500, __('exceptions.write_failed'));
        }
    }
}
