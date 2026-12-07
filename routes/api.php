<?php

use App\Http\Controllers\Api\V1\AccountController;
use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\BackupController;
use App\Http\Controllers\Api\V1\BillRuleController;
use App\Http\Controllers\Api\V1\CategoryController;
use App\Http\Controllers\Api\V1\EnvelopeController;
use App\Http\Controllers\Api\V1\OrganizationController;
use App\Http\Controllers\Api\V1\SettingsController;
use App\Http\Controllers\Api\V1\TransactionController;
use App\Http\Controllers\Api\V1\TransferController;
use App\Http\Middleware\UseApiOrganization;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->name('api.v1.')->group(function () {
    Route::prefix('auth')->name('auth.')->middleware('throttle:6,1')->group(function () {
        Route::post('register', [AuthController::class, 'register'])->name('register');
        Route::post('login', [AuthController::class, 'login'])->name('login');
    });

    Route::middleware(['auth:sanctum', UseApiOrganization::class])->group(function () {
        Route::post('auth/logout', [AuthController::class, 'logout'])->name('auth.logout');
        Route::get('user', [AuthController::class, 'user'])->name('user');
        Route::get('organizations', [OrganizationController::class, 'index'])->name('organizations.index');

        Route::get('settings', [SettingsController::class, 'show'])->name('settings.show');
        Route::patch('settings', [SettingsController::class, 'update'])->name('settings.update');

        // Records are addressed by the id the app generated. PUT creates or replaces.
        $records = ['index', 'show', 'update', 'destroy'];
        Route::apiResource('accounts', AccountController::class)->only($records);
        Route::apiResource('categories', CategoryController::class)->only($records);
        Route::apiResource('envelopes', EnvelopeController::class)->only($records);
        Route::apiResource('bill-rules', BillRuleController::class)->only($records);
        Route::apiResource('transactions', TransactionController::class)->only($records);
        Route::apiResource('transfers', TransferController::class)->only(['update', 'destroy']);

        Route::get('backup', [BackupController::class, 'show'])->name('backup.show');
        Route::put('backup', [BackupController::class, 'update'])->name('backup.update');
    });
});
