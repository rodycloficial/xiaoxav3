<?php

namespace App\Http\Controllers;

use App\Models\Carrito;
use App\Models\TipoEntrega;
use App\Models\TipoDocumento;
use App\Models\Departamento;
use App\Models\Provincia;
use App\Models\Distrito;
use App\Models\DetalleCarrito;
use App\Services\ReservaStockService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use MercadoPago\MercadoPagoConfig;
use MercadoPago\Client\Preference\PreferenceClient;

class CheckoutController extends Controller
{
    private function obtenerDetallesDisponibles(
        Carrito $carrito,
        ReservaStockService $reservas
    ) {
        $detallesValidos = $carrito->detalles->filter(function ($detalle) {
            return $detalle->variante
                && $detalle->variante->producto;
        })->values();

        if ($detallesValidos->isEmpty()) {
            return collect();
        }

        $idsVariantes = $detallesValidos
            ->pluck('id_variante')
            ->unique()
            ->values()
            ->all();

        $stocksDisponibles = $reservas->obtenerStockDisponibleVariantes(
            $idsVariantes
        );

        return $detallesValidos->filter(function ($detalle) use (
            $stocksDisponibles
        ) {
            $producto = $detalle->variante->producto;
            $idVariante = $detalle->variante->id_variante;

            $stockDisponible = max(
                0,
                (int) ($stocksDisponibles[$idVariante] ?? 0)
            );

            return (int) $producto->estado_producto === 1
                && $stockDisponible >= (int) $detalle->cantidad;
        })->values();
    }

    private function ajustarCantidadesAlStockDisponible(
        Carrito $carrito,
        ReservaStockService $reservas
    ) {
        $detallesValidos = $carrito->detalles->filter(function ($detalle) {
            return $detalle->variante
                && $detalle->variante->producto;
        })->values();

        if ($detallesValidos->isEmpty()) {
            return;
        }

        $idsVariantes = $detallesValidos
            ->pluck('id_variante')
            ->unique()
            ->values()
            ->all();

        $stocksDisponibles = $reservas->obtenerStockDisponibleVariantes(
            $idsVariantes
        );

        foreach ($detallesValidos as $detalle) {
            $producto = $detalle->variante->producto;
            $idVariante = (int) $detalle->id_variante;

            if ((int) $producto->estado_producto !== 1) {
                continue;
            }

            $stockDisponible = max(
                0,
                (int) ($stocksDisponibles[$idVariante] ?? 0)
            );

            if (
                $stockDisponible > 0 &&
                (int) $detalle->cantidad > $stockDisponible
            ) {
                $detalle->cantidad = $stockDisponible;
                $detalle->save();
            }
        }

        $carrito->load('detalles.variante.producto');
    }

    private function hayVariantesSnapshotNoDisponibles(
        Carrito $carrito,
        array $idsSnapshot,
        ReservaStockService $reservas
    ): bool {
        $idsSnapshot = collect($idsSnapshot)
            ->map(fn ($id) => (int) $id)
            ->filter(fn ($id) => $id > 0)
            ->unique()
            ->values();

        if ($idsSnapshot->isEmpty()) {
            return false;
        }

        $detallesSnapshot = $carrito->detalles->filter(
            fn ($detalle) => $idsSnapshot->contains(
                (int) $detalle->id_variante
            )
        );

        if ($detallesSnapshot->count() !== $idsSnapshot->count()) {
            return true;
        }

        $idsVariantes = $detallesSnapshot
            ->pluck('id_variante')
            ->unique()
            ->values()
            ->all();

        $stocksDisponibles = $reservas->obtenerStockDisponibleVariantes(
            $idsVariantes
        );

        foreach ($detallesSnapshot as $detalle) {
            $variante = $detalle->variante;

            if (!$variante || !$variante->producto) {
                return true;
            }

            $producto = $variante->producto;

            $stockDisponible = max(
                0,
                (int) ($stocksDisponibles[$variante->id_variante] ?? 0)
            );

            if (
                (int) $producto->estado_producto !== 1 ||
                $stockDisponible < (int) $detalle->cantidad
            ) {
                return true;
            }
        }

        return false;
    }

    public function verificarDisponibilidad(
        Request $request,
        ReservaStockService $reservas
    ) {
        $request->validate([
            'snapshot' => 'required|string',
        ]);

        try {
            $idsSnapshot = json_decode(
                Crypt::decryptString($request->input('snapshot')),
                true,
                512,
                JSON_THROW_ON_ERROR
            );
        } catch (\Throwable $e) {
            return redirect()->route('carrito.index')
                ->with(
                    'error',
                    'No se pudo comprobar la disponibilidad. Inténtalo nuevamente.'
                );
        }

        if (
            !is_array($idsSnapshot) ||
            collect($idsSnapshot)->contains(
                fn ($id) => !is_numeric($id) || (int) $id <= 0
            )
        ) {
            return redirect()->route('carrito.index')
                ->with(
                    'error',
                    'No se pudo comprobar la disponibilidad. Inténtalo nuevamente.'
                );
        }

        $idsSnapshot = collect($idsSnapshot)
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values();

        $carrito = Carrito::with('detalles.variante.producto')
            ->where('id_usuario', Auth::id())
            ->first();

        if (!$carrito) {
            return redirect()->route('carrito.index')
                ->with(
                    'error',
                    'No tienes productos disponibles para comprar.'
                );
        }

        if ($this->hayVariantesSnapshotNoDisponibles(
            $carrito,
            $idsSnapshot->all(),
            $reservas
        )) {
            session()->forget('checkout_snapshot_disponibles');

            return redirect()->route('carrito.index')
                ->with(
                    'error',
                    'Hay un producto que ya no está disponible'
                );
        }

        $this->ajustarCantidadesAlStockDisponible(
            $carrito,
            $reservas
        );

        $detallesDisponibles = $this->obtenerDetallesDisponibles(
            $carrito,
            $reservas
        );

        if ($detallesDisponibles->isEmpty()) {
            session()->forget('checkout_snapshot_disponibles');

            return redirect()->route('carrito.index')
                ->with(
                    'error',
                    'No tienes productos disponibles para comprar.'
                );
        }

        $idsDisponibles = $detallesDisponibles
            ->pluck('id_variante')
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();

        session()->put(
            'checkout_snapshot_disponibles',
            $idsDisponibles
        );

        return redirect()->route('checkout.index');
    }

    public function index(
        Request $request,
        ReservaStockService $reservas
    ) {
        $referenciasActivas = session()->get(
            'checkout_referencias_activas',
            []
        );

        if (
            is_array($referenciasActivas) &&
            !empty($referenciasActivas)
        ) {
            $resultado = app(PagoController::class)
                ->sincronizarReserva($request, $reservas)
                ->getData(true);

            if (!empty($resultado['recargar'])) {
                return redirect()->route('perfil.index', [
                    'seccion' => 'pedidos',
                ]);
            }
        }

        if (session()->has('carrito')) {
            $carrito = Carrito::firstOrCreate([
                'id_usuario' => Auth::id(),
            ]);

            foreach (session('carrito') as $idVariante => $item) {
                DetalleCarrito::updateOrCreate(
                    [
                        'id_carrito' => $carrito->id_carrito,
                        'id_variante' => $idVariante,
                    ],
                    ['cantidad' => $item['cantidad']]
                );
            }

            session()->forget('carrito');
        }

        $carrito = Carrito::with('detalles.variante.producto')
            ->where('id_usuario', Auth::id())
            ->first();

        if (!$carrito) {
            session()->forget('checkout_snapshot_disponibles');

            return redirect()->route('carrito.index')
                ->with(
                    'error',
                    'No tienes productos disponibles para comprar.'
                );
        }

        $snapshot = session()->get('checkout_snapshot_disponibles');

        if (
            !is_array($snapshot) ||
            empty($snapshot) ||
            collect($snapshot)->contains(
                fn ($id) => !is_numeric($id) || (int) $id <= 0
            )
        ) {
            session()->forget('checkout_snapshot_disponibles');

            return redirect()->route('carrito.index')
                ->with(
                    'error',
                    'No se pudo comprobar la disponibilidad. Inténtalo nuevamente.'
                );
        }

        $snapshot = collect($snapshot)
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values();

        if ($this->hayVariantesSnapshotNoDisponibles(
            $carrito,
            $snapshot->all(),
            $reservas
        )) {
            session()->forget('checkout_snapshot_disponibles');

            return redirect()->route('carrito.index')
                ->with(
                    'error',
                    'Hay un producto que ya no está disponible'
                );
        }

        $detallesDisponibles = $this->obtenerDetallesDisponibles(
            $carrito,
            $reservas
        )->filter(
            fn ($detalle) => $snapshot->contains(
                (int) $detalle->id_variante
            )
        )->values();

        if ($detallesDisponibles->count() !== $snapshot->count()) {
            session()->forget('checkout_snapshot_disponibles');

            return redirect()->route('carrito.index')
                ->with(
                    'error',
                    'Hay un producto que ya no está disponible'
                );
        }

        $carrito->setRelation('detalles', $detallesDisponibles);

        if ($carrito->detalles->isEmpty()) {
            session()->forget('checkout_snapshot_disponibles');

            return redirect()->route('carrito.index')
                ->with(
                    'error',
                    'No tienes productos disponibles para comprar.'
                );
        }

        $tiposEntrega = TipoEntrega::all();
        $tiposDocumento = TipoDocumento::all();
        $departamentos = Departamento::orderBy('nombre_departamento')->get();

        return view('carrito.checkout', compact(
            'carrito',
            'tiposEntrega',
            'tiposDocumento',
            'departamentos'
        ));
    }

    public function getProvincias($id_departamento)
    {
        return Provincia::where('id_departamento', $id_departamento)
            ->orderBy('nombre_provincia')
            ->get();
    }

    public function getDistritos($id_provincia)
    {
        return Distrito::where('id_provincia', $id_provincia)
            ->orderBy('nombre_distrito')
            ->get();
    }

    public function confirmar(
        Request $request,
        ReservaStockService $reservas
    ) {
        $request->validate([
            'id_tipo_entrega' => 'required|integer|in:1,2',
            'id_tipo_documento' => 'required|integer|exists:tipo_documento,id_tipo_documento',
            'numero_documento' => [
                'required',
                'numeric',
                function ($attribute, $value, $fail) use ($request) {
                    $tipo = TipoDocumento::find(
                        $request->id_tipo_documento
                    );

                    if ($tipo) {
                        $nombre = strtolower(
                            $tipo->nombre_tipo_documento
                        );

                        $longitud = strlen($value);

                        if (str_contains($nombre, 'dni')) {
                            if ($longitud !== 8) {
                                $fail('El documento debe tener 8 dígitos.');
                            }
                        } elseif (str_contains($nombre, 'ruc')) {
                            if ($longitud !== 11) {
                                $fail('El documento debe tener 11 dígitos.');
                            }
                        } elseif (
                            str_contains($nombre, 'carnet') ||
                            str_contains($nombre, 'extranjería') ||
                            str_contains($nombre, 'ce')
                        ) {
                            if ($longitud < 9 || $longitud > 12) {
                                $fail('El documento debe tener entre 9 y 12 dígitos.');
                            }
                        } else {
                            if ($longitud < 8 || $longitud > 12) {
                                $fail('El documento debe tener entre 8 y 12 dígitos.');
                            }
                        }
                    }
                },
            ],
            'telefono' => [
                'required',
                'numeric',
                'regex:/^9\d{8}$/',
            ],
            'id_departamento' => 'nullable|integer|exists:departamento,id_departamento',
            'id_provincia' => 'nullable|integer|exists:provincia,id_provincia',
            'id_distrito' => 'nullable|integer|exists:distrito,id_distrito',
        ], [
            'numero_documento.required' => 'El número de documento es obligatorio.',
            'numero_documento.numeric' => 'El documento debe contener solo números.',
            'telefono.required' => 'El teléfono es obligatorio.',
            'telefono.numeric' => 'El teléfono debe contener solo números.',
            'telefono.regex' => 'El teléfono debe comenzar con 9 y tener 9 dígitos.',
        ]);

        $carrito = Carrito::with('detalles.variante.producto')
            ->where('id_usuario', Auth::id())
            ->first();

        if (!$carrito) {
            session()->forget('checkout_snapshot_disponibles');

            return redirect()->route('carrito.index')
                ->with('error', 'Tu carrito está vacío.');
        }

        $snapshot = session()->get('checkout_snapshot_disponibles');

        if (
            !is_array($snapshot) ||
            empty($snapshot) ||
            collect($snapshot)->contains(
                fn ($id) => !is_numeric($id) || (int) $id <= 0
            )
        ) {
            session()->forget('checkout_snapshot_disponibles');

            return redirect()->route('carrito.index')
                ->with(
                    'error',
                    'No se pudo comprobar la disponibilidad. Inténtalo nuevamente.'
                );
        }

        $snapshot = collect($snapshot)
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values();

        if ($this->hayVariantesSnapshotNoDisponibles(
            $carrito,
            $snapshot->all(),
            $reservas
        )) {
            session()->forget('checkout_snapshot_disponibles');

            return redirect()->route('carrito.index')
                ->with(
                    'error',
                    'Hay un producto que ya no está disponible'
                );
        }

        $detallesDisponibles = $this->obtenerDetallesDisponibles(
            $carrito,
            $reservas
        )->filter(
            fn ($detalle) => $snapshot->contains(
                (int) $detalle->id_variante
            )
        )->values();

        if ($detallesDisponibles->count() !== $snapshot->count()) {
            session()->forget('checkout_snapshot_disponibles');

            return redirect()->route('carrito.index')
                ->with(
                    'error',
                    'Hay un producto que ya no está disponible'
                );
        }

        if ($detallesDisponibles->isEmpty()) {
            session()->forget('checkout_snapshot_disponibles');

            return redirect()->route('carrito.index')
                ->with(
                    'error',
                    'No tienes productos disponibles para realizar la compra.'
                );
        }

        $user = Auth::user();
        $user->id_tipo_documento = $request->id_tipo_documento;
        $user->numero_documento = $request->numero_documento;
        $user->telefono = $request->telefono;
        $user->save();

        $subtotal = 0;
        $items = [];
        $itemsCheckout = [];
        $itemsReserva = [];

        foreach ($detallesDisponibles as $detalle) {
            $producto = $detalle->variante->producto;
            $variante = $detalle->variante;
            $precio = $producto->precio_oferta ?? $producto->precio;
            $cantidad = (int) $detalle->cantidad;

            $subtotal += $precio * $cantidad;

            $items[] = [
                'title' => 'Productos',
                'quantity' => $cantidad,
                'unit_price' => (float) $precio,
                'currency_id' => 'PEN',
            ];

            $itemsCheckout[] = [
                'id_variante' => $variante->id_variante,
                'nombre_producto' => $producto->nombre_producto,
                'talla' => $variante->talla,
                'color' => $variante->color,
                'sku' => $variante->sku,
                'cantidad' => $cantidad,
                'precio_unitario' => (float) $precio,
            ];

            $itemsReserva[] = [
                'id_variante' => (int) $variante->id_variante,
                'cantidad' => $cantidad,
            ];
        }

        $total = $subtotal;
        $referencia = 'CHK-' . Auth::id() . '-' . uniqid();

        if (!$reservas->reservarVariantes(
            $itemsReserva,
            $referencia,
            300
        )) {
            $reservas->liberarVariantes(
                $itemsReserva,
                $referencia
            );

            session()->forget('checkout_snapshot_disponibles');

            return redirect()->route('carrito.index')
                ->with(
                    'error',
                    'Hay un producto que ya no está disponible'
                );
        }

        $checkoutData = [
            'id_usuario' => Auth::id(),
            'subtotal' => $subtotal,
            'total' => $total,
            'id_tipo_entrega' => (int) $request->id_tipo_entrega,
            'id_departamento' => $request->id_departamento,
            'id_provincia' => $request->id_provincia,
            'id_distrito' => $request->id_distrito,
            'items' => $itemsCheckout,
        ];

        Cache::put(
            "checkout:{$referencia}",
            $checkoutData,
            now()->addDays(4)
        );

        try {
            MercadoPagoConfig::setAccessToken(env('MP_ACCESS_TOKEN'));

            $client = new PreferenceClient();

            $fechaInicio = now();
            $fechaFinPreferencia = $fechaInicio->copy()->addMinutes(5);
            $fechaVencimientoEfectivo = $fechaInicio->copy()->addDays(3);

            $preferenceData = [
                'items' => $items,
                'payer' => [
                    'name' => Auth::user()->nombres,
                    'email' => Auth::user()->correo,
                ],
                'back_urls' => [
                    'success' => route('pago.exito'),
                    'failure' => route('pago.retorno'),
                    'pending' => route('pago.pendiente'),
                ],
                'notification_url' => route('pago.webhook'),
                'external_reference' => $referencia,
                'expires' => true,
                'expiration_date_from' => $fechaInicio->toIso8601String(),
                'expiration_date_to' => $fechaFinPreferencia->toIso8601String(),
                'date_of_expiration' => $fechaVencimientoEfectivo->toIso8601String(),
                'payment_methods' => [
                    'installments' => 1,
                    'default_installments' => 1,
                ],
            ];

            if (
                app()->environment('production') &&
                str_starts_with(config('app.url'), 'https://')
            ) {
                $preferenceData['auto_return'] = 'approved';
            }

            $preference = $client->create($preferenceData);
            $referenciasActivas = session()->get(
                'checkout_referencias_activas',
                []
            );

            if (!is_array($referenciasActivas)) {
                $referenciasActivas = [];
            }

            $referenciasActivas[] = $referencia;

            session()->put(
                'checkout_referencias_activas',
                array_values(array_unique($referenciasActivas))
            );
        } catch (\Throwable $e) {
            Cache::forget("checkout:{$referencia}");

            $reservas->liberarVariantes(
                $itemsReserva,
                $referencia
            );

            session()->forget('checkout_snapshot_disponibles');

            report($e);

            return redirect()->route('carrito.index')
                ->with(
                    'error',
                    'No se pudo iniciar el pago. Inténtalo nuevamente.'
                );
        }

        $url = app()->environment('production')
            ? $preference->init_point
            : $preference->sandbox_init_point;

        if ($request->expectsJson()) {
            return response()->json([
                'success' => true,
                'redirect_url' => $url,
            ]);
        }

        return redirect($url);
    }
}
