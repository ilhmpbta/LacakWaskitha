<?php

use App\Http\Controllers\Soc\DashboardController;
use App\Http\Controllers\Soc\IncidentController;
use App\Http\Controllers\Soc\LogController;
use App\Http\Controllers\Soc\RuleController;
use Illuminate\Support\Facades\Route;

Route::inertia('/', 'Welcome')->name('home');

Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('dashboard', DashboardController::class)->name('dashboard');
    Route::get('incidents', [IncidentController::class, 'index'])->name('incidents.index');
    Route::get('incidents/{incident}', [IncidentController::class, 'show'])->name('incidents.show');
    // Polling target for when the WebSocket is down: same data the page renders,
    // without Inertia's page payload around it.
    Route::get('incidents/{incident}/agent-run', [IncidentController::class, 'agentRun'])->name('incidents.agent-run');
    Route::get('logs', LogController::class)->name('logs.index');
    Route::get('rules', [RuleController::class, 'index'])->name('rules.index');
    Route::patch('rules/{rule}', [RuleController::class, 'toggle'])->name('rules.toggle');
});

require __DIR__.'/settings.php';
