<?php

namespace App\Http\Controllers;

use App\Models\Equipo;
use App\Support\EquipoCliente;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\File;

/**
 * Identificación de los equipos para Herramientas - Seguimiento.
 *
 * El script de cada equipo informa su nombre e IP local al iniciar Windows
 * (informar) y, la primera vez, abre el navegador para que este quede asociado
 * al equipo (vincular).
 */
class EquipoController extends Controller
{
    public function informar(Request $request): JsonResponse
    {
        $datos = $request->validate([
            'token' => ['required', 'string', 'regex:/^[a-f0-9]{64}$/'],
            'nombre' => ['required', 'string', 'max:63', 'regex:/^[\pL\pN_-]+$/u'],
            'ip' => ['required', 'ip', function (string $campo, mixed $valor, Closure $error) {
                if (! is_string($valor) || ! EquipoCliente::esDeRedLocal($valor)) {
                    $error('La IP debe ser de la red local.');
                }
            }],
        ]);

        Equipo::updateOrCreate(
            ['token_hash' => Equipo::huella($datos['token'])],
            ['nombre' => mb_strtoupper($datos['nombre']), 'ip_local' => $datos['ip']],
        );

        return response()->json(['ok' => true]);
    }

    /**
     * Instalador en un solo archivo, con la dirección del sitio ya puesta: el
     * aviso de la aplicación lo ofrece a quien entra desde un equipo sin
     * identificar.
     */
    public function instalador(Request $request): Response
    {
        $contenido = str_replace(
            '{{SERVIDOR}}',
            $request->getSchemeAndHttpHost(),
            File::get(resource_path('equipo/instalador.bat')),
        ).File::get(resource_path('equipo/identificar_equipo.ps1'));

        // cmd.exe necesita saltos de línea de Windows; en el servidor (Linux)
        // los archivos quedan con los de Unix.
        $contenido = (string) preg_replace('/\r?\n/', "\r\n", $contenido);

        return response($contenido, 200, [
            'Content-Type' => 'application/octet-stream',
            'Content-Disposition' => 'attachment; filename="Identificar-equipo.bat"',
            'Cache-Control' => 'no-store',
        ]);
    }

    public function vincular(string $token): Response
    {
        $equipo = Equipo::porToken($token);
        abort_if($equipo === null, 404);

        Cookie::queue(EquipoCliente::cookie($token));

        return response(
            '<!doctype html><html lang="es"><meta charset="utf-8"><title>Equipo identificado</title>'
            .'<body style="font-family:sans-serif;text-align:center;padding-top:15vh">'
            .'<h1>Equipo '.e($equipo->nombre).' identificado</h1>'
            .'<p>Este navegador quedó asociado al equipo. Ya puede cerrar esta pestaña.</p></body></html>'
        )->header('Referrer-Policy', 'no-referrer');
    }
}
