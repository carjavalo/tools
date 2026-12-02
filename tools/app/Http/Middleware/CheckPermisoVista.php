<?php

namespace App\Http\Middleware;

use App\Models\Permiso;
use App\Models\ProgramacionCaso;
use App\Models\RadicarCaso;
use App\Models\Role;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class CheckPermisoVista
{
    /**
     * Verifica el permiso del rol del usuario sobre la vista solicitada,
     * según la configuración del Gestor de Permisos.
     *
     * La vista se deduce del segmento de URL después de /tools/ y la acción
     * del método HTTP: GET = ver, POST = crear, PUT/PATCH = editar,
     * DELETE = borrar. El Super Admin siempre pasa; una vista sin
     * configuración para el rol también (compatibilidad).
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user || $user->rol === User::SUPER_ADMIN) {
            return $next($request);
        }

        $vista = $request->segment(2);

        if (! $vista || ! in_array($vista, Permiso::vistasKeys(), true)) {
            return $next($request);
        }

        $role = Role::where('Nombre', $user->rol)->first();

        // Rol inexistente en la tabla de roles: sin acceso a vistas administradas.
        if (! $role) {
            return $this->denegar($request, 'ver');
        }

        // Botones "Importar Censo Hospitalario" e "Importar usuarios Nuevos"
        // de Gestión de Usuarios: cada uno se rige solo por su sub-vista y hay
        // que asignarla expresamente al rol.
        if ($vista === 'gestion-usuarios') {
            $subVista = match ($request->segment(3)) {
                'importar-censo' => 'gestion-usuarios-importar-censo',
                'importar-usuarios' => 'gestion-usuarios-importar-usuarios',
                default => null,
            };

            if ($subVista !== null) {
                if (! $this->asignada($role->id, $subVista)) {
                    return $this->denegar($request, 'ver');
                }

                return $next($request);
            }
        }

        // Pestañas de Radicar Solicitud: sus endpoints se rigen además por el
        // permiso "ver" de la pestaña correspondiente.
        if ($vista === 'radicar-solicitud') {
            $sub = $request->segment(3);
            $sub4 = $request->segment(4);

            // Botones de la grilla "Ver programados": editar y borrar una
            // programación de cirugía. Se rigen por su propia sub-vista y cada
            // botón por su propia acción. Hay que asignarla expresamente: sin
            // fila guardada no se autoriza (el Super Admin ya pasó arriba).
            // También autoriza el botón "Ver programados" de la grilla a la que
            // pertenece la programación (cirugía, Hemo, Cvascular o Endo), si tiene
            // asignada la misma acción.
            // Columnas Firma Anestesia, Firma Prof y Firma Paciente de las
            // grillas "Ver programados": el QR de la firma, la imagen del
            // trazo y el PDF que el navegador rehace con las firmas puestas.
            //
            // Cada columna se rige por su propia sub-vista, que hay que
            // asignar expresamente: estas acciones cambian un documento
            // clínico y no se reparten solas. Las rutas que no dicen de qué
            // firma se trata —las que rehacen el paquete— las abre cualquiera
            // de las tres.
            //
            // Y cada grilla tiene las suyas: la que manda es la de la grilla
            // donde sale la fila, que la fija el Estado QX de la programación
            // y no quien hace la petición. Si no, tener la columna en cirugía
            // dejaría firmar los consentimientos de Hemodinamia.
            if ($sub === 'firma') {
                $tipo = $request->segment(5);
                $sufijo = $this->sufijoGrillaFirma($sub4);
                $vistas = match ($tipo) {
                    'anestesia' => ['radicar-solicitud-firma-anestesia'.$sufijo],
                    'profesional' => ['radicar-solicitud-firma-profesional'.$sufijo],
                    'paciente' => ['radicar-solicitud-firma-paciente'.$sufijo],
                    default => [
                        'radicar-solicitud-firma-anestesia'.$sufijo,
                        'radicar-solicitud-firma-profesional'.$sufijo,
                        'radicar-solicitud-firma-paciente'.$sufijo,
                    ],
                };

                $permitido = collect($vistas)->contains(fn (string $v) => $this->asignada($role->id, $v));

                if (! $permitido) {
                    return $this->denegar($request, 'ver');
                }

                return $next($request);
            }

            if ($sub === 'programacion') {
                $accionGrilla = $request->isMethod('DELETE') ? 'borrar' : 'editar';
                $permisoGrilla = Permiso::where('role_id', $role->id)
                    ->where('vista', 'radicar-solicitud-programados')
                    ->first();

                $porGrilla = $permisoGrilla && $permisoGrilla->ver && $permisoGrilla->{$accionGrilla};

                if (! $porGrilla && ! $this->botonProgramadosPermite($role->id, $sub4, $accionGrilla)) {
                    return $this->denegar($request, $accionGrilla);
                }

                return $next($request);
            }

            // Grilla "Ver programados": la consulta quien tiene el formulario
            // que lleva el botón o el botón suelto asignado en el Gestor.
            if ($sub === 'programados' && ! $this->puedeVerProgramados($role->id, (string) $request->query('tipo', ''))) {
                return $this->denegar($request, 'ver');
            }

            // Botón "Subir paquete" (Aplicar Modificaciones): se rige solo por
            // su sub-vista y hay que asignarla expresamente al rol. La grilla
            // "Rad sin Paquetes" usa el mismo endpoint, pero su permiso solo
            // vale para la primera subida: un caso ambulatorio sin paquete,
            // sin reemplazar ni anexar a uno existente.
            if ($sub !== null && ctype_digit($sub) && $sub4 === 'paquete' && $request->isMethod('POST')) {
                $permitido = $this->asignada($role->id, 'radicar-solicitud-subir-paquete')
                    || ($this->asignada($role->id, 'radicar-solicitud-sin-paquete')
                        && $request->input('modo') !== 'anexar'
                        && RadicarCaso::whereKey($sub)
                            ->where('ambito', RadicarCaso::AMBULATORIO)
                            ->where(fn ($q) => $q->whereNull('paquete')->orWhere('paquete', ''))
                            ->exists());

                if (! $permitido) {
                    return $this->denegar($request, 'ver');
                }

                return $next($request);
            }

            // Botón "Rad sin Paquetes" (Historial): se rige solo por su
            // sub-vista y hay que asignarla expresamente al rol.
            if ($sub === 'sin-paquete') {
                if (! $this->asignada($role->id, 'radicar-solicitud-sin-paquete')) {
                    return $this->denegar($request, 'ver');
                }

                return $next($request);
            }

            // Botón "Seguimiento Radicados": el modal de auditoría de tiempos
            // por estado. Se rige solo por su sub-vista y hay que asignarla
            // expresamente al rol. Va antes de la rama de 'desactivadas' por
            // claridad; los dos segmentos son distintos y no se solapan.
            if ($sub === 'seguimiento-radicados') {
                if (! $this->asignada($role->id, 'radicar-solicitud-seguimiento-radicados')) {
                    return $this->denegar($request, 'ver');
                }

                return $next($request);
            }

            // Botón "Ver desactivadas" (Historial) y el botón Activar de cada
            // fila de su modal. Se rigen solo por su sub-vista, que hay que
            // asignar expresamente: "ver" para consultar la grilla (GET) y
            // "editar" para devolver una radicación al sistema (POST). Como en
            // el resto de la matriz, "ver" es la llave de la otra acción.
            if ($sub === 'desactivadas') {
                // isMethodSafe cubre GET y HEAD (la ruta se registra como
                // GET|HEAD): con isMethod('GET') un HEAD habría caído en
                // 'editar' y se le habría negado a quien solo tiene "ver".
                $accion = $request->isMethodSafe() ? 'ver' : 'editar';

                if (! $this->asignadaCon($role->id, 'radicar-solicitud-desactivadas', $accion)) {
                    return $this->denegar($request, $accion);
                }

                return $next($request);
            }

            // Botón "Borrar caso" (Historial): DELETE /radicar-solicitud/{caso}.
            // Ya no borra la radicación, la desactiva, y se rige solo por su
            // propia sub-vista, que hay que asignar expresamente al rol. Las
            // otras rutas DELETE del módulo (una programación) se resolvieron
            // antes, así que aquí solo llega el botón del Historial.
            if ($sub !== null && ctype_digit($sub) && $sub4 === null && $request->isMethod('DELETE')) {
                if (! $this->asignada($role->id, 'radicar-solicitud-borrar-caso')) {
                    return $this->denegar($request, 'borrar');
                }

                return $next($request);
            }

            $tab = match (true) {
                $sub === 'buscar-caso' => 'radicar-solicitud-historial',
                $sub === 'grilla-exportar' => 'radicar-solicitud-historial',
                $sub === 'informe' => 'radicar-solicitud-informes',
                $sub === 'consulta' => 'radicar-solicitud-consultas',
                $sub === 'consulta-general' => 'radicar-solicitud-consulta-general',
                // Radicar: el mismo endpoint sirve a Nueva Radicación y a su
                // réplica Radicado Hospitalario; la pestaña dice cuál permiso
                // aplica.
                $sub === null && $request->isMethod('POST') && $request->input('pestana') === 'hospitalario' => 'radicar-solicitud-hospitalario',
                $sub === null && $request->isMethod('POST') => 'radicar-solicitud-nueva',
                // PUT /tools/radicar-solicitud/{caso}: botón Modificar Radicado.
                $sub !== null && ctype_digit($sub) && $request->isMethod('PUT') => 'radicar-solicitud-modificar',
                // Convenios de la EPS escogida en ese mismo modal.
                $sub !== null && ctype_digit($sub) && $sub4 === 'convenios' => 'radicar-solicitud-modificar',
                // POST /tools/radicar-solicitud/{caso}/seguimiento: formulario
                // Aplicar Modificaciones del Historial.
                $sub !== null && ctype_digit($sub) && $sub4 === 'seguimiento' => 'radicar-solicitud-seguimiento',
                default => null,
            };

            // El formulario básico guarda por este mismo endpoint que el
            // completo, así que basta con tener cualquiera de los dos. Sin
            // esto, un rol que solo tuviera el básico se quedaba sin poder
            // guardar: el permiso del completo, apagado, lo rechazaba.
            if ($tab === 'radicar-solicitud-seguimiento') {
                if (! $this->puedeSeguimiento($role->id)) {
                    return $this->denegar($request, 'ver');
                }

                return $next($request);
            }

            $permisoTab = null;
            if ($tab !== null) {
                $permisoTab = Permiso::where('role_id', $role->id)
                    ->where('vista', $tab)
                    ->first();

                if ($permisoTab && ! $permisoTab->ver) {
                    return $this->denegar($request, 'ver');
                }

                // Las pestañas que se asignan expresamente (Radicado
                // Hospitalario) no se permiten sin fila guardada.
                if (! $permisoTab && in_array($tab, Permiso::VISTAS_OPT_IN, true)) {
                    return $this->denegar($request, 'ver');
                }
            }

            // Botón Modificar Radicado: si su sub-vista está configurada y
            // permitida, autoriza por sí sola (sin exigir la acción editar de
            // la vista principal). Sin configurar, aplica la regla general.
            if ($tab === 'radicar-solicitud-modificar' && $permisoTab && $permisoTab->ver) {
                return $next($request);
            }

            // El seguimiento se rige solo por su sub-vista, y las cotizaciones
            // tienen su propio control de rol en el controlador: ninguno usa
            // la acción por método de la vista principal.
            if ($sub !== null && ctype_digit($sub)
                && in_array($sub4, ['seguimiento', 'cotizaciones'], true)) {
                return $next($request);
            }
        }

        $permiso = Permiso::where('role_id', $role->id)
            ->where('vista', $vista)
            ->first();

        // Vista sin configurar para el rol: el Operador conserva el acceso
        // histórico; cualquier otro rol requiere permiso explícito.
        if (! $permiso) {
            return $user->rol === 'Operador'
                ? $next($request)
                : $this->denegar($request, 'ver');
        }

        $accion = match ($request->method()) {
            'POST' => 'crear',
            'PUT', 'PATCH' => 'editar',
            'DELETE' => 'borrar',
            default => 'ver',
        };

        $permitido = (bool) $permiso->{$accion};
        if ($accion !== 'ver') {
            $permitido = $permitido && $permiso->ver;
        }

        if (! $permitido) {
            return $this->denegar($request, $accion);
        }

        return $next($request);
    }

    /**
     * ¿El rol puede registrar un seguimiento? Lo autoriza cualquiera de los
     * formularios que escriben en ese endpoint: el completo (Aplicar
     * Modificaciones), el básico o el de Hemo.
     *
     * El completo, sin configurar, se permite —es la regla histórica de las
     * sub-vistas—. El básico y el de Hemo, en cambio, solo cuentan si están
     * explícitamente asignados: son sub-vistas nuevas y no deben activarse solas.
     */
    private function puedeSeguimiento(int $roleId): bool
    {
        $permisos = Permiso::where('role_id', $roleId)
            ->whereIn('vista', [
                'radicar-solicitud-seguimiento',
                'radicar-solicitud-seguimiento-basico',
                'radicar-solicitud-seguimiento-hemo',
                'radicar-solicitud-seguimiento-cvascular',
                'radicar-solicitud-seguimiento-endo',
                'radicar-solicitud-seguimiento-espe-programa',
            ])
            ->get()
            ->keyBy('vista');

        $completo = $permisos->get('radicar-solicitud-seguimiento');
        $basico = $permisos->get('radicar-solicitud-seguimiento-basico');
        $hemo = $permisos->get('radicar-solicitud-seguimiento-hemo');
        $cvascular = $permisos->get('radicar-solicitud-seguimiento-cvascular');
        $endo = $permisos->get('radicar-solicitud-seguimiento-endo');
        $espePrograma = $permisos->get('radicar-solicitud-seguimiento-espe-programa');

        return (! $completo || $completo->ver)
            || ($basico && $basico->ver)
            || ($hemo && $hemo->ver)
            || ($cvascular && $cvascular->ver)
            || ($endo && $endo->ver)
            || ($espePrograma && $espePrograma->ver);
    }

    /**
     * ¿El rol puede consultar la grilla "Ver programados"? La de cirugía va con
     * el formulario Aplicar Modificaciones (permitido si no está configurado,
     * como siempre) y la de Hemo con el formulario Hemo. En los dos casos
     * también la abre el botón suelto, que hay que asignar expresamente.
     */
    private function puedeVerProgramados(int $roleId, string $tipo): bool
    {
        // Hemo, Cvascular y Endo se asignan expresamente; la de cirugía no.
        $hemo = in_array($tipo, ['hemo', 'cvascular', 'endo'], true);

        [$formulario, $boton] = match ($tipo) {
            'hemo' => ['radicar-solicitud-seguimiento-hemo', 'radicar-solicitud-ver-programados-hemo'],
            'cvascular' => ['radicar-solicitud-seguimiento-cvascular', 'radicar-solicitud-ver-programados-cvascular'],
            'endo' => ['radicar-solicitud-seguimiento-endo', 'radicar-solicitud-ver-programados-endo'],
            default => ['radicar-solicitud-seguimiento', 'radicar-solicitud-ver-programados'],
        };

        $permisos = Permiso::where('role_id', $roleId)
            ->whereIn('vista', [$formulario, $boton])
            ->get()
            ->keyBy('vista');

        $form = $permisos->get($formulario);
        $btn = $permisos->get($boton);

        $formularioPermitido = $hemo
            ? ($form && $form->ver)
            : (! $form || $form->ver);

        return $formularioPermitido || ($btn && $btn->ver);
    }

    /**
     * Terminación de las sub-vistas de firma que gobiernan esta programación:
     * '-hemo', '-cvascular', '-endo' o nada para la grilla de cirugía.
     *
     * La grilla la fija el Estado QX de la programación, de modo que un rol
     * con la columna en cirugía no puede firmar un consentimiento que sale en
     * la grilla de Hemodinamia. Si la programación no existe —o es de la otra
     * sede— se cae a cirugía y el controlador responde el 404.
     */
    private function sufijoGrillaFirma(?string $programacionId): string
    {
        if ($programacionId === null || ! ctype_digit($programacionId)) {
            return '';
        }

        $grilla = ProgramacionCaso::find($programacionId)?->tipoGrilla();

        return in_array($grilla, ['hemo', 'cvascular', 'endo'], true) ? '-'.$grilla : '';
    }

    /**
     * ¿El botón "Ver programados" de la grilla de esta programación tiene la
     * acción (editar o borrar) asignada al rol? Como el resto de la matriz,
     * "ver" es la llave de las otras dos.
     */
    private function botonProgramadosPermite(int $roleId, ?string $programacionId, string $accion): bool
    {
        if ($programacionId === null || ! ctype_digit($programacionId)) {
            return false;
        }

        $programacion = ProgramacionCaso::find($programacionId);
        if (! $programacion) {
            // Inexistente (o de la otra sede): que responda el controlador.
            return true;
        }

        $boton = match ($programacion->tipoGrilla()) {
            'hemo' => 'radicar-solicitud-ver-programados-hemo',
            'cvascular' => 'radicar-solicitud-ver-programados-cvascular',
            'endo' => 'radicar-solicitud-ver-programados-endo',
            default => 'radicar-solicitud-ver-programados',
        };

        $permiso = Permiso::where('role_id', $roleId)->where('vista', $boton)->first();

        return $permiso && $permiso->ver && $permiso->{$accion};
    }

    /**
     * ¿La sub-vista está asignada al rol con "ver"? Para las que se asignan
     * expresamente: sin fila guardada, no.
     */
    private function asignada(int $roleId, string $vista): bool
    {
        return Permiso::where('role_id', $roleId)
            ->where('vista', $vista)
            ->where('ver', true)
            ->exists();
    }

    /**
     * ¿La sub-vista está asignada al rol con esa acción? Igual que asignada(),
     * pero para las sub-vistas cuyas acciones son botones distintos: "ver"
     * sigue siendo la llave, así que se exige siempre junto con la acción.
     */
    private function asignadaCon(int $roleId, string $vista, string $accion): bool
    {
        $permiso = Permiso::where('role_id', $roleId)
            ->where('vista', $vista)
            ->first();

        return $permiso !== null && $permiso->ver && (bool) $permiso->{$accion};
    }

    /**
     * Respuesta de acceso denegado según el tipo de petición y la acción.
     */
    private function denegar(Request $request, string $accion): Response
    {
        if ($request->expectsJson()) {
            abort(403, 'No tienes permiso para realizar esta acción.');
        }

        if ($accion === 'ver') {
            return redirect()
                ->route('dashboard')
                ->with('error', 'No tienes permiso para acceder a esa opción.');
        }

        return back()->with('error', 'No tienes permiso para realizar esta acción.');
    }
}
