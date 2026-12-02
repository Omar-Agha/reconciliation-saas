<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Inertia\Middleware;
use Symfony\Component\HttpFoundation\Response;

final class HandleInertiaRequests extends Middleware
{
    protected $rootView = 'app';

    public function handle(Request $request, Closure $next): Response
    {
        $response = parent::handle($request, $next);
        $response->headers->set('Referrer-Policy', 'no-referrer');

        if ($request->user() instanceof User || $request->routeIs('invitations.*', 'password.reset')) {
            $response->headers->set('Cache-Control', 'private, no-store');
        }

        return $response;
    }

    public function share(Request $request): array
    {
        return [
            ...parent::share($request),
            'locale' => app()->getLocale(),
            'auth' => ['user' => function () use ($request): ?array {
                $user = $request->user();

                return $user instanceof User ? [
                    'name' => $user->name,
                    'email' => $user->email,
                    'verified' => $user->hasVerifiedEmail(),
                    'canAccessPlatform' => $user->canAccessPlatform(),
                ] : null;
            }],
            'status' => fn () => $request->session()->get('status'),
        ];
    }
}
