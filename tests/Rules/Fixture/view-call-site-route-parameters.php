<?php

declare(strict_types=1);

namespace ViewCallSiteRouteParameters;

use Illuminate\Support\Facades\Route;

Route::view('/page', 'signed-template', ['title' => 'Hello']);
Route::view('/page/{user}', 'signed-template', ['title' => 'Hello']);
Route::view('/page/{user:id}', 'signed-template', ['title' => 'Hello']);
Route::view('/page/{user?}', 'signed-template', ['title' => 'Hello']);
