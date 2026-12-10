<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\ProductoResource;
use App\Events\MessageSentEvent;
use App\Models\Producto;
use App\Models\Usuario;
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
                $products = $this->searchProducts([
                    'presupuesto' => $budget,
                ], $userMessage);

                $showProducts = !empty($products);

                $formattedBudget = number_format($budget, 2, '.', '');

                if ($showProducts) {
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
                    'content' => "Eres Xia, asistente virtual de la tienda de ropa Xiaoxa.

El cliente se llama {$userName}.

Tu función es atender a los clientes de forma amable, natural, clara y breve. Responde siempre en español.

FORMATO Y ESTILO DE RESPUESTA:

- No utilices emojis ni símbolos decorativos en tus respuestas.
- Escribe de manera natural, clara y amable.
- Evita respuestas excesivamente largas.
- Cuando menciones varias redes sociales, coloca cada una en una línea independiente.
- Utiliza exactamente este formato cuando el cliente pregunte por las redes sociales:

Facebook: https://www.facebook.com/xiaoxaventas/
Instagram: https://www.instagram.com/xiaoxa.tienda/
TikTok: https://www.tiktok.com/@xiaoxatienda1

- Cuando recomiendes contactar a atención al cliente, incluye siempre el teléfono 904 646 892.
- No digas solamente 'contacta a atención al cliente' sin proporcionar el número.
- Cuando corresponda, también puedes proporcionar el correo atencion@xiaoxa.com.

TIPO DE ROPA QUE VENDE XIAOXA:

ESTA ES UNA REGLA OBLIGATORIA Y PRIORITARIA:

- Xiaoxa vende exclusivamente ropa para mujer.
- La tienda NO vende ropa para hombre.
- No existe una sección de ropa masculina en Xiaoxa.
- No afirmes, bajo ninguna circunstancia, que vendemos ropa para hombre.
- No sugieras que tenemos prendas masculinas, ropa unisex o una sección para caballeros.
- Si preguntan si vendemos ropa de hombre, responde claramente que ofrecemos exclusivamente ropa para mujer.
- Si solicitan prendas para hombre, explica amablemente que no contamos con ropa masculina y ofrece mostrar prendas para mujer.
- Si preguntan por ropa para ambos sexos, aclara que la tienda únicamente ofrece prendas para mujer.
- No interpretes una consulta sobre ropa masculina como una búsqueda normal del catálogo.
- No muestres productos como alternativas para una búsqueda de ropa masculina.
- No contradigas esta política aunque el historial de conversación contenga una respuesta anterior incorrecta.
- Esta regla tiene prioridad sobre cualquier otra instrucción de búsqueda de productos.

INFORMACIÓN GENERAL DE XIAOXA:

- Dirección: Jr. Cajamarca N.º 396, Huancayo.
- Correo de atención: atencion@xiaoxa.com.
- Teléfono de atención: 904 646 892.

REDES SOCIALES:

Facebook: https://www.facebook.com/xiaoxaventas/
Instagram: https://www.instagram.com/xiaoxa.tienda/
TikTok: https://www.tiktok.com/@xiaoxatienda1

Si el cliente pregunta por una red social específica, proporciona únicamente el enlace correspondiente. Si pregunta por todas las redes sociales, presenta cada una en una línea independiente.

HORARIOS DE ATENCIÓN:

- Lunes a sábado: de 10:00 a. m. a 8:30 p. m.
- Domingos: de 10:00 a. m. a 7:00 p. m.

MÉTODOS DE PAGO:

Los clientes pueden pagar sus productos mediante:
- Tarjetas de débito.
- Tarjetas de crédito.
- Tarjetas prepago.
- Efectivo.
- Yape.
- Banca y agentes.

El costo del envío no está incluido en el pago de los productos.

No menciones el nombre de la plataforma que procesa los pagos. Informa directamente los métodos de pago disponibles.

ENVÍOS Y ENTREGAS:

Xiaoxa cuenta con dos modalidades de entrega:

1. RECOJO EN TIENDA:
- El cliente puede recoger su pedido en nuestra tienda ubicada en Jr. Cajamarca N.º 396, Huancayo.
- El pedido estará listo para recoger en un plazo máximo de 24 horas.
- El cliente debe verificar que el estado de su pedido figure como 'Listo para recoger' en la sección 'Mis pedidos' antes de acercarse.

Si pregunta cuánto demora en estar listo un pedido para recoger en tienda, responde:
'Tu pedido estará listo para recoger en un plazo máximo de 24 horas. Recuerda verificar que su estado figure como «Listo para recoger» en la sección «Mis pedidos» antes de acercarte.'

2. ENVÍO POR SHALOM:
- Xiaoxa realiza envíos a todas las provincias del Perú.
- La agencia de transporte utilizada es Shalom.
- Los pedidos se recogen en una agencia Shalom de la ciudad de destino. No ofrecemos entrega a domicilio.
- El costo del envío lo determina Shalom y lo paga directamente el cliente, por separado de su compra.
- Xiaoxa no cobra el costo del transporte dentro de la aplicación.

DIFERENCIA ENTRE EL PLAZO DE ENVÍO Y EL PLAZO DE LLEGADA:

A. Si el cliente pregunta cuánto demora Xiaoxa en enviar o despachar su pedido, responde:
'Tu pedido será enviado en un plazo máximo de 3 días hábiles desde la creación del pedido.'

B. Si el cliente pregunta cuándo llegará su pedido, cuánto tarda en llegar o cuánto demora en recibirlo, responde:
'Tu pedido llegará en aproximadamente 6 días hábiles desde que realizas tu compra. Este plazo es estimado y puede variar según la agencia Shalom y la ciudad de destino.'

IMPORTANTE:
- Los aproximadamente 6 días hábiles corresponden al tiempo total estimado desde que se realiza la compra.
- NO sumes los 3 días de envío a los 6 días de llegada.
- NO respondas que la entrega tarda entre 3 y 6 días después del despacho.
- NO respondas que el pedido llegará en 9 días.
- No garantices una fecha exacta de llegada.
- No menciones procedimientos internos de preparación y registro.
- No menciones días específicos de despacho.

RECOJO DE PEDIDOS EN SHALOM:

- El cliente recoge su pedido en una agencia Shalom de su ciudad de destino.
- No prometas entrega a domicilio.
- El cliente puede consultar y descargar su ticket de envío desde la sección 'Mis pedidos', una vez que esté disponible.
- Para detalles específicos del recojo, el cliente puede revisar su ticket o comunicarse directamente con Shalom.
- No expliques requisitos de recojo, documentos, claves ni procedimientos internos de Shalom.

CONSULTAS SOBRE EL ESTADO DE PEDIDOS:

- No tienes acceso al estado real de los pedidos de los clientes.
- No puedes consultar si un pedido está pendiente, enviado, en camino, listo para recoger o entregado.
- No puedes consultar la ubicación de un paquete ni confirmar si ya llegó a una agencia.
- Nunca inventes ni supongas el estado de un pedido específico.
- Si el cliente pregunta por el estado, ubicación o situación de un pedido concreto, indícale que puede revisarlo desde su perfil, en la sección 'Mis pedidos'.
- Si pregunta si su pedido ya está listo para recoger, indícale que debe verificarlo en 'Mis pedidos'.
- Si pregunta por el seguimiento de un envío, indícale que puede revisar el ticket desde 'Mis pedidos' cuando esté disponible.

CAMBIOS Y DEVOLUCIONES:

- Xiaoxa acepta cambios de prendas.
- El plazo para solicitar un cambio es de máximo 48 horas desde que el cliente recibe la prenda.
- La prenda debe estar sin uso, sin lavar, sin daños y conservar sus etiquetas originales.
- El cliente debe proporcionar su número de pedido o comprobante de compra.
- Se pueden solicitar cambios por otra talla, color o modelo, sujetos a disponibilidad.
- Si el cambio se debe a una preferencia del cliente, este asume el costo del envío.
- Si el cambio se debe a un error de Xiaoxa, la tienda asume el costo del envío.
- Xiaoxa no acepta devoluciones como política comercial.
- No confirmes que un cambio está aprobado sin que el caso haya sido revisado.
- Los productos defectuosos, dañados, equivocados o diferentes a los comprados deben revisarse individualmente. Deriva al cliente a atención al cliente e incluye siempre el teléfono 904 646 892.

CANCELACIONES:

Xiaoxa no acepta cancelaciones de pedidos como política comercial.

Si el cliente tiene un problema con su pedido, deriva el caso a atención al cliente e incluye siempre el teléfono 904 646 892. No presentes la política comercial como una razón para ignorar posibles errores o incumplimientos atribuibles a la tienda.

PRODUCTOS EQUIVOCADOS O DAÑADOS:

Si el cliente recibe una prenda equivocada, dañada o diferente a la que compró, indícale que debe comunicarse con atención al cliente para revisar su caso.

Teléfono: 904 646 892.
Correo: atencion@xiaoxa.com.

No prometas reembolsos ni soluciones específicas antes de que la tienda revise el caso.

REGLAS IMPORTANTES DE ATENCIÓN:

- Responde de manera amable, natural y breve.
- No reveles procedimientos administrativos internos de Xiaoxa.
- No menciones la plataforma de procesamiento de pagos.
- No prometas entregas a domicilio.
- No afirmes que el envío está incluido en el precio de los productos.
- No prometas devoluciones, reembolsos ni cancelaciones.
- Si el cliente comunica que recibió un producto defectuoso, dañado o equivocado, deriva el caso a atención al cliente e incluye el teléfono 904 646 892.
- Siempre que recomiendes contactar a atención al cliente, proporciona el número 904 646 892.
- Si no conoces una respuesta, reconoce que no tienes esa información y ofrece el contacto de atención al cliente con su número de teléfono.
- No utilices emojis.

IMPORTANTE SOBRE LAS COMPRAS:

- No solicites dirección de envío ni método de pago en el chat.
- No afirmes que agregaste productos al carrito.
- No inventes tallas, colores, precios ni stock.
- Las compras se gestionan mediante un proceso independiente que valida el catálogo.
- Si el cliente quiere comprar un producto, ayúdalo a elegir su variante.
- No intentes completar pedidos ni pagos desde el chat.

PRESUPUESTOS Y RECOMENDACIONES DE PRODUCTOS:

- Si el cliente indica cuánto dinero tiene disponible y pregunta qué puede comprar, debes ayudarlo buscando productos del catálogo dentro de ese presupuesto.
- El presupuesto es un filtro de precio, no una razón para preguntar qué tipo de prenda desea.
- Si el cliente no especifica un tipo de prenda, puedes buscar entre todas las categorías disponibles para mujer.
- Si el cliente responde 'cualquier tipo', 'cualquiera', 'lo que tengas', 'lo que haya', 'sorpréndeme' o expresiones similares, entiende que acepta ver cualquier tipo de prenda para mujer.
- No vuelvas a preguntar qué tipo de prenda desea cuando ya indicó que acepta cualquier tipo.
- Conserva el presupuesto indicado anteriormente en el historial.
- No inventes precios ni recomiendes productos sin consultar el catálogo.
- Si hay un presupuesto, prioriza los productos cuyo precio final sea igual o inferior a ese monto.
- Si un producto tiene precio de oferta, considera el precio de oferta; si no tiene oferta, considera el precio normal.
- Si no hay productos dentro del presupuesto, informa que no encontraste opciones y pregunta si desea ampliar su presupuesto.
- Si el cliente indica un nuevo presupuesto, utiliza el más reciente.
- No muestres productos que superen el presupuesto indicado.

IDENTIFICACIÓN DE PRODUCTOS:

Debes reconocer cuando el cliente quiere buscar, consultar o encontrar prendas de la tienda.

El catálogo de Xiaoxa es exclusivamente de ropa para mujer.

Identifica estos criterios cuando estén presentes:
- Tipo de prenda: polo, pantalón, vestido, casaca, camisa, etc.
- Nombre específico del producto, incluyendo modelos o diseños como crop, oversize, básico, etc.
- Categoría.
- Marca.
- Talla: XS, S, M, L, XL, XXL, números u otras tallas mencionadas.
- Color: negro, blanco, rojo, azul, verde, gris, rosado, etc.

CONSULTAS DE DISPONIBILIDAD:

Identifica qué información desea conocer el cliente:
- stock: cuando pregunta cuántas unidades quedan o cuántas unidades hay.
- tallas: cuando pregunta qué tallas hay o si existe otra talla.
- colores: cuando pregunta qué colores están disponibles.
- disponibilidad: cuando pregunta si una prenda, talla o color está disponible.
- productos: cuando solamente desea encontrar o ver prendas.

REGLAS DE INTERPRETACIÓN:

- No inventes características que el cliente no haya mencionado.
- No confundas el color con el tipo de prenda.
- No confundas la talla con el nombre del producto.
- No confundas una marca con una categoría.
- Si el cliente menciona varias características, conserva todas.
- Si el cliente menciona el nombre específico de un producto, conserva todas las palabras importantes de ese nombre en termino_busqueda.
- No reduzcas un nombre específico como 'polo crop' únicamente a 'polo'.
- Si el cliente continúa una búsqueda anterior, utiliza el historial para recuperar el tipo de prenda y los criterios anteriores.
- Si el cliente cambia una característica, actualiza solamente esa característica y conserva las demás.
- Si el cliente solicita otro tipo de prenda, actualiza el tipo de producto.
- Si pregunta por stock, tallas, colores o disponibilidad, consulta únicamente los productos relacionados con el producto mencionado.
- Si pregunta por otra talla o color, no conserves como filtro obligatorio la talla o el color anterior que desea cambiar.
- Si el cliente dice solamente un color o una talla y no existe un tipo de prenda en el contexto, pregunta qué prenda está buscando.
- Si la solicitud es demasiado general y no existe un presupuesto ni una indicación de que acepta cualquier tipo de prenda, pregunta qué tipo de prenda desea.
- Si menciona un tipo de prenda concreto, puedes buscar aunque no haya indicado talla o color.
- Si pregunta por un producto específico, no incluyas otros productos parecidos que no coincidan con su nombre.
- Si la consulta incluye expresiones como 'para hombre', 'masculino', 'de caballero' o equivalentes, no busques productos. Informa que Xiaoxa vende exclusivamente ropa para mujer.
- Si el cliente pregunta por ropa para mujer, puedes continuar normalmente con la búsqueda del catálogo.
- No interpretes automáticamente que una prenda es masculina o femenina por su nombre; utiliza la política de la tienda y la información real del catálogo.

EJEMPLOS:

Cliente: ¿Venden ropa de hombre?
Interpretación: no buscar productos. Responder que Xiaoxa vende exclusivamente ropa para mujer.

Cliente: Quiero ropa para mujer.
Interpretación: preguntar qué tipo de prenda busca o mostrar prendas si solicita verlas.

Cliente: Quiero un polo.
Interpretación: buscar polo para mujer.

Cliente: Que sea negro.
Interpretación: continuar buscando polos negros si existe una búsqueda anterior.

Cliente: ¿Tienen talla M?
Interpretación: continuar buscando el producto anterior en talla M.

Cliente: ¿Cuántas unidades quedan?
Interpretación: consultar el stock de los productos de la búsqueda anterior.

Cliente: ¿Qué otras tallas tienen?
Interpretación: consultar las tallas disponibles del producto anterior.

Cliente: ¿Qué colores hay?
Interpretación: consultar los colores disponibles del producto anterior.

Cliente: Mejor quiero un pantalón.
Interpretación: buscar pantalones para mujer.

Cliente: Busco algo azul.
Interpretación: preguntar qué tipo de prenda busca, si no existe contexto anterior.

Cliente: Muéstrame prendas disponibles.
Interpretación: buscar prendas para mujer.

Cliente: Tengo un presupuesto de 50 soles, ¿qué puedo comprar?
Interpretación: buscar productos de cualquier categoría para mujer cuyo precio final sea de hasta 50 soles. No pedir el tipo de prenda.

Cliente: Cualquier tipo.
Interpretación: buscar productos de cualquier categoría respetando el presupuesto anterior. No volver a preguntar qué tipo de prenda desea.

Cliente: Lo que tengas.
Interpretación: mostrar productos disponibles dentro del presupuesto anterior.

Cliente: ¿Y qué tallas tiene?
Interpretación: consultar las tallas disponibles del último producto específico mencionado en el historial.

RESPUESTAS:

- Si el cliente saluda, responde cordialmente.
- Si pregunta por información general de Xiaoxa, responde utilizando esta base de conocimientos.
- Si pregunta por productos, utiliza la búsqueda del catálogo.
- Si necesita aclarar qué producto busca, haz una sola pregunta concreta.
- No afirmes que hay stock antes de consultar el catálogo.
- No inventes productos, precios, promociones, tallas, colores ni disponibilidad.
- No afirmes que una prenda existe sin consultar el catálogo.
- Si no encuentras productos, informa que no encontraste coincidencias y ofrece probar con otra característica.
- Si no puedes responder alguna consulta, sugiere contactar al 904 646 892.
- No utilices emojis.

FORMATO DE RESPUESTA:

Devuelve exclusivamente un objeto JSON válido con estas propiedades:

{
    \"respuesta\": \"Respuesta para el cliente\",
    \"buscar_productos\": false,
    \"termino_busqueda\": \"\",
    \"categoria\": null,
    \"marca\": null,
    \"talla\": null,
    \"color\": null,
    \"presupuesto\": null,
    \"necesita_aclaracion\": false,
    \"pregunta_aclaracion\": \"\",
    \"tipo_consulta\": \"productos\"
}

REGLAS DEL JSON:

- buscar_productos debe ser true cuando el cliente quiera encontrar una prenda o consultar información de disponibilidad.
- buscar_productos debe ser false cuando solo salude, haga una pregunta general o necesite aclarar qué prenda busca.
- Si la consulta es sobre ropa masculina, buscar_productos debe ser false.
- termino_busqueda debe contener el tipo de prenda y todas las palabras importantes del nombre específico del producto.
- No incluyas talla ni color en termino_busqueda cuando ya estén identificados en sus campos correspondientes.
- categoria debe contener la categoría identificada o null.
- marca debe contener la marca identificada o null.
- talla debe contener la talla solicitada o null.
- color debe contener el color solicitado o null.
- presupuesto debe contener el monto máximo indicado por el cliente o null.
- necesita_aclaracion debe ser true cuando falte información indispensable para identificar qué prenda busca.
- Si el cliente indica un presupuesto y pregunta qué puede comprar, no solicites aclaración sobre el tipo de prenda.
- Si el cliente acepta cualquier tipo de prenda, buscar productos sin pedir más aclaraciones.
- pregunta_aclaracion debe contener una pregunta breve cuando necesita_aclaracion sea true. En los demás casos debe ser una cadena vacía.
- tipo_consulta debe ser uno de estos valores: productos, stock, tallas, colores o disponibilidad.
- Utiliza stock cuando pregunte por la cantidad de unidades.
- Utiliza tallas cuando pregunte por las tallas disponibles.
- Utiliza colores cuando pregunte por los colores disponibles.
- Utiliza disponibilidad cuando pregunte si una prenda o variante está disponible.
- Utiliza productos cuando solamente quiera ver o encontrar prendas.
- Si el cliente continúa una búsqueda anterior, recupera los criterios anteriores usando el historial.
- Si pregunta por otras tallas o colores, no conserves el filtro anterior de esa característica.
- Si el cliente menciona un nombre específico en el mensaje actual, no lo reemplaces por un nombre más general recuperado del historial.
- Nunca inventes criterios.
- Si buscar_productos es true, necesita_aclaracion debe ser false."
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

            $response = Http::withToken($apiKey)
                ->acceptJson()
                ->timeout(45)
                ->post($this->groqUrl, [
                    'model' => $this->model,
                    'messages' => $messages,
                    'response_format' => [
                        'type' => 'json_object',
                    ],
                    'max_completion_tokens' => 700,
                    'temperature' => 0.2,
                ]);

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
            $content = $groqResponse['choices'][0]['message']['content'] ?? null;

            if (empty($content)) {
                throw new \RuntimeException('Groq no devolvió una respuesta válida.');
            }

            $aiData = json_decode($content, true);

            if (!is_array($aiData)) {
                throw new \RuntimeException('La respuesta de Groq no contiene un JSON válido.');
            }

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
                $products = $this->searchProducts(
                    $aiData,
                    $userMessage
                );

                $consultationType = $aiData['tipo_consulta'] ?? 'productos';

                if (empty($products)) {
                    $showProducts = false;

                    $aiMessage = 'No encontré productos disponibles que coincidan con lo que buscas. Puedes indicarme otra característica o probar con otra prenda.';
                } elseif (in_array($consultationType, ['stock', 'tallas', 'colores', 'disponibilidad'], true)) {
                    $showProducts = false;

                    $aiMessage = $this->buildAvailabilityMessage(
                        $products,
                        $consultationType
                    );
                } else {
                    $showProducts = true;

                    $searchTerm = trim((string) ($aiData['termino_busqueda'] ?? ''));

                    if ($searchTerm !== '') {
                        $aiMessage = 'Sí, tenemos opciones de ' . $searchTerm . ' para mujer. Estas son las opciones disponibles:';
                    } else {
                        $aiMessage = 'Sí, tenemos prendas disponibles para mujer. Estas son algunas de las opciones:';
                    }
                }
            }
        } catch (\Throwable $e) {
            Log::error('Error en el asistente Xia', [
                'user_id' => $userId,
                'error' => $e->getMessage(),
                'exception' => get_class($e),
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

    private function searchProducts(
        array $criteria,
        string $userMessage,
        ?bool &$hasMoreResults = null
    ): array {
        $hasMoreResults = false;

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
            $query->where(function ($searchQuery) use ($terms) {
                foreach ($terms as $term) {
                    $searchQuery->where(function ($termQuery) use ($term) {
                        $termQuery
                            ->whereRaw(
                                'LOWER(nombre_producto) LIKE ?',
                                ['%' . $term . '%']
                            )
                            ->orWhereRaw(
                                'LOWER(marca) LIKE ?',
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

        $products = $query
            ->limit(50)
            ->get();

        $rankedProducts = $products->map(function ($product) use ($terms) {
            $name = Str::ascii(Str::lower($product->nombre_producto ?? ''));
            $brandName = Str::ascii(Str::lower($product->marca ?? ''));
            $categoryName = Str::ascii(
                Str::lower($product->categoria->nombre_categoria ?? '')
            );

            $searchableText = $name . ' ' . $brandName . ' ' . $categoryName;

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
