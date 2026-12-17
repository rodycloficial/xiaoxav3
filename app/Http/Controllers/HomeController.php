<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use App\Models\Producto;
use App\Models\Categoria;
use App\Models\Banner;
use App\Models\Carrito;
use App\Models\DetalleCarrito;
use App\Services\ReservaStockService;
use Illuminate\Support\Facades\Auth;

class HomeController extends Controller
{
    private function aplicarDisponibilidad(Collection $productos): void
    {
        $productos = $productos->unique('id_producto');

        $idsVariantes = $productos->flatMap(function ($producto) {
            return $producto->variantes->pluck('id_variante');
        })->unique()->values()->all();

        if (empty($idsVariantes)) {
            foreach ($productos as $producto) {
                $producto->setAttribute('stock_disponible', 0);
                $producto->setAttribute('disponible', false);
            }

            return;
        }

        $disponibilidad = app(ReservaStockService::class)
            ->obtenerStockDisponibleVariantes($idsVariantes);

        foreach ($productos as $producto) {
            $productoActivo = (bool) $producto->estado_producto;
            $stockTotalDisponible = 0;

            foreach ($producto->variantes as $variante) {
                $stockReal = (int) $variante->stock;

                $stockDisponible = $productoActivo
                    ? max(0, (int) ($disponibilidad[$variante->id_variante] ?? 0))
                    : 0;

                $variante->setAttribute('stock_real', $stockReal);
                $variante->setAttribute('stock_disponible', $stockDisponible);

                $stockTotalDisponible += $stockDisponible;
            }

            $producto->setAttribute(
                'stock_disponible',
                $stockTotalDisponible
            );

            $producto->setAttribute(
                'disponible',
                $productoActivo && $stockTotalDisponible > 0
            );
        }
    }

    public function index(Request $request)
    {
        if (Auth::check() && (int) Auth::user()->id_rol === 1) {
            return redirect()->route('admin.dashboard');
        }

        app(ReservaStockService::class)->sincronizarReservasVencidas();

        $hayFiltros = $request->filled('buscar')
            || ($request->filled('categoria') && $request->categoria != 'Todo')
            || $request->has('promocion')
            || $request->has('nuevo');

        $query = Producto::query()
            ->where('estado_producto', 1)
            ->conStock()
            ->with(['variantes.imagenes']);

        if ($request->filled('categoria') && $request->categoria != 'Todo') {
            $query->whereHas('categoria', function ($q) use ($request) {
                $q->where('nombre_categoria', $request->categoria);
            });
        }

        if ($request->has('promocion')) {
            $query->enOferta();
        }

        if ($request->has('nuevo')) {
            $query->orderBy('created_at', 'desc')->limit(8);
        }

        if ($request->filled('buscar')) {
            $buscar = trim($request->buscar);

            $palabras = array_filter(
                array_map(fn ($p) => trim($p), explode(' ', $buscar)),
                fn ($p) => strlen($p) >= 2
            );

            $query->where(function ($q) use ($palabras) {
                foreach ($palabras as $palabra) {
                    $q->where(function ($subQ) use ($palabra) {
                        $subQ->where('nombre_producto', 'like', "%{$palabra}%")
                            ->orWhere('marca', 'like', "%{$palabra}%");
                    });
                }
            });
        }

        if ($hayFiltros) {
            if (!$request->has('nuevo')) {
                $query->orderBy('created_at', 'desc');
            }

            $productos = $query->get();

            $this->aplicarDisponibilidad($productos);

            $productos = $productos->filter(function ($producto) {
                return (int) $producto->stock_disponible > 0;
            })->values();

            $categorias = collect();
        } else {
            $categorias = Categoria::where('estado_categoria', 1)
                ->with(['productos' => function ($q) {
                    $q->where('estado_producto', 1)
                        ->conStock()
                        ->with(['variantes.imagenes'])
                        ->orderBy('created_at', 'desc');
                }])
                ->orderBy('id_categoria', 'asc')
                ->get();

            $productosCargados = $categorias
                ->flatMap(fn ($categoria) => $categoria->productos)
                ->unique('id_producto')
                ->values();

            $this->aplicarDisponibilidad($productosCargados);

            foreach ($categorias as $categoria) {
                $categoria->setRelation(
                    'productos',
                    $categoria->productos
                        ->filter(function ($producto) {
                            return (int) $producto->stock_disponible > 0;
                        })
                        ->values()
                );
            }

            $categorias = $categorias->filter(function ($categoria) {
                return $categoria->productos->isNotEmpty();
            })->values();

            $productos = collect();
        }

        $banners = Banner::where('estado', 1)
            ->orderBy('orden', 'asc')
            ->get();

        return view('home.index', compact(
            'productos',
            'categorias',
            'banners'
        ));
    }

    public function show($id)
    {
        app(ReservaStockService::class)->sincronizarReservasVencidas();

        $producto = Producto::with([
            'variantes.imagenes',
            'categoria',
        ])->findOrFail($id);

        $this->aplicarDisponibilidad(collect([$producto]));

        $enCarrito = [];

        if (Auth::check()) {
            $carrito = Carrito::where('id_usuario', Auth::id())->first();

            if ($carrito) {
                $enCarrito = DetalleCarrito::where(
                    'id_carrito',
                    $carrito->id_carrito
                )
                    ->pluck('cantidad', 'id_variante')
                    ->toArray();
            }
        }

        return view('producto.detalle', compact(
            'producto',
            'enCarrito'
        ));
    }
}
