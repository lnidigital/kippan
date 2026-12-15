<?php

use App\Http\Controllers\Api\V1\AccountController;
use App\Http\Controllers\Api\V1\AttachmentController;
use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\BackupController;
use App\Http\Controllers\Api\V1\BillCommentController;
use App\Http\Controllers\Api\V1\BillRuleController;
use App\Http\Controllers\Api\V1\CardPerkController;
use App\Http\Controllers\Api\V1\CategoryController;
use App\Http\Controllers\Api\V1\CommentController;
use App\Http\Controllers\Api\V1\DeviceTokenController;
use App\Http\Controllers\Api\V1\EnvelopeController;
use App\Http\Controllers\Api\V1\NoticeController;
use App\Http\Controllers\Api\V1\NotificationController;
use App\Http\Controllers\Api\V1\OrganizationController;
use App\Http\Controllers\Api\V1\ProfileController;
use App\Http\Controllers\Api\V1\SettingsController;
use App\Http\Controllers\Api\V1\TagController;
use App\Http\Controllers\Api\V1\TransactionController;
use App\Http\Controllers\Api\V1\TransferController;
use App\Http\Controllers\AvatarController;
use App\Http\Middleware\UseApiOrganization;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->name('api.v1.')->group(function () {
    Route::prefix('auth')->name('auth.')->middleware('throttle:6,1')->group(function () {
        Route::post('register', [AuthController::class, 'register'])->name('register');
        Route::post('login', [AuthController::class, 'login'])->name('login');
        Route::post('forgot-password', [AuthController::class, 'forgotPassword'])->name('forgot-password');
    });

    Route::middleware(['auth:sanctum', UseApiOrganization::class])->group(function () {
        Route::post('auth/logout', [AuthController::class, 'logout'])->name('auth.logout');
        Route::get('user', [AuthController::class, 'user'])->name('user');
        Route::delete('user', [AuthController::class, 'destroy'])->middleware('throttle:6,1')->name('user.destroy');
        Route::put('user', [ProfileController::class, 'update'])->name('user.update');
        Route::post('user/avatar', [ProfileController::class, 'avatar'])->middleware('throttle:20,1')->name('user.avatar');
        Route::delete('user/avatar', [ProfileController::class, 'removeAvatar'])->name('user.avatar.remove');
        Route::get('users/{user}/avatar', [AvatarController::class, 'show'])->whereNumber('user')->name('avatar');
        Route::middleware('throttle:6,1')->group(function () {
            Route::put('user/password', [ProfileController::class, 'password'])->name('user.password');
            Route::post('user/two-factor', [ProfileController::class, 'enableTwoFactor'])->name('user.two-factor.enable');
            Route::post('user/two-factor/confirm', [ProfileController::class, 'confirmTwoFactor'])->name('user.two-factor.confirm');
            Route::post('user/two-factor/recovery-codes', [ProfileController::class, 'recoveryCodes'])->name('user.two-factor.codes');
            Route::delete('user/two-factor', [ProfileController::class, 'disableTwoFactor'])->name('user.two-factor.disable');
        });
        Route::post('device-tokens', [DeviceTokenController::class, 'store'])->name('device-tokens.store');
        Route::get('notifications', [NotificationController::class, 'index'])->name('notifications.index');
        Route::get('notifications/unread', [NotificationController::class, 'unread'])->name('notifications.unread');
        Route::post('notifications/read', [NotificationController::class, 'markRead'])->name('notifications.read');
        Route::delete('notifications', [NotificationController::class, 'clear'])->name('notifications.clear');
        Route::delete('notifications/{id}', [NotificationController::class, 'destroy'])->name('notifications.destroy');
        Route::post('device-tokens/test', [DeviceTokenController::class, 'test'])->middleware('throttle:6,1')->name('device-tokens.test');
        Route::delete('device-tokens/{token}', [DeviceTokenController::class, 'destroy'])->where('token', '.*')->name('device-tokens.destroy');
        Route::get('organizations', [OrganizationController::class, 'index'])->name('organizations.index');
        Route::post('organizations', [OrganizationController::class, 'store'])->name('organizations.store');
        Route::prefix('organizations/{organization}')->whereNumber('organization')->name('organizations.')->group(function () {
            Route::get('/', [OrganizationController::class, 'show'])->name('show');
            Route::patch('/', [OrganizationController::class, 'update'])->name('update');
            Route::delete('/', [OrganizationController::class, 'destroy'])->name('destroy');
            Route::post('invitations', [OrganizationController::class, 'invite'])->name('invite');
            Route::delete('invitations/{invitation}', [OrganizationController::class, 'withdraw'])->whereNumber('invitation')->name('withdraw');
            Route::delete('members/{member}', [OrganizationController::class, 'removeMember'])->whereNumber('member')->name('members.destroy');
            Route::post('owner', [OrganizationController::class, 'transfer'])->name('transfer');
        });
        Route::post('user/notices', [NoticeController::class, 'store'])->name('user.notices.store');

        Route::get('transactions/{transaction}/comments', [CommentController::class, 'index'])->name('comments.index');
        Route::post('transactions/{transaction}/comments', [CommentController::class, 'store'])->name('comments.store');
        Route::put('transactions/{transaction}/needs-look', [CommentController::class, 'flag'])->name('comments.flag');
        Route::put('comments/{comment}', [CommentController::class, 'update'])->whereNumber('comment')->name('comments.update');
        Route::delete('comments/{comment}', [CommentController::class, 'destroy'])->whereNumber('comment')->name('comments.destroy');
        Route::get('card-perks', [CardPerkController::class, 'index'])->name('card-perks.index');
        Route::get('card-perks/{perk}', [CardPerkController::class, 'show'])->whereNumber('perk')->name('card-perks.show');
        Route::put('card-perks/{perk}/today', [CardPerkController::class, 'today'])->whereNumber('perk')->name('card-perks.today');
        Route::get('card-perks/{perk}/comments', [CardPerkController::class, 'comments'])->whereNumber('perk')->name('card-perk-comments.index');
        Route::post('card-perks/{perk}/comments', [CardPerkController::class, 'storeComment'])->whereNumber('perk')->name('card-perk-comments.store');
        Route::put('card-perk-comments/{comment}', [CardPerkController::class, 'updateComment'])->whereNumber('comment')->name('card-perk-comments.update');
        Route::delete('card-perk-comments/{comment}', [CardPerkController::class, 'destroyComment'])->whereNumber('comment')->name('card-perk-comments.destroy');
        Route::get('bill-rules/{bill}/comments', [BillCommentController::class, 'index'])->name('bill-comments.index');
        Route::post('bill-rules/{bill}/comments', [BillCommentController::class, 'store'])->name('bill-comments.store');
        Route::put('bill-comments/{comment}', [BillCommentController::class, 'update'])->whereNumber('comment')->name('bill-comments.update');
        Route::delete('bill-comments/{comment}', [BillCommentController::class, 'destroy'])->whereNumber('comment')->name('bill-comments.destroy');

        Route::get('entry-extras', [TagController::class, 'extras'])->name('entry-extras');
        Route::post('transactions/{transaction}/tags', [TagController::class, 'store'])->name('tags.store');
        Route::delete('transactions/{transaction}/tags/{name}', [TagController::class, 'destroy'])->name('tags.destroy');

        Route::get('transactions/{transaction}/attachments', [AttachmentController::class, 'index'])->name('attachments.index');
        Route::post('transactions/{transaction}/attachments', [AttachmentController::class, 'store'])->name('attachments.store');
        Route::get('attachments/{attachment}', [AttachmentController::class, 'show'])->whereNumber('attachment')->name('attachments.show');
        Route::delete('attachments/{attachment}', [AttachmentController::class, 'destroy'])->whereNumber('attachment')->name('attachments.destroy');
        Route::get('needs-look', [CommentController::class, 'open'])->name('needs-look.index');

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
