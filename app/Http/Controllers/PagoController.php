<?php

namespace App\Http\Controllers;

use App\Models\Carrito;
use App\Models\Cupon;
use App\Models\CuponUsado;
use App\Models\DetallePedido;
use App\Models\Pedido;
use App\Models\Producto;
use App\Models\ProductoVariante;
use App\Services\ReservaStockService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use MercadoPago\MercadoPagoConfig;
use Illuminate\Support\Facades\Auth;
use MercadoPago\Client\Payment\PaymentClient;

class PagoController extends Controller
{
    public function exito(Request $request, ReservaStockService $reservas)
    {
        $pedido = null;

        if ($request->filled('payment_id') && $request->filled('external_reference')) {
            try {
                $token = config('services.mercadopago.access_token')
                    ?: env('MP_ACCESS_TOKEN');

                MercadoPagoConfig::setAccessToken($token);

                $client = new PaymentClient();
                $payment = $client->get($request->payment_id);

                $referencia = (string) $request->external_reference;

                if (
                    $payment->status === 'approved' &&
                    (string) $payment->external_reference === $referencia
                ) {
                    $data = Cache::get("checkout:{$referencia}");

                    $pedidoExistente = Pedido::where(
                        'payment_id',
                        (string) $payment->id
                    )->first();

                    if (
                        $data &&
                        !$this->pagoCoincideConCheckout($payment, $data)
                    ) {
                        Log::error('El pago aprobado no coincide con los datos del checkout.', [
                            'payment_id' => $payment->id,
                            'external_reference' => $referencia,
                            'transaction_amount' => $payment->transaction_amount ?? null,
                            'currency_id' => $payment->currency_id ?? null,
                            'checkout_total' => $data['total'] ?? null,
                        ]);
                    } elseif ($data || $pedidoExistente) {
                        $pedido = $this->crearPedidoSiNoExiste(
                            $referencia,
                            (string) $payment->id,
                            $reservas
                        );
                    }
                }
            } catch (\Throwable $e) {
                Log::error('Error verificando el pago desde la página de éxito.', [
                    'payment_id' => $request->payment_id,
                    'external_reference' => $request->external_reference,
                    'message' => $e->getMessage(),
                ]);
            }
        }

        return view('pagos.exito', compact('pedido'));
    }

    public function retorno(
        Request $request,
        ReservaStockService $reservas
    ) {
        $referencia = trim(
            (string) $request->query('external_reference', '')
        );

        $referenciasSesion = session()->get(
            'checkout_referencias_activas',
            []
        );

        Log::info('MP RETORNO: ingreso a la ruta de retorno.', [
            'url' => $request->fullUrl(),
            'external_reference_recibida' => $referencia ?: null,
            'id_usuario' => Auth::id(),
            'referencias_sesion' => $referenciasSesion,
        ]);

        if (
            $referencia === '' ||
            !str_starts_with(
                $referencia,
                'CHK-' . Auth::id() . '-'
            )
        ) {
            Log::warning('MP RETORNO: referencia vacía o no válida. Redirigiendo al carrito.', [
                'external_reference' => $referencia ?: null,
                'id_usuario' => Auth::id(),
                'referencias_sesion' => $referenciasSesion,
            ]);

            return redirect()->route('carrito.index');
        }

        $checkout = Cache::get("checkout:{$referencia}");

        Log::info('MP RETORNO: comprobación del checkout en caché.', [
            'external_reference' => $referencia,
            'checkout_en_cache' => !empty($checkout),
            'id_usuario_checkout' => $checkout['id_usuario'] ?? null,
            'id_usuario_actual' => Auth::id(),
        ]);

        if (
            !$checkout ||
            (int) ($checkout['id_usuario'] ?? 0) !== (int) Auth::id()
        ) {
            $checkoutPagado = Cache::get(
                "checkout-pagado:{$referencia}"
            );

            Log::warning('MP RETORNO: checkout no encontrado o no pertenece al usuario.', [
                'external_reference' => $referencia,
                'checkout_pagado_en_cache' => !empty($checkoutPagado),
                'id_pedido' => $checkoutPagado['id_pedido'] ?? null,
            ]);

            if (!empty($checkoutPagado['id_pedido'])) {
                Log::info('MP RETORNO: pedido pagado encontrado. Redirigiendo a pedidos.');

                return redirect()->route('perfil.index', [
                    'seccion' => 'pedidos',
                ]);
            }

            Log::info('MP RETORNO: redirigiendo al carrito por checkout no válido.');

            return redirect()->route('carrito.index');
        }

        $referencias = session()->get(
            'checkout_referencias_activas',
            []
        );

        if (!is_array($referencias)) {
            $referencias = [];
        }

        $referencias[] = $referencia;

        session()->put(
            'checkout_referencias_activas',
            array_values(array_unique($referencias))
        );

        Log::info('MP RETORNO: iniciando sincronización de reserva.', [
            'external_reference' => $referencia,
            'referencias_activas' => session()->get('checkout_referencias_activas', []),
        ]);

        $resultado = $this->sincronizarReserva(
            $request,
            $reservas
        )->getData(true);

        Log::info('MP RETORNO: resultado de sincronización.', [
            'external_reference' => $referencia,
            'resultado' => $resultado,
        ]);

        if (!empty($resultado['redirect_url'])) {
            Log::info('MP RETORNO: redirección mediante redirect_url.', [
                'external_reference' => $referencia,
                'redirect_url' => $resultado['redirect_url'],
            ]);

            return redirect()->to($resultado['redirect_url']);
        }

        if (!empty($resultado['recargar'])) {
            Log::info('MP RETORNO: redirección a pedidos por resultado recargar.', [
                'external_reference' => $referencia,
            ]);

            return redirect()->route('perfil.index', [
                'seccion' => 'pedidos',
            ]);
        }

        Log::info('MP RETORNO: redirección final a checkout.', [
            'external_reference' => $referencia,
        ]);

        return redirect()->route('checkout.index');
    }

    public function fallo(Request $request, ReservaStockService $reservas)
    {
        $this->procesarRetornoMercadoPago(
            $request,
            'fallo'
        );

        return view('pagos.fallo');
    }

    public function pendiente(Request $request, ReservaStockService $reservas)
    {
        $this->procesarRetornoMercadoPago(
            $request,
            'pendiente'
        );

        return view('pagos.pendiente');
    }

    public function sincronizarReserva(
        Request $request,
        ReservaStockService $reservas
    ) {
        $referencias = session()->get(
            'checkout_referencias_activas',
            []
        );

        if (!is_array($referencias) || empty($referencias)) {
            return response()->json([
                'ok' => true,
                'recargar' => false,
            ]);
        }

        $referenciasRestantes = [];
        $recargar = false;
        $volverCheckout = false;
        $snapshotRestaurado = [];

        foreach (array_unique($referencias) as $referencia) {
            if (!is_string($referencia)) {
                continue;
            }

            $referencia = trim($referencia);

            if (
                $referencia === '' ||
                !str_starts_with(
                    $referencia,
                    'CHK-' . Auth::id() . '-'
                )
            ) {
                continue;
            }

            $checkoutPagado = Cache::get(
                "checkout-pagado:{$referencia}"
            );

            if (!empty($checkoutPagado['id_pedido'])) {
                $recargar = true;
                continue;
            }

            $checkout = Cache::get("checkout:{$referencia}");

            if (
                !$checkout ||
                (int) ($checkout['id_usuario'] ?? 0) !== (int) Auth::id() ||
                empty($checkout['items']) ||
                !is_array($checkout['items'])
            ) {
                $referenciasRestantes[] = $referencia;
                continue;
            }

            $itemsReserva = collect($checkout['items'])
                ->map(function ($item) {
                    return [
                        'id_variante' => (int) ($item['id_variante'] ?? 0),
                        'cantidad' => (int) ($item['cantidad'] ?? 0),
                    ];
                })
                ->filter(function ($item) {
                    return $item['id_variante'] > 0
                        && $item['cantidad'] > 0;
                })
                ->values()
                ->all();

            if (empty($itemsReserva)) {
                $referenciasRestantes[] = $referencia;
                continue;
            }

            $pedidoProcesado = $this->verificarYProcesarPagoAprobado(
                $referencia,
                $reservas
            );

            if ($pedidoProcesado) {
                $recargar = true;
                continue;
            }

            $estado = $reservas->estadoPagoReferencia($referencia);

            if (in_array($estado, ['active', 'approved'], true)) {
                $reservada = $reservas->extenderVariantes(
                    $itemsReserva,
                    $referencia,
                    259200
                );

                if (!$reservada) {
                    $reservada = $reservas->reservarVariantes(
                        $itemsReserva,
                        $referencia,
                        259200
                    );
                }

                if (!$reservada) {
                    Log::warning(
                        'No se pudo extender o recuperar una reserva con un pago activo o aprobado.',
                        [
                            'external_reference' => $referencia,
                            'estado' => $estado,
                            'id_usuario' => Auth::id(),
                        ]
                    );
                }

                $referenciasRestantes[] = $referencia;
                continue;
            }

            if (in_array($estado, ['final', 'no_payment'], true)) {
                $reservas->liberarVariantes(
                    $itemsReserva,
                    $referencia
                );

                $snapshotRestaurado = collect($itemsReserva)
                    ->pluck('id_variante')
                    ->unique()
                    ->values()
                    ->all();

                $volverCheckout = true;

                Log::info(
                    'Reserva liberada después de verificar el estado de todos los pagos al regresar a Xiaoxa.',
                    [
                        'external_reference' => $referencia,
                        'estado' => $estado,
                        'id_usuario' => Auth::id(),
                        'items' => $itemsReserva,
                    ]
                );

                continue;
            }

            $referenciasRestantes[] = $referencia;
        }

        session()->put(
            'checkout_referencias_activas',
            array_values(array_unique($referenciasRestantes))
        );

        if ($volverCheckout && !empty($snapshotRestaurado)) {
            session()->put(
                'checkout_snapshot_disponibles',
                $snapshotRestaurado
            );
        }

        $redirigirCheckout = $volverCheckout
            && empty($referenciasRestantes)
            && !empty($snapshotRestaurado);

        return response()->json([
            'ok' => true,
            'recargar' => $recargar,
            'redirect_url' => $redirigirCheckout
                ? route('checkout.index')
                : null,
        ]);
    }

    private function procesarRetornoMercadoPago(
        Request $request,
        string $origen
    ): void {
        $referencia = (string) $request->input('external_reference', '');

        if (!str_starts_with($referencia, 'CHK-')) {
            return;
        }

        $estado = $this->consultarEstadoPagosReferencia($referencia);

        Log::info('Se verificó el estado de los pagos al regresar de Mercado Pago.', [
            'external_reference' => $referencia,
            'origen' => $origen,
            'estado' => $estado,
            'reserva_conservada' => true,
        ]);
    }

    public function verificarYProcesarPagoAprobado(
        string $referencia,
        ReservaStockService $reservas
    ): ?array {
        if (!str_starts_with($referencia, 'CHK-')) {
            return null;
        }

        $checkout = Cache::get("checkout:{$referencia}");

        if (
            !$checkout ||
            empty($checkout['items']) ||
            !is_array($checkout['items'])
        ) {
            return null;
        }

        $token = config('services.mercadopago.access_token')
            ?: env('MP_ACCESS_TOKEN');

        if (!$token) {
            Log::error('No se pudo verificar el pago porque falta el token de Mercado Pago.', [
                'external_reference' => $referencia,
            ]);

            return null;
        }

        try {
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
                    'limit' => 20,
                    'offset' => 0,
                ]);

            if (!$response->successful()) {
                Log::warning('No se pudo consultar el pago en Mercado Pago desde el estado del checkout.', [
                    'external_reference' => $referencia,
                    'http_status' => $response->status(),
                    'response' => $response->body(),
                ]);

                return null;
            }

            $pagos = $response->json('results');

            if (!is_array($pagos) || empty($pagos)) {
                return null;
            }

            MercadoPagoConfig::setAccessToken($token);

            $client = new PaymentClient();

            foreach ($pagos as $pagoEncontrado) {
                if (
                    !is_array($pagoEncontrado) ||
                    ($pagoEncontrado['status'] ?? null) !== 'approved' ||
                    empty($pagoEncontrado['id'])
                ) {
                    continue;
                }

                $payment = $client->get($pagoEncontrado['id']);

                if (
                    $payment->status !== 'approved' ||
                    (string) $payment->external_reference !== $referencia
                ) {
                    continue;
                }

                if (!$this->pagoCoincideConCheckout($payment, $checkout)) {
                    Log::error('El pago aprobado encontrado durante la consulta de estado no coincide con el checkout.', [
                        'payment_id' => $payment->id,
                        'external_reference' => $referencia,
                        'transaction_amount' => $payment->transaction_amount ?? null,
                        'currency_id' => $payment->currency_id ?? null,
                        'checkout_total' => $checkout['total'] ?? null,
                    ]);

                    continue;
                }

                $pedido = $this->crearPedidoSiNoExiste(
                    $referencia,
                    (string) $payment->id,
                    $reservas
                );

                if (!$pedido) {
                    Log::error('Se encontró un pago aprobado al consultar el estado, pero no se pudo crear el pedido.', [
                        'payment_id' => $payment->id,
                        'external_reference' => $referencia,
                    ]);

                    return null;
                }

                return [
                    'id_pedido' => $pedido->id_pedido,
                    'numero_pedido' => $pedido->numero_pedido,
                    'total_pedido' => (float) $pedido->total_pedido,
                    'estado_pedido' => $pedido->estado_pedido,
                    'payment_id' => (string) $payment->id,
                ];
            }

            return null;
        } catch (\Throwable $e) {
            Log::error('Error buscando un pago aprobado desde el estado del checkout.', [
                'external_reference' => $referencia,
                'message' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]);

            return null;
        }
    }

    public function consultarEstadoPagosReferencia(string $referencia): string
    {
        $checkout = Cache::get("checkout:{$referencia}");

        if (
            !$checkout ||
            empty($checkout['items']) ||
            !is_array($checkout['items'])
        ) {
            return 'unknown';
        }

        $token = config('services.mercadopago.access_token')
            ?: env('MP_ACCESS_TOKEN');

        if (!$token) {
            return 'unknown';
        }

        try {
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
                    'limit' => 50,
                    'offset' => 0,
                ]);

            if (!$response->successful()) {
                Log::warning('No se pudo consultar el estado de los intentos de pago.', [
                    'external_reference' => $referencia,
                    'http_status' => $response->status(),
                ]);

                return 'unknown';
            }

            $pagos = $response->json('results');

            if (!is_array($pagos)) {
                return 'unknown';
            }

            if (empty($pagos)) {
                return 'sin_pago';
            }

            $hayPendiente = false;
            $hayFinalizado = false;

            foreach ($pagos as $pago) {
                if (!is_array($pago)) {
                    return 'unknown';
                }

                if (
                    (string) ($pago['external_reference'] ?? '') !== $referencia
                ) {
                    continue;
                }

                $estado = $pago['status'] ?? null;

                if ($estado === 'approved') {
                    return 'approved';
                }

                if (in_array($estado, [
                    'pending',
                    'in_process',
                    'authorized',
                ], true)) {
                    $hayPendiente = true;
                    continue;
                }

                if (in_array($estado, [
                    'rejected',
                    'cancelled',
                    'expired',
                ], true)) {
                    $hayFinalizado = true;
                    continue;
                }

                return 'unknown';
            }

            if ($hayPendiente) {
                return 'pendiente';
            }

            if ($hayFinalizado) {
                return 'finalizado';
            }

            return 'sin_pago';
        } catch (\Throwable $e) {
            Log::warning('Error consultando los intentos de pago en Mercado Pago.', [
                'external_reference' => $referencia,
                'message' => $e->getMessage(),
            ]);

            return 'unknown';
        }
    }

    public function webhook(Request $request, ReservaStockService $reservas)
    {
        $paymentId = $request->input('data.id') ?? $request->input('id');

        if (!$paymentId) {
            return response()->json(['status' => 'ignored'], 200);
        }

        $token = config('services.mercadopago.access_token')
            ?: env('MP_ACCESS_TOKEN');

        if (!$token) {
            Log::error('No se pudo procesar la notificación de Mercado Pago porque falta el token.');

            return response()->json(['status' => 'configuration_error'], 500);
        }

        try {
            $response = Http::withToken($token)
                ->acceptJson()
                ->timeout(15)
                ->get('https://api.mercadopago.com/v1/payments/' . urlencode((string) $paymentId));

            if ($response->status() === 404 || $response->status() === 400) {
                Log::warning('Se recibió una notificación de Mercado Pago con un identificador de pago que no pudo recuperarse.', [
                    'payment_id' => $paymentId,
                    'http_status' => $response->status(),
                    'response' => $response->json(),
                ]);

                return response()->json(['status' => 'payment_not_found'], 200);
            }

            if (!$response->successful()) {
                Log::error('Mercado Pago no pudo responder la consulta del pago recibido por webhook.', [
                    'payment_id' => $paymentId,
                    'http_status' => $response->status(),
                    'response' => $response->body(),
                ]);

                return response()->json(['status' => 'payment_api_error'], 500);
            }

            $paymentData = $response->json();

            if (!is_array($paymentData) || empty($paymentData['id'])) {
                Log::error('Mercado Pago devolvió una respuesta de pago inválida.', [
                    'payment_id' => $paymentId,
                    'response' => $response->body(),
                ]);

                return response()->json(['status' => 'invalid_payment_response'], 500);
            }

            $payment = json_decode(json_encode($paymentData));

            $referencia = $payment->external_reference ?? null;

            if (!$referencia) {
                return response()->json(['status' => 'ignored'], 200);
            }

            $referencia = (string) $referencia;
            $data = Cache::get("checkout:{$referencia}");

            $pedidoExistente = Pedido::where(
                'payment_id',
                (string) $payment->id
            )->first();

            if (!$data && !$pedidoExistente) {
                Log::warning('No se encontraron datos del checkout para la notificación de Mercado Pago.', [
                    'payment_id' => $payment->id,
                    'external_reference' => $referencia,
                    'status' => $payment->status ?? null,
                ]);

                return response()->json(['status' => 'checkout_data_missing'], 500);
            }

            if (
                $data &&
                !$this->pagoCoincideConCheckout($payment, $data)
            ) {
                Log::error('El pago notificado no coincide con el importe o moneda del checkout.', [
                    'payment_id' => $payment->id,
                    'external_reference' => $referencia,
                    'status' => $payment->status,
                    'transaction_amount' => $payment->transaction_amount ?? null,
                    'currency_id' => $payment->currency_id ?? null,
                    'checkout_total' => $data['total'] ?? null,
                ]);

                return response()->json(['status' => 'payment_data_mismatch'], 400);
            }

            $itemsReserva = collect($data['items'] ?? [])
                ->map(function ($item) {
                    return [
                        'id_variante' => (int) ($item['id_variante'] ?? 0),
                        'cantidad' => (int) ($item['cantidad'] ?? 0),
                    ];
                })
                ->filter(function ($item) {
                    return $item['id_variante'] > 0 && $item['cantidad'] > 0;
                })
                ->values()
                ->all();

            if ($payment->status === 'approved') {
                $pedido = $this->crearPedidoSiNoExiste(
                    $referencia,
                    (string) $payment->id,
                    $reservas
                );

                if (!$pedido) {
                    Log::error('Mercado Pago aprobó el pago, pero no se pudo crear el pedido.', [
                        'payment_id' => $payment->id,
                        'external_reference' => $referencia,
                    ]);

                    return response()->json(['status' => 'order_pending'], 500);
                }

                return response()->json(['status' => 'ok'], 200);
            }

            if (in_array(
                $payment->status,
                ['pending', 'in_process', 'authorized'],
                true
            )) {
                if (!$itemsReserva) {
                    return response()->json(['status' => 'checkout_data_missing'], 500);
                }

                $reservada = $reservas->extenderVariantes(
                    $itemsReserva,
                    $referencia,
                    259200
                );

                if (!$reservada) {
                    $reservada = $reservas->reservarVariantes(
                        $itemsReserva,
                        $referencia,
                        259200
                    );
                }

                if (!$reservada) {
                    Log::warning('No se pudo mantener la reserva de un pago pendiente.', [
                        'payment_id' => $payment->id,
                        'status' => $payment->status,
                        'external_reference' => $referencia,
                        'items' => $itemsReserva,
                    ]);

                    return response()->json(['status' => 'reservation_conflict'], 500);
                }

                Log::info('Reserva de stock mantenida por pago pendiente o en proceso.', [
                    'payment_id' => $payment->id,
                    'status' => $payment->status,
                    'external_reference' => $referencia,
                    'items' => $itemsReserva,
                ]);

                return response()->json(['status' => 'ok'], 200);
            }

            if (in_array(
                $payment->status,
                ['rejected', 'cancelled', 'expired'],
                true
            )) {
                $estadoGeneral = $reservas->estadoPagoReferencia($referencia);

                if ($estadoGeneral === 'unknown') {
                    Log::warning('No se pudo comprobar el estado de todos los pagos de la referencia.', [
                        'payment_id' => $payment->id,
                        'external_reference' => $referencia,
                    ]);

                    return response()->json([
                        'status' => 'payment_status_unavailable',
                    ], 500);
                }

                if (in_array($estadoGeneral, ['active', 'approved'], true)) {
                    return response()->json([
                        'status' => 'another_payment_is_active',
                    ], 200);
                }

                if (!in_array($estadoGeneral, ['final', 'no_payment'], true)) {
                    return response()->json([
                        'status' => 'payment_status_unavailable',
                    ], 500);
                }

                Log::info('El intento de pago terminó sin aprobación. La reserva se conservará hasta que venza su plazo para permitir posibles reintentos.', [
                    'payment_id' => $payment->id,
                    'status' => $payment->status,
                    'estado_general' => $estadoGeneral,
                    'external_reference' => $referencia,
                    'items' => $itemsReserva,
                ]);

                return response()->json([
                    'status' => 'payment_final_waiting_reservation_expiry',
                ], 200);
            }

            return response()->json(['status' => 'ignored'], 200);

        } catch (\Throwable $e) {
            Log::error('Error procesando la notificación de Mercado Pago.', [
                'payment_id' => $paymentId,
                'message' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]);

            return response()->json(['status' => 'error'], 500);
        }
    }

    private function pagoCoincideConCheckout($payment, array $data): bool
    {
        if (
            !isset($payment->transaction_amount) ||
            !isset($payment->currency_id) ||
            !isset($data['total'])
        ) {
            return false;
        }

        $importePago = round((float) $payment->transaction_amount, 2);
        $importeCheckout = round((float) $data['total'], 2);

        return abs($importePago - $importeCheckout) < 0.01
            && $payment->currency_id === 'PEN';
    }

    private function crearPedidoSiNoExiste(
        string $referencia,
        string $paymentId,
        ReservaStockService $reservas
    ): ?Pedido {
        try {
            return Cache::lock("checkout-procesar:{$referencia}", 120)
                ->block(15, function () use ($referencia, $paymentId, $reservas) {
                    $pedidoPagado = Cache::get("checkout-pagado:{$referencia}");

                    if (!empty($pedidoPagado['id_pedido'])) {
                        $pedido = Pedido::with('detalles')
                            ->find($pedidoPagado['id_pedido']);

                        if ($pedido) {
                            if (
                                !empty($pedido->payment_id) &&
                                (string) $pedido->payment_id !== $paymentId
                            ) {
                                Log::warning('Se detectó otro pago aprobado para una referencia que ya tiene un pedido.', [
                                    'referencia' => $referencia,
                                    'payment_id_nuevo' => $paymentId,
                                    'payment_id_pedido' => $pedido->payment_id,
                                    'pedido_id' => $pedido->id_pedido,
                                ]);
                            }

                            return $pedido;
                        }
                    }

                    $existente = Pedido::with('detalles')
                        ->where('payment_id', $paymentId)
                        ->first();

                    if ($existente) {
                        $this->marcarComoCompletado($referencia, $existente);

                        $data = Cache::get("checkout:{$referencia}");

                        $reservas->liberarVariantes(
                            $data['items'] ?? [],
                            $referencia
                        );

                        Cache::forget("checkout:{$referencia}");

                        return $existente;
                    }

                    $data = Cache::get("checkout:{$referencia}");

                    if (
                        !$data ||
                        empty($data['items']) ||
                        !is_array($data['items'])
                    ) {
                        Log::warning('No se encontraron datos válidos del checkout en Cache.', [
                            'referencia' => $referencia,
                            'payment_id' => $paymentId,
                        ]);

                        return null;
                    }

                    $pedido = DB::transaction(function () use ($data, $paymentId) {
                        $existe = Pedido::where('payment_id', $paymentId)->first();

                        if ($existe) {
                            return $existe;
                        }

                        $variantes = [];
                        $idsVariantes = [];

                        foreach ($data['items'] as $item) {
                            $idVariante = (int) ($item['id_variante'] ?? 0);
                            $cantidad = (int) ($item['cantidad'] ?? 0);

                            if ($idVariante <= 0 || $cantidad <= 0) {
                                throw new \Exception('Los datos de un producto del checkout no son válidos.');
                            }

                            $variante = ProductoVariante::lockForUpdate()
                                ->find($idVariante);

                            if (!$variante) {
                                throw new \Exception(
                                    "No se encontró la variante {$idVariante}."
                                );
                            }

                            $producto = Producto::lockForUpdate()
                                ->find($variante->id_producto);

                            if (
                                !$producto ||
                                !$producto->estado_producto ||
                                (int) $variante->stock < $cantidad
                            ) {
                                throw new \Exception(
                                    "Producto no disponible o stock insuficiente para la variante {$idVariante}."
                                );
                            }

                            $variantes[$idVariante] = [
                                'variante' => $variante,
                                'producto' => $producto,
                            ];

                            $idsVariantes[] = $idVariante;
                        }

                        $cupon = null;

                        if (!empty($data['id_cupon'])) {
                            $cupon = Cupon::lockForUpdate()
                                ->find($data['id_cupon']);

                            if (!$cupon) {
                                throw new \Exception('No se encontró el cupón del checkout.');
                            }

                            $cuponYaUsado = CuponUsado::where('id_cupon', $cupon->id_cupon)
                                ->where('id_usuario', $data['id_usuario'])
                                ->exists();

                            if ($cuponYaUsado) {
                                throw new \Exception(
                                    'El usuario ya utilizó este cupón en otro pedido.'
                                );
                            }
                        }

                        $pedido = Pedido::create([
                            'numero_pedido' => $this->generarNumeroPedido(),
                            'fecha_pedido' => now(),
                            'subtotal' => $data['subtotal'],
                            'descuento' => $data['descuento'] ?? 0,
                            'total_pedido' => $data['total'],
                            'estado_pedido' => 'Pendiente',
                            'payment_id' => $paymentId,
                            'id_usuario' => $data['id_usuario'],
                            'id_cupon' => $data['id_cupon'] ?? null,
                            'id_tipo_entrega' => $data['id_tipo_entrega'],
                            'id_departamento' => $data['id_departamento'] ?? null,
                            'id_provincia' => $data['id_provincia'] ?? null,
                            'id_distrito' => $data['id_distrito'] ?? null,
                            'direccion_entrega' => null,
                            'tiempo_entrega' => null,
                        ]);

                        foreach ($data['items'] as $item) {
                            $idVariante = (int) $item['id_variante'];

                            $variante = $variantes[$idVariante]['variante'];

                            $cantidad = (int) $item['cantidad'];
                            $precio = (float) $item['precio_unitario'];

                            DetallePedido::create([
                                'id_pedido' => $pedido->id_pedido,
                                'id_variante' => $variante->id_variante,
                                'nombre_producto' => $item['nombre_producto'] ?? $variantes[$idVariante]['producto']->nombre_producto,
                                'talla' => $item['talla'] ?? $variante->talla,
                                'color' => $item['color'] ?? $variante->color,
                                'sku' => $item['sku'] ?? $variante->sku,
                                'cantidad' => $cantidad,
                                'precio_unitario' => $precio,
                                'subtotal' => round($precio * $cantidad, 2),
                            ]);

                            $variante->decrement('stock', $cantidad);
                        }

                        if ($cupon) {
                            CuponUsado::create([
                                'id_cupon' => $cupon->id_cupon,
                                'id_usuario' => $data['id_usuario'],
                                'id_pedido' => $pedido->id_pedido,
                                'usado_en' => now(),
                            ]);
                        }

                        $carrito = Carrito::where('id_usuario', $data['id_usuario'])
                            ->lockForUpdate()
                            ->first();

                        if ($carrito) {
                            $carrito->detalles()
                                ->whereIn('id_variante', $idsVariantes)
                                ->delete();
                        }

                        return $pedido;
                    });

                    Cache::put("checkout-pagado:{$referencia}", [
                        'id_pedido' => $pedido->id_pedido,
                        'numero_pedido' => $pedido->numero_pedido,
                        'total_pedido' => (float) $pedido->total_pedido,
                        'estado_pedido' => $pedido->estado_pedido,
                        'payment_id' => $paymentId,
                    ], now()->addDays(4));

                    $reservas->liberarVariantes(
                        $data['items'],
                        $referencia
                    );

                    Cache::forget("checkout:{$referencia}");

                    Log::info('Pedido creado correctamente después de confirmar el pago.', [
                        'pedido_id' => $pedido->id_pedido,
                        'numero_pedido' => $pedido->numero_pedido,
                        'payment_id' => $paymentId,
                        'referencia' => $referencia,
                    ]);

                    return $pedido->load('detalles');
                });
        } catch (\Throwable $e) {
            Log::error('Error al crear pedido después del pago.', [
                'referencia' => $referencia,
                'payment_id' => $paymentId,
                'message' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]);

            return null;
        }
    }

    private function marcarComoCompletado(string $referencia, Pedido $pedido): void
    {
        Cache::put("checkout-pagado:{$referencia}", [
            'id_pedido' => $pedido->id_pedido,
            'numero_pedido' => $pedido->numero_pedido,
            'total_pedido' => (float) $pedido->total_pedido,
            'estado_pedido' => $pedido->estado_pedido,
            'payment_id' => $pedido->payment_id,
        ], now()->addDays(4));
    }

    private function generarNumeroPedido(): string
    {
        $prefijo = 'XIA-';

        $ultimo = Pedido::where('numero_pedido', 'like', $prefijo . '%')
            ->orderByDesc('id_pedido')
            ->lockForUpdate()
            ->value('numero_pedido');

        $siguiente = $ultimo
            ? ((int) str_replace($prefijo, '', $ultimo)) + 1
            : 10001;

        return $prefijo . $siguiente;
    }
}
