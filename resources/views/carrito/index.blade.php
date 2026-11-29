@extends('layouts.app')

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

    @if(session('error'))
        <div class="mb-5 rounded-lg bg-red-50 border border-red-200 px-4 py-3 text-sm text-red-700">
            {{ session('error') }}
        </div>
    @endif

    @if(count($items) > 0)

    <div class="grid grid-cols-1 lg:grid-cols-12 gap-8 lg:gap-12">

        <div class="lg:col-span-8 min-w-0">

            {{-- ENCABEZADOS --}}
            <div class="hidden sm:grid grid-cols-12 gap-4 pb-4 mb-2 border-b border-gray-200 text-sm text-gray-800">
                <div class="col-span-7 pl-2">Producto</div>

                <div class="col-span-2 text-center">
                    Precio
                </div>

                <div class="col-span-1 text-center sm:translate-x-2">
                    Cantidad
                </div>

                <div class="col-span-2 text-right pr-2">
                    Subtotal
                </div>
            </div>

            <div>

                @php
                    $seccionNoDisponibleMostrada = false;
                @endphp

                @foreach($items as $id => $detalles)

                    @php
                        $disponible = $detalles['disponible'] ?? (($detalles['stock'] ?? 0) > 0);
                    @endphp

                    @if(!$disponible && !$seccionNoDisponibleMostrada)

                        <div class="border-b border-gray-200 py-5 pl-2">
                            <h3 class="text-sm font-semibold text-gray-500">
                                No disponible
                            </h3>
                        </div>

                        @php
                            $seccionNoDisponibleMostrada = true;
                        @endphp

                    @endif

                    <div data-item-wrapper class="border-b border-gray-200">

                        <div class="grid grid-cols-2 sm:grid-cols-12 gap-x-4 gap-y-3 sm:gap-4 items-center py-6"
                             data-item-id="{{ $id }}"
                             data-precio="{{ $detalles['precio'] }}"
                             data-disponible="{{ $disponible ? 1 : 0 }}">

                            {{-- PRODUCTO --}}
                            @if($disponible)
                                <a href="{{ route('producto.show', $detalles['id_producto'] ?? '') }}"
                                   class="col-span-2 sm:col-span-7 flex items-center gap-4 min-w-0 pl-2">
                            @else
                                <div class="col-span-2 sm:col-span-7 flex items-center gap-4 min-w-0 pl-2 cursor-default select-none">
                            @endif

                                <div class="relative shrink-0">
                                    @if(!empty($detalles['imagen']))
                                        <img src="{{ url('/api/imagen/' . $detalles['imagen']) }}"
                                             alt="{{ $detalles['nombre'] }}"
                                             class="w-24 h-32 object-cover bg-gray-100">
                                    @else
                                        <div class="w-24 h-32 bg-gray-200 flex items-center justify-center">
                                            <x-heroicon-o-photo class="w-7 h-7 text-gray-400" />
                                        </div>
                                    @endif
                                </div>

                                <div class="flex flex-col justify-center min-w-0">

                                    <div class="flex items-center gap-2 flex-wrap">
                                        <h3 class="text-sm text-gray-800 leading-tight">
                                            {{ ucwords(strtolower($detalles['nombre'])) }}
                                        </h3>

                                        @if(!empty($detalles['precio_oferta']))
                                            <span class="bg-red-500 text-white text-[11px] font-semibold leading-none min-w-[1px] text-center px-1 py-1 rounded-md shrink-0">
                                                -{{ abs($detalles['descuento'] ?? 50) }}%
                                            </span>
                                        @endif
                                    </div>

                                    <p class="text-xs text-gray-800 mt-1">
                                        Talla: {{ $detalles['talla'] ?? '—' }}
                                    </p>

                                    <p class="text-xs text-gray-800">
                                        Color: {{ $detalles['color'] ?? '—' }}
                                    </p>

                                </div>

                            @if($disponible)
                                </a>
                            @else
                                </div>
                            @endif

                            {{-- PRECIO --}}
                            <div class="col-span-1 sm:col-span-2 text-left sm:text-center {{ !$disponible ? 'cursor-default select-none' : '' }}">

                                <span class="sm:hidden text-xs text-gray-400 mr-1">Precio:</span>

                                @if(!empty($detalles['precio_oferta']))
                                    <div class="inline-flex flex-col items-start sm:items-center leading-tight align-top">
                                        <span class="text-xs text-gray-500 line-through">
                                            S/ {{ number_format($detalles['precio_normal'], 2) }}
                                        </span>

                                        <span class="text-sm text-red-500">
                                            S/ {{ number_format($detalles['precio'], 2) }}
                                        </span>
                                    </div>
                                @else
                                    <span class="text-sm text-gray-900">
                                        S/ {{ number_format($detalles['precio'], 2) }}
                                    </span>
                                @endif

                            </div>

                            {{-- CANTIDAD --}}
                            <div class="col-span-1 sm:col-span-1 flex items-center justify-center min-w-0 sm:translate-x-[10px]">

                                <div class="selector-cantidad flex items-center w-max shrink-0 border-2 border-gray-400 rounded-lg overflow-hidden transition-opacity {{ !$disponible ? 'cursor-default select-none' : '' }}">

                                    @if($disponible)
                                        <button type="button"
                                                onclick="cambiarCantidad('{{ $id }}', -1, this)"
                                                class="w-8 h-8 shrink-0 flex items-center justify-center text-gray-600 hover:bg-gray-100 transition">
                                            <x-heroicon-o-minus class="w-3.5 h-3.5" />
                                        </button>
                                    @else
                                        <button type="button"
                                                tabindex="-1"
                                                class="w-8 h-8 shrink-0 flex items-center justify-center text-gray-600 cursor-default">
                                            <x-heroicon-o-minus class="w-3.5 h-3.5" />
                                        </button>
                                    @endif

                                    <span class="w-8 shrink-0 text-center text-sm text-gray-800 cantidad-display cursor-default select-none">
                                        {{ $detalles['cantidad'] }}
                                    </span>

                                    @if($disponible)
                                        <button type="button"
                                                onclick="cambiarCantidad('{{ $id }}', 1, this)"
                                                data-stock="{{ $detalles['stock'] ?? 0 }}"
                                                class="btn-aumentar w-8 h-8 shrink-0 flex items-center justify-center transition
                                                       {{ ($detalles['cantidad'] ?? 0) >= ($detalles['stock'] ?? 0) ? 'text-gray-400 cursor-default' : 'text-gray-600 hover:bg-gray-100' }}"
                                                {{ ($detalles['cantidad'] ?? 0) >= ($detalles['stock'] ?? 0) ? 'disabled' : '' }}>
                                            <x-heroicon-o-plus class="w-3.5 h-3.5" />
                                        </button>
                                    @else
                                        <button type="button"
                                                tabindex="-1"
                                                class="w-8 h-8 shrink-0 flex items-center justify-center text-gray-600 cursor-default">
                                            <x-heroicon-o-plus class="w-3.5 h-3.5" />
                                        </button>
                                    @endif

                                </div>

                            </div>

                            {{-- SUBTOTAL --}}
                            <div class="col-span-2 sm:col-span-2 text-right pr-2 {{ !$disponible ? 'cursor-default select-none' : '' }}">

                                <span class="sm:hidden text-xs text-gray-400 mr-1">Subtotal:</span>

                                <span class="text-sm text-gray-800 subtotal-display">
                                    S/ {{ number_format($detalles['precio'] * $detalles['cantidad'], 2) }}
                                </span>

                            </div>

                        </div>

                        {{-- ELIMINAR --}}
                        <div class="flex justify-end mt-1 pb-4 pr-2">
                            <button type="button"
                                    onclick="eliminarProducto('{{ $id }}', this.closest('[data-item-wrapper]').querySelector('[data-item-id]'))"
                                    class="text-xs text-red-500 font-medium transition-colors">
                                Eliminar
                            </button>
                        </div>

                    </div>

                @endforeach

            </div>

        </div>

        {{-- RESUMEN DE COMPRA --}}
        <div class="lg:col-span-4">
            <div class="lg:sticky lg:top-24 pt-4 lg:pt-16">

                <div class="p-0 sm:p-7 bg-transparent">

                    <div class="flex justify-between items-center">
                        <span class="font-semibold text-gray-800 text-sm">Total</span>

                        <span class="font-semibold text-gray-800 text-sm total-global">
                            S/ {{ number_format($total, 2) }}
                        </span>
                    </div>

                    @if($total > 0)
                        <a href="{{ route('checkout.index') }}"
                           class="flex mt-7 items-center justify-center w-full bg-gray-900 text-white rounded-full py-4 text-[14px] font-semibold transition-all uppercase">
                            Ir a pagar
                        </a>
                    @else
                        <button type="button"
                                disabled
                                class="flex mt-7 items-center justify-center w-full bg-gray-400 text-white rounded-full py-4 text-[14px] font-semibold uppercase opacity-70">
                            Ir a pagar
                        </button>
                    @endif

                    <a href="{{ route('home') }}"
                       class="flex mt-6 items-center justify-center gap-2 w-full sm:w-auto mx-auto text-gray-800 text-sm font-semibold transition-all hover:text-gray-600">
                        <x-heroicon-o-arrow-left class="w-4 h-4" />
                        Seguir comprando
                    </a>

                </div>

            </div>
        </div>

    </div>

    @else

    {{-- BOLSA VACÍA --}}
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

@endsection

@push('scripts')
<script>
    function carritoData() {
        return {};
    }

    async function cambiarCantidad(idVariante, delta, btn) {
        const fila = btn.closest('[data-item-id]');
        if (!fila || fila.dataset.disponible !== '1') return;

        const cantidadEl = fila.querySelector('.cantidad-display');
        const subtotalEl = fila.querySelector('.subtotal-display');
        const btnAumentar = fila.querySelector('.btn-aumentar');
        const selectorEl = fila.querySelector('.selector-cantidad');

        const precio = parseFloat(fila.dataset.precio) || 0;
        const cantidadActual = parseInt(cantidadEl.textContent.trim());
        const stock = btnAumentar ? parseInt(btnAumentar.dataset.stock) : 999;

        const nuevaCantidad = cantidadActual + delta;

        if (nuevaCantidad < 1) {
            await eliminarProducto(idVariante, fila);
            return;
        }

        if (nuevaCantidad > stock) return;

        if (selectorEl) {
            selectorEl.style.opacity = '0.4';
            selectorEl.style.pointerEvents = 'none';
        }

        try {
            let url;

            if (delta > 0) {
                url = `{{ url('/carrito/aumentar') }}/${idVariante}`;
            } else {
                url = `{{ url('/carrito/disminuir') }}/${idVariante}`;
            }

            await fetch(url, {
                method: 'GET',
                headers: {
                    'X-Requested-With': 'XMLHttpRequest',
                    'Accept': 'application/json',
                },
                credentials: 'same-origin',
            });

            cantidadEl.textContent = nuevaCantidad;

            const nuevoSubtotal = precio * nuevaCantidad;
            subtotalEl.textContent = 'S/ ' + nuevoSubtotal.toFixed(2);

            recalcularTotalGlobal();

        } catch (error) {

        } finally {
            restaurarSelector(fila, nuevaCantidad, stock);
        }
    }

    async function eliminarProducto(idVariante, fila) {
        if (!fila) return;

        const selectorEl = fila.querySelector('.selector-cantidad');
        const btnEliminar = document.querySelector(`button[onclick*="eliminarProducto('${idVariante}'"]`);

        if (selectorEl) {
            selectorEl.style.opacity = '0.4';
            selectorEl.style.pointerEvents = 'none';
        }

        if (btnEliminar) {
            btnEliminar.style.pointerEvents = 'none';
        }

        try {
            const url = `{{ url('/carrito/eliminar') }}/${idVariante}`;

            await fetch(url, {
                method: 'GET',
                headers: {
                    'X-Requested-With': 'XMLHttpRequest',
                    'Accept': 'application/json',
                },
                credentials: 'same-origin',
            });

            const wrapper = fila.closest('[data-item-wrapper]');

            wrapper.style.transition = 'opacity 0.2s, transform 0.2s';
            wrapper.style.opacity = '0';
            wrapper.style.transform = 'translateX(-20px)';

            setTimeout(() => {
                wrapper.remove();

                recalcularTotalGlobal();

                if (document.querySelectorAll('[data-item-id]').length === 0) {
                    window.location.reload();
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

    function restaurarSelector(fila, cantidad, stock) {
        const selectorEl = fila.querySelector('.selector-cantidad');
        const btnAumentar = fila.querySelector('.btn-aumentar');

        if (!selectorEl) return;

        selectorEl.style.opacity = '1';
        selectorEl.style.pointerEvents = 'auto';

        if (btnAumentar) {
            const deshabilitado = cantidad >= stock;

            btnAumentar.disabled = deshabilitado;

            btnAumentar.classList.toggle('text-gray-400', deshabilitado);
            btnAumentar.classList.toggle('cursor-default', deshabilitado);

            btnAumentar.classList.toggle('text-gray-600', !deshabilitado);
            btnAumentar.classList.toggle('hover:bg-gray-100', !deshabilitado);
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
        const contenedor = totalEl?.parentElement?.parentElement;

        if (!contenedor) return;

        const enlacePago = contenedor.querySelector('a[href="{{ route('checkout.index') }}"]');
        const botonDeshabilitado = contenedor.querySelector('button[disabled]');

        const total = parseFloat(
            (totalEl.textContent || '').replace('S/', '').trim()
        ) || 0;

        if (total <= 0 && enlacePago) {
            const boton = document.createElement('button');
            boton.type = 'button';
            boton.disabled = true;
            boton.className = 'flex mt-7 items-center justify-center w-full bg-gray-400 text-white rounded-full py-4 text-[14px] font-semibold uppercase opacity-70';
            boton.textContent = 'Ir a pagar';
            enlacePago.replaceWith(boton);
        } else if (total > 0 && botonDeshabilitado) {
            const enlace = document.createElement('a');
            enlace.href = '{{ route('checkout.index') }}';
            enlace.className = 'flex mt-7 items-center justify-center w-full bg-gray-900 text-white rounded-full py-4 text-[14px] font-semibold transition-all uppercase';
            enlace.textContent = 'Ir a pagar';
            botonDeshabilitado.replaceWith(enlace);
        }
    }
</script>
@endpush