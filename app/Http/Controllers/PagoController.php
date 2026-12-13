<?php

namespace App\Http\Controllers;

use App\Models\Carrito;
use App\Models\Cupon;
use App\Models\CuponUsado;
use App\Models\DetallePedido;
use App\Models\Pedido;
use App\Models\Producto;
use App\Models\ProductoVariante;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use MercadoPago\MercadoPagoConfig;
use MercadoPago\Client\Payment\PaymentClient;

class PagoController extends Controller
{
    public function exito(Request $request)
    {
        $pedido = null;

        Log::info('Retorno de Mercado Pago a página de éxito', [
            'status' => $request->status,
            'payment_id' => $request->payment_id,
            'external_reference' => $request->external_reference,
        ]);

        if (
            $request->status === 'approved'
            && $request->payment_id
            && $request->external_reference
        ) {
            $pedido = $this->crearPedidoSiNoExiste(
                $request->external_reference,
                (string) $request->payment_id
            );
        }

        if (!$pedido) {
            Log::warning('No se pudo obtener o crear el pedido desde la página de éxito', [
                'payment_id' => $request->payment_id,
                'external_reference' => $request->external_reference,
                'status' => $request->status,
            ]);
        }

        return view('pagos.exito', compact('pedido'));
    }

    public function fallo(Request $request)
    {
        if ($request->external_reference) {
            Cache::forget("checkout:{$request->external_reference}");
        }

        return view('pagos.fallo');
    }

    public function pendiente(Request $request)
    {
        return view('pagos.pendiente');
    }

    public function webhook(Request $request)
    {
        $paymentId = $request->input('data.id') ?? $request->input('id');

        Log::info('Notificación recibida de Mercado Pago', [
            'payment_id' => $paymentId,
            'type' => $request->input('type'),
            'topic' => $request->input('topic'),
        ]);

        if (!$paymentId) {
            Log::warning('Webhook de Mercado Pago recibido sin identificador de pago', [
                'payload' => $request->all(),
            ]);

            return response()->json(['status' => 'ignored'], 200);
        }

        try {
            MercadoPagoConfig::setAccessToken(env('MP_ACCESS_TOKEN'));

            $client = new PaymentClient();
            $payment = $client->get($paymentId);

            Log::info('Información del pago consultada en Mercado Pago', [
                'payment_id' => $payment->id,
                'status' => $payment->status,
                'external_reference' => $payment->external_reference,
            ]);

            if ($payment->status === 'approved' && $payment->external_reference) {
                $pedido = $this->crearPedidoSiNoExiste(
                    $payment->external_reference,
                    (string) $payment->id
                );

                if ($pedido) {
                    Log::info('Pedido procesado correctamente desde webhook', [
                        'pedido_id' => $pedido->id_pedido,
                        'payment_id' => $payment->id,
                        'external_reference' => $payment->external_reference,
                    ]);
                } else {
                    Log::warning('El webhook no pudo crear u obtener el pedido', [
                        'payment_id' => $payment->id,
                        'external_reference' => $payment->external_reference,
                    ]);
                }
            } else {
                Log::info('El pago no está aprobado o no tiene referencia externa', [
                    'payment_id' => $payment->id,
                    'status' => $payment->status,
                    'external_reference' => $payment->external_reference,
                ]);
            }

        } catch (\Throwable $e) {
            Log::error('Error procesando webhook de Mercado Pago', [
                'payment_id' => $paymentId,
                'message' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]);
        }

        return response()->json(['status' => 'ok'], 200);
    }

    private function crearPedidoSiNoExiste(string $referencia, string $paymentId): ?Pedido
    {
        Log::info('Iniciando proceso de creación de pedido', [
            'referencia' => $referencia,
            'payment_id' => $paymentId,
        ]);

        $existente = Pedido::with('detalles')
            ->where('payment_id', $paymentId)
            ->first();

        if ($existente) {
            $this->marcarComoCompletado($referencia, $existente);

            return $existente;
        }

        $data = Cache::get("checkout:{$referencia}");

        if (
            !$data ||
            empty($data['items']) ||
            !is_array($data['items'])
        ) {
            Log::warning('No se encontraron datos válidos del checkout en Cache', [
                'referencia' => $referencia,
                'payment_id' => $paymentId,
            ]);

            return null;
        }

        try {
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
                    'numero_pedido'     => $this->generarNumeroPedido(),
                    'fecha_pedido'      => now(),
                    'subtotal'          => $data['subtotal'],
                    'descuento'         => $data['descuento'] ?? 0,
                    'total_pedido'      => $data['total'],
                    'estado_pedido'     => 'Pendiente',
                    'payment_id'        => $paymentId,
                    'id_usuario'        => $data['id_usuario'],
                    'id_cupon'          => $data['id_cupon'] ?? null,
                    'id_tipo_entrega'   => $data['id_tipo_entrega'],
                    'id_departamento'   => $data['id_departamento'] ?? null,
                    'id_provincia'      => $data['id_provincia'] ?? null,
                    'id_distrito'       => $data['id_distrito'] ?? null,
                    'direccion_entrega' => null,
                    'tiempo_entrega'    => null,
                ]);

                foreach ($data['items'] as $item) {
                    $idVariante = (int) $item['id_variante'];

                    $variante = $variantes[$idVariante]['variante'];
                    $producto = $variantes[$idVariante]['producto'];

                    $cantidad = (int) $item['cantidad'];
                    $precio = (float) $item['precio_unitario'];

                    DetallePedido::create([
                        'id_pedido'       => $pedido->id_pedido,
                        'id_variante'     => $variante->id_variante,
                        'nombre_producto' => $item['nombre_producto'] ?? $producto->nombre_producto,
                        'talla'           => $item['talla'] ?? $variante->talla,
                        'color'           => $item['color'] ?? $variante->color,
                        'sku'             => $item['sku'] ?? $variante->sku,
                        'cantidad'        => $cantidad,
                        'precio_unitario' => $precio,
                        'subtotal'        => round($precio * $cantidad, 2),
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

            Cache::forget("checkout:{$referencia}");

            Cache::put("checkout-pagado:{$referencia}", [
                'id_pedido'     => $pedido->id_pedido,
                'numero_pedido' => $pedido->numero_pedido,
                'total_pedido'  => (float) $pedido->total_pedido,
                'estado_pedido' => $pedido->estado_pedido,
            ], now()->addDay());

            Log::info('Pedido creado correctamente', [
                'pedido_id' => $pedido->id_pedido,
                'numero_pedido' => $pedido->numero_pedido,
                'payment_id' => $paymentId,
                'referencia' => $referencia,
            ]);

            return $pedido->load('detalles');

        } catch (\Throwable $e) {
            Log::error('Error al crear pedido después del pago', [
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
            'id_pedido'     => $pedido->id_pedido,
            'numero_pedido' => $pedido->numero_pedido,
            'total_pedido'  => (float) $pedido->total_pedido,
            'estado_pedido' => $pedido->estado_pedido,
        ], now()->addDay());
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
