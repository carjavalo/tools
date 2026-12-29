<?php

namespace App\Support;

use App\Models\Auditoria;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;

/**
 * Escribe la bitácora de actividad.
 *
 * Punto único por el que pasan todos los registros, para que la regla de qué
 * se guarda y qué no viva en un solo sitio.
 */
class RegistroAuditoria
{
    /** Campos que jamás deben quedar escritos en la bitácora. */
    private const CAMPOS_SENSIBLES = [
        'password',
        'password_confirmation',
        'remember_token',
        'two_factor_secret',
        'two_factor_recovery_codes',
        // Firma de consentimientos: con el token se podría firmar por otro.
        'token',
        'firma_imagen',
    ];

    /** Campos que no aportan nada a una lectura humana. */
    private const CAMPOS_IGNORADOS = [
        'created_at',
        'updated_at',
        'email_verified_at',
        'ubicaciones',
        'paquete_anterior',
        'paquete_resultante',
        'firmado_agente',
    ];

    /** Cuántos registros se han escrito en este proceso. */
    private static int $registrados = 0;

    public static function registrados(): int
    {
        return self::$registrados;
    }

    /**
     * Registra un evento. Nunca lanza: un fallo al auditar no puede tumbar la
     * operación que el usuario estaba haciendo.
     *
     * @param  array<string, mixed>|null  $cambios
     */
    public static function registrar(
        string $evento,
        string $descripcion,
        ?string $modulo = null,
        ?Model $registro = null,
        ?array $cambios = null,
        ?User $actor = null,
    ): void {
        try {
            $usuario = $actor ?? Auth::user();

            // El Super Admin queda fuera de la bitácora por decisión expresa.
            if ($usuario instanceof User && $usuario->isSuperAdmin()) {
                return;
            }

            $peticion = request();
            $ip = EquipoCliente::ip($peticion);
            $registrado = EquipoCliente::registrado($peticion);
            $equipo = $registrado?->nombre ?? ($ip ? EquipoCliente::nombreConocido($ip) : '');
            // Dentro de la red, la IP que ve el servidor ya es la local.
            $ipLocal = $ip && EquipoCliente::esDeRedLocal($ip) ? $ip : $registrado?->ip_local;

            $datos = [
                'user_id' => $usuario?->id,
                'usuario' => $usuario ? self::nombreCompleto($usuario) : 'Sistema',
                'cuenta' => $usuario?->email ?? $usuario?->Numero_D,
                'rol' => $usuario?->rol,
                'evento' => $evento,
                'modulo' => $modulo,
                'descripcion' => $descripcion,
                'registro_tipo' => $registro ? class_basename($registro) : null,
                'registro_id' => $registro ? (string) $registro->getKey() : null,
                'cambios' => $cambios ?: null,
                'ip' => $ip,
                'ip_local' => $ipLocal,
                'equipo' => $equipo ?: null,
                'navegador' => mb_substr((string) $peticion?->userAgent(), 0, 255) ?: null,
            ];

            try {
                $fila = Auditoria::create($datos);
            } catch (QueryException $e) {
                // Si el servidor aún no tiene las columnas del equipo, se
                // guarda lo demás: es preferible a perder el registro.
                $fila = Auditoria::create(Arr::except($datos, ['equipo', 'ip_local']));
                $equipo = '';
                Log::warning('Auditoría guardada sin los datos del equipo (falta ejecutar agregar_equipo_auditoria_servidor.sql): '.$e->getMessage());
            }

            self::$registrados++;

            if ($equipo === null) {
                self::completarEquipo($fila, $ip);
            }
        } catch (\Throwable $e) {
            // Se deja constancia en el log de la aplicación y se sigue.
            Log::warning('No se pudo registrar la auditoría: '.$e->getMessage());
        }
    }

    /**
     * Anota el nombre del equipo una vez enviada la respuesta: preguntarlo a
     * la red puede tardar y el usuario no tiene por qué esperarlo.
     */
    private static function completarEquipo(Auditoria $fila, string $ip): void
    {
        app()->terminating(function () use ($fila, $ip) {
            try {
                $equipo = EquipoCliente::buscarNombre($ip);

                if ($equipo !== '') {
                    $fila->update(['equipo' => $equipo]);
                }
            } catch (\Throwable $e) {
                Log::warning('No se pudo identificar el equipo '.$ip.': '.$e->getMessage());
            }
        });
    }

    /**
     * Nombre completo del usuario tal como debe leerse en la bitácora.
     */
    public static function nombreCompleto(User $user): string
    {
        $nombre = trim(implode(' ', array_filter([
            $user->name,
            $user->Apellido1,
            $user->apellido2,
        ])));

        return $nombre !== '' ? $nombre : (string) $user->email;
    }

    /**
     * ¿Este campo puede quedar escrito en la bitácora?
     */
    public static function campoAuditable(string $campo): bool
    {
        return ! in_array($campo, self::CAMPOS_SENSIBLES, true)
            && ! in_array($campo, self::CAMPOS_IGNORADOS, true);
    }
}
