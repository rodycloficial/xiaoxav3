<!DOCTYPE html>
<html lang="es">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>@yield('title', 'Xiaoxa')</title>
    @vite(['resources/css/app.css', 'resources/js/app.js'])

    <style>
        [x-cloak] { display: none !important; }

        .no-scrollbar::-webkit-scrollbar { display: none; }
        .no-scrollbar { -ms-overflow-style: none; scrollbar-width: none; }

        html.ocultar-regreso-checkout {
            visibility: hidden !important;
        }
    </style>

    <script>
        (() => {
            const esCarrito = @json(request()->is('carrito'));
            const claveRegreso = 'xiaoxa_regreso_checkout';

            if (!esCarrito) {
                return;
            }

            try {
                if (sessionStorage.getItem(claveRegreso) === '1') {
                    document.documentElement.classList.add('ocultar-regreso-checkout');
                }
            } catch (error) {
            }
        })();
    </script>

    @stack('styles')
</head>

<body class="bg-[#fbfaf8] text-gray-900 min-h-screen flex flex-col">
    <div class="sticky top-0 z-50">
        <x-navbar :modoCarrito="request()->routeIs('carrito.*') || request()->routeIs('checkout.*') || request()->routeIs('pago.*') || request()->routeIs('perfil.*')" />
    </div>

    <main class="flex-1 w-full" style="min-height: calc(100vh - 160px);">
        @yield('content')
    </main>

    @hasSection('ocultar-footer')
    @else
        <x-footer />
    @endif

    @stack('scripts')

    <script>
        (() => {
            let sincronizandoReserva = false;

            const esCarrito = @json(request()->is('carrito'));
            const esCheckout = @json(request()->is('finalizar-compra'));
            const claveRegreso = 'xiaoxa_regreso_checkout';

            const ocultarCarrito = () => {
                if (esCarrito) {
                    document.documentElement.classList.add('ocultar-regreso-checkout');
                }
            };

            const mostrarCarrito = () => {
                document.documentElement.classList.remove('ocultar-regreso-checkout');

                try {
                    sessionStorage.removeItem(claveRegreso);
                } catch (error) {
                }
            };

            const obtenerEstadoRegreso = () => {
                if (!esCarrito) {
                    return false;
                }

                try {
                    return sessionStorage.getItem(claveRegreso) === '1';
                } catch (error) {
                    return false;
                }
            };

            if (esCarrito) {
                window.addEventListener('pagehide', ocultarCarrito);
            }

            if (esCheckout) {
                window.addEventListener('pagehide', () => {
                    try {
                        sessionStorage.setItem(claveRegreso, '1');
                    } catch (error) {
                    }
                });
            }

            const sincronizarReserva = async () => {
                if (sincronizandoReserva) {
                    return;
                }

                sincronizandoReserva = true;

                const ocultarDuranteSincronizacion =
                    esCarrito &&
                    (
                        document.documentElement.classList.contains('ocultar-regreso-checkout') ||
                        obtenerEstadoRegreso()
                    );

                let redireccionando = false;

                try {
                    const csrfToken = document.querySelector('meta[name="csrf-token"]')?.content;

                    if (!csrfToken) {
                        return;
                    }

                    const response = await fetch(@json(route('checkout.sincronizar-reserva')), {
                        method: 'POST',
                        headers: {
                            'Content-Type': 'application/json',
                            'Accept': 'application/json',
                            'X-CSRF-TOKEN': csrfToken,
                            'X-Requested-With': 'XMLHttpRequest'
                        },
                        credentials: 'same-origin',
                        cache: 'no-store',
                        body: JSON.stringify({})
                    });

                    if (!response.ok) {
                        return;
                    }

                    const resultado = await response.json();

                    if (resultado.ok && resultado.redirect_url) {
                        redireccionando = true;

                        try {
                            sessionStorage.removeItem(claveRegreso);
                        } catch (error) {
                        }

                        if (ocultarDuranteSincronizacion) {
                            window.location.replace(resultado.redirect_url);
                        } else {
                            window.location.assign(resultado.redirect_url);
                        }

                        return;
                    }

                    if (resultado.ok && resultado.recargar) {
                        redireccionando = true;

                        try {
                            sessionStorage.removeItem(claveRegreso);
                        } catch (error) {
                        }

                        window.location.reload();
                    }
                } catch (error) {
                } finally {
                    sincronizandoReserva = false;

                    if (ocultarDuranteSincronizacion && !redireccionando) {
                        mostrarCarrito();
                    }
                }
            };

            window.addEventListener('pageshow', () => {
                if (esCheckout) {
                    try {
                        sessionStorage.removeItem(claveRegreso);
                    } catch (error) {
                    }
                }

                sincronizarReserva();
            });
        })();
    </script>
</body>

</html>
