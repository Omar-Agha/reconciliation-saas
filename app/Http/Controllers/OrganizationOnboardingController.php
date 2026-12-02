<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\User;
use App\Modules\Tenancy\Actions\CreateOrganization;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

final class OrganizationOnboardingController
{
    public function store(Request $request, CreateOrganization $createOrganization): Response
    {
        /** @var User $user */
        $user = $request->user();
        $data = $request->validate(['name' => ['required', 'string', 'max:120']]);
        $organization = $createOrganization->execute($user, $data['name']);

        return Inertia::location(route('filament.customer.pages.dashboard', ['tenant' => $organization]));
    }
}
