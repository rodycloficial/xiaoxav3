@extends('layouts.app')

@section('title', $producto->nombre_producto . ' - Xiaoxa')

@section('content')

@php
    $variantesPorColor = $producto->variantes->groupBy('color');
    $colores = $variantesPorColor->keys()->filter();
    $tallas = $producto->variantes->pluck('talla')->unique();

    $coloresUnicos = [];

    foreach ($colores as $color) {
        $variante = $producto->variantes->where('color', $color)->first();

        $coloresUnicos[] = [
            'nombre' => $color,
            'hex' => $variante->color_hex ?? '#cccccc'
        ];
    }

    $todasLasImagenes = $producto->variantes
        ->flatMap(fn($v) => $v->imagenes->map(fn($i) => [
            'ruta' => url('/api/imagen/' . $i->imagen),
        ]))
        ->unique('ruta')
        ->values();

    $esColorClaro = function ($hex) {
        $hex = ltrim($hex, '#');

        if (strlen($hex) !== 6) return false;

        $r = hexdec(substr($hex, 0, 2));
        $g = hexdec(substr($hex, 2, 2));
        $b = hexdec(substr($hex, 4, 2));

        $luminancia = (0.299 * $r + 0.587 * $g + 0.114 * $b);

        return $luminancia > 230;
    };

    $productoDisponible = (bool) $producto->estado_producto
        && (int) ($producto->stock_disponible ?? 0) > 0;

    $variantesConImagenes = $producto->variantes->map(function ($v) {
        return [
            'id_variante' => $v->id_variante,
            'color' => $v->color,
            'talla' => $v->talla,
            'stock_disponible' => (int) ($v->stock_disponible ?? $v->stock),
            'imagenes' => $v->imagenes
                ->map(fn($i) => url('/api/imagen/' . $i->imagen))
                ->toArray(),
        ];
    });
@endphp

<div class="max-w-7xl mx-auto px-4 sm:px-8 pt-6 pb-2">
    <div class="flex items-center gap-2 flex-wrap">
        <a href="{{ route('home') }}" class="flex items-center gap-1" title="Volver al inicio">
            <span class="text-base font-normal text-black">Inicio</span>
            <x-heroicon-o-chevron-right class="w-3 h-3 text-black" />
        </a>

        @if($producto->categoria)
            <a href="{{ route('home', ['categoria' => $producto->categoria->nombre_categoria]) }}" class="flex items-center gap-1">
                <span class="text-base font-normal text-black">
                    {{ ucwords(strtolower($producto->categoria->nombre_categoria)) }}
                </span>
                <x-heroicon-o-chevron-right class="w-3 h-3 text-black" />
            </a>
        @endif

        <span class="text-base font-normal text-black truncate">
            {{ ucwords(strtolower($producto->nombre_producto)) }}
        </span>
    </div>
</div>

<main class="max-w-7xl mx-auto px-4 sm:px-8 py-8">
    <div class="flex flex-col lg:flex-row items-start">

        <div class="w-full lg:w-[65%] min-w-0">
            <div class="flex min-w-0">

                <div class="hidden sm:flex flex-col gap-3 w-[84px] shrink-0 max-h-[800px] overflow-y-auto overflow-x-hidden scroll-gallery px-[6px] py-[6px]">
                    @foreach($todasLasImagenes as $index => $img)
                        <button type="button"
                                onclick="cambiarImagen(this, {{ Illuminate\Support\Js::from($img['ruta']) }})"
                                class="thumbnail-btn {{ $index === 0 ? 'thumbnail-active' : '' }} w-[66px] h-[100px] flex-shrink-0 bg-transparent p-0">
                            <img src="{{ $img['ruta'] }}" class="block w-full h-full object-cover">
                        </button>
                    @endforeach
                </div>

                <div class="flex-1 min-w-0 relative overflow-hidden flex items-start justify-center">
                    <div class="imagen-principal-wrapper relative w-full">
                        <img id="imagen-principal"
                             src="{{ $todasLasImagenes->first()['ruta'] ?? '' }}"
                             alt="{{ $producto->nombre_producto }}">

                        <button type="button" id="btn-prev-img" onclick="imagenAnterior()" class="sm:hidden absolute left-2 top-1/2 -translate-y-1/2 bg-white/80 rounded-full p-2 shadow-md z-10 hidden">
                            <x-heroicon-o-chevron-left class="w-5 h-5 text-black" />
                        </button>

                        <button type="button" id="btn-next-img" onclick="imagenSiguiente()" class="sm:hidden absolute right-2 top-1/2 -translate-y-1/2 bg-white/80 rounded-full p-2 shadow-md z-10">
                            <x-heroicon-o-chevron-right class="w-5 h-5 text-black" />
                        </button>
                    </div>
                </div>
            </div>
        </div>

        <div class="w-full lg:w-[35%] space-y-0 px-4 sm:px-0 mt-6 lg:mt-0">

            <div class="pb-5 mt-2">
                <p class="text-xs font-semibold text-gray-400 uppercase tracking-[0.2em] mb-2">{{ $producto->marca }}</p>

                <h1 class="text-[35px] font-normal leading-snug text-gray-800">
                    {{ ucwords(strtolower($producto->nombre_producto)) }}
                </h1>
            </div>

            @if($producto->precio_oferta)
                <div class="flex items-center gap-3 flex-wrap">
                    <span class="text-[40px] font-normal text-red-500">
                        S/ {{ number_format($producto->precio_oferta, 2) }}
                    </span>

                    <span class="text-[30px] text-gray-500 line-through">
                        S/ {{ number_format($producto->precio, 2) }}
                    </span>

                    <span class="bg-red-500 text-white text-[15px] font-semibold leading-none min-w-[46px] text-center px-1 py-1.5 rounded-md shadow-sm">
                        -{{ abs($producto->descuento) }}%
                    </span>
                </div>
            @else
                <span class="text-[40px] font-normal text-gray-900">
                    S/ {{ number_format($producto->precio, 2) }}
                </span>
            @endif

            @if(!empty($producto->detalles) && count($producto->detalles) > 0)
                <div class="py-5">
                    <p class="text-lg font-semibold mb-3">Detalles</p>

                    <ul class="space-y-2">
                        @foreach($producto->detalles as $detalle)
                            @if(!empty(trim($detalle)))
                                <li class="flex items-start gap-2 text-sm leading-relaxed">
                                    <span class="w-1.5 h-1.5 rounded-full bg-gray-700 flex-shrink-0 mt-2"></span>
                                    <span>{{ $detalle }}</span>
                                </li>
                            @endif
                        @endforeach
                    </ul>
                </div>
            @endif

            @if(!$productoDisponible)
                <div class="py-5">
                    <p class="text-sm font-semibold text-red-600">
                        Producto agotado temporalmente.
                    </p>
                </div>
            @else

                @if(count($coloresUnicos) > 0)
                    <div class="py-4">
                        <div class="flex items-baseline gap-2 mb-3">
                            <p class="text-sm font-bold text-gray-900">Color:</p>
                            <span id="color-seleccionado" class="text-sm text-gray-700"></span>
                        </div>

                        <div class="flex flex-wrap gap-3">
                            @foreach($coloresUnicos as $c)
                                <button type="button"
                                        onclick="seleccionarColor(this, {{ Illuminate\Support\Js::from($c['nombre']) }})"
                                        class="color-btn w-10 h-10 rounded-full transition-all box-border {{ $esColorClaro($c['hex']) ? 'color-claro' : '' }}"
                                        style="--color: {{ $c['hex'] }}; background-color: var(--color);"
                                        data-color="{{ $c['nombre'] }}"
                                        data-color-hex="{{ $c['hex'] }}"
                                        data-claro="{{ $esColorClaro($c['hex']) ? '1' : '0' }}"
                                        title="{{ $c['nombre'] }}">
                                </button>
                            @endforeach
                        </div>
                    </div>
                @endif

                <div class="py-4">
                    <p class="text-sm font-bold mb-3">Talla:</p>

                    <div class="flex flex-wrap gap-2">
                        @foreach($tallas as $talla)
                            <button type="button"
                                    onclick="selectTalla(this)"
                                    class="talla-btn w-12 h-9 border-2 border-gray-400 rounded-lg text-sm font-semibold text-gray-900 bg-white"
                                    data-talla="{{ $talla }}">
                                {{ $talla }}
                            </button>
                        @endforeach
                    </div>

                    <p id="toast-error" class="text-xs text-red-600 mt-1.5 font-medium opacity-0 transition-opacity duration-300 pointer-events-none"></p>
                </div>

                <div class="pt-2 pb-6">
                    <form id="form-carrito" action="{{ route('carrito.add', $producto->id_producto) }}" method="POST">
                        @csrf

                        <input type="hidden" name="color" id="input-color">
                        <input type="hidden" name="talla" id="input-talla">
                        <input type="hidden" name="id_variante" id="input-variante">
                        <input type="hidden" name="cantidad" id="input-cantidad" value="1">

                        <div class="flex items-center gap-3">
                            <div id="quantity-controls" class="flex items-center border-2 border-gray-400 rounded-lg overflow-hidden transition-all">
                                <button type="button" id="btn-minus" onclick="disminuirCantidad()" disabled
                                        class="w-9 h-11 flex items-center justify-center text-gray-600 hover:bg-gray-100 transition disabled:cursor-not-allowed disabled:hover:bg-transparent">
                                    <x-heroicon-o-minus class="w-4 h-4" />
                                </button>

                                <span id="cantidad-display" class="w-8 text-center text-sm font-semibold">1</span>

                                <button type="button" id="btn-plus" onclick="aumentarCantidad()" disabled
                                        class="w-9 h-11 flex items-center justify-center text-gray-600 hover:bg-gray-100 transition disabled:cursor-not-allowed disabled:hover:bg-transparent">
                                    <x-heroicon-o-plus class="w-4 h-4" />
                                </button>
                            </div>

                            <button type="submit"
                                    id="btn-agregar-carrito"
                                    class="flex-1 bg-gray-900 text-white rounded-lg h-11 text-xs font-bold uppercase tracking-wider hover:bg-gray-800 active:scale-[0.99] transition-all">
                                Agregar a la bolsa
                            </button>
                        </div>
                    </form>
                </div>
            @endif

        </div>
    </div>
</main>

@if(session('error'))
    <div id="toast-producto-no-disponible"
         role="alert"
         aria-live="assertive"
         class="fixed bottom-6 left-1/2 z-[9999] w-[calc(100%-32px)] max-w-md -translate-x-1/2 translate-y-4 opacity-0 pointer-events-none transition-all duration-300">

        <div class="flex items-center justify-between gap-4 rounded-xl bg-gray-900 px-5 py-4 text-white shadow-xl">
            <p class="flex-1 text-left text-sm font-medium leading-relaxed">
                {{ session('error') }}
            </p>

            <button type="button"
                    onclick="cerrarToastProducto()"
                    aria-label="Cerrar mensaje"
                    class="shrink-0 flex items-center justify-center text-white/80 hover:text-white transition-colors">
                <x-heroicon-o-x-mark class="w-5 h-5" />
            </button>
        </div>
    </div>
@endif

@endsection

@push('styles')
<style>
    .imagen-principal-wrapper {
        position: relative;
        width: 100%;
        max-width: 640px;
        aspect-ratio: 4 / 5;
        overflow: hidden;
        background-color: #fff;
    }

    .imagen-principal-wrapper img#imagen-principal {
        position: absolute;
        top: 0;
        left: 0;
        width: 100%;
        height: 100%;
        object-fit: contain;
        object-position: center;
    }

    .thumbnail-btn {
        flex-shrink: 0;
        width: 66px;
        height: 100px;
        border: none;
        outline: none;
        box-shadow: none;
        overflow: visible;
        transition: box-shadow 0.2s ease;
    }

    .thumbnail-btn img {
        display: block;
        width: 100%;
        height: 100%;
        object-fit: cover;
    }

    .thumbnail-active {
        box-shadow: 0 0 0 3px #fff, 0 0 0 4.5px #111;
    }

    .color-btn {
        box-sizing: border-box;
        border: 0;
        transition: box-shadow 0.2s ease;
    }

    .color-btn.color-activo {
        box-shadow: inset 0 0 0 3px var(--color), inset 0 0 0 5px #fff;
    }

    .color-btn.color-activo-negro {
        box-shadow: inset 0 0 0 3px var(--color), inset 0 0 0 5px #aaa;
    }

    .color-btn.color-claro {
        box-shadow: inset 0 0 0 1px rgba(0,0,0,0.08);
    }

    .color-btn.color-claro.color-activo {
        box-shadow: inset 0 0 0 1px rgba(0,0,0,0.08), inset 0 0 0 4px var(--color), inset 0 0 0 5.5px #fff;
    }

    .color-btn.color-claro.color-activo-negro {
        box-shadow: inset 0 0 0 1px rgba(0,0,0,0.08), inset 0 0 0 4px var(--color), inset 0 0 0 5.5px #aaa;
    }

    .color-btn:disabled {
        opacity: 0.35;
        cursor: not-allowed;
        filter: grayscale(1);
    }

    .talla-btn {
        box-sizing: border-box;
        font-weight: 600;
        color: #000 !important;
        background-color: #fff;
        border-color: #9ca3af;
        text-decoration: none !important;
    }

    .talla-btn.talla-activa {
        background-color: #000 !important;
        color: #fff !important;
        border-color: #000 !important;
    }

    .talla-btn:disabled,
    .talla-btn.talla-bloqueada {
        color: #9ca3af !important;
        text-decoration: none !important;
        cursor: default !important;
        opacity: 1;
    }

    #quantity-controls button:disabled {
        cursor: default !important;
    }

    #quantity-controls button:not(:disabled) {
        cursor: pointer;
    }

    .scroll-gallery {
        overflow-x: hidden;
    }

    .scroll-gallery::-webkit-scrollbar {
        width: 3px;
        height: 0;
    }

    .scroll-gallery::-webkit-scrollbar-track {
        background: transparent;
    }

    .scroll-gallery::-webkit-scrollbar-thumb {
        background: #ccc;
        border-radius: 99px;
    }
</style>
@endpush

@push('scripts')
<script>
    const variantes = @json($producto->variantes);
    const enCarrito = @json($enCarrito ?? []);
    const isAuth = {{ Auth::check() ? 'true' : 'false' }};
    const productoDisponible = @json($productoDisponible);
    const variantesConImagenes = @json($variantesConImagenes);
    const todasLasImagenesJs = @json($todasLasImagenes);

    let colorSeleccionado = "";
    let tallaSeleccionada = "";
    let cantidad = 1;
    let stockMaximo = 0;
    let indiceImagenActual = 0;

    function stockDisponibleVariante(variante) {
        return Math.max(
            0,
            parseInt(variante.stock_disponible ?? variante.stock) || 0
        );
    }

    function cantidadEnCarrito(variante) {
        return Math.max(
            0,
            parseInt(enCarrito[variante.id_variante] || 0)
        );
    }

    function unidadesParaAgregar(variante) {
        return Math.max(
            0,
            stockDisponibleVariante(variante) - cantidadEnCarrito(variante)
        );
    }

    function varianteTieneStock(variante) {
        return variante && stockDisponibleVariante(variante) > 0;
    }

    function actualizarFlechas() {
        const btnPrev = document.getElementById('btn-prev-img');
        const btnNext = document.getElementById('btn-next-img');

        if (!btnPrev || !btnNext) return;

        btnPrev.classList.toggle('hidden', indiceImagenActual === 0);

        btnNext.classList.toggle(
            'hidden',
            indiceImagenActual >= todasLasImagenesJs.length - 1
        );
    }

    function imagenAnterior() {
        if (indiceImagenActual > 0) {
            indiceImagenActual--;

            document.getElementById('imagen-principal').src =
                todasLasImagenesJs[indiceImagenActual].ruta;

            actualizarFlechas();
        }
    }

    function imagenSiguiente() {
        if (indiceImagenActual < todasLasImagenesJs.length - 1) {
            indiceImagenActual++;

            document.getElementById('imagen-principal').src =
                todasLasImagenesJs[indiceImagenActual].ruta;

            actualizarFlechas();
        }
    }

    function cambiarImagen(elemento, ruta) {
        document.getElementById('imagen-principal').src = ruta;

        const index = todasLasImagenesJs.findIndex(img => img.ruta === ruta);

        if (index !== -1) {
            indiceImagenActual = index;
            actualizarFlechas();
        }

        document.querySelectorAll('.thumbnail-btn').forEach(btn => {
            btn.classList.remove('thumbnail-active');
        });

        elemento.classList.add('thumbnail-active');
    }

    function mostrarPrimeraImagenDelColor(color) {
        const variante = variantesConImagenes.find(v =>
            v.color &&
            v.color.toLowerCase() === color.toLowerCase() &&
            v.imagenes.length > 0
        );

        if (!variante) return;

        const ruta = variante.imagenes[0];

        document.getElementById('imagen-principal').src = ruta;

        const index = todasLasImagenesJs.findIndex(img => img.ruta === ruta);

        if (index !== -1) {
            indiceImagenActual = index;
            actualizarFlechas();
        }

        document.querySelectorAll('.thumbnail-btn').forEach(btn => {
            const img = btn.querySelector('img');

            if (img && img.src === ruta) {
                btn.classList.add('thumbnail-active');
            } else {
                btn.classList.remove('thumbnail-active');
            }
        });
    }

    function reiniciarCantidad() {
        cantidad = 1;

        document.getElementById('cantidad-display').innerText = cantidad;
        document.getElementById('input-cantidad').value = cantidad;
    }

    function actualizarControlesCantidad() {
        const btnMinus = document.getElementById('btn-minus');
        const btnPlus = document.getElementById('btn-plus');
        const display = document.getElementById('cantidad-display');

        if (!tallaSeleccionada || stockMaximo <= 0) {
            btnMinus.disabled = true;
            btnPlus.disabled = true;

            btnMinus.classList.add('text-gray-400');
            btnPlus.classList.add('text-gray-400');
            display.classList.add('text-gray-400');

            btnMinus.classList.remove('text-gray-600');
            btnPlus.classList.remove('text-gray-600');
            display.classList.remove('text-gray-900');

            return;
        }

        btnMinus.classList.remove('text-gray-400');
        btnPlus.classList.remove('text-gray-400');
        display.classList.remove('text-gray-400');

        btnMinus.classList.add('text-gray-600');
        btnPlus.classList.add('text-gray-600');
        display.classList.add('text-gray-900');

        btnMinus.disabled = cantidad <= 1;
        btnPlus.disabled = cantidad >= stockMaximo;
    }

    function seleccionarColor(elemento, nombre) {
        if (elemento.disabled) return;

        colorSeleccionado = nombre;

        document.getElementById('color-seleccionado').innerText = nombre;
        document.getElementById('input-color').value = nombre;

        document.querySelectorAll('.color-btn').forEach(btn => {
            btn.classList.remove('color-activo', 'color-activo-negro');
        });

        if (elemento.dataset.claro === '1') {
            elemento.classList.add('color-activo-negro');
        } else {
            elemento.classList.add('color-activo');
        }

        mostrarPrimeraImagenDelColor(nombre);

        document.querySelectorAll('.talla-btn').forEach(btn => {
            btn.classList.remove('talla-activa');
        });

        tallaSeleccionada = "";
        document.getElementById('input-talla').value = "";
        document.getElementById('input-variante').value = "";

        reiniciarCantidad();

        const toast = document.getElementById('toast-error');
        toast.classList.remove('opacity-100');
        toast.classList.add('opacity-0');

        bloquearTallasPorColor();
        actualizarVarianteYStock();
    }

    function selectTalla(elemento) {
        if (elemento.disabled) return;

        tallaSeleccionada = elemento.dataset.talla;
        document.getElementById('input-talla').value = tallaSeleccionada;

        document.querySelectorAll('.talla-btn').forEach(btn => {
            btn.classList.remove('talla-activa');
        });

        elemento.classList.add('talla-activa');

        const toast = document.getElementById('toast-error');

        toast.classList.remove('opacity-100');
        toast.classList.add('opacity-0');

        reiniciarCantidad();
        actualizarVarianteYStock();
    }

    function buscarVarianteSeleccionada() {
        if (!colorSeleccionado || !tallaSeleccionada) {
            return null;
        }

        return variantes.find(v =>
            v.color &&
            v.talla &&
            v.color.trim().toLowerCase() === colorSeleccionado.trim().toLowerCase() &&
            v.talla.trim().toLowerCase() === tallaSeleccionada.trim().toLowerCase()
        ) ?? null;
    }

    function actualizarVarianteYStock() {
        const variante = buscarVarianteSeleccionada();

        if (!variante || !varianteTieneStock(variante)) {
            stockMaximo = 0;
            document.getElementById('input-variante').value = '';
            actualizarControlesCantidad();
            return;
        }

        document.getElementById('input-variante').value = variante.id_variante;

        stockMaximo = unidadesParaAgregar(variante);

        actualizarControlesCantidad();
    }

    function bloquearTallasPorColor() {
        document.querySelectorAll('.talla-btn').forEach(btn => {
            const talla = btn.dataset.talla;

            const variante = variantes.find(v =>
                v.color &&
                v.talla &&
                v.color.trim().toLowerCase() === colorSeleccionado.trim().toLowerCase() &&
                v.talla.trim().toLowerCase() === talla.trim().toLowerCase()
            );

            const disponible = varianteTieneStock(variante);

            btn.disabled = !disponible;
            btn.classList.toggle('talla-bloqueada', !disponible);

            if (!disponible && tallaSeleccionada === talla) {
                btn.classList.remove('talla-activa');
                tallaSeleccionada = '';
                document.getElementById('input-talla').value = '';
                document.getElementById('input-variante').value = '';
                stockMaximo = 0;
            }
        });

        actualizarControlesCantidad();
    }

    function bloquearColoresSinStock() {
        document.querySelectorAll('.color-btn').forEach(btn => {
            const color = (btn.dataset.color || '').trim().toLowerCase();

            const tieneDisponibilidad = variantes.some(v =>
                v.color &&
                v.color.trim().toLowerCase() === color &&
                varianteTieneStock(v)
            );

            btn.disabled = !tieneDisponibilidad;
        });
    }

    function aumentarCantidad() {
        if (cantidad >= stockMaximo) return;

        cantidad++;

        document.getElementById('cantidad-display').innerText = cantidad;
        document.getElementById('input-cantidad').value = cantidad;

        actualizarControlesCantidad();
    }

    function disminuirCantidad() {
        if (cantidad > 1) {
            cantidad--;

            document.getElementById('cantidad-display').innerText = cantidad;
            document.getElementById('input-cantidad').value = cantidad;

            actualizarControlesCantidad();
        }
    }

    function mostrarToast(mensaje) {
        const toast = document.getElementById('toast-error');

        toast.textContent = mensaje;
        toast.classList.remove('opacity-0');
        toast.classList.add('opacity-100');
    }

    document.getElementById('form-carrito')?.addEventListener('submit', function(e) {
        const talla = document.getElementById('input-talla').value;
        const varianteId = document.getElementById('input-variante').value;

        if (!isAuth) {
            return;
        }

        if (!colorSeleccionado || !talla || !varianteId) {
            e.preventDefault();
            mostrarToast('Debes seleccionar un color y una talla disponibles.');
            return;
        }

        const variante = variantes.find(v =>
            String(v.id_variante) === String(varianteId)
        );

        if (
            !variante ||
            !varianteTieneStock(variante) ||
            unidadesParaAgregar(variante) < cantidad
        ) {
            e.preventDefault();
            mostrarToast('La cantidad seleccionada ya no está disponible. Actualiza la página.');
        }
    });

    function cerrarToastProducto() {
        const toast = document.getElementById('toast-producto-no-disponible');

        if (!toast) return;

        toast.classList.remove('opacity-100', 'translate-y-0');
        toast.classList.add('opacity-0', 'translate-y-4', 'pointer-events-none');
    }

    document.addEventListener('DOMContentLoaded', function () {
        actualizarFlechas();

        if (productoDisponible) {
            bloquearColoresSinStock();

            const primerColorDisponible = Array.from(
                document.querySelectorAll('.color-btn')
            ).find(btn => !btn.disabled);

            if (primerColorDisponible) {
                seleccionarColor(
                    primerColorDisponible,
                    primerColorDisponible.dataset.color
                );
            } else {
                document.querySelectorAll('.talla-btn').forEach(btn => {
                    btn.disabled = true;
                    btn.classList.add('talla-bloqueada');
                });
            }
        }

        const toast = document.getElementById('toast-producto-no-disponible');

        if (toast) {
            requestAnimationFrame(() => {
                toast.classList.remove('opacity-0', 'translate-y-4', 'pointer-events-none');
                toast.classList.add('opacity-100', 'translate-y-0');
            });

            setTimeout(() => {
                cerrarToastProducto();
            }, 3500);
        }
    });
</script>
@endpush
