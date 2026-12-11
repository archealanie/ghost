<?php

use App\Http\Controllers\Api\ApprovalController;
use App\Http\Controllers\Api\MetaController;
use App\Http\Controllers\Api\ProjectController;
use App\Http\Controllers\Api\WorkRequestController;
use Illuminate\Support\Facades\Route;

Route::prefix('api')->group(function () {
    Route::get('agents', [MetaController::class, 'agents']);
    Route::get('engines', [MetaController::class, 'engines']);
    Route::get('projects', [ProjectController::class, 'index']);
    Route::post('projects/scan', [ProjectController::class, 'scan']);
    Route::post('projects', [ProjectController::class, 'store']);
    Route::get('projects/{project}/dashboard', [ProjectController::class, 'dashboard']);
    Route::post('projects/{project}/requests', [WorkRequestController::class, 'store']);
    Route::get('requests/{workRequest}', [WorkRequestController::class, 'show']);
    Route::post('approvals/{approval}/decision', [ApprovalController::class, 'decide']);
});

Route::view('/{any?}', 'app')->where('any', '^(?!api|horizon|up).*$');
