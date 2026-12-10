<?php

use App\Http\Controllers\AvatarController;
use App\Http\Controllers\DrawingController;
use App\Http\Controllers\ErrorReportController;
use App\Http\Controllers\GameController;
use App\Http\Controllers\RoomController;
use Illuminate\Support\Facades\Route;

Route::get('/health', \App\Http\Controllers\HealthController::class)->middleware('limit:health');
Route::get('/status', [GameController::class, 'status'])->middleware('limit:status');
Route::get('/content', [GameController::class, 'content'])->middleware('limit:content');
Route::post('/errors', [ErrorReportController::class, 'store'])->middleware('limit:errors');

Route::post('/rooms', [RoomController::class, 'store'])->middleware('limit:room-create');
Route::get('/rooms/{code}', [RoomController::class, 'show'])->middleware('limit:room-read');
Route::delete('/rooms/{code}', [RoomController::class, 'destroy'])->middleware('limit:room-host');
Route::post('/rooms/auth', [RoomController::class, 'auth'])->middleware('limit:room-auth');
Route::post('/rooms/{code}/kick', [RoomController::class, 'kick'])->middleware('limit:room-host');
Route::post('/rooms/{code}/alive', [RoomController::class, 'alive'])->middleware('limit:room-host');

Route::post('/rooms/{code}/drawings', [DrawingController::class, 'store'])->middleware('limit:drawing-up');
Route::get('/drawings/{id}', [DrawingController::class, 'show'])->middleware('limit:drawing-get');

Route::post('/rooms/{code}/avatars', [AvatarController::class, 'store'])->middleware('limit:avatar-up');
Route::delete('/rooms/{code}/avatars/{id}', [AvatarController::class, 'destroy'])->middleware('limit:avatar-up');
Route::get('/avatars/{id}', [AvatarController::class, 'show'])->middleware('limit:avatar-get');
