<?php

declare(strict_types=1);

namespace App\Filament\Customer\Exceptions;

use App\Filament\Customer\CustomerAccess;
use App\Filament\Customer\Resources\ExceptionCaseResource;
use App\Models\User;
use App\Modules\Exceptions\InvestigationAccess;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Hidden;
use Filament\Notifications\Notification;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

final class ReviewForm
{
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
    public static function submit(string $intent, Action $action, Closure $operation): void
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

                return $operation($actor, $membership, $uuid, $context);
            });
        } catch (HttpExceptionInterface $error) {
            if (! in_array($error->getStatusCode(), [409, 422], true)) {
                throw $error;
            }
            Notification::make()->danger()->title($error->getMessage() ?: __('exceptions.invalid'))
                ->body(__('exceptions.refresh_help'))->send();
            $action->halt();

            return;
        }
        Notification::make()->success()->title(__('exceptions.saved'))->send();
        $action->successRedirectUrl(ExceptionCaseResource::getUrl('view', ['record' => $result['case'], 'occurrence' => $result['occurrence']]));
    }
}
