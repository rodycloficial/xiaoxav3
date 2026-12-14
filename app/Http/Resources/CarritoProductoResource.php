<?php

namespace App\Http\Resources;

use Illuminate\Http\Resources\Json\JsonResource;

class CarritoProductoResource extends JsonResource
{
    public function toArray($request)
    {
        $imagenes = [];

        if ($this->relationLoaded('variantes')) {
            foreach ($this->variantes as $variante) {
                if (!$variante->relationLoaded('imagenes')) {
                    continue;
                }

                foreach ($variante->imagenes as $img) {
                    $url = filter_var($img->imagen, FILTER_VALIDATE_URL)
                        ? $img->imagen
                        : url('/api/imagen/' . $img->imagen);

                    if (!in_array($url, $imagenes)) {
                        $imagenes[] = $url;
                    }
                }
            }
        }

        $imagenPrincipal = $imagenes[0] ?? null;

        $detalles = $this->detalles ?? [];

        if (!is_array($detalles)) {
            $detalles = $detalles ? [$detalles] : [];
        }

        $estadoProducto = $this->estado_producto;

        $activo = filter_var(
            $estadoProducto,
            FILTER_VALIDATE_BOOLEAN,
            FILTER_NULL_ON_FAILURE
        );

        if ($activo === null) {
            $activo = mb_strtolower(
                trim((string) $estadoProducto)
            ) === 'activo';
        }

        $stockReal = 0;
        $stockDisponible = 0;

        if ($this->relationLoaded('variantes')) {
            foreach ($this->variantes as $variante) {
                $stockReal += max(0, (int) $variante->stock);

                $stockDisponible += max(
                    0,
                    (int) (
                        $variante->stock_disponible
                        ?? $variante->stock
                    )
                );
            }
        }

        return [
            'id_producto' => $this->id_producto,
            'titulo' => $this->nombre_producto,
            'detalles' => $detalles,
            'precio' => (float) $this->precio,
            'precio_oferta' => $this->precio_oferta !== null
                ? (float) $this->precio_oferta
                : null,
            'marca' => $this->marca,
            'imagen_principal' => $imagenPrincipal,
            'imagenes' => $imagenes,
            'categoria' => $this->categoria?->nombre_categoria,
            'id_categoria' => $this->id_categoria,
            'stock' => $stockDisponible,
            'stock_real' => $stockReal,
            'stock_disponible' => $stockDisponible,
            'disponible' => $activo && $stockDisponible > 0,
            'en_oferta' => $this->precio_oferta !== null,
        ];
    }
}
