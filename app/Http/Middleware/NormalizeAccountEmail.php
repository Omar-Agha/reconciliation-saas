<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class NormalizeAccountEmail
{
    public function handle(Request $request, Closure $next): Response
    {
        $email = $request->input('email');

        if (! $request->isMethodSafe() && is_string($email)) {
            $request->merge(['email' => User::normalizeEmail($email)]);
        }

        return $next($request);
    }
}
