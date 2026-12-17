<?php

namespace App\Services;

use App\Models\ProductoVariante;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

class ReservaStockService
{
    private const DURACION_DATOS = 345600;
    private const DURACION_PAGO = 259200;

    private function clave(int $idVariante): string
    {
        return "reserva-stock:variante:{$idVariante}";
    }

    private function mutex(int $idVariante)
    {
        return Cache::lock("reserva-stock:mutex:{$idVariante}", 20);
    }

    private function normalizarItems(array $items): array
    {
        $normalizados = [];

        foreach ($items as $item) {
            if (is_array($item)) {
                $id = (int) ($item['id_variante'] ?? 0);
                $cantidad = (int) ($item['cantidad'] ?? 0);
            } else {
                $id = (int) $item;
                $cantidad = 1;
            }

            if ($id <= 0 || $cantidad <= 0) {
                return [];
            }

            $normalizados[$id] = ($normalizados[$id] ?? 0) + $cantidad;
        }

        ksort($normalizados);

        $resultado = [];

        foreach ($normalizados as $id => $cantidad) {
            $resultado[] = [
                'id_variante' => (int) $id,
                'cantidad' => (int) $cantidad,
            ];
        }

        return $resultado;
    }

    
    public function estadoPagoReferencia(string $referencia): string
    {
        $token = config('services.mercadopago.access_token')
            ?: env('MP_ACCESS_TOKEN');

        if (!$token || trim($referencia) === '') {
            return 'unknown';
        }

        try {
            $estados = [];
            $offset = 0;
            $limite = 50;
            $maximoPagos = 500;
            $total = null;

            do {
                $response = Http::withToken($token)
                    ->acceptJson()
                    ->timeout(10)
                    ->get('https://api.mercadopago.com/v1/payments/search', [
                        'sort' => 'date_created',
                        'criteria' => 'desc',
                        'external_reference' => $referencia,
                        'range' => 'date_created',
                        'begin_date' => 'NOW-4DAYS',
                        'end_date' => 'NOW',
                        'limit' => $limite,
                        'offset' => $offset,
                    ]);

                if (!$response->successful()) {
                    report(new \RuntimeException(
                        'Error consultando pagos en Mercado Pago. HTTP ' .
                        $response->status() . ': ' . $response->body()
                    ));

                    return 'unknown';
                }

                $resultado = $response->json();

                if (
                    !is_array($resultado) ||
                    !isset($resultado['results']) ||
                    !is_array($resultado['results'])
                ) {
                    return 'unknown';
                }

                $pagos = $resultado['results'];

                if ($total === null) {
                    $total = $resultado['paging']['total'] ?? null;

                    if ($total !== null && (!is_numeric($total) || (int) $total < 0)) {
                        return 'unknown';
                    }

                    if ($total !== null && (int) $total > $maximoPagos) {
                        return 'unknown';
                    }
                }

                foreach ($pagos as $pago) {
                    if (
                        !is_array($pago) ||
                        !isset($pago['external_reference']) ||
                        !is_string($pago['external_reference']) ||
                        !isset($pago['status']) ||
                        !is_string($pago['status'])
                    ) {
                        return 'unknown';
                    }

                    if ($pago['external_reference'] !== $referencia) {
                        continue;
                    }

                    $estado = $pago['status'];

                    if (!in_array($estado, [
                        'approved',
                        'pending',
                        'in_process',
                        'authorized',
                        'rejected',
                        'cancelled',
                        'expired',
                        'refunded',
                        'charged_back',
                    ], true)) {
                        return 'unknown';
                    }

                    $estados[] = $estado;
                }

                $cantidadRecibida = count($pagos);
                $offset += $limite;

                if ($total === null) {
                    if ($cantidadRecibida === $limite) {
                        return 'unknown';
                    }

                    break;
                }

            } while ($offset < (int) $total);

            if (empty($estados)) {
                return 'no_payment';
            }

            if (in_array('approved', $estados, true)) {
                return 'approved';
            }

            if (count(array_intersect($estados, [
                'pending',
                'in_process',
                'authorized',
            ])) > 0) {
                return 'active';
            }

            if (count(array_diff($estados, [
                'rejected',
                'cancelled',
                'expired',
                'refunded',
                'charged_back',
            ])) === 0) {
                return 'final';
            }

            return 'unknown';

        } catch (Throwable $e) {
            report($e);

            return 'unknown';
        }
    }


    public function sincronizarReservasVencidas(): void
    {
        $idsVariantes = ProductoVariante::query()
            ->pluck('id_variante')
            ->map(fn ($id) => (int) $id)
            ->all();

        if (empty($idsVariantes)) {
            return;
        }

        $this->obtenerStockDisponibleVariantes($idsVariantes, true);
    }

    /**
     * Devuelve [id_variante => stock_disponible].
     * Permite consultar todas las reservas al regresar a la tienda.
     */
    public function obtenerStockDisponibleVariantes(
        array $idsVariantes,
        bool $consultarTodasLasReservas = false
    ): array {
        $ids = array_values(array_unique(array_filter(
            array_map('intval', $idsVariantes),
            fn ($id) => $id > 0
        )));

        if (empty($ids)) {
            return [];
        }

        $stocksReales = ProductoVariante::query()
            ->whereIn('id_variante', $ids)
            ->pluck('stock', 'id_variante');

        $resultado = [];

        foreach ($ids as $idVariante) {
            $stockReal = max(0, (int) ($stocksReales[$idVariante] ?? 0));

            try {
                $stockDisponible = $this->mutex($idVariante)->block(
                    15,
                    function () use (
                        $idVariante,
                        $stockReal,
                        $consultarTodasLasReservas
                    ) {
                        $clave = $this->clave($idVariante);
                        $datos = Cache::get($clave, []);
                        $reservas = $datos['reservas'] ?? [];

                        if (!is_array($reservas)) {
                            $reservas = [];
                        }

                        $ahora = now()->timestamp;
                        $cambio = false;

                        foreach ($reservas as $referencia => $reserva) {
                            $vence = (int) ($reserva['reservada_hasta'] ?? 0);

                            if (
                                !$consultarTodasLasReservas &&
                                $vence > $ahora
                            ) {
                                continue;
                            }

                            $estado = $this->estadoPagoReferencia((string) $referencia);

                            if (in_array($estado, ['active', 'approved'], true)) {
                                $reservas[$referencia]['reservada_hasta'] = now()
                                    ->addSeconds(self::DURACION_PAGO)
                                    ->timestamp;

                                $reservas[$referencia]['estado'] = $estado;
                                $cambio = true;
                                continue;
                            }

                            if (in_array($estado, ['final', 'no_payment'], true)) {
                                unset($reservas[$referencia]);
                                $cambio = true;
                            }
                        }

                        if ($cambio) {
                            if (empty($reservas)) {
                                Cache::forget($clave);
                            } else {
                                Cache::put($clave, [
                                    'reservas' => $reservas,
                                ], now()->addSeconds(self::DURACION_DATOS));
                            }
                        }

                        $cantidadReservada = 0;

                        foreach ($reservas as $reserva) {
                            $cantidadReservada += max(
                                0,
                                (int) ($reserva['cantidad'] ?? 0)
                            );
                        }

                        return max(0, $stockReal - $cantidadReservada);
                    }
                );

                $resultado[$idVariante] = $stockDisponible;
            } catch (Throwable $e) {
                report($e);

                $datos = Cache::get($this->clave($idVariante), []);
                $reservas = $datos['reservas'] ?? [];
                $cantidadReservada = 0;

                if (is_array($reservas)) {
                    foreach ($reservas as $reserva) {
                        $cantidadReservada += max(
                            0,
                            (int) ($reserva['cantidad'] ?? 0)
                        );
                    }
                }

                $resultado[$idVariante] = max(
                    0,
                    $stockReal - $cantidadReservada
                );
            }
        }

        return $resultado;
    }

    public function reservarVariantes(
        array $items,
        string $referencia,
        int $segundos = 300
    ): bool {
        $items = $this->normalizarItems($items);

        if (empty($items) || trim($referencia) === '') {
            return false;
        }

        $reservadas = [];

        try {
            foreach ($items as $item) {
                $idVariante = $item['id_variante'];
                $cantidad = $item['cantidad'];

                $reservada = $this->mutex($idVariante)->block(15, function () use (
                    $idVariante,
                    $cantidad,
                    $referencia,
                    $segundos
                ) {
                    $clave = $this->clave($idVariante);
                    $datos = Cache::get($clave, []);
                    $reservas = $datos['reservas'] ?? [];

                    if (!is_array($reservas)) {
                        $reservas = [];
                    }

                    foreach ($reservas as $ref => $reserva) {
                        if ($ref === $referencia) {
                            continue;
                        }

                        $vence = (int) ($reserva['reservada_hasta'] ?? 0);

                        if ($vence > now()->timestamp) {
                            continue;
                        }

                        $estado = $this->estadoPagoReferencia((string) $ref);

                        if (in_array($estado, ['active', 'approved'], true)) {
                            $reservas[$ref]['reservada_hasta'] = now()
                                ->addSeconds(self::DURACION_PAGO)
                                ->timestamp;

                            $reservas[$ref]['estado'] = $estado;
                            continue;
                        }

                        if ($estado === 'unknown') {
                            Cache::put($clave, [
                                'reservas' => $reservas,
                            ], now()->addSeconds(self::DURACION_DATOS));

                            return false;
                        }

                        if (in_array($estado, ['final', 'no_payment'], true)) {
                            unset($reservas[$ref]);
                        }
                    }

                    $variante = ProductoVariante::query()
                        ->where('id_variante', $idVariante)
                        ->first();

                    if (!$variante) {
                        return false;
                    }

                    $stock = max(0, (int) $variante->stock);
                    $cantidadReservada = 0;

                    foreach ($reservas as $reserva) {
                        $cantidadReservada += max(
                            0,
                            (int) ($reserva['cantidad'] ?? 0)
                        );
                    }

                    $cantidadDeEstaReferencia = (int) (
                        $reservas[$referencia]['cantidad'] ?? 0
                    );

                    $otrasReservas = $cantidadReservada - $cantidadDeEstaReferencia;

                    if ($otrasReservas + $cantidad > $stock) {
                        Cache::put($clave, [
                            'reservas' => $reservas,
                        ], now()->addSeconds(self::DURACION_DATOS));

                        return false;
                    }

                    $reservas[$referencia] = [
                        'cantidad' => $cantidad,
                        'reservada_hasta' => now()->addSeconds($segundos)->timestamp,
                        'estado' => 'reserved',
                    ];

                    Cache::put($clave, [
                        'reservas' => $reservas,
                    ], now()->addSeconds(self::DURACION_DATOS));

                    return true;
                });

                if (!$reservada) {
                    $this->liberarVariantes(
                        array_column($reservadas, 'id_variante'),
                        $referencia
                    );

                    return false;
                }

                $reservadas[] = $item;
            }

            return true;
        } catch (LockTimeoutException $e) {
            $this->liberarVariantes(
                array_column($reservadas, 'id_variante'),
                $referencia
            );

            return false;
        } catch (Throwable $e) {
            $this->liberarVariantes(
                array_column($reservadas, 'id_variante'),
                $referencia
            );

            throw $e;
        }
    }

    public function extenderVariantes(
        array $items,
        string $referencia,
        int $segundos
    ): bool {
        $items = $this->normalizarItems($items);

        if (empty($items) || trim($referencia) === '') {
            return false;
        }

        try {
            foreach ($items as $item) {
                $idVariante = $item['id_variante'];

                $extendida = $this->mutex($idVariante)->block(15, function () use (
                    $idVariante,
                    $referencia,
                    $segundos
                ) {
                    $clave = $this->clave($idVariante);
                    $datos = Cache::get($clave, []);
                    $reservas = $datos['reservas'] ?? [];

                    if (!isset($reservas[$referencia])) {
                        return false;
                    }

                    $reservas[$referencia]['reservada_hasta'] = now()
                        ->addSeconds($segundos)
                        ->timestamp;

                    $reservas[$referencia]['estado'] = 'active';

                    Cache::put($clave, [
                        'reservas' => $reservas,
                    ], now()->addSeconds(self::DURACION_DATOS));

                    return true;
                });

                if (!$extendida) {
                    return false;
                }
            }

            return true;
        } catch (Throwable $e) {
            report($e);

            return false;
        }
    }

    public function liberarVariantes(array $items, string $referencia): void
    {
        $items = $this->normalizarItems($items);

        foreach ($items as $item) {
            $idVariante = $item['id_variante'];

            try {
                $this->mutex($idVariante)->block(15, function () use (
                    $idVariante,
                    $referencia
                ) {
                    $clave = $this->clave($idVariante);
                    $datos = Cache::get($clave, []);
                    $reservas = $datos['reservas'] ?? [];

                    if (!is_array($reservas)) {
                        return;
                    }

                    unset($reservas[$referencia]);

                    if (empty($reservas)) {
                        Cache::forget($clave);
                    } else {
                        Cache::put($clave, [
                            'reservas' => $reservas,
                        ], now()->addSeconds(self::DURACION_DATOS));
                    }
                });
            } catch (Throwable $e) {
                report($e);
            }
        }
    }
}
