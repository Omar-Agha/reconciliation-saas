<?php

declare(strict_types=1);

namespace App\Filament;

use App\Models\User;
use Closure;
use Filament\Facades\Filament;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class AuthorizePanelAccess
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        $panel = Filament::getCurrentPanel();

        abort_unless($user instanceof User && $panel !== null && $user->canAccessPanel($panel), 403);

        return $next($request);
    }
}
