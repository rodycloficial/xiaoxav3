@extends('layouts.app')
@section('ocultar-footer', '1')
@section('title', 'Datos de compra - Xiaoxa')

@section('content')

<div class="max-w-7xl mx-auto px-4 sm:px-8 pt-6 pb-2">
    <div class="flex items-center justify-center gap-1 sm:gap-2 flex-wrap">
        <a href="{{ route('carrito.index') }}" class="flex items-center gap-1">
            <span class="text-sm sm:text-[20px] font-normal text-gray-800">Mi bolsa</span>
        </a>
        <x-heroicon-o-chevron-right class="w-4 h-4 sm:w-5 sm:h-5 text-gray-400 shrink-0" />
        <span class="text-sm sm:text-[20px] font-bold text-gray-800">Datos de compra</span>
        <x-heroicon-o-chevron-right class="w-4 h-4 sm:w-5 sm:h-5 text-gray-400 shrink-0" />
        <span class="text-sm sm:text-[20px] font-normal text-gray-800">Compra finalizada</span>
    </div>
</div>

@php
    $total = 0;
    $resumenProductos = [];

    if ($carrito && $carrito->detalles->count()) {
        foreach ($carrito->detalles as $detalle) {
            $variante = $detalle->variante ?? null;
            $producto = $variante?->producto;

            if (!$producto) continue;

            $precio = $producto->precio_oferta ?? $producto->precio;
            $subtotalItem = $precio * $detalle->cantidad;
            $total += $subtotalItem;

            $resumenProductos[] = [
                'nombre' => $producto->nombre_producto,
                'cantidad' => $detalle->cantidad,
                'subtotal' => $subtotalItem,
            ];
        }
    }

    $tipoDocumentoTextoInicial = 'Seleccionar';
    $longitudDocInicial = '8';

    if (auth()->user()->id_tipo_documento) {
        $td = $tiposDocumento->firstWhere(
            'id_tipo_documento',
            auth()->user()->id_tipo_documento
        );

        if ($td) {
            $tipoDocumentoTextoInicial = $td->nombre_tipo_documento;
            $nombreLower = strtolower($td->nombre_tipo_documento);

            if (str_contains($nombreLower, 'ruc')) {
                $longitudDocInicial = '11';
            } elseif (
                str_contains($nombreLower, 'carnet') ||
                str_contains($nombreLower, 'extranjería') ||
                str_contains($nombreLower, 'ce')
            ) {
                $longitudDocInicial = '9-12';
            }
        }
    }
@endphp

<div x-data="checkoutData({{ $total }})" x-cloak
    class="max-w-7xl mx-auto px-4 sm:px-8 py-8 grid grid-cols-1 lg:grid-cols-12 gap-8 lg:gap-12">

    <div class="lg:col-span-8 space-y-8">
        <div>
            <h2 class="text-base font-normal text-gray-700 mb-5">Datos personales</h2>

            <div class="grid grid-cols-1 sm:grid-cols-3 gap-4">
                <div>
                    <label class="block text-sm font-normal text-gray-700 mb-2">Tipo de documento</label>

                    <div x-data="{ open: false }" class="relative">
                        <input type="hidden" name="id_tipo_documento" :value="idTipoDocumento">

                        <button type="button" @click="open = !open"
                            class="w-full flex items-center justify-between gap-2 pl-4 pr-4 py-2.5 border rounded-full bg-white text-sm text-gray-700 cursor-pointer focus:outline-none transition-colors"
                            :class="errores.idTipoDocumento ? 'border-red-500 focus:border-red-500' : 'border-gray-200 focus:border-gray-400'">
                            <span x-text="idTipoDocumentoTexto" class="truncate"></span>
                            <x-heroicon-o-chevron-down class="w-4 h-4 shrink-0" />
                        </button>

                        <div x-show="open" x-cloak @click.outside="open = false"
                            class="absolute z-50 mt-2 w-full bg-white border border-gray-200 rounded-2xl shadow-lg overflow-hidden">
                            <div class="max-h-64 overflow-y-auto py-1">
                                @foreach($tiposDocumento as $td)
                                    @php
                                        $nombreLower = strtolower($td->nombre_tipo_documento);
                                        $longitud = '8';

                                        if (str_contains($nombreLower, 'ruc')) {
                                            $longitud = '11';
                                        } elseif (
                                            str_contains($nombreLower, 'carnet') ||
                                            str_contains($nombreLower, 'extranjería') ||
                                            str_contains($nombreLower, 'ce')
                                        ) {
                                            $longitud = '9-12';
                                        }
                                    @endphp

                                    <button type="button"
                                        @click="idTipoDocumento = '{{ $td->id_tipo_documento }}'; idTipoDocumentoTexto = '{{ addslashes($td->nombre_tipo_documento) }}'; longDocRequerida = '{{ $longitud }}'; open = false; if(errores.idTipoDocumento) delete errores.idTipoDocumento"
                                        class="w-full text-left px-4 py-2 text-sm text-gray-600 hover:bg-gray-50 transition">
                                        {{ $td->nombre_tipo_documento }}
                                    </button>
                                @endforeach
                            </div>
                        </div>
                    </div>

                    <p x-show="errores.idTipoDocumento" x-cloak class="text-xs text-red-600 mt-1.5 font-medium">
                        <span x-text="errores.idTipoDocumento"></span>
                    </p>
                </div>

                <div>
                    <label class="block text-sm font-normal text-gray-700 mb-2">Número de documento</label>

                    <input type="text" name="numero_documento"
                        x-model="numeroDocumento"
                        @input="numeroDocumento = numeroDocumento.replace(/[^0-9]/g, ''); if(errores.numeroDocumento) delete errores.numeroDocumento"
                        placeholder="Ingresar documento"
                        :disabled="!idTipoDocumento"
                        class="w-full border rounded-full px-4 py-2.5 text-sm text-gray-700 placeholder-gray-400 bg-white focus:outline-none transition-colors disabled:cursor-not-allowed"
                        :class="errores.numeroDocumento ? 'border-red-500 focus:border-red-500' : 'border-gray-200 focus:border-gray-400'">

                    <p x-show="errores.numeroDocumento" x-cloak class="text-xs text-red-600 mt-1.5 font-medium">
                        <span x-text="errores.numeroDocumento"></span>
                    </p>
                </div>

                <div>
                    <label class="block text-sm font-normal text-gray-700 mb-2">Teléfono</label>

                    <input type="text" name="telefono"
                        x-model="telefono"
                        @input="telefono = telefono.replace(/[^0-9]/g, ''); if(errores.telefono) delete errores.telefono"
                        placeholder="Ingresar teléfono"
                        class="w-full border rounded-full px-4 py-2.5 text-sm text-gray-700 placeholder-gray-400 bg-white focus:outline-none transition-colors"
                        :class="errores.telefono ? 'border-red-500 focus:border-red-500' : 'border-gray-200 focus:border-gray-400'">

                    <p x-show="errores.telefono" x-cloak class="text-xs text-red-600 mt-1.5 font-medium">
                        <span x-text="errores.telefono"></span>
                    </p>
                </div>
            </div>
        </div>

        <div>
            <h2 class="text-base font-normal text-gray-700 mb-5">Datos de entrega</h2>

            <div class="flex flex-col items-start gap-y-3 mb-6 text-sm text-gray-700">
                <label class="flex items-center gap-2 cursor-pointer">
                    <input type="radio" name="tipo_entrega" value="1"
                        x-model.number="tipoEntrega"
                        @change="limpiarUbigeo()"
                        class="w-4 h-4 cursor-pointer"
                        style="accent-color: #111827;">
                    <span>Retiro en tienda</span>
                </label>

                <label class="flex items-center gap-2 cursor-pointer">
                    <input type="radio" name="tipo_entrega" value="2"
                        x-model.number="tipoEntrega"
                        @change="limpiarUbigeo()"
                        class="w-4 h-4 cursor-pointer"
                        style="accent-color: #111827;">
                    <span>Envío a provincia</span>
                </label>
            </div>

            <div x-show="tipoEntrega == 2" class="grid grid-cols-1 sm:grid-cols-3 gap-4">
                <div>
                    <label class="block text-sm font-normal text-gray-700 mb-2">Departamento</label>

                    <div class="relative">
                        <select x-model="idDepartamento"
                            @change="cargarProvincias"
                            class="w-full border rounded-full pl-4 pr-10 py-2.5 text-sm text-gray-700 bg-white focus:outline-none transition-colors appearance-none"
                            :class="errores.departamento ? 'border-red-500 focus:border-red-500' : 'border-gray-200 focus:border-gray-400'">
                            <option value="" disabled hidden>Seleccionar</option>

                            @foreach($departamentos as $dep)
                                <option value="{{ $dep->id_departamento }}">
                                    {{ $dep->nombre_departamento }}
                                </option>
                            @endforeach
                        </select>

                        <x-heroicon-o-chevron-down class="w-4 h-4 text-gray-400 absolute right-4 top-1/2 -translate-y-1/2 pointer-events-none" />
                    </div>

                    <p x-show="errores.departamento" x-cloak class="text-xs text-red-600 mt-1.5 font-medium">
                        <span x-text="errores.departamento"></span>
                    </p>
                </div>

                <div>
                    <label class="block text-sm font-normal text-gray-700 mb-2">Provincia</label>

                    <div class="relative">
                        <select x-model="idProvincia"
                            @change="cargarDistritos"
                            :disabled="!idDepartamento"
                            class="w-full border rounded-full pl-4 pr-10 py-2.5 text-sm text-gray-700 bg-white focus:outline-none transition-colors appearance-none disabled:cursor-not-allowed"
                            :class="errores.provincia ? 'border-red-500 focus:border-red-500' : 'border-gray-200 focus:border-gray-400'">
                            <option value="" disabled hidden>Seleccionar</option>

                            <template x-for="prov in provincias" :key="prov.id_provincia">
                                <option :value="prov.id_provincia" x-text="prov.nombre_provincia"></option>
                            </template>
                        </select>

                        <x-heroicon-o-chevron-down class="w-4 h-4 text-gray-400 absolute right-4 top-1/2 -translate-y-1/2 pointer-events-none" />
                    </div>

                    <p x-show="errores.provincia" x-cloak class="text-xs text-red-600 mt-1.5 font-medium">
                        <span x-text="errores.provincia"></span>
                    </p>
                </div>

                <div>
                    <label class="block text-sm font-normal text-gray-700 mb-2">Distrito</label>

                    <div class="relative">
                        <select x-model="idDistrito"
                            :disabled="!idProvincia"
                            class="w-full border rounded-full pl-4 pr-10 py-2.5 text-sm text-gray-700 bg-white focus:outline-none transition-colors appearance-none disabled:cursor-not-allowed"
                            :class="errores.distrito ? 'border-red-500 focus:border-red-500' : 'border-gray-200 focus:border-gray-400'">
                            <option value="" disabled hidden>Seleccionar</option>

                            <template x-for="dist in distritos" :key="dist.id_distrito">
                                <option :value="dist.id_distrito" x-text="dist.nombre_distrito"></option>
                            </template>
                        </select>

                        <x-heroicon-o-chevron-down class="w-4 h-4 text-gray-400 absolute right-4 top-1/2 -translate-y-1/2 pointer-events-none" />
                    </div>

                    <p x-show="errores.distrito" x-cloak class="text-xs text-red-600 mt-1.5 font-medium">
                        <span x-text="errores.distrito"></span>
                    </p>
                </div>
            </div>

            <div class="mt-6">
                <div x-show="tipoEntrega == 2" class="space-y-4">
                    <p class="text-sm text-gray-800">Tu pedido llegará en un plazo de 3 a 6 días hábiles.</p>

                    <div class="relative bg-gray-900 rounded-2xl p-4 overflow-hidden">
                        <div class="flex items-start gap-3">
                            <div class="w-9 h-9 bg-white/10 rounded-xl flex items-center justify-center shrink-0">
                                <x-heroicon-o-exclamation-circle class="w-5 h-5 text-white" />
                            </div>

                            <p class="text-gray-200 text-sm leading-relaxed pt-1">
                                Cuando su pedido haya sido revisado, podrá ver la fecha y dirección donde deberá recoger su pedido en la lista de sus pedidos, ubicada en el apartado de su perfil.
                            </p>
                        </div>
                    </div>
                </div>

                <div x-show="tipoEntrega != 2" class="space-y-4">
                    <div class="relative bg-gray-900 rounded-2xl p-4 overflow-hidden">
                        <div class="flex items-start gap-3">
                            <div class="w-9 h-9 bg-white/10 rounded-xl flex items-center justify-center shrink-0">
                                <x-heroicon-o-exclamation-circle class="w-5 h-5 text-white" />
                            </div>

                            <p class="text-gray-200 text-sm leading-relaxed pt-1">
                                Cuando su pedido haya sido revisado, podrá ver la fecha en que deberá recogerlo en la lista de sus pedidos, ubicada en el apartado de su perfil.
                            </p>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <div class="lg:col-span-4">
        <div class="bg-[#f1f1f1] rounded-2xl p-6 sm:p-7 lg:sticky lg:top-24">
            <h2 class="font-bold text-lg mb-6 text-gray-900">Resumen del pedido</h2>

            <div class="space-y-3 mb-5">
                @foreach($resumenProductos as $item)
                    <div class="flex items-start justify-between gap-3">
                        <div class="min-w-0 flex-1">
                            <p class="text-sm text-gray-800 leading-tight">
                                {{ ucwords(strtolower($item['nombre'])) }} x {{ $item['cantidad'] }}
                            </p>
                        </div>

                        <span class="text-sm text-gray-800 shrink-0">
                            S/ {{ number_format($item['subtotal'], 2) }}
                        </span>
                    </div>
                @endforeach
            </div>

            <div class="flex justify-between items-center">
                <span class="font-semibold text-gray-800 text-sm">Total</span>
                <span class="font-semibold text-gray-800 text-sm">
                    S/ {{ number_format($total, 2) }}
                </span>
            </div>

            <button
                type="button"
                @click="intentarPagar"
                :disabled="enviando"
                :aria-busy="enviando"
                :class="enviando ? 'opacity-70 cursor-not-allowed' : ''"
                class="flex mt-7 items-center justify-center w-full bg-gray-900 text-white rounded-full py-4 text-[14px] font-semibold transition-all uppercase">
                <span x-text="enviando ? 'Procesando...' : 'Ir a pagar'"></span>
            </button>
        </div>

        <a href="{{ route('home') }}"
            class="sm:hidden flex mt-6 items-center justify-center gap-2 w-full text-gray-800 text-sm font-semibold transition-all hover:text-gray-600">
            <x-heroicon-o-arrow-left class="w-4 h-4" />
            Seguir comprando
        </a>
    </div>

    <form id="form-pedido" method="POST" action="{{ route('checkout.confirmar') }}" class="hidden">
        @csrf

        <input type="hidden" name="id_tipo_entrega" x-bind:value="tipoEntrega">
        <input type="hidden" name="id_departamento" x-bind:value="idDepartamento">
        <input type="hidden" name="id_provincia" x-bind:value="idProvincia">
        <input type="hidden" name="id_distrito" x-bind:value="idDistrito">
        <input type="hidden" name="id_tipo_documento" x-bind:value="idTipoDocumento">
        <input type="hidden" name="numero_documento" x-bind:value="numeroDocumento">
        <input type="hidden" name="telefono" x-bind:value="telefono">
    </form>

</div>

@endsection

@push('scripts')
<script>
    function checkoutData(totalProductos) {
        return {
            tipoEntrega: {{ $tiposEntrega->first()->id_tipo_entrega ?? 1 }},
            idDepartamento: '',
            idProvincia: '',
            idDistrito: '',
            provincias: [],
            distritos: [],
            totalProductos: totalProductos,
            errores: {},
            enviando: false,
            idTipoDocumento: '{{ auth()->user()->id_tipo_documento ?? '' }}',
            idTipoDocumentoTexto: '{{ addslashes($tipoDocumentoTextoInicial) }}',
            numeroDocumento: '{{ auth()->user()->numero_documento ?? '' }}',
            telefono: '{{ auth()->user()->telefono ?? '' }}',
            longDocRequerida: '{{ $longitudDocInicial }}',

            limpiarUbigeo() {
                this.idDepartamento = '';
                this.idProvincia = '';
                this.idDistrito = '';
                this.provincias = [];
                this.distritos = [];

                if (this.errores.departamento) delete this.errores.departamento;
                if (this.errores.provincia) delete this.errores.provincia;
                if (this.errores.distrito) delete this.errores.distrito;
            },

            async cargarProvincias() {
                this.idProvincia = '';
                this.idDistrito = '';
                this.distritos = [];
                this.provincias = [];

                if (this.errores.departamento) delete this.errores.departamento;
                if (!this.idDepartamento) return;

                const res = await fetch(`/api/provincias/${this.idDepartamento}`);
                this.provincias = await res.json();
            },

            async cargarDistritos() {
                this.idDistrito = '';
                this.distritos = [];

                if (this.errores.provincia) delete this.errores.provincia;
                if (!this.idProvincia) return;

                const res = await fetch(`/api/distritos/${this.idProvincia}`);
                this.distritos = await res.json();
            },

            async intentarPagar() {
                if (this.enviando) return;

                this.errores = {};

                if (!this.idTipoDocumento) {
                    this.errores.idTipoDocumento = 'Selecciona un tipo de documento.';
                }

                const doc = this.numeroDocumento.trim();

                if (!doc) {
                    this.errores.numeroDocumento = 'El número de documento es obligatorio.';
                } else if (!/^\d+$/.test(doc)) {
                    this.errores.numeroDocumento = 'El documento debe contener solo números.';
                } else if (this.longDocRequerida === '9-12') {
                    if (doc.length < 9 || doc.length > 12) {
                        this.errores.numeroDocumento = 'El documento debe tener entre 9 y 12 dígitos.';
                    }
                } else if (doc.length !== parseInt(this.longDocRequerida)) {
                    this.errores.numeroDocumento = `El documento debe tener ${this.longDocRequerida} dígitos.`;
                }

                const tel = this.telefono.trim();

                if (!tel) {
                    this.errores.telefono = 'El teléfono es obligatorio.';
                } else if (tel.length !== 9) {
                    this.errores.telefono = 'El teléfono debe tener 9 dígitos.';
                } else if (tel.charAt(0) !== '9') {
                    this.errores.telefono = 'El teléfono debe comenzar con 9.';
                }

                if (this.tipoEntrega == 2) {
                    if (!this.idDepartamento) {
                        this.errores.departamento = 'El departamento es obligatorio.';
                    }

                    if (!this.idProvincia) {
                        this.errores.provincia = 'La provincia es obligatoria.';
                    }

                    if (!this.idDistrito) {
                        this.errores.distrito = 'El distrito es obligatorio.';
                    }
                }

                if (Object.keys(this.errores).length > 0) {
                    return;
                }

                this.enviando = true;

                try {
                    const formulario = document.getElementById('form-pedido');
                    const datos = new FormData(formulario);

                    const response = await fetch(formulario.action, {
                        method: 'POST',
                        headers: {
                            'Accept': 'application/json',
                            'X-Requested-With': 'XMLHttpRequest'
                        },
                        credentials: 'same-origin',
                        cache: 'no-store',
                        body: datos
                    });

                    const resultado = await response.json();

                    if (response.ok && resultado.success && resultado.redirect_url) {
                        window.location.assign(resultado.redirect_url);
                        return;
                    }

                    if (response.status === 422 && resultado.errors) {
                        const erroresServidor = resultado.errors;

                        if (erroresServidor.id_tipo_documento) {
                            this.errores.idTipoDocumento = erroresServidor.id_tipo_documento[0];
                        }

                        if (erroresServidor.numero_documento) {
                            this.errores.numeroDocumento = erroresServidor.numero_documento[0];
                        }

                        if (erroresServidor.telefono) {
                            this.errores.telefono = erroresServidor.telefono[0];
                        }

                        if (erroresServidor.id_departamento) {
                            this.errores.departamento = erroresServidor.id_departamento[0];
                        }

                        if (erroresServidor.id_provincia) {
                            this.errores.provincia = erroresServidor.id_provincia[0];
                        }

                        if (erroresServidor.id_distrito) {
                            this.errores.distrito = erroresServidor.id_distrito[0];
                        }

                        if (erroresServidor.id_tipo_entrega) {
                            this.errores.tipoEntrega = erroresServidor.id_tipo_entrega[0];
                        }

                        this.enviando = false;
                        return;
                    }

                    this.enviando = false;
                    alert(resultado.message || 'No se pudo iniciar el pago. Inténtalo nuevamente.');
                } catch (error) {
                    this.enviando = false;
                    alert('No se pudo conectar con el servidor. Inténtalo nuevamente.');
                }
            },
        }
    }
</script>
@endpush
