<?php

use App\Http\Controllers\Agent\ApprovalRequestController;
use App\Http\Controllers\Agent\EnrollController;
use App\Http\Controllers\Agent\EventController;
use App\Http\Controllers\Agent\InventoryController;
use App\Http\Controllers\Agent\ReleaseDownloadController;
use App\Http\Controllers\Agent\SyncController;
use App\Http\Middleware\AuthenticateAgent;
use Illuminate\Support\Facades\Route;

Route::post('enroll', EnrollController::class)->middleware('throttle:agent-enroll')->name('enroll');

Route::middleware([AuthenticateAgent::class, 'throttle:agent'])->group(function () {
    Route::post('sync', SyncController::class)->name('sync');
    Route::post('events', EventController::class)->name('events');
    Route::post('inventory', InventoryController::class)->name('inventory');
    Route::post('requests', [ApprovalRequestController::class, 'store'])->name('requests.store');
    Route::get('releases/{release}', ReleaseDownloadController::class)->name('releases.download');
    Route::get('requests/{uuid}', [ApprovalRequestController::class, 'show'])->name('requests.show');
});
