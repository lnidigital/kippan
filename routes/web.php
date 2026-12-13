<?php

use App\Http\Controllers\AvatarController;
use App\Http\Controllers\Tallora\AttachmentFileController;
use App\Http\Controllers\Tallora\BillLinkController;
use App\Http\Controllers\Tallora\EntryLinkController;
use App\Http\Controllers\Tallora\ExportController;
use App\Http\Controllers\Tallora\ImportFileController;
use App\Http\Controllers\Tallora\InvitationController;
use App\Http\Controllers\Tallora\PerkLinkController;
use App\Http\Controllers\Tallora\SwitchOrganizationController;
use App\Http\Controllers\Tallora\TimezoneController;
use Illuminate\Support\Facades\Route;

Route::view('/', 'welcome')->name('home');
Route::view('privacy', 'privacy')->name('privacy');

Route::middleware(['auth', 'verified'])->group(function () {
    // The starter kit's home. Login and the logo still point here.
    Route::redirect('dashboard', 'today')->name('dashboard');

    Route::livewire('today', 'pages::ledger.today')->name('today');
    Route::livewire('activity', 'pages::ledger.activity')->name('activity');
    Route::livewire('budgets', 'pages::ledger.budgets')->name('budgets');
    Route::livewire('insights', 'pages::ledger.insights')->name('insights');
    Route::livewire('perks', 'pages::ledger.perks')->name('perks');
    Route::livewire('notifications', 'pages::ledger.notifications')->name('notifications');

    // Setup, under Me beside the profile and sign-in settings.
    Route::livewire('settings/accounts', 'pages::settings.accounts')->name('ledger.accounts');
    Route::livewire('settings/categories', 'pages::settings.categories')->name('ledger.categories');
    Route::livewire('settings/recurring', 'pages::settings.recurring')->name('ledger.bills');
    Route::livewire('settings/ledger', 'pages::settings.ledger')->name('ledger.settings');
    Route::livewire('settings/import', 'pages::settings.import')->name('ledger.import');
    Route::livewire('settings/perks', 'pages::settings.perks')->name('ledger.perks');
    Route::livewire('settings/rules', 'pages::settings.rules')->name('ledger.rules');
    Route::livewire('settings/data', 'pages::settings.data')->name('ledger.data');
    Route::livewire('settings/organizations', 'pages::settings.organizations')->name('ledger.organizations');
    Route::get('entries/{organization}/{entry}', EntryLinkController::class)->whereNumber('organization')->name('entries.show');
    Route::get('perks/{organization}/{perk}', PerkLinkController::class)->whereNumber(['organization', 'perk'])->name('perks.show');
    Route::get('bills/{organization}/{bill}', BillLinkController::class)->whereNumber('organization')->name('bills.show');
    Route::post('organizations/{organization}/switch', SwitchOrganizationController::class)->whereNumber('organization')->name('organizations.switch');
    Route::get('settings/data/backup', [ExportController::class, 'backup'])->name('ledger.backup');
    Route::get('settings/data/csv', [ExportController::class, 'csv'])->name('ledger.csv');
    Route::get('settings/import/{batch}/file', ImportFileController::class)->whereNumber('batch')->name('ledger.import.file');
    Route::get('attachments/{attachment}', AttachmentFileController::class)->whereNumber('attachment')->name('ledger.attachment');
    Route::get('avatars/{user}', [AvatarController::class, 'show'])->whereNumber('user')->name('avatar');

    Route::post('timezone', TimezoneController::class)->name('timezone');
});

// A profile photo for push notifications, which fetch it without signing in.
Route::get('avatars/{user}/signed', [AvatarController::class, 'signed'])->whereNumber('user')->middleware('signed')->name('avatar.signed');

// Signed in, but not necessarily verified: a newly registered invitee can join straight away.
// Open to guests: someone without an account is sent to sign up, then back here.
Route::get('invitations/{token}', InvitationController::class)->name('invitations.accept');

require __DIR__.'/settings.php';
