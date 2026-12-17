<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Crypt;
use App\Models\Carrito;
use App\Models\DetalleCarrito;
use App\Models\ProductoVariante;
use App\Models\ProductoVarianteImagen;
use App\Services\ReservaStockService;

class CarritoController extends Controller
{
    public function __construct(
        private ReservaStockService $reservas
    ) {
    }

    private function obtenerImagen($variante)
    {
        $primeraImagen = $variante->imagenes->first();

        if ($primeraImagen && !empty($primeraImagen->imagen)) {
            return $primeraImagen->imagen;
        }

        $imagenPorColor = ProductoVarianteImagen::whereHas('variante', function ($q) use ($variante) {
            $q->where('id_producto', $variante->producto->id_producto)
                ->where('color', $variante->color);
        })
            ->whereNotNull('imagen')
            ->first();

        if ($imagenPorColor && !empty($imagenPorColor->imagen)) {
            return $imagenPorColor->imagen;
        }

        return $variante->producto->imagen ?? null;
    }

    private function obtenerDescuento($producto)
    {
        if (!$producto->precio_oferta || $producto->precio_oferta <= 0) {
            return null;
        }

        if (!$producto->precio || $producto->precio <= 0) {
            return null;
        }

        return round(
            (1 - ($producto->precio_oferta / $producto->precio)) * 100
        );
    }

    public function add(Request $request, $id)
    {
        if (!Auth::check()) {
            return redirect()->route('login');
        }

        $idVariante = (int) $request->id_variante;
        $cantidad = max(1, (int) ($request->cantidad ?? 1));

        if ($idVariante <= 0) {
            return redirect()->back()->with(
                'error',
                'Producto no disponible'
            );
        }

        $variante = ProductoVariante::with([
            'producto',
            'imagenes',
        ])->find($idVariante);

        if (
            !$variante ||
            !$variante->producto ||
            (int) $variante->id_producto !== (int) $id ||
            (int) $variante->producto->estado_producto !== 1
        ) {
            return redirect()->back()->with(
                'error',
                'Producto no disponible'
            );
        }

        $stocks = $this->reservas->obtenerStockDisponibleVariantes([
            $idVariante,
        ]);

        $stockDisponible = max(
            0,
            (int) ($stocks[$idVariante] ?? 0)
        );

        if ($stockDisponible <= 0) {
            return redirect()->back()->with(
                'error',
                'Producto no disponible'
            );
        }

        $carritoExistente = Carrito::where('id_usuario', Auth::id())->first();

        $detalle = null;

        if ($carritoExistente) {
            $detalle = DetalleCarrito::where(
                'id_carrito',
                $carritoExistente->id_carrito
            )
                ->where('id_variante', $idVariante)
                ->first();
        }

        $yaEnCarrito = $detalle ? (int) $detalle->cantidad : 0;

        $cantidadDisponibleParaAgregar = max(
            0,
            $stockDisponible - $yaEnCarrito
        );

        if ($cantidadDisponibleParaAgregar <= 0) {
            return redirect()->back()->with(
                'error',
                'Producto no disponible'
            );
        }

        $cantidadAgregar = min(
            $cantidad,
            $cantidadDisponibleParaAgregar
        );

        $nuevaCantidad = $yaEnCarrito + $cantidadAgregar;

        $carrito = $carritoExistente ?? Carrito::firstOrCreate([
            'id_usuario' => Auth::id(),
        ]);

        if ($detalle) {
            $detalle->cantidad = $nuevaCantidad;
            $detalle->save();
        } else {
            DetalleCarrito::create([
                'id_carrito' => $carrito->id_carrito,
                'id_variante' => $idVariante,
                'cantidad' => $nuevaCantidad,
            ]);
        }

        return redirect()->route('carrito.index');
    }

    public function index()
    {
        $items = [];
        $total = 0;

        if (Auth::check()) {
            $carrito = Carrito::with([
                'detalles.variante.producto',
                'detalles.variante.imagenes',
            ])
                ->where('id_usuario', Auth::id())
                ->first();

            if ($carrito) {
                $detallesValidos = $carrito->detalles->filter(
                    fn ($detalle) =>
                        $detalle->variante && $detalle->variante->producto
                );

                $idsVariantes = $detallesValidos
                    ->pluck('id_variante')
                    ->unique()
                    ->values()
                    ->all();

                $stocks = $this->reservas
                    ->obtenerStockDisponibleVariantes($idsVariantes);

                foreach ($detallesValidos as $detalle) {
                    $variante = $detalle->variante;
                    $producto = $variante->producto;

                    $stockDisponible = max(
                        0,
                        (int) ($stocks[$variante->id_variante] ?? 0)
                    );

                    $cantidad = (int) $detalle->cantidad;

                    if (
                        (int) $producto->estado_producto === 1 &&
                        $stockDisponible > 0 &&
                        $cantidad > $stockDisponible
                    ) {
                        $cantidad = $stockDisponible;

                        $detalle->cantidad = $cantidad;
                        $detalle->save();
                    }

                    $disponible = (int) $producto->estado_producto === 1
                        && $stockDisponible > 0
                        && $stockDisponible >= $cantidad;

                    $items[$detalle->id_variante] = [
                        'id_variante' => $detalle->id_variante,
                        'id_producto' => $producto->id_producto,
                        'nombre' => $producto->nombre_producto,
                        'cantidad' => $cantidad,
                        'precio' => $producto->precio_oferta
                            ?? $producto->precio,
                        'precio_normal' => $producto->precio,
                        'precio_oferta' => $producto->precio_oferta,
                        'descuento' => $this->obtenerDescuento($producto),
                        'imagen' => $this->obtenerImagen($variante),
                        'talla' => $variante->talla,
                        'color' => $variante->color,
                        'stock' => (int) $variante->stock,
                        'stock_disponible' => $stockDisponible,
                        'disponible' => $disponible,
                    ];

                    if ($disponible) {
                        $total += $items[$detalle->id_variante]['precio']
                            * $cantidad;
                    }
                }
            }
        }

        uasort($items, function ($a, $b) {
            if ($a['disponible'] === $b['disponible']) {
                return 0;
            }

            return $a['disponible'] ? -1 : 1;
        });

        $idsVariantesCarrito = collect($items)
            ->filter(fn ($item) => $item['disponible'])
            ->keys()
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();

        $snapshotDisponibles = Crypt::encryptString(
            json_encode($idsVariantesCarrito)
        );

        return view('carrito.index', compact(
            'items',
            'total',
            'snapshotDisponibles'
        ));
    }

    public function aumentar($idVariante)
    {
        if (!Auth::check()) {
            return redirect()->route('login');
        }

        $carrito = Carrito::where('id_usuario', Auth::id())->first();

        if (!$carrito) {
            return redirect()->route('carrito.index');
        }

        $stocks = $this->reservas->obtenerStockDisponibleVariantes([
            (int) $idVariante,
        ]);

        $stockDisponible = max(
            0,
            (int) ($stocks[$idVariante] ?? 0)
        );

        if ($stockDisponible <= 0) {
            return redirect()->route('carrito.index');
        }

        DB::transaction(function () use (
            $carrito,
            $idVariante,
            $stockDisponible
        ) {
            $detalle = DetalleCarrito::where('id_carrito', $carrito->id_carrito)
                ->where('id_variante', $idVariante)
                ->lockForUpdate()
                ->first();

            if (!$detalle) {
                return;
            }

            $variante = ProductoVariante::with('producto')
                ->find($idVariante);

            if (
                !$variante ||
                !$variante->producto ||
                (int) $variante->producto->estado_producto !== 1
            ) {
                return;
            }

            $cantidadActual = (int) $detalle->cantidad;

            if ($cantidadActual < $stockDisponible) {
                $detalle->cantidad = $cantidadActual + 1;
                $detalle->save();
            }
        });

        return redirect()->route('carrito.index');
    }

    public function disminuir($idVariante)
    {
        if (!Auth::check()) {
            return redirect()->route('login');
        }

        $carrito = Carrito::where('id_usuario', Auth::id())->first();

        if ($carrito) {
            $detalle = DetalleCarrito::where('id_carrito', $carrito->id_carrito)
                ->where('id_variante', $idVariante)
                ->first();

            if ($detalle) {
                if ($detalle->cantidad > 1) {
                    $detalle->cantidad--;
                    $detalle->save();
                } else {
                    $detalle->delete();
                }
            }
        }

        return redirect()->route('carrito.index');
    }

    public function eliminar($idVariante)
    {
        if (!Auth::check()) {
            return redirect()->route('login');
        }

        $carrito = Carrito::where('id_usuario', Auth::id())->first();

        if ($carrito) {
            DetalleCarrito::where('id_carrito', $carrito->id_carrito)
                ->where('id_variante', $idVariante)
                ->delete();
        }

        return redirect()->route('carrito.index');
    }
}
