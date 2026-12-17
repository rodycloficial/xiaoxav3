<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\HomeController;
use App\Http\Controllers\ProductoController;
use App\Http\Controllers\CarritoController;
use App\Http\Controllers\CheckoutController;
use App\Http\Controllers\PagoController;
use App\Http\Controllers\PerfilController;

Route::get('/', [HomeController::class, 'index'])->name('home');

Route::get('/productos', [ProductoController::class, 'index'])->name('productos.index');
Route::get('/productos/{id}', [ProductoController::class, 'show'])->name('productos.show');

Route::post('/pago/webhook', [PagoController::class, 'webhook'])->name('pago.webhook');

Route::middleware(['auth', 'verified'])->group(function () {
    Route::prefix('carrito')->name('carrito.')->group(function () {
        Route::get('/', [CarritoController::class, 'index'])->name('index');
        Route::post('/agregar', [CarritoController::class, 'agregar'])->name('agregar');
        Route::put('/actualizar/{id}', [CarritoController::class, 'actualizar'])->name('actualizar');
        Route::delete('/eliminar/{id}', [CarritoController::class, 'eliminar'])->name('eliminar');
    });

    Route::prefix('finalizar-compra')->name('checkout.')->group(function () {
        Route::get('/', [CheckoutController::class, 'index'])->name('index');
        Route::post('/verificar', [CheckoutController::class, 'verificarDisponibilidad'])->name('verificar');
        Route::post('/confirmar', [CheckoutController::class, 'confirmar'])->name('confirmar');
    });

    Route::post(
        '/checkout/sincronizar-reserva',
        [PagoController::class, 'sincronizarReserva']
    )->name('checkout.sincronizar-reserva');

    Route::prefix('pago')->name('pago.')->group(function () {
        Route::get('/exito', [PagoController::class, 'exito'])->name('exito');
        Route::get('/fallo', [PagoController::class, 'fallo'])->name('fallo');
        Route::get('/pendiente', [PagoController::class, 'pendiente'])->name('pendiente');
    });

    Route::prefix('perfil')->name('perfil.')->group(function () {
        Route::get('/', [PerfilController::class, 'index'])->name('index');
    });
});
