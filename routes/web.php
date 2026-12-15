<?php

use App\Http\Controllers\DisplayFontController;
use App\Http\Controllers\DisplayImageController;
use Illuminate\Support\Facades\Route;

Route::redirect('/', '/admin');

// Nom de route attendu par le middleware auth (Passport OAuth).
Route::get('/login', fn () => redirect('/admin/login'))->name('login');

// Images envoyées aux écrans : le Pi les télécharge sans compte ni session.
Route::get('/display-images/{name}', DisplayImageController::class)
    ->where('name', '[A-Za-z0-9]{40}\.(png|gif|webp)')
    ->withoutMiddleware('web')
    ->name('display-images.show');

// Polices de la bibliothèque, téléchargées par le Pi
Route::get('/display-fonts/{file}', DisplayFontController::class)
    ->where('file', '[a-f0-9]{64}\.(ttf|otf)')
    ->withoutMiddleware('web')
    ->name('display-fonts.show');
