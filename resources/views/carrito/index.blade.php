@extends('layouts.app')
@section('ocultar-footer', '1')
@section('title', 'Mi bolsa - Xiaoxa')

@section('content')

<div class="max-w-7xl mx-auto px-4 sm:px-8 pt-6 pb-2">
    <div class="flex items-center justify-center gap-1 sm:gap-2 flex-wrap">
        <a href="{{ route('carrito.index') }}" class="flex items-center gap-1">
            <span class="text-sm sm:text-[20px] font-bold text-gray-800">Mi bolsa</span>
        </a>
        <x-heroicon-o-chevron-right class="w-4 h-4 sm:w-5 sm:h-5 text-gray-400 shrink-0" />
        <span class="text-sm sm:text-[20px] font-normal text-gray-800">Datos de compra</span>
        <x-heroicon-o-chevron-right class="w-4 h-4 sm:w-5 sm:h-5 text-gray-400 shrink-0" />
        <span class="text-sm sm:text-[20px] font-normal text-gray-800">Compra finalizada</span>
    </div>
</div>

<div class="max-w-7xl mx-auto px-4 sm:px-8 py-8" x-data="carritoData()" x-cloak>

    @if(count($items) > 0)

    <div class="grid grid-cols-1 lg:grid-cols-12 gap-8 lg:gap-12">

        <div class="lg:col-span-8 min-w-0">

            @php
                $seccionNoDisponibleMostrada = false;
            @endphp

            @foreach($items as $id => $detalles)

                @php
                    $disponible = (bool) ($detalles['disponible'] ?? false);
                    $stockDisponible = max(0, (int) ($detalles['stock_disponible'] ?? 0));
                    $cantidadActual = (int) $detalles['cantidad'];
                    $puedeAumentar = $disponible && $cantidadActual < $stockDisponible;
                @endphp

                @if(!$disponible && !$seccionNoDisponibleMostrada)

                    <div data-no-disponible-heading class="pt-2 pb-2 mb-2">
                        <h3 class="text-base font-semibold text-gray-700">
                            No disponible
                        </h3>
                    </div>

                    @php
                        $seccionNoDisponibleMostrada = true;
                    @endphp

                @endif

                <div data-item-wrapper class="mb-3">

                    <div data-item-id="{{ $id }}"
                         data-precio="{{ $detalles['precio'] }}"
                         data-disponible="{{ $disponible ? 1 : 0 }}"
                         class="relative flex gap-3 sm:gap-4 p-2.5 sm:p-3 pr-3 sm:pr-4 bg-white">

                        @if($disponible)
                            <a href="{{ route('producto.show', $detalles['id_producto'] ?? '') }}"
                               class="shrink-0 self-center">
                        @else
                            <div class="shrink-0 self-center cursor-default select-none">
                        @endif

                            @if(!empty($detalles['imagen']))
                                <img src="{{ url('/api/imagen/' . $detalles['imagen']) }}"
                                     alt="{{ $detalles['nombre'] }}"
                                     class="w-[128px] h-[160px] sm:w-[144px] sm:h-[180px] object-cover bg-gray-200">
                            @else
                                <div class="w-[128px] h-[160px] sm:w-[144px] sm:h-[180px] bg-gray-200 flex items-center justify-center">
                                    <x-heroicon-o-photo class="w-7 h-7 text-gray-400" />
                                </div>
                            @endif

                        @if($disponible)
                            </a>
                        @else
                            </div>
                        @endif

                        <div class="flex flex-col justify-between flex-1 min-w-0 pr-2 sm:pr-4">

                            <div class="min-w-0">

                                @if($disponible)
                                    <a href="{{ route('producto.show', $detalles['id_producto'] ?? '') }}"
                                       class="inline-block max-w-full">
                                @else
                                    <div class="cursor-default select-none">
                                @endif

                                    <h3 class="text-base sm:text-lg font-medium text-gray-900 leading-tight">
                                        {{ ucwords(strtolower($detalles['nombre'])) }}
                                    </h3>

                                @if($disponible)
                                    </a>
                                @else
                                    </div>
                                @endif

                                <div class="mt-2 space-y-1 cursor-default select-none">
                                    <p class="text-sm text-gray-700">
                                        Color: {{ $detalles['color'] ?? '—' }}
                                    </p>

                                    <p class="text-sm text-gray-700">
                                        Talla: {{ $detalles['talla'] ?? '—' }}
                                    </p>
                                </div>

                            </div>

                            <div class="flex items-center mt-3">

                                <div class="selector-cantidad flex items-center w-max shrink-0 border border-gray-400 rounded-md overflow-hidden {{ !$disponible ? 'cursor-default select-none' : '' }}">

                                    @if($disponible)
                                        <button type="button"
                                                onclick="cambiarCantidad('{{ $id }}', -1, this)"
                                                class="w-8 h-8 shrink-0 flex items-center justify-center text-gray-700 hover:bg-gray-200 transition">
                                            <x-heroicon-o-minus class="w-3.5 h-3.5" />
                                        </button>
                                    @else
                                        <button type="button"
                                                tabindex="-1"
                                                disabled
                                                class="w-8 h-8 shrink-0 flex items-center justify-center text-gray-500 cursor-default">
                                            <x-heroicon-o-minus class="w-3.5 h-3.5" />
                                        </button>
                                    @endif

                                    <span class="w-8 shrink-0 text-center text-sm text-gray-800 cantidad-display cursor-default select-none">
                                        {{ $cantidadActual }}
                                    </span>

                                    @if($disponible)
                                        <button type="button"
                                                onclick="cambiarCantidad('{{ $id }}', 1, this)"
                                                data-stock="{{ $stockDisponible }}"
                                                class="btn-aumentar w-8 h-8 shrink-0 flex items-center justify-center transition
                                                       {{ $puedeAumentar ? 'text-gray-700 hover:bg-gray-200' : 'text-gray-400 cursor-default' }}"
                                                {{ !$puedeAumentar ? 'disabled' : '' }}>
                                            <x-heroicon-o-plus class="w-3.5 h-3.5" />
                                        </button>
                                    @else
                                        <button type="button"
                                                tabindex="-1"
                                                disabled
                                                class="w-8 h-8 shrink-0 flex items-center justify-center text-gray-500 cursor-default">
                                            <x-heroicon-o-plus class="w-3.5 h-3.5" />
                                        </button>
                                    @endif

                                </div>

                            </div>

                        </div>

                        <div class="absolute right-3 sm:right-4 top-1/2 -translate-y-1/2 flex items-center justify-end gap-1.5 sm:gap-2 whitespace-nowrap cursor-default select-none">

                            @if(!empty($detalles['precio_oferta']))

                                <span class="{{ $disponible ? 'bg-red-500 text-white' : 'bg-neutral-400 text-white' }} text-[10px] sm:text-xs font-semibold leading-none px-1.5 py-1 rounded">
                                    -{{ abs($detalles['descuento'] ?? 50) }}%
                                </span>

                                <span class="text-xs sm:text-sm font-semibold text-gray-500 line-through">
                                    S/ {{ number_format($detalles['precio_normal'], 2) }}
                                </span>

                                <span class="text-sm sm:text-base font-semibold {{ $disponible ? 'text-red-500' : 'text-gray-600' }}">
                                    S/ {{ number_format($detalles['precio'], 2) }}
                                </span>

                            @else

                                <span class="text-sm sm:text-base font-semibold text-gray-900">
                                    S/ {{ number_format($detalles['precio'], 2) }}
                                </span>

                            @endif

                        </div>

                        <button type="button"
                                onclick="eliminarProducto('{{ $id }}', this.closest('[data-item-wrapper]').querySelector('[data-item-id]'))"
                                class="absolute right-3 sm:right-4 bottom-3 text-sm text-red-500 font-medium hover:text-red-600 transition-colors shrink-0">
                            Eliminar
                        </button>

                    </div>

                </div>

            @endforeach

        </div>

        <div class="lg:col-span-4">
            <div class="lg:sticky lg:top-24 pt-4 lg:pt-16">

                <div class="p-0 sm:p-7 bg-transparent">

                    <div class="flex justify-between items-center">
                        <span class="font-semibold text-gray-800 text-sm">Total</span>

                        <span class="font-semibold text-gray-800 text-sm total-global">
                            S/ {{ number_format($total, 2) }}
                        </span>
                    </div>

                    <form action="{{ route('checkout.verificar') }}"
                          method="POST"
                          id="form-ir-pagar"
                          class="mt-7">

                        @csrf

                        <input type="hidden"
                               name="snapshot"
                               value="{{ $snapshotDisponibles }}">

                        <button type="submit"
                                id="btn-ir-pagar"
                                class="flex items-center justify-center w-full rounded-full py-4 text-[14px] font-semibold transition-all uppercase
                                       {{ $total > 0 ? 'bg-gray-900 text-white' : 'bg-gray-400 text-white opacity-70' }}"
                                {{ $total <= 0 ? 'disabled' : '' }}>
                            Ir a pagar
                        </button>

                    </form>

                    <a href="{{ route('home') }}"
                       class="md:hidden flex mt-6 items-center justify-center gap-2 w-full sm:w-auto mx-auto text-gray-800 text-sm font-semibold transition-all hover:text-gray-600">
                        <x-heroicon-o-arrow-left class="w-4 h-4" />
                        Seguir comprando
                    </a>

                </div>

            </div>
        </div>

    </div>

    @else

    <div class="flex flex-col items-center justify-center text-center py-24">
        <x-heroicon-o-shopping-bag class="w-16 h-16 mx-auto mb-4 text-gray-200" />

        <h3 class="text-lg font-bold text-gray-800 mb-2">
            Tu bolsa está vacía
        </h3>

        <p class="text-sm text-gray-500 max-w-xs mx-auto">
            Aún no has agregado ningún producto. Descubre nuestra colección y encuentra algo que te guste.
        </p>
    </div>

    @endif

</div>

@if(session('error'))
    <div id="toast-error"
         role="alert"
         aria-live="assertive"
         class="fixed bottom-6 left-1/2 z-[9999] w-[calc(100%-32px)] max-w-md -translate-x-1/2 translate-y-4 opacity-0 pointer-events-none transition-all duration-300">

        <div class="flex items-center gap-3 rounded-xl bg-gray-900 px-5 py-4 text-white shadow-xl">

            <x-heroicon-o-exclamation-circle class="w-6 h-6 shrink-0 text-white" />

            <p class="text-sm font-medium leading-relaxed">
                {{ session('error') }}
            </p>

        </div>

    </div>
@endif

@endsection

@push('scripts')
<script>
    function carritoData() {
        return {};
    }

    async function cambiarCantidad(idVariante, delta, btn) {
        const fila = btn.closest('[data-item-id]');

        if (!fila || fila.dataset.disponible !== '1') return;

        const selectorEl = fila.querySelector('.selector-cantidad');
        const cantidadActual = parseInt(
            fila.querySelector('.cantidad-display').textContent.trim()
        );

        const btnAumentar = fila.querySelector('.btn-aumentar');
        const stockDisponible = btnAumentar
            ? parseInt(btnAumentar.dataset.stock) || 0
            : 0;

        const nuevaCantidad = cantidadActual + delta;

        if (nuevaCantidad < 1 || nuevaCantidad > stockDisponible) {
            return;
        }

        if (selectorEl) {
            selectorEl.style.opacity = '0.4';
            selectorEl.style.pointerEvents = 'none';
        }

        try {
            const url = delta > 0
                ? `{{ url('/carrito/aumentar') }}/${idVariante}`
                : `{{ url('/carrito/disminuir') }}/${idVariante}`;

            const respuesta = await fetch(url, {
                method: 'GET',
                headers: {
                    'X-Requested-With': 'XMLHttpRequest',
                    'Accept': 'application/json',
                },
                credentials: 'same-origin',
            });

            if (!respuesta.ok) {
                throw new Error('No se pudo actualizar el carrito.');
            }

            window.location.reload();

        } catch (error) {
            if (selectorEl) {
                selectorEl.style.opacity = '1';
                selectorEl.style.pointerEvents = 'auto';
            }
        }
    }

    async function eliminarProducto(idVariante, fila) {
        if (!fila) return;

        const selectorEl = fila.querySelector('.selector-cantidad');
        const btnEliminar = fila.querySelector('button[onclick*="eliminarProducto"]');

        if (selectorEl) {
            selectorEl.style.opacity = '0.4';
            selectorEl.style.pointerEvents = 'none';
        }

        if (btnEliminar) {
            btnEliminar.style.pointerEvents = 'none';
        }

        try {
            const url = `{{ url('/carrito/eliminar') }}/${idVariante}`;

            const respuesta = await fetch(url, {
                method: 'GET',
                headers: {
                    'X-Requested-With': 'XMLHttpRequest',
                    'Accept': 'application/json',
                },
                credentials: 'same-origin',
            });

            if (!respuesta.ok) {
                throw new Error('No se pudo eliminar el producto.');
            }

            const wrapper = fila.closest('[data-item-wrapper]');

            wrapper.style.transition = 'opacity 0.2s, transform 0.2s';
            wrapper.style.opacity = '0';
            wrapper.style.transform = 'translateX(-20px)';

            setTimeout(() => {
                wrapper.remove();

                recalcularTotalGlobal();

                const quedanProductos = document.querySelectorAll('[data-item-id]').length;

                if (quedanProductos === 0) {
                    window.location.reload();
                    return;
                }

                const quedanNoDisponibles = document.querySelector(
                    '[data-item-id][data-disponible="0"]'
                );

                if (!quedanNoDisponibles) {
                    document.querySelector('[data-no-disponible-heading]')?.remove();
                }

            }, 200);

        } catch (error) {
            if (selectorEl) {
                selectorEl.style.opacity = '1';
                selectorEl.style.pointerEvents = 'auto';
            }

            if (btnEliminar) {
                btnEliminar.style.pointerEvents = 'auto';
            }
        }
    }

    function recalcularTotalGlobal() {
        let total = 0;

        document.querySelectorAll('[data-item-id]').forEach(fila => {
            if (fila.dataset.disponible !== '1') return;

            const precio = parseFloat(fila.dataset.precio) || 0;
            const cantidad = parseInt(
                fila.querySelector('.cantidad-display').textContent.trim()
            );

            total += precio * cantidad;
        });

        const totalEl = document.querySelector('.total-global');

        if (totalEl) {
            totalEl.textContent = 'S/ ' + total.toFixed(2);
        }

        actualizarBotonPago();
    }

    function actualizarBotonPago() {
        const totalEl = document.querySelector('.total-global');
        const boton = document.getElementById('btn-ir-pagar');

        if (!totalEl || !boton) return;

        const total = parseFloat(
            (totalEl.textContent || '').replace('S/', '').trim()
        ) || 0;

        boton.disabled = total <= 0;

        if (total <= 0) {
            boton.className = 'flex items-center justify-center w-full rounded-full py-4 text-[14px] font-semibold transition-all uppercase bg-gray-400 text-white opacity-70';
        } else {
            boton.className = 'flex items-center justify-center w-full rounded-full py-4 text-[14px] font-semibold transition-all uppercase bg-gray-900 text-white';
        }
    }

    document.addEventListener('DOMContentLoaded', function () {
        const toast = document.getElementById('toast-error');

        if (toast) {
            requestAnimationFrame(() => {
                toast.classList.remove('translate-y-4', 'opacity-0');
                toast.classList.add('translate-y-0', 'opacity-100');
            });

            setTimeout(() => {
                toast.classList.remove('translate-y-0', 'opacity-100');
                toast.classList.add('translate-y-4', 'opacity-0');

                setTimeout(() => {
                    toast.remove();
                }, 300);
            }, 3500);
        }

        const form = document.getElementById('form-ir-pagar');
        const boton = document.getElementById('btn-ir-pagar');

        if (form && boton) {
            form.addEventListener('submit', function () {
                if (boton.disabled) return;

                boton.disabled = true;
                boton.textContent = 'Verificando disponibilidad...';
                boton.classList.add('opacity-70', 'cursor-wait');
            });
        }
    });
</script>
@endpush
