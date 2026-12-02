<?php

declare(strict_types=1);

use App\Http\Controllers\AccountController;
use App\Http\Controllers\AuthenticationController;
use App\Http\Controllers\DownloadImportOriginalController;
use App\Http\Controllers\EmailVerificationController;
use App\Http\Controllers\OrganizationInvitationController;
use App\Http\Controllers\OrganizationOnboardingController;
use App\Http\Controllers\PasswordController;
use App\Http\Middleware\NormalizeAccountEmail;
use Illuminate\Support\Facades\Route;

Route::inertia('/', 'Home')->name('home');

Route::middleware(['guest', NormalizeAccountEmail::class])->group(function (): void {
    Route::inertia('/login', 'auth/Login')->name('login');
    Route::post('/login', [AuthenticationController::class, 'login'])->middleware('throttle:20,1,login')->name('login.store');
    Route::inertia('/register', 'auth/Register')->name('register');
    Route::post('/register', [AuthenticationController::class, 'register'])->middleware('throttle:6,1,register')->name('register.store');
    Route::inertia('/forgot-password', 'auth/ForgotPassword')->name('password.request');
    Route::post('/forgot-password', [PasswordController::class, 'sendResetLink'])->middleware('throttle:6,1,password-email')->name('password.email');
    Route::get('/reset-password/{token}', [PasswordController::class, 'resetForm'])->name('password.reset');
    Route::post('/reset-password', [PasswordController::class, 'reset'])->middleware('throttle:6,1,password-reset')->name('password.update');
});

Route::inertia('/invitations/open', 'tenancy/Invitation', ['invitation' => null])->name('invitations.open');
Route::get('/invitations/accept', [OrganizationInvitationController::class, 'show'])->name('invitations.show');
Route::post('/invitations/capture', [OrganizationInvitationController::class, 'capture'])->middleware('throttle:15,1,invitation-capture')->name('invitations.capture');

Route::middleware('auth')->group(function (): void {
    Route::post('/logout', [AuthenticationController::class, 'logout'])->name('logout');
    Route::get('/email/verify', [EmailVerificationController::class, 'notice'])->name('verification.notice');
    Route::get('/email/verify/{id}/{hash}', [EmailVerificationController::class, 'verify'])->middleware(['signed', 'throttle:6,1,verify-email'])->name('verification.verify');
    Route::post('/email/verification-notification', [EmailVerificationController::class, 'resend'])->middleware('throttle:6,1,resend-verification')->name('verification.send');

    Route::inertia('/account', 'auth/Account')->name('account.edit');
    Route::patch('/account', [AccountController::class, 'update'])->middleware([NormalizeAccountEmail::class, 'throttle:10,1,account-update'])->name('account.update');
    Route::put('/account/password', [AccountController::class, 'changePassword'])->middleware('throttle:10,1,account-password')->name('account.password');
});

Route::middleware(['auth', 'verified'])->group(function (): void {
    Route::get('/app/{organization}/import-batches/{batch}/original', DownloadImportOriginalController::class)
        ->whereNumber(['organization', 'batch'])
        ->middleware('throttle:30,1,original-evidence')
        ->name('import-batches.original');

    Route::inertia('/onboarding', 'tenancy/Onboarding')->name('organizations.create');
    Route::post('/onboarding', [OrganizationOnboardingController::class, 'store'])->middleware('throttle:6,1,onboarding')->name('organizations.store');
    Route::post('/invitations/accept', [OrganizationInvitationController::class, 'accept'])->middleware('throttle:12,1,invitation-accept')->name('invitations.accept');
});
