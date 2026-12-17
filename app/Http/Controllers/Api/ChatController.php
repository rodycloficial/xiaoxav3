<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\ProductoResource;
use App\Events\MessageSentEvent;
use App\Models\Producto;
use App\Models\Usuario;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class ChatController extends Controller
{
    protected $groqUrl = 'https://api.groq.com/openai/v1/chat/completions';

    protected $model = 'openai/gpt-oss-20b';

    public function sendMessage(Request $request)
    {
        $validated = $request->validate([
            'user_id' => 'required|integer',
            'message' => 'required|string|max:4000',
            'history' => 'sometimes|array|max:30',
            'history.*.role' => 'required|in:user,assistant',
            'history.*.content' => 'required|string|max:4000',
            'context_products' => 'sometimes|array|max:6',
            'context_products.*' => 'integer',
            'purchase_context' => 'nullable|array:product_id,product_name,selected_size,selected_color',
            'purchase_context.product_id' => 'required_with:purchase_context|integer',
            'purchase_context.product_name' => 'sometimes|nullable|string',
            'purchase_context.selected_size' => 'sometimes|nullable|string',
            'purchase_context.selected_color' => 'sometimes|nullable|string',
        ]);

        $authenticatedUser = $request->user();
        $userId = (int) ($authenticatedUser->id_usuario ?? $validated['user_id']);

        if ($userId !== (int) $validated['user_id']) {
            return response()->json([
                'success' => false,
                'message' => 'No autorizado.',
            ], 403);
        }

        $user = Usuario::find($userId);
        $userName = $user ? $user->nombres : 'usuario';

        $userMessage = trim($validated['message']);
        $conversationHistory = array_slice($validated['history'] ?? [], -20);

        $products = [];
        $showProducts = false;
        $cartAction = null;
        $purchaseContext = null;
        $clearPurchaseContext = false;
        $aiMessage = '';

        try {
            $normalizedUserMessage = $this->normalizeText($userMessage);
            $currentPurchaseContext = $validated['purchase_context'] ?? null;

            if (
                $currentPurchaseContext &&
                $this->shouldExitPurchaseFlow($normalizedUserMessage)
            ) {
                $clearPurchaseContext = true;
            } else {
                $purchaseResult = $this->handlePurchaseFlow(
                    $userMessage,
                    $validated['context_products'] ?? [],
                    $currentPurchaseContext
                );

                if ($purchaseResult !== null) {
                    $aiMessage = $purchaseResult['message'];
                    $purchaseContext = $purchaseResult['purchase_context'] ?? null;
                    $cartAction = $purchaseResult['cart_action'] ?? null;
                    $clearPurchaseContext = $purchaseResult['clear_purchase_context'] ?? false;

                    $this->broadcastAssistantMessage(
                        $userId,
                        $aiMessage,
                        [],
                        false,
                        $purchaseContext,
                        $clearPurchaseContext,
                        $cartAction
                    );

                    return response()->json([
                        'success' => true,
                        'message' => 'Respuesta enviada',
                    ]);
                }
            }

            if ($this->isMenClothingQuestion($normalizedUserMessage)) {
                $aiMessage = 'En Xiaoxa ofrecemos exclusivamente ropa para mujer. No contamos con prendas para hombre. ¿Te gustaría ver nuestras prendas para mujer?';

                $this->broadcastAssistantMessage(
                    $userId,
                    $aiMessage,
                    [],
                    false,
                    null,
                    true
                );

                return response()->json([
                    'success' => true,
                    'message' => 'Respuesta enviada',
                ]);
            }

            if ($this->isSocialMediaQuestion($normalizedUserMessage)) {
                $aiMessage = $this->buildSocialMediaMessage();

                $this->broadcastAssistantMessage(
                    $userId,
                    $aiMessage,
                    [],
                    false,
                    null,
                    $clearPurchaseContext
                );

                return response()->json([
                    'success' => true,
                    'message' => 'Respuesta enviada',
                ]);
            }

            if ($this->isCategoryQuestion($userMessage)) {
                $aiMessage = $this->buildCategoriesMessage();

                $this->broadcastAssistantMessage(
                    $userId,
                    $aiMessage,
                    [],
                    false,
                    null,
                    $clearPurchaseContext
                );

                return response()->json([
                    'success' => true,
                    'message' => 'Respuesta enviada',
                ]);
            }

            $budget = $this->extractBudgetFromConversation(
                $conversationHistory,
                $userMessage
            );

            if (
                $budget !== null &&
                (
                    $this->extractBudgetFromText($userMessage) !== null ||
                    $this->isBroadProductRequest($normalizedUserMessage)
                )
            ) {
                $approximate = false;
                $searchFailed = false;

                $products = $this->safeSearchProducts([
                    'presupuesto' => $budget,
                ], $userMessage, $approximate, $searchFailed);

                $showProducts = !empty($products);

                $formattedBudget = number_format($budget, 2, '.', '');

                if ($searchFailed) {
                    $aiMessage = 'En este momento no pude consultar el catálogo. Intenta nuevamente en unos minutos o contacta al 904 646 892.';
                } elseif ($showProducts) {
                    $aiMessage = 'Estas son algunas prendas para mujer que encontré en nuestra tienda con un precio de hasta S/ ' . $formattedBudget . '.';
                } else {
                    $aiMessage = 'Por el momento no encontré prendas disponibles dentro de tu presupuesto de S/ ' . $formattedBudget . '. Puedes indicarme si deseas ampliar un poco tu presupuesto para mostrarte más opciones.';
                }

                $this->broadcastAssistantMessage(
                    $userId,
                    $aiMessage,
                    $products,
                    $showProducts,
                    null,
                    true
                );

                return response()->json([
                    'success' => true,
                    'message' => 'Respuesta enviada',
                ]);
            }

            $apiKey = config('services.groq.key') ?: env('GROQ_API_KEY');

            if (empty($apiKey)) {
                throw new \RuntimeException('No se encuentra configurada la API key de Groq.');
            }

            $messages = [
                [
                    'role' => 'system',
                    'content' => $this->buildSystemPrompt($userName),
                ],
            ];

            foreach ($conversationHistory as $message) {
                $messages[] = [
                    'role' => $message['role'],
                    'content' => $message['content'],
                ];
            }

            $messages[] = [
                'role' => 'user',
                'content' => $userMessage,
            ];

            // Llamada a Groq con reintento ante errores temporales o respuestas vacías.
            $response = $this->callGroq($apiKey, $messages, $userId);

            if (!$response->successful()) {
                Log::error('XIA: Groq devolvió un error HTTP', [
                    'user_id' => $userId,
                    'status' => $response->status(),
                    'response' => mb_substr($response->body(), 0, 3000),
                ]);

                throw new \RuntimeException(
                    'Groq respondió con un error HTTP: ' . $response->status()
                );
            }

            $groqResponse = $response->json();
            $choice = $groqResponse['choices'][0] ?? [];
            $content = $choice['message']['content'] ?? null;
            $finishReason = $choice['finish_reason'] ?? null;

            if (empty($content) || $finishReason === 'length') {
                Log::warning('XIA: respuesta vacía o truncada', [
                    'user_id' => $userId,
                    'finish_reason' => $finishReason,
                    'usage' => $groqResponse['usage'] ?? null,
                ]);
            }

            $aiData = $this->parseAiJson((string) $content);

            if ($aiData === null) {
                // No se rompe el chat: se le pide al cliente que repita su consulta.
                Log::warning('XIA: no se pudo interpretar el JSON de la IA', [
                    'user_id' => $userId,
                    'content' => mb_substr((string) $content, 0, 1500),
                ]);

                $aiMessage = 'No logré entender bien tu consulta. ¿Qué prenda estás buscando?';
            } else {
                $aiMessage = trim((string) ($aiData['respuesta'] ?? ''));

                if ($aiMessage === '') {
                    $aiMessage = 'Claro. ¿Qué prenda estás buscando?';
                }

                if (($aiData['necesita_aclaracion'] ?? false) === true) {
                    $question = trim((string) ($aiData['pregunta_aclaracion'] ?? ''));

                    if ($question !== '') {
                        $aiMessage = $question;
                    }
                } elseif (($aiData['buscar_productos'] ?? false) === true) {
                    $consultationType = $aiData['tipo_consulta'] ?? 'productos';
                    $approximate = false;
                    $searchFailed = false;

                    // La búsqueda aproximada solo aplica cuando quiere ver productos,
                    // no cuando pregunta por stock, tallas, colores o disponibilidad.
                    $products = $this->safeSearchProducts(
                        $aiData,
                        $userMessage,
                        $approximate,
                        $searchFailed,
                        $consultationType === 'productos'
                    );

                    $searchTerm = trim((string) ($aiData['termino_busqueda'] ?? ''));

                    if ($searchFailed) {
                        $showProducts = false;

                        $aiMessage = 'En este momento no pude consultar el catálogo. Intenta nuevamente en unos minutos o contacta al 904 646 892.';
                    } elseif (empty($products)) {
                        $showProducts = false;

                        $aiMessage = 'No encontré productos disponibles que coincidan con lo que buscas. Puedes indicarme otra característica o probar con otra prenda.';
                    } elseif (in_array($consultationType, ['stock', 'tallas', 'colores', 'disponibilidad'], true)) {
                        $showProducts = false;

                        $aiMessage = $this->buildAvailabilityMessage(
                            $products,
                            $consultationType
                        );
                    } elseif ($approximate) {
                        $showProducts = true;

                        $aiMessage = $searchTerm !== ''
                            ? 'No encontré exactamente "' . $searchTerm . '", pero estas opciones de nuestra tienda se parecen a lo que buscas:'
                            : 'No encontré una coincidencia exacta, pero estas opciones se parecen a lo que buscas:';
                    } else {
                        $showProducts = true;

                        if ($searchTerm !== '') {
                            $aiMessage = 'Sí, tenemos opciones de ' . $searchTerm . ' para mujer. Estas son las opciones disponibles:';
                        } else {
                            $aiMessage = 'Sí, tenemos prendas disponibles para mujer. Estas son algunas de las opciones:';
                        }
                    }
                }
            }
        } catch (\Throwable $e) {
            Log::error('Error en el asistente Xia', [
                'user_id' => $userId,
                'error' => $e->getMessage(),
                'exception' => get_class($e),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]);

            $aiMessage = 'Lo siento, no puedo conectarme al asistente en este momento. Por favor, contacta al 904 646 892 para atención personalizada.';
            $products = [];
            $showProducts = false;
        }

        $this->broadcastAssistantMessage(
            $userId,
            $aiMessage,
            $products,
            $showProducts,
            $purchaseContext,
            $clearPurchaseContext,
            $cartAction
        );

        return response()->json([
            'success' => true,
            'message' => 'Respuesta enviada',
        ]);
    }

    /**
     * Prompt del sistema. Solo contiene lo que el código NO resuelve antes
     * de llamar a la IA (ropa de hombre, redes sociales, categorías y
     * presupuestos se manejan en PHP).
     */
    private function buildSystemPrompt(string $userName): string
    {
        return <<<PROMPT
Eres Xia, asistente virtual de la tienda de ropa Xiaoxa. El cliente se llama {$userName}.
Atiendes de forma amable, natural, clara y breve. Responde siempre en español, sin emojis ni símbolos decorativos.

INFORMACIÓN DE XIAOXA:
- Vende exclusivamente ropa para mujer. No existe sección masculina ni unisex. Si preguntan por ropa de hombre, aclara que solo ofrecemos ropa para mujer, no busques productos y ofrece mostrar prendas para mujer. Esta regla prevalece aunque el historial diga lo contrario.
- Dirección: Jr. Cajamarca N.º 396, Huancayo.
- Teléfono de atención: 904 646 892. Correo: atencion@xiaoxa.com.
- Horarios: lunes a sábado de 10:00 a. m. a 8:30 p. m.; domingos de 10:00 a. m. a 7:00 p. m.
- Siempre que recomiendes contactar a atención al cliente, incluye el teléfono 904 646 892.
- Si no conoces una respuesta, reconócelo y ofrece ese contacto.

MÉTODOS DE PAGO:
Tarjetas de débito, crédito y prepago, efectivo, Yape, banca y agentes. El costo del envío no está incluido en el pago de los productos. No menciones la plataforma que procesa los pagos.

ENTREGAS:
1. Recojo en tienda (Jr. Cajamarca N.º 396, Huancayo): el pedido estará listo en un plazo máximo de 24 horas. El cliente debe verificar que su estado figure como «Listo para recoger» en «Mis pedidos» antes de acercarse.
2. Envío por Shalom a todas las provincias del Perú: el cliente recoge su pedido en una agencia Shalom de su ciudad de destino. No hay entrega a domicilio. El costo del envío lo determina Shalom y lo paga el cliente por separado; Xiaoxa no lo cobra en la aplicación. El cliente puede consultar y descargar su ticket de envío en «Mis pedidos» cuando esté disponible. No expliques requisitos, documentos ni procedimientos internos de Shalom.

PLAZOS:
- Si pregunta cuánto demora Xiaoxa en enviar o despachar: «Tu pedido será enviado en un plazo máximo de 3 días hábiles desde la creación del pedido.»
- Si pregunta cuándo llegará o cuánto tarda en llegar: «Tu pedido llegará en aproximadamente 6 días hábiles desde que realizas tu compra. Este plazo es estimado y puede variar según la agencia Shalom y la ciudad de destino.»
- Los 6 días son el total desde la compra: no los sumes a los 3 días de envío, no digas 9 días, no garantices fechas exactas ni menciones días de despacho.

ESTADO DE PEDIDOS:
No tienes acceso al estado real de los pedidos ni a la ubicación de los paquetes. Nunca inventes ni supongas un estado. Indica que puede revisarlo en su perfil, sección «Mis pedidos».

CAMBIOS, DEVOLUCIONES Y CANCELACIONES:
- Se aceptan cambios por otra talla, color o modelo, sujetos a disponibilidad, hasta 48 horas después de recibir la prenda. La prenda debe estar sin uso, sin lavar, sin daños y con sus etiquetas. El cliente debe dar su número de pedido o comprobante.
- Si el cambio es por preferencia del cliente, él asume el costo del envío; si es por error de Xiaoxa, lo asume la tienda.
- No se aceptan devoluciones ni cancelaciones como política comercial, pero no uses esto para ignorar errores atribuibles a la tienda.
- No confirmes que un cambio está aprobado sin revisión del caso.
- Productos defectuosos, dañados, equivocados o diferentes a los comprados, o cualquier problema con un pedido: deriva a atención al cliente (904 646 892, atencion@xiaoxa.com). No prometas reembolsos ni soluciones antes de la revisión.

COMPRAS:
- No pidas dirección ni método de pago en el chat, no completes pedidos ni pagos, no afirmes que agregaste productos al carrito.
- Las compras las gestiona un proceso independiente que valida el catálogo. Si el cliente quiere comprar, ayúdalo a elegir su variante.
- Nunca inventes productos, tallas, colores, precios, promociones ni stock. No afirmes que hay stock o que una prenda existe sin consultar el catálogo.

BÚSQUEDA DE PRODUCTOS:
Identifica estos criterios cuando estén presentes: tipo de prenda (polo, pantalón, vestido, casaca, abrigo, etc.), nombre específico del producto (crop, oversize, básico, etc.), categoría, marca, talla y color.
- No inventes criterios ni confundas color, talla, marca o categoría con el nombre del producto.
- Si menciona un nombre específico, conserva todas sus palabras importantes en termino_busqueda (por ejemplo «polo crop», no solo «polo») y no lo reemplaces por un nombre más general del historial.
- No incluyas talla ni color en termino_busqueda si ya están en sus campos.
- Si continúa una búsqueda anterior, recupera los criterios del historial. Si cambia una característica, actualiza solo esa y conserva las demás. Si pide otro tipo de prenda, actualiza el tipo.
- Si pregunta por otras tallas o colores, no conserves como filtro la talla o el color que quiere cambiar.
- Si pregunta por stock, tallas, colores o disponibilidad, consulta solo el producto mencionado o el último producto específico del historial.
- Si dice solo un color o una talla y no hay prenda en el contexto, pregunta qué prenda busca.
- Si la solicitud es demasiado general, haz una sola pregunta concreta. Si menciona un tipo de prenda concreto, busca aunque no indique talla ni color.
- Si dice «cualquier tipo», «lo que tengas», «sorpréndeme» o similar, acepta cualquier prenda y no vuelvas a preguntar el tipo.
- Si no hay resultados, informa que no encontraste coincidencias y ofrece probar otra característica.

EJEMPLOS:
- «Quiero un polo» -> buscar polo.
- «Que sea negro» -> continuar con polos, color negro.
- «¿Tienen talla M?» -> continuar el producto anterior en talla M.
- «¿Cuántas unidades quedan?» -> tipo_consulta stock del producto anterior.
- «¿Qué otras tallas tienen?» -> tipo_consulta tallas, sin filtro de talla.
- «¿Qué colores hay?» -> tipo_consulta colores.
- «Mejor quiero un pantalón» -> buscar pantalones.
- «Busco algo azul» sin contexto -> preguntar qué prenda busca.

FORMATO DE RESPUESTA:
Devuelve exclusivamente un objeto JSON válido con estas propiedades:

{
    "respuesta": "Respuesta para el cliente",
    "buscar_productos": false,
    "termino_busqueda": "",
    "categoria": null,
    "marca": null,
    "talla": null,
    "color": null,
    "presupuesto": null,
    "necesita_aclaracion": false,
    "pregunta_aclaracion": "",
    "tipo_consulta": "productos"
}

REGLAS DEL JSON:
- buscar_productos es true cuando el cliente quiere encontrar una prenda o consultar disponibilidad; false cuando solo saluda, hace una pregunta general, necesita aclarar la prenda o pregunta por ropa masculina.
- necesita_aclaracion es true solo cuando falta información indispensable; entonces pregunta_aclaracion contiene una pregunta breve. En los demás casos es una cadena vacía.
- Si buscar_productos es true, necesita_aclaracion debe ser false.
- categoria, marca, talla, color y presupuesto contienen lo indicado por el cliente o null. El presupuesto es el monto máximo.
- tipo_consulta es uno de: productos (ver o encontrar prendas), stock (cantidad de unidades), tallas, colores, disponibilidad (si una prenda o variante está disponible).
PROMPT;
    }

    /**
     * Llama a Groq. Reintenta una vez ante errores de conexión, 429, 5xx,
     * JSON inválido generado por el modelo (400 json_validate_failed)
     * o respuesta vacía / truncada.
     */
    private function callGroq(string $apiKey, array $messages, int $userId): Response
    {
        $maxAttempts = 2;
        $response = null;

        for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
            try {
                $response = Http::withToken($apiKey)
                    ->acceptJson()
                    ->timeout(45)
                    ->post($this->groqUrl, [
                        'model' => $this->model,
                        'messages' => $messages,
                        'response_format' => [
                            'type' => 'json_object',
                        ],
                        // Los tokens de razonamiento cuentan dentro de este límite.
                        'max_completion_tokens' => 3000,
                        'reasoning_effort' => 'low',
                        'temperature' => 0.2,
                    ]);
            } catch (ConnectionException $e) {
                Log::warning('XIA: error de conexión con Groq', [
                    'user_id' => $userId,
                    'attempt' => $attempt,
                    'error' => $e->getMessage(),
                ]);

                if ($attempt === $maxAttempts) {
                    throw $e;
                }

                usleep(500000);
                continue;
            }

            $status = $response->status();

            if ($response->successful()) {
                $choice = $response->json('choices.0') ?? [];
                $content = $choice['message']['content'] ?? null;
                $finishReason = $choice['finish_reason'] ?? null;

                $emptyOrTruncated = empty($content) || $finishReason === 'length';

                if (!$emptyOrTruncated || $attempt === $maxAttempts) {
                    return $response;
                }

                Log::warning('XIA: respuesta vacía o truncada, se reintentará', [
                    'user_id' => $userId,
                    'attempt' => $attempt,
                    'finish_reason' => $finishReason,
                    'usage' => $response->json('usage'),
                ]);

                usleep(500000);
                continue;
            }

            $shouldRetry = $status === 429
                || $status >= 500
                || ($status === 400 && str_contains($response->body(), 'json_validate_failed'));

            if (!$shouldRetry) {
                return $response;
            }

            Log::warning('XIA: Groq devolvió un error temporal, se reintentará', [
                'user_id' => $userId,
                'attempt' => $attempt,
                'status' => $status,
                'response' => mb_substr($response->body(), 0, 1000),
            ]);

            if ($attempt < $maxAttempts) {
                usleep(500000);
            }
        }

        return $response;
    }

    /**
     * Convierte el texto de la IA en array. Tolera bloques ```json ... ```
     * y texto extra alrededor del JSON. Devuelve null si no puede interpretarlo.
     */
    private function parseAiJson(string $content): ?array
    {
        $content = trim($content);

        if ($content === '') {
            return null;
        }

        $content = trim((string) preg_replace('/^```(?:json)?|```$/mi', '', $content));

        $data = json_decode($content, true);

        if (is_array($data)) {
            return $data;
        }

        $start = strpos($content, '{');
        $end = strrpos($content, '}');

        if ($start !== false && $end !== false && $end > $start) {
            $data = json_decode(substr($content, $start, $end - $start + 1), true);

            if (is_array($data)) {
                return $data;
            }
        }

        return null;
    }

    /**
     * Busca productos sin que un error de base de datos o del Resource
     * se confunda con un error de conexión del asistente.
     */
    private function safeSearchProducts(
        array $criteria,
        string $userMessage,
        ?bool &$approximate = null,
        bool &$failed = false,
        bool $allowApproximate = true
    ): array {
        $approximate = false;
        $failed = false;

        try {
            return $this->searchProducts(
                $criteria,
                $userMessage,
                $approximate,
                $allowApproximate
            );
        } catch (\Throwable $e) {
            Log::error('XIA: error al buscar productos', [
                'error' => $e->getMessage(),
                'exception' => get_class($e),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
                'criteria' => $criteria,
            ]);

            $approximate = false;
            $failed = true;

            return [];
        }
    }

    private function extractBudgetFromConversation(
        array $history,
        string $currentMessage
    ): ?float {
        $messages = [];

        foreach ($history as $message) {
            if (($message['role'] ?? '') === 'user') {
                $messages[] = (string) ($message['content'] ?? '');
            }
        }

        $messages[] = $currentMessage;

        foreach (array_reverse($messages) as $message) {
            $budget = $this->extractBudgetFromText($message);

            if ($budget !== null) {
                return $budget;
            }
        }

        return null;
    }

    private function extractBudgetFromText(string $message): ?float
    {
        $normalizedMessage = $this->normalizeText($message);

        if (preg_match(
            '/(?:presupuesto|tengo|dispongo|cuento con|hasta|maximo|menos de|no mas de)[^\d]{0,35}(\d+(?:[.,]\d{1,2})?)/',
            $normalizedMessage,
            $matches
        )) {
            $amount = (float) str_replace(',', '.', $matches[1]);

            return $amount > 0 ? $amount : null;
        }

        if (preg_match(
            '/(\d+(?:[.,]\d{1,2})?)\s*(?:soles?|s\/\.?)/',
            $normalizedMessage,
            $matches
        )) {
            $amount = (float) str_replace(',', '.', $matches[1]);

            return $amount > 0 ? $amount : null;
        }

        return null;
    }

    private function isBroadProductRequest(string $message): bool
    {
        return (bool) preg_match(
            '/\b(cualquier tipo|cualquier prenda|cualquier producto|cualquiera|lo que tengas|lo que haya|lo que tengas disponible|sorprendeme|que puedo comprar|que podria comprar|que me recomiendas|recomiendame|muestrame|mostrarme|ver productos|ver prendas|todas las prendas|cualquier categoria)\b/',
            $message
        );
    }

    private function isMenClothingQuestion(string $message): bool
    {
        return (bool) preg_match(
            '/\b(hombre|hombres|masculino|masculina|masculinos|masculinas|caballero|caballeros|varon|varones)\b/',
            $message
        );
    }

    private function isSocialMediaQuestion(string $message): bool
    {
        return (bool) preg_match(
            '/\b(redes sociales|red social|facebook|instagram|tiktok|tik tok)\b/',
            $message
        );
    }

    private function buildSocialMediaMessage(): string
    {
        return "Estas son nuestras redes sociales:\n\n"
            . "Facebook: https://www.facebook.com/xiaoxaventas/\n"
            . "Instagram: https://www.instagram.com/xiaoxa.tienda/\n"
            . "TikTok: https://www.tiktok.com/@xiaoxatienda1";
    }

    private function isCategoryQuestion(string $message): bool
    {
        $normalizedMessage = $this->normalizeText($message);

        return (bool) preg_match(
            '/\b(que|cuales|cuantas)\b.*\bcategorias?\b|\bcategorias?\b.*\b(venden|tienen|ofrecen|manejan|hay|disponibles)\b/',
            $normalizedMessage
        );
    }

    private function buildCategoriesMessage(): string
    {
        $categories = Producto::query()
            ->where('estado_producto', true)
            ->whereHas('categoria')
            ->with('categoria')
            ->get()
            ->pluck('categoria.nombre_categoria')
            ->filter(fn ($name) => is_string($name) && trim($name) !== '')
            ->map(fn ($name) => trim($name))
            ->unique(fn ($name) => $this->normalizeText($name))
            ->sort()
            ->values();

        if ($categories->isEmpty()) {
            return 'Por el momento no tengo categorías disponibles para mostrarte.';
        }

        return "Estas son las categorías disponibles en Xiaoxa:\n\n- "
            . $categories->implode("\n- ");
    }

    private function broadcastAssistantMessage(
        int $userId,
        string $message,
        array $products = [],
        bool $showProducts = false,
        ?array $purchaseContext = null,
        bool $clearPurchaseContext = false,
        ?array $cartAction = null
    ): void {
        if (
            preg_match(
                '/atencion al cliente|atencion personalizada|contacta(?:r)? con (?:nuestro|el) equipo|comunicate con (?:nosotros|la tienda)|comunicarse con atencion/i',
                $this->normalizeText($message)
            ) &&
            !str_contains($message, '904 646 892')
        ) {
            $message .= "\n\nTeléfono de atención: 904 646 892.";
        }

        broadcast(new MessageSentEvent(
            $userId,
            $message,
            $products,
            $showProducts,
            $purchaseContext,
            $clearPurchaseContext,
            $cartAction
        ));
    }

    private function shouldExitPurchaseFlow(string $message): bool
    {
        return (bool) preg_match(
            '/\b(cancelar|cancela|olvidalo|dejalo|dejarlo|no quiero|mejor quiero|otro producto|otra prenda|quiero otro|quiero otra|busco|necesito)\b/',
            $message
        );
    }

    private function handlePurchaseFlow(
        string $message,
        array $contextProducts,
        ?array $purchaseContext
    ): ?array {
        $normalizedMessage = $this->normalizeText($message);

        if ($purchaseContext && !empty($purchaseContext['product_id'])) {
            return $this->resolvePurchaseVariant(
                (int) $purchaseContext['product_id'],
                $message,
                false,
                $purchaseContext
            );
        }

        if (!$this->isPurchaseIntent($normalizedMessage)) {
            return null;
        }

        $ids = collect($contextProducts)
            ->map(fn ($id) => (int) $id)
            ->filter(fn ($id) => $id > 0)
            ->unique()
            ->values();

        if ($ids->isEmpty()) {
            return [
                'message' => 'Claro, te ayudo con la compra. Primero, muéstrame el producto que deseas comprar.',
                'clear_purchase_context' => true,
            ];
        }

        $selectedIndex = null;

        if (preg_match('/\b(segundo|segunda|2|dos)\b/', $normalizedMessage)) {
            $selectedIndex = 1;
        } elseif (preg_match('/\b(tercero|tercera|3|tres)\b/', $normalizedMessage)) {
            $selectedIndex = 2;
        } elseif (preg_match('/\b(cuarto|cuarta|4|cuatro)\b/', $normalizedMessage)) {
            $selectedIndex = 3;
        } elseif (preg_match('/\b(quinto|quinta|5|cinco)\b/', $normalizedMessage)) {
            $selectedIndex = 4;
        } elseif (preg_match('/\b(sexto|sexta|6|seis)\b/', $normalizedMessage)) {
            $selectedIndex = 5;
        } elseif (preg_match('/\b(primero|primera|1|uno|una)\b/', $normalizedMessage)) {
            $selectedIndex = 0;
        } elseif ($ids->count() === 1) {
            $selectedIndex = 0;
        }

        if ($selectedIndex === null || !isset($ids[$selectedIndex])) {
            return [
                'message' => 'Claro. ¿Cuál de las prendas que te mostré deseas comprar? Puedes indicarme el número o el nombre del producto.',
                'clear_purchase_context' => true,
            ];
        }

        return $this->resolvePurchaseVariant(
            $ids[$selectedIndex],
            $message,
            true
        );
    }

    private function isPurchaseIntent(string $message): bool
    {
        return (bool) preg_match(
            '/\b(comprar\s+(el|la|ese|esa|este|esta|primero|primera|segundo|segunda|tercero|tercera)|quiero\s+comprar\s+(el|la|ese|esa|este|esta|primero|primera|segundo|segunda|tercero|tercera)|quiero\s+(comprarlo|comprarla|el primero|la primera|el segundo|la segunda|el tercero|la tercera|ese|esa|este|esta)|lo quiero|la quiero|ese quiero|esa quiero|me llevo|me lo llevo|me la llevo|agregar al carrito|anadir al carrito|añadir al carrito)\b/',
            $message
        );
    }

    private function resolvePurchaseVariant(
        int $productId,
        string $message,
        bool $initial = false,
        ?array $previousContext = null
    ): array {
        $product = Producto::query()
            ->where('id_producto', $productId)
            ->where('estado_producto', true)
            ->with([
                'variantes' => function ($query) {
                    $query->where('stock', '>', 0);
                },
            ])
            ->first();

        if (!$product || $product->variantes->isEmpty()) {
            return [
                'message' => 'Lo siento, este producto ya no tiene variantes disponibles. Puedes elegir otra prenda del catálogo.',
                'clear_purchase_context' => true,
            ];
        }

        $variants = $product->variantes;
        $normalizedMessage = $this->normalizeText($message);

        $sizes = $variants
            ->pluck('talla')
            ->filter()
            ->unique()
            ->values();

        $colors = $variants
            ->pluck('color')
            ->filter()
            ->unique()
            ->values();

        $messageSize = $this->findSelectedValue(
            $sizes->all(),
            $normalizedMessage
        );

        $messageColor = $this->findSelectedValue(
            $colors->all(),
            $normalizedMessage
        );

        $selectedSize = $messageSize
            ?? ($previousContext['selected_size'] ?? null);

        $selectedColor = $messageColor
            ?? ($previousContext['selected_color'] ?? null);

        if ($sizes->count() === 1) {
            $selectedSize ??= $sizes->first();
        }

        if ($colors->count() === 1) {
            $selectedColor ??= $colors->first();
        }

        $filteredVariants = $variants->filter(function ($variant) use ($selectedSize, $selectedColor) {
            if (
                $selectedSize !== null &&
                $this->normalizeText((string) $variant->talla) !== $this->normalizeText((string) $selectedSize)
            ) {
                return false;
            }

            if (
                $selectedColor !== null &&
                $this->normalizeText((string) $variant->color) !== $this->normalizeText((string) $selectedColor)
            ) {
                return false;
            }

            return true;
        })->values();

        if ($filteredVariants->count() === 1) {
            $variant = $filteredVariants->first();

            return [
                'message' => 'Voy a verificar la disponibilidad y agregar ' . $product->nombre_producto . ' a tu carrito.',
                'cart_action' => [
                    'id_variante' => (int) $variant->id_variante,
                    'cantidad' => 1,
                    'mensaje_confirmacion' => 'Listo. Agregué ' . $product->nombre_producto . ' a tu carrito. Puedes revisarlo y continuar con tu compra.',
                ],
                'clear_purchase_context' => true,
            ];
        }

        $nextContext = [
            'product_id' => (int) $product->id_producto,
            'product_name' => $product->nombre_producto,
            'selected_size' => $selectedSize,
            'selected_color' => $selectedColor,
        ];

        if ($filteredVariants->isEmpty()) {
            return [
                'message' => 'Esa combinación no está disponible para ' . $product->nombre_producto . '. ' . $this->buildVariantOptionsMessage($variants),
                'purchase_context' => $nextContext,
            ];
        }

        $availableSizes = $filteredVariants
            ->pluck('talla')
            ->filter()
            ->unique()
            ->values();

        $availableColors = $filteredVariants
            ->pluck('color')
            ->filter()
            ->unique()
            ->values();

        $question = 'Claro. Para agregar ' . $product->nombre_producto . ' a tu carrito, ';

        if ($availableSizes->count() > 1 && $selectedSize === null) {
            $question .= '¿qué talla deseas? Tenemos: ' . $availableSizes->implode(', ') . '.';
        } elseif ($availableColors->count() > 1 && $selectedColor === null) {
            $question .= '¿qué color prefieres? Tenemos: ' . $availableColors->implode(', ') . '.';
        } else {
            $question .= 'elige una de estas opciones: ' . $this->buildVariantOptionsMessage($filteredVariants);
        }

        return [
            'message' => $question,
            'purchase_context' => $nextContext,
        ];
    }

    private function findSelectedValue(array $values, string $message): ?string
    {
        foreach ($values as $value) {
            $normalizedValue = $this->normalizeText((string) $value);

            if ($normalizedValue === '') {
                continue;
            }

            if (preg_match(
                '/(^| )' . preg_quote($normalizedValue, '/') . '( |$)/',
                $message
            )) {
                return (string) $value;
            }
        }

        return null;
    }

    private function buildVariantOptionsMessage($variants): string
    {
        return $variants
            ->map(function ($variant) {
                $parts = [];

                if (!empty($variant->talla)) {
                    $parts[] = 'talla ' . $variant->talla;
                }

                if (!empty($variant->color)) {
                    $parts[] = 'color ' . $variant->color;
                }

                if (empty($parts)) {
                    return 'opción disponible';
                }

                return implode(' y ', $parts);
            })
            ->unique()
            ->values()
            ->implode('; ') . '.';
    }

    private function normalizeText(string $value): string
    {
        return trim(
            preg_replace(
                '/\s+/',
                ' ',
                Str::ascii(Str::lower($value))
            )
        );
    }

    /**
     * Busca productos. Primero exige que coincidan TODOS los términos (AND).
     * Si no hay resultados y hay más de un término, prueba con coincidencia
     * parcial (OR) y marca $approximate = true para avisar al cliente.
     *
     * Busca en: nombre_producto, marca, categoria.nombre_categoria y detalles (JSON).
     */
    private function searchProducts(
        array $criteria,
        string $userMessage,
        ?bool &$approximate = null,
        bool $allowApproximate = true
    ): array {
        $approximate = false;

        $searchTerm = trim((string) ($criteria['termino_busqueda'] ?? ''));
        $category = trim((string) ($criteria['categoria'] ?? ''));
        $brand = trim((string) ($criteria['marca'] ?? ''));
        $size = trim((string) ($criteria['talla'] ?? ''));
        $color = trim((string) ($criteria['color'] ?? ''));
        $budget = isset($criteria['presupuesto']) && is_numeric($criteria['presupuesto'])
            ? (float) $criteria['presupuesto']
            : null;

        $stopWords = [
            'para', 'con', 'una', 'uno', 'unos', 'unas',
            'quiero', 'busco', 'necesito', 'deseo', 'por',
            'favor', 'que', 'del', 'los', 'las', 'tengo',
            'ver', 'mostrar', 'muestrame', 'de', 'un',
            'el', 'la', 'me', 'gustaria', 'quisiera',
            'tipo', 'color', 'talla', 'tallas', 'colores',
            'stock', 'disponible', 'disponibles', 'hay',
            'tiene', 'tienen', 'otras', 'otros', 'otra',
            'otro', 'cuales', 'cuantas', 'cuantos',
            'unidades', 'queda', 'quedan', 'producto',
            'productos', 'este', 'esta', 'ese', 'esa',
            'como', 'tambien', 'si', 'es', 'son',
            'al', 'en', 'mi', 'su', 'sus'
        ];

        $searchText = Str::ascii(
            Str::lower($searchTerm . ' ' . $category . ' ' . $brand)
        );

        $terms = collect(
            preg_split('/[^\pL\pN]+/u', $searchText, -1, PREG_SPLIT_NO_EMPTY)
        )
            ->map(function ($term) {
                // "pieles" -> "piel", "pantalones" -> "pantalon"
                if (strlen($term) > 4 && Str::endsWith($term, 'es')) {
                    return substr($term, 0, -2);
                }

                // "vestidos" -> "vestido", "polos" -> "polo"
                if (strlen($term) > 3 && Str::endsWith($term, 's')) {
                    return substr($term, 0, -1);
                }

                return $term;
            })
            ->filter(fn ($term) => strlen($term) >= 2)
            ->reject(fn ($term) => in_array($term, $stopWords, true))
            ->unique()
            ->values()
            ->all();

        if (
            empty($terms) &&
            $category === '' &&
            $brand === '' &&
            ($budget === null || $budget <= 0)
        ) {
            return [];
        }

        $variantFilter = function ($query) use ($size, $color) {
            $query->where('stock', '>', 0);

            if ($size !== '') {
                $query->where('talla', 'like', '%' . $size . '%');
            }

            if ($color !== '') {
                $query->where('color', 'like', '%' . $color . '%');
            }
        };

        $runSearch = function (string $mode) use (
            $terms,
            $variantFilter,
            $budget,
            $category,
            $brand
        ) {
            $query = Producto::query()
                ->where('estado_producto', true)
                ->whereHas('variantes', $variantFilter)
                ->with([
                    'categoria',
                    'variantes' => $variantFilter,
                    'variantes.imagenes',
                ]);

            if ($budget !== null && $budget > 0) {
                $query->whereRaw(
                    '(CASE WHEN precio_oferta IS NOT NULL AND precio_oferta > 0 THEN precio_oferta ELSE precio END) <= ?',
                    [$budget]
                );

                $query->orderByRaw(
                    '(CASE WHEN precio_oferta IS NOT NULL AND precio_oferta > 0 THEN precio_oferta ELSE precio END) ASC'
                );
            }

            if ($category !== '') {
                $normalizedCategory = Str::ascii(Str::lower($category));

                $query->whereHas('categoria', function ($categoryQuery) use ($normalizedCategory) {
                    $categoryQuery->whereRaw(
                        'LOWER(nombre_categoria) LIKE ?',
                        ['%' . $normalizedCategory . '%']
                    );
                });
            }

            if ($brand !== '') {
                $normalizedBrand = Str::ascii(Str::lower($brand));

                $query->whereRaw(
                    'LOWER(marca) LIKE ?',
                    ['%' . $normalizedBrand . '%']
                );
            }

            if (!empty($terms)) {
                $query->where(function ($searchQuery) use ($terms, $mode) {
                    foreach ($terms as $term) {
                        $method = $mode === 'and' ? 'where' : 'orWhere';

                        $searchQuery->{$method}(function ($termQuery) use ($term) {
                            $termQuery
                                ->whereRaw(
                                    'LOWER(nombre_producto) LIKE ?',
                                    ['%' . $term . '%']
                                )
                                ->orWhereRaw(
                                    'LOWER(marca) LIKE ?',
                                    ['%' . $term . '%']
                                )
                                // Búsqueda en el campo JSON "detalles" (CAST a CHAR para MySQL/MariaDB)
                                ->orWhereRaw(
                                    'LOWER(CAST(detalles AS CHAR)) LIKE ?',
                                    ['%' . $term . '%']
                                )
                                ->orWhereHas('categoria', function ($categoryQuery) use ($term) {
                                    $categoryQuery->whereRaw(
                                        'LOWER(nombre_categoria) LIKE ?',
                                        ['%' . $term . '%']
                                    );
                                });
                        });
                    }
                });
            }

            return $query->limit(50)->get();
        };

        $products = $runSearch('and');

        if (
            $products->isEmpty() &&
            $allowApproximate &&
            count($terms) > 1
        ) {
            $products = $runSearch('or');

            if ($products->isNotEmpty()) {
                $approximate = true;
            }
        }

        $rankedProducts = $products->map(function ($product) use ($terms) {
            $name = Str::ascii(Str::lower($product->nombre_producto ?? ''));
            $brandName = Str::ascii(Str::lower($product->marca ?? ''));
            $categoryName = Str::ascii(
                Str::lower($product->categoria->nombre_categoria ?? '')
            );

            // Convertir el array "detalles" a texto plano para búsqueda
            $detailsText = '';
            if (is_array($product->detalles)) {
                $detailsText = Str::ascii(Str::lower(json_encode($product->detalles)));
            } elseif (!empty($product->detalles)) {
                $detailsText = Str::ascii(Str::lower((string) $product->detalles));
            }

            $searchableText = $name . ' ' . $brandName . ' ' . $categoryName . ' ' . $detailsText;

            $score = 0;

            foreach ($terms as $term) {
                if (Str::contains($searchableText, $term)) {
                    $score++;
                }
            }

            if (!empty($terms) && Str::contains($name, implode(' ', $terms))) {
                $score += 2;
            }

            $product->search_score = $score;

            return $product;
        });

        $rankedProducts = $rankedProducts
            ->sortByDesc('search_score')
            ->take(6)
            ->values();

        return $rankedProducts
            ->map(fn ($product) => ProductoResource::make($product)->resolve())
            ->all();
    }

    private function buildAvailabilityMessage(array $products, string $type): string
    {
        $lines = [];

        foreach ($products as $product) {
            $productName = $product['titulo'] ?? 'Producto';
            $variants = $product['variantes'] ?? [];

            $availableVariants = collect($variants)
                ->filter(fn ($variant) => (int) ($variant['stock'] ?? 0) > 0);

            if ($availableVariants->isEmpty()) {
                continue;
            }

            if ($type === 'stock') {
                $totalStock = $availableVariants->sum(
                    fn ($variant) => (int) ($variant['stock'] ?? 0)
                );

                $lines[] = "{$productName}: {$totalStock} unidades disponibles.";
            } elseif ($type === 'tallas') {
                $sizes = $availableVariants
                    ->pluck('talla')
                    ->filter()
                    ->unique()
                    ->values()
                    ->all();

                if (!empty($sizes)) {
                    $lines[] = "{$productName}: " . implode(', ', $sizes) . '.';
                }
            } elseif ($type === 'colores') {
                $colors = $availableVariants
                    ->pluck('color')
                    ->filter()
                    ->unique()
                    ->values()
                    ->all();

                if (!empty($colors)) {
                    $lines[] = "{$productName}: " . implode(', ', $colors) . '.';
                }
            } else {
                $variantDetails = $availableVariants
                    ->map(function ($variant) {
                        $details = [];

                        if (!empty($variant['talla'])) {
                            $details[] = 'talla ' . $variant['talla'];
                        }

                        if (!empty($variant['color'])) {
                            $details[] = 'color ' . $variant['color'];
                        }

                        $description = !empty($details)
                            ? implode(', ', $details)
                            : 'variante disponible';

                        return ucfirst($description) . ': ' . (int) $variant['stock'] . ' unidades';
                    })
                    ->all();

                $lines[] = "{$productName}: " . implode('; ', $variantDetails) . '.';
            }
        }

        if (empty($lines)) {
            return 'No encontré variantes con stock disponible para esa consulta.';
        }

        $intro = match ($type) {
            'stock' => 'Esta es la cantidad disponible en el catálogo:',
            'tallas' => 'Estas son las tallas que tenemos disponibles:',
            'colores' => 'Estos son los colores disponibles:',
            default => 'Encontré estas opciones disponibles:',
        };

        return $intro . "\n\n" . implode("\n", $lines);
    }
}