<?php

use App\Http\Controllers\Admin\UserController;
use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\Auth\VerifyEmailController;
use App\Http\Controllers\MomController;
use App\Http\Controllers\SettingsController;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return Auth::check() ? redirect('/mom') : redirect('/login');
})->name('home');

Route::middleware('guest')->group(function () {
    Route::get('/login', [LoginController::class, 'showLoginForm'])->name('login');
    Route::post('/login', [LoginController::class, 'login'])->middleware('throttle:6,1');
});

Route::post('/logout', [LoginController::class, 'logout'])->middleware('auth');

Route::get('/email/verify/{id}/{hash}', VerifyEmailController::class)
    ->middleware('signed')
    ->name('verification.verify');

Route::middleware('auth')->prefix('mom')->name('mom.')->group(function () {
    Route::get('/', [MomController::class, 'index'])->name('index');
    Route::get('/history', [MomController::class, 'history'])->name('history');
    Route::post('/generate', [MomController::class, 'generate'])->name('generate');
    Route::post('/transcribe', [MomController::class, 'transcribe'])->name('transcribe');
    Route::post('/quick-summary', [MomController::class, 'quickSummary'])->name('quick-summary');
    Route::post('/draft', [MomController::class, 'draft'])->name('draft');
    Route::get('/{meeting}/status', [MomController::class, 'status'])->name('status');
    Route::post('/{meeting}/transcribe', [MomController::class, 'transcribe'])->name('meeting.transcribe');
    Route::post('/{meeting}/generate', [MomController::class, 'generateFromExisting'])->name('meeting.generate');
    Route::post('/{meeting}/retry-transcription', [MomController::class, 'retryTranscription'])->name('meeting.retry-transcription');
    Route::post('/audio/chunk', [MomController::class, 'uploadAudioChunk'])->name('audio.chunk');
    Route::post('/audio/upload/complete', [MomController::class, 'completeAudioUpload'])->name('audio.upload-complete');
    Route::get('/{meeting}/pdf', [MomController::class, 'pdf'])->name('pdf');
    Route::get('/{meeting}/markdown', [MomController::class, 'markdown'])->name('markdown');
    Route::get('/{meeting}/docx', [MomController::class, 'downloadDocx'])->name('docx');
    Route::get('/{meeting}/audio', [MomController::class, 'audio'])->name('meeting.audio');
    Route::get('/{meeting}/segments', [MomController::class, 'segments'])->name('meeting.segments');
    Route::get('/{meeting}', [MomController::class, 'show'])->name('show');
    Route::post('/{meeting}/save', [MomController::class, 'save'])->name('save');
    Route::delete('/{meeting}', [MomController::class, 'destroy'])->name('destroy');
});

Route::middleware('auth')->group(function () {
    Route::get('/settings', [SettingsController::class, 'show']);
    Route::post('/settings', [SettingsController::class, 'update']);
    Route::get('/settings/models', [SettingsController::class, 'models']);
    Route::get('/settings/models/stt', [SettingsController::class, 'modelsStt']);
    Route::post('/settings/test', [SettingsController::class, 'test']);
});

Route::middleware(['auth', 'admin'])->prefix('admin')->name('admin.')->group(function () {
    Route::get('/users', [UserController::class, 'index'])->name('users.index');
    Route::post('/users', [UserController::class, 'store'])->name('users.store');
    Route::patch('/users/{user}', [UserController::class, 'update'])->name('users.update');
    Route::delete('/users/{user}', [UserController::class, 'destroy'])->name('users.destroy');
});
