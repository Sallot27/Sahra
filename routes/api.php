<?php

use App\Http\Controllers\AvatarController;
use App\Http\Controllers\DrawingController;
use App\Http\Controllers\ErrorReportController;
use App\Http\Controllers\GameController;
use App\Http\Controllers\RoomController;
use Illuminate\Support\Facades\Route;

Route::get('/health', \App\Http\Controllers\HealthController::class)->middleware('throttle:health');
Route::get('/status', [GameController::class, 'status'])->middleware('throttle:status');
Route::get('/content', [GameController::class, 'content'])->middleware('throttle:content');
Route::post('/errors', [ErrorReportController::class, 'store'])->middleware('throttle:errors');

Route::post('/rooms', [RoomController::class, 'store'])->middleware('throttle:room-create');
Route::get('/rooms/{code}', [RoomController::class, 'show'])->middleware('throttle:room-read');
Route::delete('/rooms/{code}', [RoomController::class, 'destroy'])->middleware('throttle:room-host');
Route::post('/rooms/auth', [RoomController::class, 'auth'])->middleware('throttle:room-auth');
Route::post('/rooms/{code}/kick', [RoomController::class, 'kick'])->middleware('throttle:room-host');
Route::post('/rooms/{code}/alive', [RoomController::class, 'alive'])->middleware('throttle:room-host');

Route::post('/rooms/{code}/drawings', [DrawingController::class, 'store'])->middleware('throttle:drawing-up');
Route::get('/drawings/{id}', [DrawingController::class, 'show'])->middleware('throttle:drawing-get');

Route::post('/rooms/{code}/avatars', [AvatarController::class, 'store'])->middleware('throttle:avatar-up');
Route::delete('/rooms/{code}/avatars/{id}', [AvatarController::class, 'destroy'])->middleware('throttle:avatar-up');
Route::get('/avatars/{id}', [AvatarController::class, 'show'])->middleware('throttle:avatar-get');
