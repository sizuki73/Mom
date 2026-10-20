<?php

use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\MeetingController;
use App\Http\Controllers\Api\V1\SettingsController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function () {
    Route::post('auth/login', [AuthController::class, 'login'])->middleware('throttle:6,1');

    Route::middleware('auth:sanctum')->group(function () {
        Route::post('auth/logout', [AuthController::class, 'logout']);
        Route::get('auth/me', [AuthController::class, 'me']);

        Route::get('settings', [SettingsController::class, 'show']);
        Route::put('settings', [SettingsController::class, 'update']);
        Route::get('settings/models', [SettingsController::class, 'models']);
        Route::get('settings/models/stt', [SettingsController::class, 'modelsStt']);
        Route::post('settings/test', [SettingsController::class, 'test']);

        Route::get('meetings', [MeetingController::class, 'index']);
        Route::post('meetings', [MeetingController::class, 'store']);
        Route::get('meetings/{meeting}/status', [MeetingController::class, 'status']);
        Route::get('meetings/{meeting}/pdf', [MeetingController::class, 'pdf']);
        Route::get('meetings/{meeting}/markdown', [MeetingController::class, 'markdown']);
        Route::get('meetings/{meeting}/audio', [MeetingController::class, 'audio']);
        Route::get('meetings/{meeting}/segments', [MeetingController::class, 'segments']);
        Route::post('meetings/{meeting}/generate', [MeetingController::class, 'generate']);
        Route::post('meetings/{meeting}/transcribe', [MeetingController::class, 'transcribe']);
        Route::post('meetings/{meeting}/retry-transcription', [MeetingController::class, 'retryTranscription']);
        Route::post('meetings/{meeting}/quick-summary', [MeetingController::class, 'quickSummary']);
        Route::get('meetings/{meeting}', [MeetingController::class, 'show']);
        Route::put('meetings/{meeting}', [MeetingController::class, 'update']);
        Route::delete('meetings/{meeting}', [MeetingController::class, 'destroy']);
    });
});
