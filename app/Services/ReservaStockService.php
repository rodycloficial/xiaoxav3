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
            $ahora = now();

            $response = Http::withToken($token)
                ->acceptJson()
                ->timeout(6)
                ->get('https://api.mercadopago.com/v1/payments/search', [
                    'sort' => 'date_created',
                    'criteria' => 'desc',
                    'external_reference' => $referencia,
                    'range' => 'date_created',
                    'begin_date' => $ahora->copy()->subDays(4)->toIso8601String(),
                    'end_date' => $ahora->toIso8601String(),
                    'limit' => 20,
                    'offset' => 0,
                ]);

            if (!$response->successful()) {
                report(new \RuntimeException(
                    'No se pudo consultar el estado de pago en Mercado Pago. HTTP ' .
                    $response->status()
                ));

                return 'unknown';
            }

            $pagos = $response->json('results', []);

            if (!is_array($pagos)) {
                return 'unknown';
            }

            if (empty($pagos)) {
                return 'no_payment';
            }

            $estados = collect($pagos)
                ->pluck('status')
                ->filter(fn ($estado) => is_string($estado) && $estado !== '')
                ->unique()
                ->values();

            if ($estados->isEmpty()) {
                return 'unknown';
            }

            if ($estados->contains('approved')) {
                return 'approved';
            }

            if ($estados->contains(fn ($estado) => in_array(
                $estado,
                ['pending', 'in_process', 'authorized'],
                true
            ))) {
                return 'active';
            }

            if ($estados->every(fn ($estado) => in_array(
                $estado,
                ['rejected', 'cancelled', 'expired', 'refunded', 'charged_back'],
                true
            ))) {
                return 'final';
            }

            return 'unknown';
        } catch (Throwable $e) {
            report($e);

            return 'unknown';
        }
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

                    foreach ($reservas as $ref => $reserva) {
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
