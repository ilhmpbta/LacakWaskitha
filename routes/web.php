<?php

use App\Http\Controllers\Soc\AssistantController;
use App\Http\Controllers\Soc\DashboardController;
use App\Http\Controllers\Soc\IncidentController;
use App\Http\Controllers\Soc\LogController;
use App\Http\Controllers\Soc\RuleController;
use Illuminate\Support\Facades\Route;

Route::inertia('/', 'Welcome')->name('home');

Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('dashboard', DashboardController::class)->name('dashboard');
    Route::get('incidents', [IncidentController::class, 'index'])->name('incidents.index');
    Route::get('incidents/feed', [IncidentController::class, 'feed'])->name('incidents.feed');
    Route::get('incidents/{incident}', [IncidentController::class, 'show'])->name('incidents.show');
    // Polling target for when the WebSocket is down: same data the page renders,
    // without Inertia's page payload around it.
    Route::get('incidents/{incident}/agent-run', [IncidentController::class, 'agentRun'])->name('incidents.agent-run');
    Route::get('logs/feed', [LogController::class, 'feed'])->name('logs.feed');
    Route::get('logs', LogController::class)->name('logs.index');
    Route::get('rules', [RuleController::class, 'index'])->name('rules.index');
    Route::patch('rules/{rule}', [RuleController::class, 'toggle'])->name('rules.toggle');
    Route::get('assistant', [AssistantController::class, 'index'])->name('assistant.index');
    Route::post('assistant/conversations', [AssistantController::class, 'store'])->name('assistant.conversations.store');
    Route::get('assistant/conversations/{conversation}', [AssistantController::class, 'show'])->name('assistant.conversations.show');
    Route::post('assistant/conversations/{conversation}/messages', [AssistantController::class, 'storeMessage'])
        ->middleware('throttle:assistant-chat')
        ->name('assistant.conversations.messages.store');
    Route::delete('assistant/conversations/{conversation}', [AssistantController::class, 'destroy'])->name('assistant.conversations.destroy');
});

require __DIR__.'/settings.php';
