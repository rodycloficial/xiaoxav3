<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\CarritoResource;
use App\Models\Cupon;
use App\Models\Carrito;
use App\Models\DetalleCarrito;
use App\Models\ProductoVariante;
use App\Services\ReservaStockService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class CarritoController extends Controller
{
    private function relations(): array
    {
        return [
            'detalles.variante.imagenes',
            'detalles.variante.producto.variantes.imagenes',
            'detalles.variante.producto.categoria',
        ];
    }

    private function obtenerDisponibilidad(array $idsVariantes): array
    {
        if (empty($idsVariantes)) {
            return [];
        }

        return app(ReservaStockService::class)
            ->obtenerStockDisponibleVariantes($idsVariantes);
    }

    private function aplicarDisponibilidad(?Carrito $carrito): ?Carrito
    {
        if (!$carrito) {
            return null;
        }

        $ids = [];

        foreach ($carrito->detalles as $detalle) {
            if ($detalle->variante) {
                $ids[] = $detalle->variante->id_variante;

                foreach ($detalle->variante->producto?->variantes ?? [] as $variante) {
                    $ids[] = $variante->id_variante;
                }
            }
        }

        $disponibilidad = $this->obtenerDisponibilidad(
            array_values(array_unique($ids))
        );

        foreach ($carrito->detalles as $detalle) {
            $variante = $detalle->variante;

            if (!$variante) {
                continue;
            }

            $stockDisponible = (int) (
                $disponibilidad[$variante->id_variante] ?? 0
            );

            $variante->setAttribute('stock_real', (int) $variante->stock);
            $variante->setAttribute('stock_disponible', $stockDisponible);

            $producto = $variante->producto;

            if ($producto) {
                $stockProducto = 0;

                foreach ($producto->variantes as $varianteProducto) {
                    $stock = (int) (
                        $disponibilidad[$varianteProducto->id_variante] ?? 0
                    );

                    $varianteProducto->setAttribute(
                        'stock_real',
                        (int) $varianteProducto->stock
                    );

                    $varianteProducto->setAttribute(
                        'stock_disponible',
                        $stock
                    );

                    $stockProducto += $stock;
                }

                $producto->setAttribute(
                    'stock_disponible',
                    $stockProducto
                );
            }

            $productoActivo = $producto && $producto->estado_producto;
            $cantidadActual = (int) $detalle->cantidad;

            if ($productoActivo && $stockDisponible > 0) {
                if ($cantidadActual > $stockDisponible) {
                    $detalle->cantidad = $stockDisponible;
                    $detalle->save();
                }

                $detalle->setAttribute('disponible', true);
            } else {
                $detalle->setAttribute('disponible', false);
            }
        }

        return $carrito;
    }

    private function cargarCarrito(?Carrito $carrito): ?Carrito
    {
        if (!$carrito) {
            return null;
        }

        $carrito->load($this->relations());

        return $this->aplicarDisponibilidad($carrito);
    }

    private function detalleDisponible(DetalleCarrito $detalle): bool
    {
        $variante = $detalle->variante;
        $producto = $variante?->producto;

        if (!$variante || !$producto || !$producto->estado_producto) {
            return false;
        }

        $disponibilidad = $this->obtenerDisponibilidad([
            $variante->id_variante,
        ]);

        return (int) ($disponibilidad[$variante->id_variante] ?? 0)
            >= (int) $detalle->cantidad;
    }

    public function obtener(Request $request)
    {
        $carrito = Carrito::where('id_usuario', $request->id_usuario)
            ->with($this->relations())
            ->first();

        $this->aplicarDisponibilidad($carrito);

        return response()->json([
            'success' => true,
            'data' => $carrito ? new CarritoResource($carrito) : null,
        ]);
    }

    public function crear(Request $request)
    {
        $carrito = Carrito::firstOrCreate([
            'id_usuario' => $request->id_usuario,
        ]);

        $this->cargarCarrito($carrito);

        return response()->json([
            'success' => true,
            'data' => new CarritoResource($carrito),
        ]);
    }

    public function agregar(Request $request)
    {
        $request->validate([
            'id_usuario' => 'required|integer|exists:usuario,id_usuario',
            'id_variante' => 'required|integer',
            'cantidad' => 'required|integer|min:1',
        ]);

        try {
            $varianteInicial = ProductoVariante::with('producto')
                ->find($request->id_variante);

            if (!$varianteInicial || !$varianteInicial->producto) {
                return response()->json([
                    'success' => false,
                    'message' => 'La variante seleccionada ya no está disponible.',
                ], 404);
            }

            if (!$varianteInicial->producto->estado_producto) {
                return response()->json([
                    'success' => false,
                    'message' => 'Este producto ya no está disponible.',
                ], 409);
            }

            $disponibilidad = $this->obtenerDisponibilidad([
                $varianteInicial->id_variante,
            ]);

            $stockDisponible = (int) (
                $disponibilidad[$varianteInicial->id_variante] ?? 0
            );

            if ($stockDisponible <= 0) {
                return response()->json([
                    'success' => false,
                    'message' => 'Esta variante ya no tiene unidades disponibles.',
                ], 409);
            }

            $resultado = DB::transaction(function () use (
                $request,
                $stockDisponible
            ) {
                $variante = ProductoVariante::with('producto')
                    ->lockForUpdate()
                    ->find($request->id_variante);

                if (!$variante) {
                    return [
                        'success' => false,
                        'message' => 'La variante seleccionada ya no está disponible.',
                        'status' => 404,
                    ];
                }

                $producto = $variante->producto;

                if (!$producto || !$producto->estado_producto) {
                    return [
                        'success' => false,
                        'message' => 'Este producto ya no está disponible.',
                        'status' => 409,
                    ];
                }

                $carrito = Carrito::firstOrCreate([
                    'id_usuario' => $request->id_usuario,
                ]);

                $detalle = DetalleCarrito::where(
                    'id_carrito',
                    $carrito->id_carrito
                )
                    ->where('id_variante', $variante->id_variante)
                    ->lockForUpdate()
                    ->first();

                $cantidadActual = $detalle
                    ? (int) $detalle->cantidad
                    : 0;

                $cantidadSolicitada = (int) $request->cantidad;
                $cantidadTotal = $cantidadActual + $cantidadSolicitada;

                if ($cantidadTotal > $stockDisponible) {
                    return [
                        'success' => false,
                        'message' => 'No hay suficientes unidades disponibles. Disponibilidad actual: '
                            . $stockDisponible . '.',
                        'status' => 409,
                    ];
                }

                if ($detalle) {
                    $detalle->update([
                        'cantidad' => $cantidadTotal,
                    ]);
                } else {
                    DetalleCarrito::create([
                        'id_carrito' => $carrito->id_carrito,
                        'id_variante' => $variante->id_variante,
                        'cantidad' => $cantidadSolicitada,
                    ]);
                }

                $carrito->load($this->relations());
                $this->aplicarDisponibilidad($carrito);

                return [
                    'success' => true,
                    'data' => new CarritoResource($carrito),
                ];
            });

            if (!$resultado['success']) {
                return response()->json([
                    'success' => false,
                    'message' => $resultado['message'],
                ], $resultado['status']);
            }

            return response()->json([
                'success' => true,
                'data' => $resultado['data'],
            ]);
        } catch (\Throwable $e) {
            report($e);

            return response()->json([
                'success' => false,
                'message' => 'No se pudo agregar el producto al carrito.',
            ], 500);
        }
    }

    public function actualizar(Request $request)
    {
        $request->validate([
            'id_detalle_carrito' => 'required|integer',
            'cantidad' => 'required|integer|min:1',
        ]);

        $detalle = DetalleCarrito::with('variante.producto')
            ->find($request->id_detalle_carrito);

        if (!$detalle) {
            return response()->json([
                'success' => false,
                'message' => 'Detalle no encontrado.',
            ], 404);
        }

        $nuevaCantidad = (int) $request->cantidad;
        $cantidadActual = (int) $detalle->cantidad;

        if ($nuevaCantidad > $cantidadActual) {
            $variante = $detalle->variante;
            $producto = $variante?->producto;

            if (!$variante || !$producto || !$producto->estado_producto) {
                return response()->json([
                    'success' => false,
                    'message' => 'Este producto ya no está disponible.',
                ], 409);
            }

            $disponibilidad = $this->obtenerDisponibilidad([
                $variante->id_variante,
            ]);

            $stockDisponible = (int) (
                $disponibilidad[$variante->id_variante] ?? 0
            );

            if ($nuevaCantidad > $stockDisponible) {
                return response()->json([
                    'success' => false,
                    'message' => 'No hay suficientes unidades disponibles. Disponibilidad actual: '
                        . $stockDisponible . '.',
                ], 409);
            }
        }

        $detalle->update([
            'cantidad' => $nuevaCantidad,
        ]);

        $carrito = Carrito::find($detalle->id_carrito);
        $this->cargarCarrito($carrito);

        return response()->json([
            'success' => true,
            'data' => $carrito ? new CarritoResource($carrito) : null,
        ]);
    }

    public function eliminar(Request $request)
    {
        $detalle = DetalleCarrito::find($request->id_detalle_carrito);

        if (!$detalle) {
            return response()->json([
                'success' => false,
                'message' => 'Detalle no encontrado',
            ], 404);
        }

        $idCarrito = $detalle->id_carrito;
        $detalle->delete();

        $carrito = Carrito::find($idCarrito);
        $this->cargarCarrito($carrito);

        return response()->json([
            'success' => true,
            'data' => $carrito ? new CarritoResource($carrito) : null,
        ]);
    }

    public function limpiar(Request $request)
    {
        $carrito = Carrito::where('id_usuario', $request->id_usuario)
            ->first();

        if ($carrito) {
            $carrito->detalles()->delete();
            $this->cargarCarrito($carrito);
        }

        return response()->json([
            'success' => true,
            'data' => $carrito ? new CarritoResource($carrito) : null,
            'message' => 'Carrito limpiado',
        ]);
    }

    public function total($idCarrito)
    {
        $carrito = Carrito::with($this->relations())->find($idCarrito);

        if (!$carrito) {
            return response()->json([
                'success' => false,
                'message' => 'Carrito no encontrado',
            ], 404);
        }

        $this->aplicarDisponibilidad($carrito);

        $total = 0;

        foreach ($carrito->detalles as $detalle) {
            if (!$detalle->disponible) {
                continue;
            }

            $producto = $detalle->variante?->producto;

            if (!$producto) {
                continue;
            }

            $precio = $producto->precio_oferta ?? $producto->precio;
            $total += $precio * $detalle->cantidad;
        }

        return response()->json([
            'success' => true,
            'total' => $total,
        ]);
    }

    public function verificarStock($idVariante, Request $request)
    {
        $cantidad = max(1, (int) $request->input('cantidad', 1));

        $variante = ProductoVariante::with('producto')->find($idVariante);

        if (!$variante || !$variante->producto) {
            return response()->json([
                'success' => true,
                'disponible' => false,
                'stock' => 0,
                'message' => 'El producto ya no está disponible.',
            ]);
        }

        $disponibilidad = $this->obtenerDisponibilidad([
            $variante->id_variante,
        ]);

        $stockDisponible = (int) (
            $disponibilidad[$variante->id_variante] ?? 0
        );

        $disponible = (bool) $variante->producto->estado_producto
            && $stockDisponible >= $cantidad;

        return response()->json([
            'success' => true,
            'disponible' => $disponible,
            'stock' => $stockDisponible,
            'message' => $disponible
                ? null
                : 'El producto ya no está disponible.',
        ]);
    }

    public function cuponesDisponibles()
    {
        $idUsuario = Auth::id();

        $query = Cupon::where('estado_cupon', 1)
            ->where('fecha_vencimiento', '>=', now()->toDateString());

        if ($idUsuario) {
            $query->withExists([
                'usos as usado' => function ($q) use ($idUsuario) {
                    $q->where('id_usuario', $idUsuario);
                },
            ]);
        }

        $cupones = $query
            ->orderBy('fecha_vencimiento', 'asc')
            ->get()
            ->map(function ($cupon) use ($idUsuario) {
                $usado = $idUsuario
                    ? (bool) $cupon->usado
                    : false;

                return [
                    'id_cupon' => $cupon->id_cupon,
                    'codigo' => $cupon->codigo_cupon,
                    'monto' => (float) $cupon->monto_cupon,
                    'monto_minimo' => (float) $cupon->monto_compra_minima,
                    'fecha_vencimiento' => $cupon->fecha_vencimiento->format('Y-m-d'),
                    'usado' => $usado,
                    'disponible' => !$usado,
                ];
            });

        return response()->json([
            'success' => true,
            'data' => $cupones,
        ]);
    }

    public function aplicarCupon(Request $request)
    {
        $request->validate([
            'codigo_cupon' => 'required|string|max:50',
        ]);

        $idUsuario = Auth::id();
        $codigo = strtoupper(trim($request->codigo_cupon));

        $cupon = Cupon::where('codigo_cupon', $codigo)->first();

        if (!$cupon) {
            return response()->json([
                'success' => false,
                'message' => 'El cupón no existe.',
            ], 404);
        }

        $carrito = Carrito::with('detalles.variante.producto')
            ->where('id_usuario', $idUsuario)
            ->first();

        if (!$carrito || $carrito->detalles->isEmpty()) {
            return response()->json([
                'success' => false,
                'message' => 'El carrito está vacío.',
            ], 400);
        }

        $this->aplicarDisponibilidad($carrito);

        $subtotal = 0;

        foreach ($carrito->detalles as $detalle) {
            if (!$detalle->disponible) {
                continue;
            }

            $producto = $detalle->variante?->producto;

            if (!$producto) {
                continue;
            }

            $precio = $producto->precio_oferta ?? $producto->precio;
            $subtotal += $precio * $detalle->cantidad;
        }

        if ($subtotal <= 0) {
            return response()->json([
                'success' => false,
                'message' => 'No tienes productos disponibles para aplicar el cupón.',
            ], 400);
        }

        if (!$cupon->esValidoPara($idUsuario, $subtotal)) {
            if (!$cupon->estado_cupon) {
                $mensaje = 'El cupón está inactivo.';
            } elseif ($cupon->fecha_vencimiento < now()) {
                $mensaje = 'El cupón está vencido.';
            } elseif ($subtotal < $cupon->monto_compra_minima) {
                $mensaje = 'El monto mínimo es S/ '
                    . number_format($cupon->monto_compra_minima, 2);
            } elseif ($cupon->yaFueUsadoPor($idUsuario)) {
                $mensaje = 'Ya usaste este cupón.';
            } else {
                $mensaje = 'El cupón no es válido.';
            }

            return response()->json([
                'success' => false,
                'message' => $mensaje,
            ], 400);
        }

        session([
            'cupon_id' => $cupon->id_cupon,
            'cupon_codigo' => $cupon->codigo_cupon,
            'cupon_descuento' => (float) $cupon->monto_cupon,
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Cupón aplicado correctamente.',
            'id_cupon' => $cupon->id_cupon,
            'codigo' => $cupon->codigo_cupon,
            'descuento' => (float) $cupon->monto_cupon,
            'subtotal' => (float) $subtotal,
            'nuevo_total' => (float) max(0, $subtotal - $cupon->monto_cupon),
        ]);
    }

    public function quitarCupon()
    {
        session()->forget([
            'cupon_id',
            'cupon_codigo',
            'cupon_descuento',
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Cupón removido.',
        ]);
    }
}
