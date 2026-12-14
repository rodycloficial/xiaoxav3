<?php

namespace App\Http\Resources;

use Illuminate\Http\Resources\Json\JsonResource;

class CarritoVarianteResource extends JsonResource
{
    public function toArray($request)
    {
        $imagenes = [];

        $agregarImagenes = function ($variante) use (&$imagenes) {
            if (!$variante->relationLoaded('imagenes')) {
                return;
            }

            foreach ($variante->imagenes as $imagen) {
                $url = filter_var($imagen->imagen, FILTER_VALIDATE_URL)
                    ? $imagen->imagen
                    : url('/api/imagen/' . $imagen->imagen);

                if (!in_array($url, $imagenes)) {
                    $imagenes[] = $url;
                }
            }
        };

        $agregarImagenes($this->resource);

        if (
            $this->relationLoaded('producto') &&
            $this->producto &&
            $this->producto->relationLoaded('variantes')
        ) {
            foreach ($this->producto->variantes as $otraVariante) {
                if (
                    $otraVariante->id_variante != $this->id_variante &&
                    $this->color !== null &&
                    strcasecmp(
                        trim((string) $otraVariante->color),
                        trim((string) $this->color)
                    ) === 0
                ) {
                    $agregarImagenes($otraVariante);
                }
            }
        }

        $stockReal = max(0, (int) $this->stock);

        $stockDisponible = max(
            0,
            (int) ($this->stock_disponible ?? $stockReal)
        );

        return [
            'id_variante' => $this->id_variante,
            'talla' => $this->talla,
            'color' => $this->color,
            'color_hex' => $this->color_hex,
            'sku' => $this->sku,
            'stock' => $stockDisponible,
            'stock_real' => $stockReal,
            'stock_disponible' => $stockDisponible,
            'disponible' => $stockDisponible > 0,
            'imagenes' => $imagenes,
            'imagen_principal' => $imagenes[0] ?? null,
            'producto' => new CarritoProductoResource(
                $this->whenLoaded('producto')
            ),
        ];
    }
}
