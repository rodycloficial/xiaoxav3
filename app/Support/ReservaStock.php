<?php

namespace App\Support;

use App\Models\ProductoVariante;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Carbon;
use RuntimeException;

class ReservaStock
{
    private const PREFIJO = 'xiaoxa:reserva:variante:';
    private const PREFIJO_LOCK = 'xiaoxa:reserva:lock:';
    private const DURACION_CACHE_DIAS = 4;

    public static function reservar(array $items, string $referencia): void
    {
        $cantidades = self::agruparCantidades($items);
        ksort($cantidades);

        $reservadas = [];

        try {
            foreach ($cantidades as $idVariante => $cantidad) {
                $variante = ProductoVariante::with('producto')->find($idVariante);

                if (
                    !$variante ||
                    !$variante->producto ||
                    !$variante->producto->estado_producto
                ) {
                    throw new RuntimeException(
                        'Uno de los productos ya no está disponible.'
                    );
                }

                Cache::lock(self::PREFIJO_LOCK . $idVariante, 10)
                    ->block(5, function () use (
                        $idVariante,
                        $cantidad,
                        $referencia,
                        $variante
                    ) {
                        $clave = self::PREFIJO . $idVariante;
                        $reservas = self::obtenerReservas($clave);

                        $ocupado = 0;

                        foreach ($reservas as $otraReferencia => $reserva) {
                            if ($otraReferencia !== $referencia) {
                                $ocupado += (int) $reserva['cantidad'];
                            }
                        }

                        if (
                            $ocupado + $cantidad >
                            (int) $variante->stock
                        ) {
                            throw new RuntimeException(
                                'Una de las variantes ya está reservada por otro cliente o no tiene stock suficiente.'
                            );
                        }

                        $reservas[$referencia] = [
                            'cantidad' => $cantidad,
                            'vence' => now()->addMinutes(5)->timestamp,
                        ];

                        self::guardarReservas($clave, $reservas);
                    });

                $reservadas[] = $idVariante;
            }
        } catch (\Throwable $e) {
            self::liberarPorIds($reservadas, $referencia);

            throw $e;
        }
    }

    public static function ampliar(
        array $items,
        string $referencia,
        Carbon $fechaVencimiento
    ): bool {
        $cantidades = self::agruparCantidades($items);
        ksort($cantidades);

        $resultado = true;

        foreach ($cantidades as $idVariante => $cantidad) {
            $actualizada = Cache::lock(
                self::PREFIJO_LOCK . $idVariante,
                10
            )->block(5, function () use (
                $idVariante,
                $cantidad,
                $referencia,
                $fechaVencimiento
            ) {
                $clave = self::PREFIJO . $idVariante;
                $reservas = self::obtenerReservas($clave);

                if (!isset($reservas[$referencia])) {
                    $variante = ProductoVariante::find($idVariante);

                    if (!$variante) {
                        return false;
                    }

                    $ocupado = 0;

                    foreach ($reservas as $reserva) {
                        $ocupado += (int) $reserva['cantidad'];
                    }

                    if ($ocupado + $cantidad > (int) $variante->stock) {
                        return false;
                    }
                }

                $reservas[$referencia] = [
                    'cantidad' => $cantidad,
                    'vence' => $fechaVencimiento->timestamp,
                ];

                self::guardarReservas($clave, $reservas);

                return true;
            });

            if (!$actualizada) {
                $resultado = false;
            }
        }

        return $resultado;
    }

    public static function liberar(array $items, string $referencia): void
    {
        $ids = array_keys(self::agruparCantidades($items));

        self::liberarPorIds($ids, $referencia);
    }

    private static function liberarPorIds(
        array $ids,
        string $referencia
    ): void {
        sort($ids);

        foreach ($ids as $idVariante) {
            Cache::lock(self::PREFIJO_LOCK . $idVariante, 10)
                ->block(5, function () use ($idVariante, $referencia) {
                    $clave = self::PREFIJO . $idVariante;
                    $reservas = self::obtenerReservas($clave);

                    unset($reservas[$referencia]);

                    self::guardarReservas($clave, $reservas);
                });
        }
    }

    private static function agruparCantidades(array $items): array
    {
        $cantidades = [];

        foreach ($items as $item) {
            $id = (int) ($item['id_variante'] ?? 0);
            $cantidad = (int) ($item['cantidad'] ?? 0);

            if ($id <= 0 || $cantidad <= 0) {
                throw new RuntimeException(
                    'Los datos de una variante no son válidos.'
                );
            }

            $cantidades[$id] = ($cantidades[$id] ?? 0) + $cantidad;
        }

        return $cantidades;
    }

    private static function obtenerReservas(string $clave): array
    {
        $reservas = Cache::get($clave, []);
        $ahora = now()->timestamp;

        foreach ($reservas as $referencia => $reserva) {
            if ((int) ($reserva['vence'] ?? 0) <= $ahora) {
                unset($reservas[$referencia]);
            }
        }

        return $reservas;
    }

    private static function guardarReservas(
        string $clave,
        array $reservas
    ): void {
        if (empty($reservas)) {
            Cache::forget($clave);
            return;
        }

        Cache::put(
            $clave,
            $reservas,
            now()->addDays(self::DURACION_CACHE_DIAS)
        );
    }
}
