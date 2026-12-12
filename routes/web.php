<?php

use App\Http\Controllers\Api\AgentController;
use App\Http\Controllers\Api\AgentRunController;
use App\Http\Controllers\Api\ApprovalController;
use App\Http\Controllers\Api\MemoryController;
use App\Http\Controllers\Api\MetaController;
use App\Http\Controllers\Api\ProjectController;
use App\Http\Controllers\Api\WorkRequestController;
use Illuminate\Support\Facades\Route;

Route::prefix('api')->group(function () {
    Route::get('agents', [MetaController::class, 'agents']);
    Route::patch('agents/{agent}', [AgentController::class, 'update']);
    Route::get('engines', [MetaController::class, 'engines']);
    Route::get('workflows', [MetaController::class, 'workflows']);
    Route::get('settings', [MetaController::class, 'settings']);
    Route::post('health', [MetaController::class, 'runHealth']);

    Route::get('projects', [ProjectController::class, 'index']);
    Route::post('projects/scan', [ProjectController::class, 'scan']);
    Route::post('projects', [ProjectController::class, 'store']);
    Route::get('projects/{project}/dashboard', [ProjectController::class, 'dashboard']);
    Route::post('projects/{project}/requests', [WorkRequestController::class, 'store']);
    Route::post('projects/{project}/preview', [WorkRequestController::class, 'preview']);
    Route::get('projects/{project}/memory', [MemoryController::class, 'index']);
    Route::get('projects/{project}/memory/file', [MemoryController::class, 'show']);
    Route::put('projects/{project}/memory/file', [MemoryController::class, 'update']);

    Route::get('requests', [WorkRequestController::class, 'index']);
    Route::get('requests/{workRequest}', [WorkRequestController::class, 'show']);
    Route::post('requests/{workRequest}/{action}', [WorkRequestController::class, 'control'])
        ->whereIn('action', ['pause', 'resume', 'stop', 'message', 'switch']);

    Route::get('runs/{agentRun}', [AgentRunController::class, 'show']);

    Route::post('approvals/{approval}/decision', [ApprovalController::class, 'decide']);
    Route::post('learnings/{learning}/decision', [MemoryController::class, 'decideLearning']);
});

Route::view('/{any?}', 'app')->where('any', '^(?!api|horizon|up).*$');
