<?php

use App\Http\Controllers\Admin\UserController;
use App\Http\Controllers\Auth\LoginController;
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

Route::middleware('auth')->prefix('mom')->name('mom.')->group(function () {
    Route::get('/', [MomController::class, 'index'])->name('index');
    Route::get('/history', [MomController::class, 'history'])->name('history');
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

Route::middleware('admin')->prefix('admin')->name('admin.')->group(function () {
    Route::get('/users', [UserController::class, 'index'])->name('users.index');
    Route::post('/users', [UserController::class, 'store'])->name('users.store');
    Route::patch('/users/{user}', [UserController::class, 'update'])->name('users.update');
    Route::delete('/users/{user}', [UserController::class, 'destroy'])->name('users.destroy');
});
