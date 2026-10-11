<?php

use Illuminate\Support\Facades\Route;

// O backend é uma API; a interface é servida pelo frontend React.
Route::get('/', fn () => response()->json(['service' => 'n1rota-api']));
