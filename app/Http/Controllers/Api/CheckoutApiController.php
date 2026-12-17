<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Controllers\PagoController;
use App\Models\Carrito;
use App\Models\Cupon;
use App\Models\Departamento;
use App\Models\Provincia;
use App\Models\Distrito;
use App\Services\ReservaStockService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use MercadoPago\MercadoPagoConfig;
use MercadoPago\Client\Preference\PreferenceClient;

class CheckoutApiController extends Controller
{
    private ReservaStockService $reservaStockService;

    private const MENSAJE_DISPONIBILIDAD =
        'Hay un producto en tu bolsa que ya no está disponible';

    public function __construct(ReservaStockService $reservaStockService)
    {
        $this->reservaStockService = $reservaStockService;
    }

    public function departamentos()
    {
        $departamentos = Departamento::orderBy('nombre_departamento')
            ->get([
                'id_departamento',
                'nombre_departamento',
            ]);

        return response()->json($departamentos);
    }

    public function provincias(int $id_departamento)
    {
        $provincias = Provincia::where('id_departamento', $id_departamento)
            ->orderBy('nombre_provincia')
            ->get([
                'id_provincia',
                'id_departamento',
                'nombre_provincia',
            ]);

        return response()->json($provincias);
    }

    public function distritos(int $id_provincia)
    {
        $distritos = Distrito::where('id_provincia', $id_provincia)
            ->orderBy('nombre_distrito')
            ->get([
                'id_distrito',
                'id_provincia',
                'nombre_distrito',
            ]);

        return response()->json($distritos);
    }

    public function crearPreferencia(Request $request)
    {
        $request->validate([
            'id_tipo_entrega' => 'required|integer|in:1,2',
            'id_tipo_documento' => 'required|integer|exists:tipo_documento,id_tipo_documento',
            'numero_documento' => 'required|string|max:20',
            'telefono' => 'required|string|max:20',
            'id_departamento' => [
                'required_if:id_tipo_entrega,2',
                'nullable',
                'integer',
                'exists:departamento,id_departamento',
            ],
            'id_provincia' => [
                'required_if:id_tipo_entrega,2',
                'nullable',
                'integer',
                'exists:provincia,id_provincia',
            ],
            'id_distrito' => [
                'required_if:id_tipo_entrega,2',
                'nullable',
                'integer',
                'exists:distrito,id_distrito',
            ],
            'codigo_cupon' => 'nullable|string|max:50',
            'variantes_checkout' => 'required|array|min:1',
            'variantes_checkout.*.id_variante' => 'required|integer|distinct',
            'variantes_checkout.*.cantidad' => 'required|integer|min:1',
        ]);

        $usuario = Auth::user();

        $idDepartamento = null;
        $idProvincia = null;
        $idDistrito = null;

        if ((int) $request->id_tipo_entrega === 2) {
            $idDepartamento = (int) $request->id_departamento;
            $idProvincia = (int) $request->id_provincia;
            $idDistrito = (int) $request->id_distrito;

            $provinciaValida = Provincia::where('id_provincia', $idProvincia)
                ->where('id_departamento', $idDepartamento)
                ->exists();

            if (!$provinciaValida) {
                return response()->json([
                    'success' => false,
                    'message' => 'La provincia seleccionada no pertenece al departamento indicado.',
                ], 422);
            }

            $distritoValido = Distrito::where('id_distrito', $idDistrito)
                ->where('id_provincia', $idProvincia)
                ->exists();

            if (!$distritoValido) {
                return response()->json([
                    'success' => false,
                    'message' => 'El distrito seleccionado no pertenece a la provincia indicada.',
                ], 422);
            }
        }

        $carrito = Carrito::with('detalles.variante.producto')
            ->where('id_usuario', $usuario->id_usuario)
            ->first();

        if (!$carrito || $carrito->detalles->isEmpty()) {
            return response()->json([
                'success' => false,
                'message' => 'Tu carrito está vacío.',
            ], 422);
        }

        $detallesPorVariante = $carrito->detalles->keyBy(
            fn ($detalle) => (int) $detalle->id_variante
        );

        $idsVariantesCheckout = collect($request->variantes_checkout)
            ->pluck('id_variante')
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();

        $stockDisponibleVariantes =
            $this->reservaStockService->obtenerStockDisponibleVariantes(
                $idsVariantesCheckout
            );

        $subtotal = 0;
        $items = [];
        $itemsHistoricos = [];
        $itemsReserva = [];

        foreach ($request->variantes_checkout as $varianteCheckout) {
            $idVariante = (int) $varianteCheckout['id_variante'];
            $cantidadEsperada = (int) $varianteCheckout['cantidad'];

            $detalle = $detallesPorVariante->get($idVariante);

            if (!$detalle) {
                return response()->json([
                    'success' => false,
                    'message' => self::MENSAJE_DISPONIBILIDAD,
                ], 409);
            }

            $variante = $detalle->variante;
            $producto = $variante?->producto;
            $cantidadActual = (int) $detalle->cantidad;

            $stockDisponible = (int) (
                $stockDisponibleVariantes[$idVariante] ?? 0
            );

            if (
                !$variante ||
                !$producto ||
                !$producto->estado_producto ||
                $cantidadActual !== $cantidadEsperada ||
                $cantidadActual <= 0 ||
                $stockDisponible < $cantidadEsperada
            ) {
                return response()->json([
                    'success' => false,
                    'message' => self::MENSAJE_DISPONIBILIDAD,
                ], 409);
            }

            $precio = round(
                (float) ($producto->precio_oferta ?? $producto->precio),
                2
            );

            $subtotal += $precio * $cantidadActual;

            $items[] = [
                'title' => 'Productos',
                'quantity' => $cantidadActual,
                'unit_price' => $precio,
                'currency_id' => 'PEN',
            ];

            $itemsHistoricos[] = [
                'id_variante' => $variante->id_variante,
                'nombre_producto' => $producto->nombre_producto,
                'talla' => $variante->talla,
                'color' => $variante->color,
                'sku' => $variante->sku,
                'cantidad' => $cantidadActual,
                'precio_unitario' => $precio,
            ];

            $itemsReserva[] = [
                'id_variante' => $idVariante,
                'cantidad' => $cantidadActual,
            ];
        }

        if (empty($items)) {
            return response()->json([
                'success' => false,
                'message' => 'No tienes productos disponibles para comprar.',
            ], 422);
        }

        foreach ($items as &$item) {
            $item['title'] = 'Productos';
        }

        unset($item);

        $subtotal = round($subtotal, 2);

        $descuento = 0;
        $idCupon = null;

        if ($request->filled('codigo_cupon')) {
            $cupon = Cupon::where(
                'codigo_cupon',
                strtoupper(trim($request->codigo_cupon))
            )->first();

            if ($cupon && $cupon->esValidoPara($usuario->id_usuario, $subtotal)) {
                $descuento = min(
                    round((float) $cupon->monto_cupon, 2),
                    $subtotal
                );

                $idCupon = $cupon->id_cupon;
            }
        }

        $total = round(max(0, $subtotal - $descuento), 2);

        if ($descuento > 0 && $subtotal > 0) {
            $factor = $total / $subtotal;
            $sumaAjustada = 0;
            $totalItems = count($items);

            foreach ($items as $i => &$item) {
                if ($i === $totalItems - 1) {
                    $precioRestante = round($total - $sumaAjustada, 2);
                    $cantidad = $item['quantity'];

                    $item['unit_price'] = round(
                        $precioRestante / $cantidad,
                        2
                    );
                } else {
                    $item['unit_price'] = round(
                        $item['unit_price'] * $factor,
                        2
                    );

                    $sumaAjustada += $item['unit_price'] * $item['quantity'];
                }
            }

            unset($item);
        }

        $referencia = 'CHK-' . $usuario->id_usuario . '-' . uniqid();

        $checkoutData = [
            'id_usuario' => $usuario->id_usuario,
            'subtotal' => $subtotal,
            'descuento' => $descuento,
            'id_cupon' => $idCupon,
            'total' => $total,
            'id_tipo_entrega' => (int) $request->id_tipo_entrega,
            'id_departamento' => $idDepartamento,
            'id_provincia' => $idProvincia,
            'id_distrito' => $idDistrito,
            'items' => $itemsHistoricos,
        ];

        $reservaExitosa = $this->reservaStockService->reservarVariantes(
            $itemsReserva,
            $referencia,
            300
        );

        if (!$reservaExitosa) {
            return response()->json([
                'success' => false,
                'message' => self::MENSAJE_DISPONIBILIDAD,
            ], 409);
        }

        try {
            Cache::put(
                "checkout:{$referencia}",
                $checkoutData,
                now()->addDays(4)
            );

            $token = config('services.mercadopago.access_token')
                ?: env('MP_ACCESS_TOKEN');

            if (!$token) {
                throw new \RuntimeException(
                    'No está configurado el token de Mercado Pago.'
                );
            }

            MercadoPagoConfig::setAccessToken($token);

            $client = new PreferenceClient();

            $inicioVigencia = now();
            $finVigencia = $inicioVigencia->copy()->addSeconds(300);

            $preferenceData = [
                'items' => $items,
                'payer' => [
                    'name' => $usuario->nombres,
                    'email' => $usuario->correo,
                ],
                'back_urls' => [
                    'success' => route('pago.exito'),
                    'failure' => route('pago.fallo'),
                    'pending' => route('pago.pendiente'),
                ],
                'notification_url' => route('pago.webhook'),
                'external_reference' => $referencia,
                'expires' => true,
                'expiration_date_from' => $inicioVigencia->format('Y-m-d\TH:i:sP'),
                'expiration_date_to' => $finVigencia->format('Y-m-d\TH:i:sP'),
                'payment_methods' => [
                    'installments' => 1,
                    'default_installments' => 1,
                ],
            ];

            $preference = $client->create($preferenceData);

            $checkoutData['preference_id'] = (string) $preference->id;
            $checkoutData['expires_at'] = $finVigencia->timestamp;

            Cache::put(
                "checkout:{$referencia}",
                $checkoutData,
                now()->addDays(4)
            );
        } catch (\Throwable $e) {
            $this->reservaStockService->liberarVariantes(
                $itemsReserva,
                $referencia
            );

            Cache::forget("checkout:{$referencia}");

            report($e);

            return response()->json([
                'success' => false,
                'message' => 'Error al crear la preferencia de pago.',
            ], 500);
        }

        $url = app()->environment('production')
            ? $preference->init_point
            : $preference->sandbox_init_point;

        return response()->json([
            'success' => true,
            'data' => [
                'referencia' => $referencia,
                'init_point' => $url,
            ],
        ]);
    }

    public function estadoPago(Request $request, string $referencia)
    {
        $usuario = Auth::user();

        if (!str_starts_with($referencia, 'CHK-' . $usuario->id_usuario . '-')) {
            return response()->json([
                'success' => false,
                'message' => 'Referencia inválida.',
            ], 403);
        }

        $completado = Cache::get("checkout-pagado:{$referencia}");

        if ($completado) {
            return response()->json([
                'success' => true,
                'data' => array_merge(
                    ['estado' => 'completado'],
                    $completado
                ),
            ]);
        }

        if (Cache::get("checkout-finalizado:{$referencia}")) {
            return response()->json([
                'success' => true,
                'data' => [
                    'estado' => 'finalizado',
                ],
            ]);
        }

        $checkout = Cache::get("checkout:{$referencia}");

        if (!$checkout) {
            return response()->json([
                'success' => true,
                'data' => [
                    'estado' => 'no_encontrado',
                ],
            ]);
        }

        $pagoController = app(PagoController::class);

        $pagoController->verificarYProcesarPagoAprobado(
            $referencia,
            $this->reservaStockService
        );

        $completado = Cache::get("checkout-pagado:{$referencia}");

        if ($completado) {
            return response()->json([
                'success' => true,
                'data' => array_merge(
                    ['estado' => 'completado'],
                    $completado
                ),
            ]);
        }

        if ($request->boolean('cancelar')) {
            try {
                $resultado = Cache::lock(
                    "checkout-procesar:{$referencia}",
                    120
                )->block(15, function () use ($referencia, $pagoController) {
                    $completado = Cache::get("checkout-pagado:{$referencia}");

                    if ($completado) {
                        return [
                            'estado' => 'completado',
                            'pedido' => $completado,
                        ];
                    }

                    if (Cache::get("checkout-finalizado:{$referencia}")) {
                        return [
                            'estado' => 'finalizado',
                        ];
                    }

                    $checkout = Cache::get("checkout:{$referencia}");

                    if (!$checkout) {
                        return [
                            'estado' => 'no_encontrado',
                        ];
                    }

                    $estadoMercadoPago = $pagoController
                        ->consultarEstadoPagosReferencia($referencia);

                    if (in_array(
                        $estadoMercadoPago,
                        ['sin_pago', 'finalizado'],
                        true
                    )) {
                        if (!$this->invalidarPreferenciaMercadoPago($checkout)) {
                            return [
                                'estado' => 'verificando',
                            ];
                        }

                        $itemsReserva = collect($checkout['items'] ?? [])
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

                        $this->reservaStockService->liberarVariantes(
                            $itemsReserva,
                            $referencia
                        );

                        Cache::put(
                            "checkout-finalizado:{$referencia}",
                            true,
                            now()->addDays(4)
                        );

                        Cache::forget("checkout:{$referencia}");

                        return [
                            'estado' => 'finalizado',
                        ];
                    }

                    return [
                        'estado' => match ($estadoMercadoPago) {
                            'pendiente' => 'pendiente',
                            default => 'verificando',
                        },
                    ];
                });

                if ($resultado['estado'] === 'completado') {
                    return response()->json([
                        'success' => true,
                        'data' => array_merge(
                            ['estado' => 'completado'],
                            $resultado['pedido']
                        ),
                    ]);
                }

                return response()->json([
                    'success' => true,
                    'data' => [
                        'estado' => $resultado['estado'],
                    ],
                ]);
            } catch (\Throwable $e) {
                report($e);

                return response()->json([
                    'success' => true,
                    'data' => [
                        'estado' => 'verificando',
                    ],
                ]);
            }
        }

        $estadoMercadoPago = $pagoController
            ->consultarEstadoPagosReferencia($referencia);

        $estado = match ($estadoMercadoPago) {
            'pendiente' => 'pendiente',
            'sin_pago' => 'sin_pago',
            'finalizado' => 'finalizado',
            default => 'verificando',
        };

        return response()->json([
            'success' => true,
            'data' => [
                'estado' => $estado,
            ],
        ]);
    }

    private function invalidarPreferenciaMercadoPago(array $checkout): bool
    {
        $preferenceId = $checkout['preference_id'] ?? null;
        $expiresAt = (int) ($checkout['expires_at'] ?? 0);

        if (!$preferenceId) {
            return false;
        }

        if ($expiresAt > 0 && $expiresAt <= now()->timestamp) {
            return true;
        }

        $token = config('services.mercadopago.access_token')
            ?: env('MP_ACCESS_TOKEN');

        if (!$token) {
            return false;
        }

        try {
            $response = Http::withToken($token)
                ->acceptJson()
                ->timeout(10)
                ->put(
                    'https://api.mercadopago.com/checkout/preferences/' .
                    urlencode((string) $preferenceId),
                    [
                        'expires' => true,
                        'expiration_date_to' => now()->format('Y-m-d\TH:i:sP'),
                    ]
                );

            if (!$response->successful()) {
                report(new \RuntimeException(
                    'No se pudo invalidar la preferencia de Mercado Pago. HTTP ' .
                    $response->status() . ': ' . $response->body()
                ));

                return false;
            }

            return true;
        } catch (\Throwable $e) {
            report($e);

            return false;
        }
    }
}
