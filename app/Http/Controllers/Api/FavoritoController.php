<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\ProductoResource;
use App\Models\Favorito;
use App\Services\ReservaStockService;
use Illuminate\Http\Request;

class FavoritoController extends Controller
{
    public function __construct(
        private ReservaStockService $reservas
    ) {
    }

    private function actualizarStockDisponible($producto): void
    {
        if (!$producto) {
            return;
        }

        $variantes = $producto->variantes;

        $idsVariantes = $variantes
            ->pluck('id_variante')
            ->unique()
            ->values()
            ->all();

        $stocks = $this->reservas->obtenerStockDisponibleVariantes(
            $idsVariantes
        );

        foreach ($variantes as $variante) {
            $variante->setAttribute(
                'stock_disponible',
                max(0, (int) ($stocks[$variante->id_variante] ?? 0))
            );
        }
    }

    public function obtener(Request $request)
    {
        $favoritos = Favorito::where('id_usuario', $request->id_usuario)
            ->with('producto.variantes')
            ->get()
            ->pluck('producto')
            ->filter();

        foreach ($favoritos as $producto) {
            $this->actualizarStockDisponible($producto);
        }

        return response()->json([
            'success' => true,
            'data' => ProductoResource::collection($favoritos)
        ]);
    }

    public function agregar(Request $request)
    {
        $request->validate([
            'id_usuario' => 'required|integer',
            'id_producto' => 'required|integer|exists:producto,id_producto'
        ]);

        $favorito = Favorito::firstOrCreate([
            'id_usuario' => $request->id_usuario,
            'id_producto' => $request->id_producto
        ]);

        $producto = $favorito->load('producto.variantes')->producto;

        $this->actualizarStockDisponible($producto);

        return response()->json([
            'success' => true,
            'message' => 'Producto agregado a favoritos',
            'data' => new ProductoResource($producto)
        ]);
    }

    public function eliminar(Request $request)
    {
        $request->validate([
            'id_usuario' => 'required|integer',
            'id_producto' => 'required|integer'
        ]);

        $deleted = Favorito::where('id_usuario', $request->id_usuario)
            ->where('id_producto', $request->id_producto)
            ->delete();

        return response()->json([
            'success' => $deleted > 0,
            'message' => $deleted > 0
                ? 'Eliminado de favoritos'
                : 'No se encontró el favorito'
        ]);
    }
}
