<?php

namespace App\Http\Resources;

use Illuminate\Http\Resources\Json\JsonResource;

class DetalleCarritoResource extends JsonResource
{
    public function toArray($request)
    {
        $variante = $this->variante;
        $producto = $variante?->producto;

        $disponible = (bool) $this->getAttribute('disponible');

        return [
            'id_detalle' => $this->id_detalle_carrito,
            'cantidad' => (int) $this->cantidad,
            'disponible' => $disponible,
            'variante' => new CarritoVarianteResource(
                $this->whenLoaded('variante')
            ),
        ];
    }
}
