<?php

use App\Http\Controllers\AlertController;
use App\Http\Controllers\ApplicationController;
use App\Http\Controllers\AuditController;
use App\Http\Controllers\BaselineController;
use App\Http\Controllers\ComputerController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\EnrollmentTokenController;
use App\Http\Controllers\GroupController;
use App\Http\Controllers\HardeningController;
use App\Http\Controllers\InstallScriptController;
use App\Http\Controllers\PolicyController;
use App\Http\Controllers\PresetController;
use App\Http\Controllers\ReleaseController;
use App\Http\Controllers\RequestController;
use App\Http\Controllers\RingfenceController;
use App\Http\Controllers\SoftwareController;
use App\Http\Controllers\StorageController;
use App\Http\Controllers\WebController;
use Illuminate\Support\Facades\Route;

Route::redirect('/', '/dashboard')->name('home');

Route::get('install/macos.sh', [InstallScriptController::class, 'macos'])->name('install.macos');
Route::get('install/windows.ps1', [InstallScriptController::class, 'windows'])->name('install.windows');

Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('dashboard', DashboardController::class)->name('dashboard');

    Route::post('alerts/{alert}/acknowledge', [AlertController::class, 'acknowledge'])->name('alerts.acknowledge');
    Route::post('alerts/{alert}/resolve', [AlertController::class, 'resolve'])->name('alerts.resolve');

    Route::get('requests', [RequestController::class, 'index'])->name('requests.index');
    Route::post('requests/{approvalRequest}/approve', [RequestController::class, 'approve'])->name('requests.approve');
    Route::post('requests/{approvalRequest}/reject', [RequestController::class, 'reject'])->name('requests.reject');

    Route::get('computers', [ComputerController::class, 'index'])->name('computers.index');
    Route::get('computers/{computer}', [ComputerController::class, 'show'])->name('computers.show');
    Route::patch('computers/{computer}', [ComputerController::class, 'update'])->name('computers.update');
    Route::delete('computers/{computer}', [ComputerController::class, 'destroy'])->name('computers.destroy');
    Route::post('computers/{computer}/unlock', [ComputerController::class, 'unlock'])->name('computers.unlock');

    Route::get('applications', [ApplicationController::class, 'index'])->name('applications.index');
    Route::put('applications/{slug}', [ApplicationController::class, 'update'])->name('applications.update');
    Route::get('hardening', [HardeningController::class, 'index'])->name('hardening.index');
    Route::get('software', [SoftwareController::class, 'index'])->name('software.index');
    Route::put('software/minimum', [SoftwareController::class, 'minimum'])->name('software.minimum');

    Route::get('storage', [StorageController::class, 'index'])->name('storage.index');
    Route::put('storage/groups/{group}', [StorageController::class, 'update'])->name('storage.groups.update');
    Route::post('storage/devices', [StorageController::class, 'store'])->name('storage.devices.store');
    Route::delete('storage/devices/{device}', [StorageController::class, 'destroy'])->name('storage.devices.destroy');

    Route::get('releases', [ReleaseController::class, 'index'])->name('releases.index');
    Route::patch('releases/{release}', [ReleaseController::class, 'update'])->name('releases.update');

    Route::post('ringfence/network', [RingfenceController::class, 'blockNetwork'])->name('ringfence.network.store');
    Route::delete('ringfence/network/{block}', [RingfenceController::class, 'unblockNetwork'])->name('ringfence.network.destroy');
    Route::get('ringfence', [RingfenceController::class, 'index'])->name('ringfence.index');
    Route::post('ringfence', [RingfenceController::class, 'store'])->name('ringfence.store');
    Route::put('ringfence/{rule}', [RingfenceController::class, 'update'])->name('ringfence.update');
    Route::delete('ringfence/{rule}', [RingfenceController::class, 'destroy'])->name('ringfence.destroy');
    Route::get('web', [WebController::class, 'index'])->name('web.index');
    Route::put('web/categories/{category}', [WebController::class, 'category'])->name('web.categories.update');
    Route::post('web/rules', [WebController::class, 'store'])->name('web.rules.store');
    Route::delete('web/rules/{rule}', [WebController::class, 'destroy'])->name('web.rules.destroy');

    Route::get('groups', [GroupController::class, 'index'])->name('groups.index');
    Route::post('groups', [GroupController::class, 'store'])->name('groups.store');
    Route::patch('groups/{group}', [GroupController::class, 'update'])->name('groups.update');
    Route::delete('groups/{group}', [GroupController::class, 'destroy'])->name('groups.destroy');
    Route::get('groups/{group}/baseline', [BaselineController::class, 'show'])->name('groups.baseline');
    Route::post('groups/{group}/baseline', [BaselineController::class, 'store'])->name('groups.baseline.store');
    Route::post('groups/{group}/tokens', [EnrollmentTokenController::class, 'store'])->name('groups.tokens.store');
    Route::delete('tokens/{token}', [EnrollmentTokenController::class, 'destroy'])->name('tokens.destroy');

    Route::get('policies', [PolicyController::class, 'index'])->name('policies.index');
    Route::post('policies', [PolicyController::class, 'store'])->name('policies.store');
    Route::put('policies/wdac/{group}', [PolicyController::class, 'wdac'])->name('policies.wdac');
    Route::put('presets/{preset}', [PresetController::class, 'update'])->name('presets.update');
    Route::delete('policies/{policy}', [PolicyController::class, 'destroy'])->name('policies.destroy');

    Route::get('audit', [AuditController::class, 'index'])->name('audit.index');
    Route::get('audit/export', [AuditController::class, 'export'])->name('audit.export');
});

require __DIR__.'/settings.php';
