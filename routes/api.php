<?php

use App\Http\Controllers\Api\CaseController;
use App\Http\Controllers\Api\CoordinationController;
use App\Http\Controllers\Api\DonationController;
use App\Http\Controllers\Api\FieldAttachmentController;
use App\Http\Controllers\Api\FieldFamilySyncController;
use App\Http\Controllers\Api\FieldFormController;
use App\Http\Controllers\Api\ProviderReferralController;
use App\Http\Controllers\Api\VisitSyncController;
use App\Http\Controllers\Donor\BasketController;
use App\Http\Controllers\Donor\CampaignController;
use App\Http\Controllers\Donor\CaseBrowseController;
use App\Http\Controllers\Donor\JobMarketController;
use App\Http\Controllers\Donor\MyDonationsController;
use Illuminate\Support\Facades\Route;

/*
 | Donor routes. Every one of them answers with MaskedCaseResource (rule 2);
 | docs/06-tests.md has one leak test per route below.
 */
Route::middleware(['auth:sanctum', 'throttle:api'])->prefix('donor')->name('donor.')->group(function () {
    Route::get('cases/{supportType}', [CaseBrowseController::class, 'index'])->name('cases.index');
    Route::get('case/{case}', [CaseBrowseController::class, 'show'])->name('cases.show');

    Route::get('basket', [BasketController::class, 'show'])->name('basket.show');
    // T-57 — a hold moves money about, so the writes are capped tighter than
    // the reads they sit beside.
    Route::middleware('throttle:api-write')->group(function () {
        Route::post('basket/items', [BasketController::class, 'addItem'])->name('basket.add');
        Route::post('basket/campaigns', [BasketController::class, 'addCampaign'])->name('basket.add_campaign');
        Route::post('basket/reserve', [BasketController::class, 'reserve'])->name('basket.reserve');
    });

    Route::get('donations', [MyDonationsController::class, 'index'])->name('donations.index');
    Route::post('donations', [DonationController::class, 'store'])
        ->middleware('throttle:api-write')->name('donations.store');

    Route::get('campaigns', [CampaignController::class, 'index'])->name('campaigns.index');
    Route::get('campaigns/{campaign}', [CampaignController::class, 'show'])->name('campaigns.show');

    Route::get('jobs', [JobMarketController::class, 'index'])->name('jobs.index');
    Route::post('jobs/{profile}/contact', [JobMarketController::class, 'requestContact'])
        ->middleware('throttle:api-write')->name('jobs.contact');
});

/*
 | Internal routes. `council` is denied every one of the write routes below —
 | docs/06-tests.md has one test per route.
 */
Route::middleware(['auth:sanctum', 'throttle:api'])->group(function () {
    Route::get('cases', [CaseController::class, 'index'])->name('cases.index');
    Route::get('cases/{case}', [CaseController::class, 'show'])->name('cases.show');
    Route::middleware('throttle:api-write')->group(function () {
        Route::post('cases', [CaseController::class, 'store'])->name('cases.store');
        Route::post('cases/{case}/approve', [CaseController::class, 'approve'])->name('cases.approve');
        Route::post('cases/{case}/reject', [CaseController::class, 'reject'])->name('cases.reject');
        Route::post('cases/{case}/publish', [CaseController::class, 'publish'])->name('cases.publish');
        Route::post('cases/{case}/change-requests', [CaseController::class, 'requestChange'])->name('cases.change');
        Route::post('cases/{case}/deliveries', [CaseController::class, 'confirmDelivery'])->name('cases.delivery');

        Route::post('donations/{donation}/verify', [DonationController::class, 'verify'])->name('donations.verify');
        Route::post('donations/{donation}/reject', [DonationController::class, 'reject'])->name('donations.reject');

        Route::post('referrals/{code}/redeem', [ProviderReferralController::class, 'redeem'])->name('referrals.redeem');
    });

    // The only route that takes a national ID — rate limited (T-38).
    Route::post('coordination/lookup', [CoordinationController::class, 'lookup'])
        ->middleware('throttle:national-id')
        ->name('coordination.lookup');

    /*
     | T-347 — the empty family file, fetched when the delegate signs in and
     | kept on the device. No family travels on it; it is the questions, the
     | Arabic words for every list, and the localities this delegate may file
     | a family in.
     */
    Route::get('field/form', [FieldFormController::class, 'show'])->name('field.form');

    // Looser than the other writes: a field app coming back online pushes its
    // whole queue in a burst.
    Route::post('visits/sync', [VisitSyncController::class, 'store'])
        ->middleware('throttle:sync')->name('visits.sync');

    // T-351 — and the families it filled in while there was no network, which
    // arrive the same way and for the same reason.
    Route::post('field/families/sync', [FieldFamilySyncController::class, 'store'])
        ->middleware('throttle:sync')->name('field.families.sync');

    /*
     | T-354 — and the papers photographed in the house. One request each,
     | because six photographs are megabytes and a telephone that loses its
     | signal halfway through must not lose the rest of the queue.
     */
    Route::post('field/attachments', [FieldAttachmentController::class, 'store'])
        ->middleware('throttle:sync')->name('field.attachments');

    Route::get('referrals/{code}', [ProviderReferralController::class, 'verify'])->name('referrals.verify');
});
