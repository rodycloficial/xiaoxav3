<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\ProductoResource;
use App\Http\Resources\VarianteResource;
use App\Models\Producto;
use App\Services\ReservaStockService;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

class ProductoController extends Controller
{
    public function __construct(
        private ReservaStockService $reservas
    ) {
    }

    private function adjuntarDisponibilidad(Collection $productos): Collection
    {
        $idsVariantes = $productos
            ->flatMap(fn ($producto) => $producto->variantes->pluck('id_variante'))
            ->unique()
            ->values()
            ->all();

        $stocks = $this->reservas->obtenerStockDisponibleVariantes($idsVariantes);

        foreach ($productos as $producto) {
            foreach ($producto->variantes as $variante) {
                $variante->setAttribute(
                    'stock_disponible',
                    max(0, (int) ($stocks[$variante->id_variante] ?? 0))
                );
            }

            $producto->setAttribute(
                'stock_disponible',
                $producto->variantes->sum(
                    fn ($variante) => (int) $variante->stock_disponible
                )
            );
        }

        return $productos;
    }

    private function paginarDisponibles(
        $query,
        Request $request,
        ?callable $filtroVariantes = null
    ): LengthAwarePaginator {
        $productos = $query->get();

        $this->adjuntarDisponibilidad($productos);

        $productos = $productos->filter(function ($producto) use ($filtroVariantes) {
            if ((int) $producto->estado_producto !== 1) {
                return false;
            }

            if ((int) $producto->stock_disponible <= 0) {
                return false;
            }

            if ($filtroVariantes !== null) {
                return $producto->variantes->contains(
                    fn ($variante) =>
                        (int) $variante->stock_disponible > 0
                        && $filtroVariantes($variante)
                );
            }

            return true;
        })->values();

        $pagina = max(1, (int) $request->get('page', 1));
        $limite = min(100, max(1, (int) $request->get('limit', 10)));

        $total = $productos->count();

        $elementos = $productos
            ->forPage($pagina, $limite)
            ->values();

        return new LengthAwarePaginator(
            $elementos,
            $total,
            $limite,
            $pagina,
            [
                'path' => $request->url(),
                'query' => $request->query(),
            ]
        );
    }

    private function respuestaPaginada(LengthAwarePaginator $productos)
    {
        return response()->json([
            'success' => true,
            'data' => ProductoResource::collection($productos),
            'current_page' => $productos->currentPage(),
            'last_page' => $productos->lastPage(),
            'total' => $productos->total(),
        ]);
    }

    public function index(Request $request)
    {
        $query = Producto::activos()
            ->with(['categoria', 'variantes.imagenes']);

        if ($request->filled('categoria')) {
            $cat = $request->categoria;

            if (is_numeric($cat)) {
                $query->where('id_categoria', $cat);
            } else {
                $query->whereHas('categoria', function ($q) use ($cat) {
                    $q->where('nombre_categoria', $cat);
                });
            }
        }

        if ($request->filled('busqueda')) {
            $query->buscar($request->busqueda);
        }

        if ($request->boolean('promocion')) {
            $query->enOferta();
        }

        if ($request->boolean('nuevo')) {
            $query->orderBy('created_at', 'desc');
        } else {
            $orden = $request->get('orden', 'created_at');
            $direccion = $request->get('direccion', 'desc');

            $ordenPermitido = [
                'created_at',
                'nombre_producto',
                'precio',
                'id_producto',
            ];

            if (!in_array($orden, $ordenPermitido, true)) {
                $orden = 'created_at';
            }

            if (!in_array($direccion, ['asc', 'desc'], true)) {
                $direccion = 'desc';
            }

            $query->orderBy($orden, $direccion);
        }

        $filtroVariantes = null;

        if ($request->filled('talla') || $request->filled('color')) {
            $talla = $request->get('talla');
            $color = $request->get('color');

            $filtroVariantes = function ($variante) use ($talla, $color) {
                if ($talla !== null && $variante->talla !== $talla) {
                    return false;
                }

                if ($color !== null && $variante->color !== $color) {
                    return false;
                }

                return true;
            };
        }

        return $this->respuestaPaginada(
            $this->paginarDisponibles($query, $request, $filtroVariantes)
        );
    }

    public function show($id)
    {
        $producto = Producto::activos()
            ->with(['categoria', 'variantes.imagenes'])
            ->find($id);

        if (!$producto) {
            return response()->json([
                'success' => false,
                'message' => 'Producto no encontrado',
            ], 404);
        }

        $this->adjuntarDisponibilidad(collect([$producto]));

        if ((int) $producto->stock_disponible <= 0) {
            return response()->json([
                'success' => false,
                'message' => 'Producto no disponible',
            ], 404);
        }

        return response()->json([
            'success' => true,
            'data' => new ProductoResource($producto),
        ]);
    }

    public function variantes($id)
    {
        $producto = Producto::activos()
            ->with('variantes.imagenes')
            ->find($id);

        if (!$producto) {
            return response()->json([
                'success' => false,
                'message' => 'Producto no encontrado',
            ], 404);
        }

        $this->adjuntarDisponibilidad(collect([$producto]));

        $variantes = $producto->variantes;

        return response()->json([
            'success' => true,
            'data' => VarianteResource::collection($variantes),
        ]);
    }

    public function ofertas(Request $request)
    {
        try {
            $query = Producto::activos()
                ->enOferta()
                ->with(['categoria', 'variantes.imagenes']);

            $query->orderBy('created_at', 'desc');

            return $this->respuestaPaginada(
                $this->paginarDisponibles($query, $request)
            );
        } catch (\Throwable $e) {
            Log::error('Error en ofertas: ' . $e->getMessage());

            return response()->json([
                'success' => false,
                'message' => 'Error al cargar productos en oferta',
            ], 500);
        }
    }

    public function buscar(Request $request)
    {
        try {
            $request->validate([
                'q' => 'required|string|min:2',
            ]);

            $query = Producto::activos()
                ->buscar($request->q)
                ->with(['categoria', 'variantes.imagenes'])
                ->orderBy('created_at', 'desc');

            return $this->respuestaPaginada(
                $this->paginarDisponibles($query, $request)
            );
        } catch (\Throwable $e) {
            Log::error('Error en buscar: ' . $e->getMessage());

            return response()->json([
                'success' => false,
                'message' => 'Error en la búsqueda',
            ], 500);
        }
    }

    public function porTalla(Request $request, $talla)
    {
        try {
            $query = Producto::activos()
                ->with(['categoria', 'variantes.imagenes'])
                ->orderBy('created_at', 'desc');

            return $this->respuestaPaginada(
                $this->paginarDisponibles(
                    $query,
                    $request,
                    fn ($variante) => $variante->talla === $talla
                )
            );
        } catch (\Throwable $e) {
            Log::error('Error en porTalla: ' . $e->getMessage());

            return response()->json([
                'success' => false,
                'message' => 'Error al filtrar por talla',
            ], 500);
        }
    }

    public function porColor(Request $request, $color)
    {
        try {
            $query = Producto::activos()
                ->with(['categoria', 'variantes.imagenes'])
                ->orderBy('created_at', 'desc');

            return $this->respuestaPaginada(
                $this->paginarDisponibles(
                    $query,
                    $request,
                    fn ($variante) => $variante->color === $color
                )
            );
        } catch (\Throwable $e) {
            Log::error('Error en porColor: ' . $e->getMessage());

            return response()->json([
                'success' => false,
                'message' => 'Error al filtrar por color',
            ], 500);
        }
    }
}
