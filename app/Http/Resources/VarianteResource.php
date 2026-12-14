<?php

namespace App\Http\Resources;

use Illuminate\Http\Resources\Json\JsonResource;

class VarianteResource extends JsonResource
{
    public function toArray($request)
    {
        $imagenes = $this->relationLoaded('imagenes')
            ? $this->imagenes
                ->map(fn ($img) => url('/api/imagen/' . $img->imagen))
                ->values()
                ->toArray()
            : [];

        $imagenPrincipal = $imagenes[0] ?? null;

        $stockReal = max(0, (int) $this->stock);
        $stockDisponible = max(
            0,
            (int) ($this->stock_disponible ?? $stockReal)
        );

        return [
            'id' => $this->id_variante,
            'talla' => $this->talla,
            'color' => $this->color,
            'color_hex' => $this->color_hex,
            'stock' => $stockDisponible,
            'stock_real' => $stockReal,
            'stock_disponible' => $stockDisponible,
            'sku' => $this->sku,
            'disponible' => $stockDisponible > 0,
            'imagen_principal' => $imagenPrincipal,
            'imagenes' => $imagenes,
        ];
    }
}
