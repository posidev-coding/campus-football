<?php

use App\Http\Controllers\Auth\SignInLinkController;
use App\Http\Controllers\Auth\VerifyEmailController;
use App\Livewire\Actions\Logout;
use Illuminate\Support\Facades\Route;

Route::middleware('guest')->group(function () {
    Route::livewire('login', 'auth.login')->name('login');
    Route::livewire('register', 'auth.register')->name('register');
    Route::livewire('forgot-password', 'auth.forgot-password')->name('password.request');
    Route::livewire('reset-password/{token}', 'auth.reset-password')->name('password.reset');
});

/*
 * The emailed sign-in link (App\Support\SignInLink). Neither guest nor auth:
 * a signed-out reader is who it is for, and a reader already signed in —
 * to the same account or another — must still be able to use it. GET shows
 * one button and spends nothing; the POST to the SAME signed URL spends it.
 * The controller checks the signature itself, because an expired link is
 * answered differently from a forged one.
 */
Route::get('sign-in/{user}/{nonce}', [SignInLinkController::class, 'show'])
    ->middleware('throttle:20,1')
    ->where(['user' => '[0-9]+', 'nonce' => '[A-Za-z0-9]{40}'])
    ->name('sign-in.link');

Route::post('sign-in/{user}/{nonce}', [SignInLinkController::class, 'store'])
    ->middleware('throttle:20,1')
    ->where(['user' => '[0-9]+', 'nonce' => '[A-Za-z0-9]{40}'])
    ->name('sign-in.link.use');

Route::middleware('auth')->group(function () {
    Route::livewire('verify-email', 'auth.verify-email')->name('verification.notice');

    /*
     * Where a verify click lands for a reader the server knows is installed
     * (User::hasInstalled()): the browser tab's off-ramp back to the app.
     * See VerifyEmailController::landing() for the branch.
     */
    Route::livewire('verified', 'auth.verified')->name('verification.done');

    Route::get('verify-email/{id}/{hash}', VerifyEmailController::class)
        ->middleware(['signed', 'throttle:6,1'])
        ->name('verification.verify');

    Route::livewire('confirm-password', 'auth.confirm-password')->name('password.confirm');

    Route::post('logout', Logout::class)->name('logout');
});
