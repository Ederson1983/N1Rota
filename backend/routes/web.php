<?php

use App\Http\Controllers\Api\V1\Admin\AdminSsoController;
use Illuminate\Support\Facades\Route;

// O backend é uma API; a interface é servida pelo frontend React.
Route::get('/', fn () => response()->json(['service' => 'n1rota-api']));

// Acesso da equipe pela Nissitech Central (navegação de página com a sessão do painel).
Route::get('api/v1/admin/sso/start', [AdminSsoController::class, 'start'])->middleware('throttle:admin-sso')->name('admin.sso.start');
Route::get('api/v1/admin/sso/callback', [AdminSsoController::class, 'callback'])->middleware('throttle:admin-sso')->name('admin.sso.callback');
