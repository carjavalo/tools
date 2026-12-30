<?php

namespace App\Support;

use App\Models\Equipo;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Cookie as GalletaEquipo;

/**
 * Identifica el equipo desde el que se hace una petición: su IP en la red
 * local y su nombre.
 *
 * El navegador no entrega ninguno de los dos datos. La IP es la que ve el
 * servidor y el nombre se le pregunta a la red (DNS inverso, y NetBIOS cuando
 * el servidor es Windows). Eso solo funciona si el servidor está en la misma
 * red que los equipos: entrando por el dominio se ve únicamente la IP pública
 * de la institución, igual para todos. Para ese caso cada equipo informa sus
 * datos con el script de la carpeta equipo_seguimiento, y el navegador lleva
 * una cookie que dice de qué equipo es.
 */
class EquipoCliente
{
    /** Las IP se reasignan (DHCP): el nombre no se recuerda por mucho tiempo. */
    private const MINUTOS_CON_NOMBRE = 30;

    /** Un equipo que no responde cuesta unos 5 segundos: se insiste menos. */
    private const MINUTOS_SIN_NOMBRE = 120;

    public const COOKIE = 'equipo_seguimiento';

    /** Tope que admiten los navegadores (400 días); se renueva al ingresar. */
    private const MINUTOS_COOKIE = 400 * 24 * 60;

    public static function cookie(string $token): GalletaEquipo
    {
        return Cookie::make(self::COOKIE, $token, self::MINUTOS_COOKIE);
    }

    /** Renueva la cookie para que no venza en un equipo que sí se usa. */
    public static function renovarCookie(?Request $peticion): void
    {
        $token = $peticion?->cookie(self::COOKIE);

        if (is_string($token) && $token !== '') {
            Cookie::queue(self::cookie($token));
        }
    }

    /**
     * ¿Hay que pedirle a este usuario que identifique su equipo? Solo a quien
     * entra por internet: en la red local el nombre lo averigua el servidor. El
     * Super Admin no se audita, los pacientes usan equipos propios y el
     * instalador es de Windows.
     */
    public static function faltaIdentificar(?Request $peticion): bool
    {
        $usuario = $peticion?->user();

        return $usuario !== null
            && $usuario->rol !== User::SUPER_ADMIN
            && strcasecmp((string) $usuario->rol, 'paciente') !== 0
            && str_contains((string) $peticion->userAgent(), 'Windows NT')
            && ! self::esDeRedLocal((string) $peticion->ip())
            && self::registrado($peticion) === null;
    }

    /** Equipo asociado al navegador que hace la petición, si se identificó. */
    public static function registrado(?Request $peticion): ?Equipo
    {
        $token = $peticion?->cookie(self::COOKIE);

        if (! is_string($token) || $token === '') {
            return null;
        }

        // Una petición puede dejar muchos registros: se consulta una vez.
        if (! $peticion->attributes->has(self::COOKIE)) {
            try {
                $equipo = Equipo::porToken($token);
            } catch (\Throwable $e) {
                // No saber el equipo no puede impedir que quede el registro.
                Log::warning('No se pudo consultar el equipo: '.$e->getMessage());
                $equipo = null;
            }

            $peticion->attributes->set(self::COOKIE, $equipo);
        }

        return $peticion->attributes->get(self::COOKIE);
    }

    /**
     * IP del equipo. Si se está trabajando en el propio servidor (127.0.0.1),
     * devuelve la IP que ese equipo tiene en la red.
     */
    public static function ip(?Request $peticion): ?string
    {
        $ip = $peticion?->ip();

        // Con un proxy delante, 127.0.0.1 es el proxy y no el usuario.
        if ($ip === null || ! self::esLoopback($ip) || $peticion->headers->has('X-Forwarded-For')) {
            return $ip;
        }

        return self::ipDelServidor() ?? $ip;
    }

    /**
     * Nombre ya conocido del equipo, sin consultar la red. Null si aún no se
     * ha buscado; cadena vacía si se buscó y no respondió.
     */
    public static function nombreConocido(string $ip): ?string
    {
        if (! self::esDeRedLocal($ip)) {
            return '';
        }

        return Cache::get(self::clave($ip));
    }

    /**
     * Busca el nombre del equipo en la red. Puede tardar varios segundos: debe
     * llamarse después de enviar la respuesta.
     */
    public static function buscarNombre(string $ip): string
    {
        $conocido = self::nombreConocido($ip);
        if ($conocido !== null) {
            return $conocido;
        }

        $nombre = self::esLoopback($ip) || $ip === self::ipDelServidor()
            ? (string) gethostname()
            : (string) @gethostbyaddr($ip);

        // Sin respuesta, gethostbyaddr devuelve la misma IP.
        $nombre = $nombre === $ip ? '' : self::nombreCorto($nombre);

        Cache::put(
            self::clave($ip),
            $nombre,
            now()->addMinutes($nombre === '' ? self::MINUTOS_SIN_NOMBRE : self::MINUTOS_CON_NOMBRE),
        );

        return $nombre;
    }

    /** ECOM04151.huv.gov.co -> ECOM04151 */
    public static function nombreCorto(string $nombre): string
    {
        return mb_substr(mb_strtoupper(explode('.', trim($nombre))[0]), 0, 100);
    }

    /** ¿Es una dirección privada, es decir, de la red interna? */
    public static function esDeRedLocal(string $ip): bool
    {
        return filter_var($ip, FILTER_VALIDATE_IP) !== false
            && filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false;
    }

    private static function esLoopback(string $ip): bool
    {
        return $ip === '::1' || str_starts_with($ip, '127.');
    }

    /**
     * IP del servidor en la red. Abrir un socket UDP no envía nada: solo hace
     * que el sistema elija la tarjeta de red real, y no una virtual (Docker,
     * WSL).
     */
    private static function ipDelServidor(): ?string
    {
        $socket = @stream_socket_client('udp://8.8.8.8:53', $codigo, $error, 1);
        if (! $socket) {
            return null;
        }

        $local = (string) stream_socket_get_name($socket, false);
        fclose($socket);

        $ip = substr($local, 0, (int) strrpos($local, ':'));

        return filter_var($ip, FILTER_VALIDATE_IP) ? $ip : null;
    }

    private static function clave(string $ip): string
    {
        return 'equipo-cliente:'.$ip;
    }
}
