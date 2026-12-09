<?php

use Illuminate\Support\Facades\Route;

Route::get('/', fn () => redirect('/meta/panel'));
Route::get('/meta/onboarding', fn () => view('meta.embedded-signup'));
Route::get('/meta/panel', fn () => view('meta.app-review'));
