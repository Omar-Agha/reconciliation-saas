<?php

declare(strict_types=1);

namespace App\Filament\Customer\Exceptions;

use App\Filament\Customer\CustomerAccess;
use App\Filament\Customer\Resources\ExceptionCaseResource;
use App\Models\User;
use App\Modules\Exceptions\CaseQueries;
use App\Modules\Exceptions\InvestigationAccess;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Hidden;
use Filament\Notifications\Notification;
use Filament\Support\Enums\Width;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

final class ReviewForm
{
    /** @param Closure():array<string,mixed> $context */
    public static function intake(Closure $context): Action
    {
        return Action::make('investigate')->visible(fn () => ExceptionCaseResource::canViewAny())
            ->modalWidth(Width::Medium)->modalAutofocus()
            ->modalHeading(function () use ($context): string {
                $data = $context();
                if ($case = $data['reviewCase']) {
                    return __('exceptions.confirm_attach', ['id' => $case->id]);
                }

                return isset($data['decision']) ? __('exceptions.confirm_match', ['id' => $data['decision']->id]) : __('exceptions.confirm_open');
            })
            ->modalContent(fn () => view('filament.customer.exceptions.confirm', $context()))
            ->modalSubmitActionLabel(fn (): string => __($context()['reviewCase'] ? 'exceptions.attach_evidence' : 'exceptions.start_review'));
    }

    /** @param Closure(User):list<int|string|null> $context */
    public static function intent(Closure $context): Hidden
    {
        return Hidden::make('intent')->default(fn (): string => app(CustomerAccess::class)->run(
            function (User $actor) use ($context): string {
                $member = app(InvestigationAccess::class)->member($actor);

                return Crypt::encrypt([$member->organization_id, $actor->id, $member->id, (string) Str::uuid(), $context($actor)]);
            },
        ));
    }

    /**
     * @param  Closure(User,int,string,list<int|string|null>):array{case:int,version:int,occurrence:int}  $operation
     */
    public static function submit(string $intent, Action $action, Closure $operation, bool $removing = false): void
    {
        try {
            $result = app(CustomerAccess::class)->run(function (User $actor) use ($intent, $operation): array {
                try {
                    [$organization, $user, $membership, $uuid, $context] = Crypt::decrypt($intent);
                } catch (DecryptException) {
                    abort(403);
                }
                $member = app(InvestigationAccess::class)->member($actor);
                abort_unless($organization === $member->organization_id && $user === $actor->id && $membership === $member->id, 403);

                $queries = app(CaseQueries::class);
                $replay = $queries->recordedAction($actor, $uuid) !== null;
                $result = $operation($actor, $membership, $uuid, $context);
                $event = $replay ? null : $queries->recordedAction($actor, $uuid);

                return ['event' => $event, 'case' => $result['case'], 'occurrence' => $result['occurrence']];
            });
        } catch (HttpExceptionInterface $error) {
            if (! in_array($error->getStatusCode(), [409, 422], true)) {
                throw $error;
            }
            Notification::make()->danger()->title($error->getMessage() ?: __('exceptions.invalid'))
                ->send();
            $action->halt();

            return;
        }
        $event = $result['event'];
        if ($event === 'assign' && $removing) {
            $event = 'remove';
        }
        if ($event === null) {
            Notification::make()->info()->title(__('exceptions.unchanged'))->send();
        } else {
            Notification::make()->success()->title(__('exceptions.events.'.$event))->send();
        }
        $action->successRedirectUrl(ExceptionCaseResource::getUrl('view', ['record' => $result['case'], 'occurrence' => $result['occurrence']]));
    }
}
