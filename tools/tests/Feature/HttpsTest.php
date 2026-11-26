<?php

/**
 * El interruptor de HTTPS.
 *
 * Existe porque tools.huv.gov.co vive en http: el certificado que responde por
 * 443 está autofirmado y venció el 2 de octubre de 2026, así que mandar el
 * sitio a https antes de reemplazarlo llevaría al personal a la pantalla de
 * "conexión no privada". Queda listo para encenderlo con una línea del .env el
 * día que haya un certificado confiable, y esto comprueba que esa línea
 * realmente hace algo: un interruptor que no se prueba es un interruptor que no
 * se sabe si funciona.
 */
test('sin el interruptor, la aplicación sigue armando sus URL en http', function () {
    expect(config('app.forzar_https'))->toBeFalse()
        ->and(url('/login'))->toStartWith('http://');
});

test('con FORZAR_HTTPS=true todas las URL que arma la aplicación salen en https', function () {
    // Se levanta la aplicación de nuevo con la variable puesta: así se prueba
    // el camino entero —.env, config/app.php y AppServiceProvider— y no solo la
    // llamada a forceScheme(), que es justo la parte que nadie escribe mal.
    putenv('FORZAR_HTTPS=true');
    $_ENV['FORZAR_HTTPS'] = 'true';

    try {
        $this->refreshApplication();

        expect(config('app.forzar_https'))->toBeTrue()
            // Lo que importa no es solo la barra de direcciones: en una página
            // https un asset o una descarga en http es contenido mixto, y el QR
            // del consentimiento llevaría al celular al sitio inseguro.
            ->and(url('/login'))->toStartWith('https://')
            ->and(route('tools.radicar-solicitud'))->toStartWith('https://');
    } finally {
        // Sin esto el resto de la suite correría con el interruptor puesto.
        putenv('FORZAR_HTTPS');
        unset($_ENV['FORZAR_HTTPS']);
    }
});
