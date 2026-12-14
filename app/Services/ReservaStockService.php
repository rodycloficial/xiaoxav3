<?php

namespace App\Services;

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
        array $idsVariantes,
        string $referencia,
        int $segundos = 300
    ): bool {
        $idsVariantes = array_values(array_unique(array_map('intval', $idsVariantes)));
        sort($idsVariantes);

        if (empty($idsVariantes) || trim($referencia) === '') {
            return false;
        }

        $reservadas = [];

        try {
            foreach ($idsVariantes as $idVariante) {
                if ($idVariante <= 0) {
                    $this->liberarVariantes($reservadas, $referencia);
                    return false;
                }

                $reservada = $this->mutex($idVariante)->block(15, function () use (
                    $idVariante,
                    $referencia,
                    $segundos
                ) {
                    $clave = $this->clave($idVariante);
                    $actual = Cache::get($clave);

                    if ($actual && ($actual['referencia'] ?? null) !== $referencia) {
                        $referenciaAnterior = $actual['referencia'] ?? null;

                        if (!$referenciaAnterior) {
                            return false;
                        }

                        $vence = (int) ($actual['reservada_hasta'] ?? 0);

                        if ($vence > now()->timestamp) {
                            return false;
                        }

                        $estado = $this->estadoPagoReferencia($referenciaAnterior);

                        if (in_array($estado, ['active', 'approved'], true)) {
                            Cache::put($clave, [
                                'referencia' => $referenciaAnterior,
                                'reservada_hasta' => now()
                                    ->addSeconds(self::DURACION_PAGO)
                                    ->timestamp,
                                'estado' => $estado,
                            ], now()->addSeconds(self::DURACION_DATOS));

                            return false;
                        }

                        if ($estado === 'unknown') {
                            return false;
                        }

                        if (!in_array($estado, ['final', 'no_payment'], true)) {
                            return false;
                        }

                        Cache::forget($clave);
                    }

                    Cache::put($clave, [
                        'referencia' => $referencia,
                        'reservada_hasta' => now()->addSeconds($segundos)->timestamp,
                        'estado' => 'reserved',
                    ], now()->addSeconds(self::DURACION_DATOS));

                    return true;
                });

                if (!$reservada) {
                    $this->liberarVariantes($reservadas, $referencia);
                    return false;
                }

                $reservadas[] = $idVariante;
            }

            return true;
        } catch (LockTimeoutException $e) {
            $this->liberarVariantes($reservadas, $referencia);

            return false;
        } catch (Throwable $e) {
            $this->liberarVariantes($reservadas, $referencia);

            throw $e;
        }
    }

    public function extenderVariantes(
        array $idsVariantes,
        string $referencia,
        int $segundos
    ): bool {
        $idsVariantes = array_values(array_unique(array_map('intval', $idsVariantes)));
        sort($idsVariantes);

        if (empty($idsVariantes) || trim($referencia) === '') {
            return false;
        }

        $extendidas = [];

        try {
            foreach ($idsVariantes as $idVariante) {
                if ($idVariante <= 0) {
                    return false;
                }

                $extendida = $this->mutex($idVariante)->block(15, function () use (
                    $idVariante,
                    $referencia,
                    $segundos
                ) {
                    $clave = $this->clave($idVariante);
                    $actual = Cache::get($clave);

                    if (($actual['referencia'] ?? null) !== $referencia) {
                        return false;
                    }

                    Cache::put($clave, [
                        'referencia' => $referencia,
                        'reservada_hasta' => now()->addSeconds($segundos)->timestamp,
                        'estado' => 'active',
                    ], now()->addSeconds(self::DURACION_DATOS));

                    return true;
                });

                if (!$extendida) {
                    return false;
                }

                $extendidas[] = $idVariante;
            }

            return count($extendidas) === count($idsVariantes);
        } catch (Throwable $e) {
            report($e);

            return false;
        }
    }

    public function liberarVariantes(array $idsVariantes, string $referencia): void
    {
        $idsVariantes = array_values(array_unique(array_map('intval', $idsVariantes)));
        sort($idsVariantes);

        foreach ($idsVariantes as $idVariante) {
            if ($idVariante <= 0) {
                continue;
            }

            try {
                $this->mutex($idVariante)->block(15, function () use (
                    $idVariante,
                    $referencia
                ) {
                    $clave = $this->clave($idVariante);
                    $actual = Cache::get($clave);

                    if (($actual['referencia'] ?? null) === $referencia) {
                        Cache::forget($clave);
                    }
                });
            } catch (Throwable $e) {
                report($e);
            }
        }
    }
}
