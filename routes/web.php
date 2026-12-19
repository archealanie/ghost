<?php

use App\Http\Controllers\Api\AgentController;
use App\Http\Controllers\Api\AgentRunController;
use App\Http\Controllers\Api\ApprovalController;
use App\Http\Controllers\Api\AttachmentController;
use App\Http\Controllers\Api\ChatController;
use App\Http\Controllers\Api\DocTemplateController;
use App\Http\Controllers\Api\EngineController;
use App\Http\Controllers\Api\MemoryController;
use App\Http\Controllers\Api\MetaController;
use App\Http\Controllers\Api\PhasePresetController;
use App\Http\Controllers\Api\ProjectController;
use App\Http\Controllers\Api\ReviewFindingController;
use App\Http\Controllers\Api\SkillController;
use App\Http\Controllers\Api\WorkRequestController;
use Illuminate\Support\Facades\Route;

Route::prefix('api')->group(function () {
    Route::get('agents', [MetaController::class, 'agents']);
    Route::patch('agents/{agent}', [AgentController::class, 'update']);
    Route::post('agents/{agent}/defaults', [AgentController::class, 'restoreDefaults']);
    Route::get('templates', [DocTemplateController::class, 'index']);
    Route::post('templates', [DocTemplateController::class, 'store']);
    Route::post('templates/import', [DocTemplateController::class, 'import']);
    Route::post('templates/images', [DocTemplateController::class, 'storeImage']);
    Route::get('templates/images/{name}', [DocTemplateController::class, 'image']);
    Route::put('templates/{template}', [DocTemplateController::class, 'update']);
    Route::delete('templates/{template}', [DocTemplateController::class, 'destroy']);
    Route::get('engines', [MetaController::class, 'engines']);
    Route::get('engines/auth', [EngineController::class, 'auth']);
    Route::post('engines/auth/refresh', [EngineController::class, 'refresh']);
    Route::post('engines/{engine}/login', [EngineController::class, 'login']);
    Route::post('engines/{engine}/login/code', [EngineController::class, 'code']);
    Route::delete('engines/{engine}/login', [EngineController::class, 'cancel']);
    Route::post('engines/{engine}/logout', [EngineController::class, 'logout']);
    Route::get('workflows', [MetaController::class, 'workflows']);
    Route::get('phase-presets', [PhasePresetController::class, 'index']);
    Route::post('phase-presets', [PhasePresetController::class, 'store']);
    Route::patch('phase-presets/{phasePreset}', [PhasePresetController::class, 'update']);
    Route::delete('phase-presets/{phasePreset}', [PhasePresetController::class, 'destroy']);
    Route::get('settings', [MetaController::class, 'settings']);
    Route::patch('settings', [MetaController::class, 'updateSettings']);
    Route::post('health', [MetaController::class, 'runHealth']);

    Route::get('projects', [ProjectController::class, 'index']);
    Route::get('projects/browse', [ProjectController::class, 'browse']);
    Route::post('projects/folders', [ProjectController::class, 'makeFolder']);
    Route::post('projects/scan', [ProjectController::class, 'scan']);
    Route::post('projects', [ProjectController::class, 'store']);
    Route::patch('projects/{project}', [ProjectController::class, 'update']);
    Route::delete('projects/{project}', [ProjectController::class, 'destroy']);
    Route::get('projects/{project}/git', [ProjectController::class, 'git']);
    Route::get('projects/{project}/environment', [ProjectController::class, 'environment']);
    Route::put('projects/{project}/environment', [ProjectController::class, 'saveEnvironment']);
    Route::delete('projects/{project}/environment', [ProjectController::class, 'forgetEnvironment']);
    Route::post('projects/{project}/environment/check', [ProjectController::class, 'checkEnvironment']);
    Route::get('projects/{project}/app-freshness', [ProjectController::class, 'appFreshness']);
    Route::post('projects/{project}/attachments', [AttachmentController::class, 'store']);
    Route::get('projects/{project}/attachments/{name}', [AttachmentController::class, 'show']);
    Route::get('projects/{project}/dashboard', [ProjectController::class, 'dashboard']);
    Route::get('projects/{project}/stats', [ProjectController::class, 'stats']);
    Route::post('projects/{project}/requests', [WorkRequestController::class, 'store']);
    Route::post('projects/{project}/chat', [ChatController::class, 'store']);
    Route::post('projects/{project}/preview', [WorkRequestController::class, 'preview']);
    Route::get('projects/{project}/memory', [MemoryController::class, 'index']);
    Route::get('projects/{project}/memory/file', [MemoryController::class, 'show']);
    Route::put('projects/{project}/memory/file', [MemoryController::class, 'update']);
    Route::get('projects/{project}/skills', [SkillController::class, 'index']);
    Route::post('projects/{project}/skills', [SkillController::class, 'store']);
    Route::put('projects/{project}/skills/{skill}', [SkillController::class, 'update']);
    Route::post('projects/{project}/skills/{skill}/assign', [SkillController::class, 'assign']);
    Route::delete('projects/{project}/skills/{skill}', [SkillController::class, 'destroy']);
    Route::post('projects/{project}/skills/{skill}/share', [SkillController::class, 'share']);
    Route::post('projects/{project}/skills/{skill}/export', [SkillController::class, 'export']);
    Route::post('projects/{project}/skills-library/{skill}', [SkillController::class, 'import']);
    Route::get('projects/{project}/cli-skills', [SkillController::class, 'cli']);
    Route::get('skill-library', [SkillController::class, 'library']);
    Route::delete('skill-library/{skill}', [SkillController::class, 'forget']);

    Route::get('requests', [WorkRequestController::class, 'index']);
    Route::get('requests/{workRequest}', [WorkRequestController::class, 'show']);
    Route::get('requests/{workRequest}/git', [WorkRequestController::class, 'git']);
    Route::post('requests/{workRequest}/{action}', [WorkRequestController::class, 'control'])
        ->whereIn('action', ['pause', 'resume', 'stop', 'message', 'switch', 'start', 'continue']);

    Route::get('runs/{agentRun}', [AgentRunController::class, 'show']);
    Route::get('review-findings', [ReviewFindingController::class, 'index']);

    Route::post('approvals/{approval}/decision', [ApprovalController::class, 'decide']);
    Route::post('learnings/{learning}/decision', [MemoryController::class, 'decideLearning']);
});

Route::view('/{any?}', 'app')->where('any', '^(?!api|horizon|up).*$');
