<?php

namespace App\Http\Controllers;

use App\Models\Equipo;
use App\Support\EquipoCliente;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cookie;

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
