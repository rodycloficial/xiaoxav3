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
    </style>

    @stack('styles')
</head>

<body class="bg-[#fbfaf8] text-gray-900 min-h-screen flex flex-col">
    {{-- NAVBAR STICKY --}}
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

            const sincronizarReserva = async () => {
                if (sincronizandoReserva) {
                    return;
                }

                sincronizandoReserva = true;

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
                        window.location.assign(resultado.redirect_url);
                        return;
                    }

                    if (resultado.ok && resultado.recargar) {
                        window.location.reload();
                    }
                } catch (error) {
                    // Si falla la consulta, no se modifica ni se libera ninguna reserva.
                } finally {
                    sincronizandoReserva = false;
                }
            };

            window.addEventListener('pageshow', sincronizarReserva);
        })();
    </script>
</body>
</html>
