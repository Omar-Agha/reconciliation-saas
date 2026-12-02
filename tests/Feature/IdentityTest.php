<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Audit\Enums\AuditAction;
use App\Modules\Audit\Models\AuditEvent;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\URL;

it('registers a shared account and requires verification before onboarding', function (): void {
    Notification::fake();

    $this->post('/register', [
        'name' => 'New Operator',
        'email' => 'NEW@example.test',
        'password' => 'verify-my-account',
        'password_confirmation' => 'verify-my-account',
        'is_platform_admin' => true,
    ])->assertRedirect();

    $user = User::query()->where('email', 'new@example.test')->firstOrFail();
    $this->assertAuthenticatedAs($user);
    expect($user->is_platform_admin)->toBeFalse();
    expect($user->hasVerifiedEmail())->toBeFalse();
    Notification::assertSentTo($user, VerifyEmail::class);
    $this->get('/onboarding')->assertRedirect(route('verification.notice'));

    $verification = URL::temporarySignedRoute('verification.verify', now()->addMinutes(15), [
        'id' => $user->id,
        'hash' => sha1($user->getEmailForVerification()),
    ]);
    $this->get($verification)->assertRedirect();
    expect($user->fresh()->hasVerifiedEmail())->toBeTrue();
    $this->get('/onboarding')->assertOk();
});

it('logs in with a canonical account email and invalidates login on logout', function (): void {
    $user = User::factory()->create(['email' => 'operator@example.test']);

    $this->post('/login', ['email' => 'OPERATOR@example.test', 'password' => 'development-password'])
        ->assertRedirect();
    $this->assertAuthenticatedAs($user);
    $this->post('/logout')->assertRedirect();
    $this->assertGuest();
    $this->get('/app')->assertRedirect(route('login'));
});

it('rejects invalid credentials and redirects guests away from private entry points', function (): void {
    $user = User::factory()->create();

    $this->post('/login', ['email' => $user->email, 'password' => 'wrong-password'])->assertSessionHasErrors('email');
    $this->assertGuest();
    $this->get('/admin')->assertRedirect(route('login'));
    $this->get('/onboarding')->assertRedirect(route('login'));
    $this->get('/account')->assertRedirect(route('login'));
    $this->get('/admin/horizon')->assertRedirect(route('login'));
});

it('resets the password once via the documented Laravel password flow', function (): void {
    Notification::fake();
    $user = User::factory()->create();

    $this->post('/forgot-password', ['email' => $user->email])->assertRedirect();
    $notification = Notification::sent($user, ResetPassword::class)->sole();
    $input = [
        'email' => $user->email,
        'token' => $notification->token,
        'password' => 'my-new-secure-password',
        'password_confirmation' => 'my-new-secure-password',
    ];
    $this->post('/reset-password', $input)->assertRedirect(route('login'));
    expect(Hash::check($input['password'], $user->fresh()->password))->toBeTrue();
    $this->post('/reset-password', $input)->assertSessionHasErrors('email');
});

it('requires the current password for email changes and audits a verified account change without secrets', function (): void {
    Notification::fake();
    $user = User::factory()->create();
    $newEmail = 'updated@example.test';
    $input = ['name' => 'Updated Operator', 'email' => $newEmail, 'current_password' => 'wrong-password'];

    $this->actingAs($user)->patch('/account', $input)->assertSessionHasErrors('current_password');
    expect($user->fresh()->email)->toBe($user->email);
    $this->assertDatabaseCount('audit_events', 0);

    $input['current_password'] = 'development-password';
    $this->patch('/account', $input)->assertRedirect();
    $updated = $user->fresh();
    expect($updated->email)->toBe($newEmail)->and($updated->hasVerifiedEmail())->toBeFalse();
    Notification::assertSentTo($updated, VerifyEmail::class);
    $this->assertDatabaseHas('audit_events', ['actor_user_id' => $user->id, 'action' => AuditAction::AccountEmailChanged->value]);
    $audit = AuditEvent::query()->sole();
    expect($audit->toJson())->not->toContain($newEmail, $input['current_password']);
    $this->actingAs($updated)->get('/app')->assertRedirect(route('verification.notice'));
});

it('grants platform privileges to an existing verified account with a one-time audit record', function (): void {
    $target = User::factory()->create();
    $unverified = User::factory()->unverified()->create();

    $this->artisan('platform:grant-admin', ['email' => $unverified->email, '--yes' => true])->assertFailed();
    $this->artisan('platform:grant-admin', ['email' => $target->email, '--yes' => true])->assertSuccessful();
    $this->artisan('platform:grant-admin', ['email' => $target->email, '--yes' => true])->assertSuccessful();

    expect($target->fresh()->canAccessPlatform())->toBeTrue();
    expect($unverified->fresh()->is_platform_admin)->toBeFalse();
    $this->assertDatabaseHas('audit_events', ['action' => AuditAction::PlatformAdministratorProvisioned->value, 'organization_id' => null]);
    $this->assertDatabaseCount('audit_events', 1);
});
