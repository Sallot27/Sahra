<?php

use App\Http\Controllers\AdminController;
use App\Http\Controllers\GameController;
use App\Http\Controllers\PrivateMediaController;
use Illuminate\Support\Facades\Route;

// The game: the same page is the big screen and the phone controller.
Route::get('/', [GameController::class, 'index'])->name('game');

// Privacy policy and terms of use (Arabic).
Route::view('/privacy', 'privacy', [
    'updated' => 'ديسمبر ٢٠٢٦',
    'contact' => config('sahra.contact'),
])->name('privacy');

// Private-edition media (music, show clips, films, meme pictures, host voice): 404 in the commercial edition.
// Real files in public/ are served by the web server before this route is reached.
Route::get('/{dir}/{path}', [PrivateMediaController::class, 'show'])
    ->whereIn('dir', ['audio', 'video', 'img'])
    ->where('path', '[A-Za-z0-9_\-./]+\.(mp3|mp4|jpg|json|webp|gif|png|jpeg|svg)')
    ->name('private-media');

// Content panel at /admin (enabled when ADMIN_PASSWORD is set).
Route::prefix('admin')->name('admin.')->group(function () {
    Route::get('/login', [AdminController::class, 'login'])->name('login');
    Route::post('/login', [AdminController::class, 'authenticate'])->name('authenticate');

    Route::middleware('admin')->group(function () {
        Route::post('/logout', [AdminController::class, 'logout'])->name('logout');
        Route::redirect('/', '/admin/questions');

        Route::get('/questions', [AdminController::class, 'questions'])->name('questions');
        Route::get('/questions/new', [AdminController::class, 'editQuestion'])->name('questions.new');
        Route::post('/questions', [AdminController::class, 'saveQuestion'])->name('questions.store');
        Route::get('/questions/{question}', [AdminController::class, 'editQuestion'])->name('questions.edit');
        Route::put('/questions/{question}', [AdminController::class, 'saveQuestion'])->name('questions.update');

        Route::get('/prompts', [AdminController::class, 'prompts'])->name('prompts');
        Route::post('/prompts', [AdminController::class, 'addPrompts'])->name('prompts.store');

        Route::get('/words', [AdminController::class, 'words'])->name('words');
        Route::post('/words', [AdminController::class, 'addWords'])->name('words.store');

        Route::patch('/{type}/{id}/toggle', [AdminController::class, 'toggle'])
            ->whereIn('type', ['questions', 'prompts', 'words'])->whereNumber('id')->name('toggle');
        Route::delete('/{type}/{id}', [AdminController::class, 'destroy'])
            ->whereIn('type', ['questions', 'prompts', 'words'])->whereNumber('id')->name('destroy');
    });
});
