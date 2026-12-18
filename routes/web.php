<?php

use App\Http\Controllers\ExcelTemplateController;
use App\Http\Controllers\ImportController;
use App\Http\Controllers\SessionController;
use App\Http\Controllers\TourController;
use App\Http\Controllers\UploadController;
use App\Http\Middleware\ActiveUser;
use Illuminate\Support\Facades\Route;

Route::view('/login', 'login')->middleware('guest')->name('login');
Route::post('/login', [SessionController::class, 'login'])->middleware(['guest', 'throttle:10,1,login']);
Route::get('/as/{user}', [SessionController::class, 'impersonate'])->middleware(['signed', 'throttle:30,1,links'])->name('impersonate');
Route::post('/logout', [SessionController::class, 'logout'])->middleware('auth')->name('logout');
Route::middleware(['auth', ActiveUser::class])->group(function (): void {
    Route::get('/', [TourController::class, 'index'])->name('home');
    Route::get('/tours/{tour}', [TourController::class, 'index'])->name('tours.show');
    Route::post('/tours/{tour}/sync', [UploadController::class, 'sync'])->middleware('throttle:15,1,sync');
    Route::post('/tours/{tour}/videos', [UploadController::class, 'begin'])->middleware('throttle:60,1,begin')->name('videos.begin');
    Route::post('/videos/{video}/parts/{part}', [UploadController::class, 'sign'])->whereNumber('part')->middleware('throttle:900,1,part');
    Route::post('/videos/{video}/complete', [UploadController::class, 'complete']);
    Route::patch('/videos/{video}', [UploadController::class, 'rename']);
    Route::delete('/videos/{video}', [UploadController::class, 'destroy']);
    Route::get('/excel/{type}', ExcelTemplateController::class)->whereIn('type', ['schedule', 'sites', 'distribution', 'tours'])->name('excel');
    Route::get('/import', [ImportController::class, 'show'])->name('import');
    Route::post('/import', [ImportController::class, 'store'])->middleware('throttle:10,1,import');
});
