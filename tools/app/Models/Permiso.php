<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Permiso extends Model
{
    /**
     * The table associated with the model.
     *
     * @var string
     */
    protected $table = 'permisos';

    /**
     * Catálogo de vistas administrables por el Gestor de Permisos.
     * La clave coincide con el segmento de URL bajo /tools/.
     *
     * @var array<int, array{key: string, titulo: string, grupo: string, acciones: array<int, string>}>
     */
    public const VISTAS = [
        // Página de inicio del módulo. A qué sede entra cada rol no se decide
        // aquí sino en la sección Sedes del Gestor de Permisos.
        ['key' => 'programacion-cirugia', 'titulo' => 'Programación de Cirugía', 'grupo' => 'Principal', 'acciones' => ['ver']],
        ['key' => 'radicar-solicitud', 'titulo' => 'Radicar Solicitud', 'grupo' => 'Principal', 'acciones' => ['ver', 'crear', 'editar', 'borrar']],
        ['key' => 'radicar-solicitud-nueva', 'titulo' => 'Pestaña Nueva Radicación', 'grupo' => 'Radicar Solicitud — Pestañas', 'acciones' => ['ver']],
        ['key' => 'radicar-solicitud-historial', 'titulo' => 'Pestaña Historial / Búsqueda', 'grupo' => 'Radicar Solicitud — Pestañas', 'acciones' => ['ver']],
        ['key' => 'radicar-solicitud-informes', 'titulo' => 'Pestaña Informes', 'grupo' => 'Radicar Solicitud — Pestañas', 'acciones' => ['ver']],
        // Réplica de Nueva Radicación con su propio permiso. Viene apagada:
        // el Super Admin la asigna a los roles que la necesiten.
        ['key' => 'radicar-solicitud-hospitalario', 'titulo' => 'Pestaña Radicado Hospitalario', 'grupo' => 'Radicar Solicitud — Pestañas', 'acciones' => ['ver']],
        // Variante de Informes con una sola fila por radicación (su último
        // movimiento) y filtro por EPS. Viene apagada hasta asignarla al rol.
        ['key' => 'radicar-solicitud-consultas', 'titulo' => 'Pestaña Consultas', 'grupo' => 'Radicar Solicitud — Pestañas', 'acciones' => ['ver']],
        // Copia de Consultas con filtro por tipo de programado (Estado QX) y
        // por Fecha Vencimiento Autorización. Apagada hasta asignarla al rol.
        ['key' => 'radicar-solicitud-consulta-general', 'titulo' => 'Pestaña Consulta General', 'grupo' => 'Radicar Solicitud — Pestañas', 'acciones' => ['ver']],
        ['key' => 'radicar-solicitud-modificar', 'titulo' => 'Botón Modificar Radicado (Historial)', 'grupo' => 'Radicar Solicitud — Pestañas', 'acciones' => ['ver']],
        // Botón "Rad sin Paquetes" del Historial: grilla, exportable a Excel,
        // de las radicaciones ambulatorias que no tienen el PDF del paquete.
        // Viene apagado: solo el Super Admin lo tiene hasta asignarlo al rol.
        ['key' => 'radicar-solicitud-sin-paquete', 'titulo' => 'Botón Rad sin Paquetes (Historial)', 'grupo' => 'Radicar Solicitud — Pestañas', 'acciones' => ['ver']],
        // Botón "Ver desactivadas" del Historial: modal con las radicaciones
        // que se dieron de baja, con la fecha, hora, autor y motivo de cada
        // una. Sus dos acciones no son una pantalla sino dos botones:
        // "ver" abre el modal y lista las bajas, y "editar" habilita el botón
        // Activar de cada fila, que devuelve la radicación al sistema. Como
        // "ver" es la llave del resto de la matriz, sin ella tampoco se
        // activa. Viene apagado: solo el Super Admin lo tiene hasta asignarlo.
        ['key' => 'radicar-solicitud-desactivadas', 'titulo' => 'Botón Ver desactivadas (Historial)', 'grupo' => 'Radicar Solicitud — Pestañas', 'acciones' => ['ver', 'editar']],
        // Botón "Borrar caso" del Historial: no elimina la radicación, la
        // desactiva pidiendo el motivo. Antes era exclusivo del Super Admin y
        // no se podía repartir; ahora se asigna aquí, expresamente, igual que
        // los demás botones del Historial.
        ['key' => 'radicar-solicitud-borrar-caso', 'titulo' => 'Botón Borrar caso (Historial)', 'grupo' => 'Radicar Solicitud — Pestañas', 'acciones' => ['ver']],
        // Botón "Seguimiento Radicados": modal de auditoría con cuánto tiempo
        // pasa cada radicación en cada estado, cambio por cambio, con la fecha,
        // la hora y quién lo hizo. El botón aparece en Nueva Radicación,
        // Radicado Hospitalario, Historial, Informes, Consultas y Consulta
        // General, pero el permiso es uno solo. Apagado hasta asignarlo.
        ['key' => 'radicar-solicitud-seguimiento-radicados', 'titulo' => 'Botón Seguimiento Radicados', 'grupo' => 'Radicar Solicitud — Pestañas', 'acciones' => ['ver']],
        ['key' => 'radicar-solicitud-cotizaciones', 'titulo' => 'Formulario Cotizaciones de Conceptos No Convenidos (Historial)', 'grupo' => 'Radicar Solicitud — Pestañas', 'acciones' => ['ver']],
        // Versión reducida del formulario Aplicar Modificaciones: solo Estado
        // Actual, Fecha Recibido Serv y Observaciones CCX. Es para los perfiles
        // del servicio, que únicamente registran la recepción del caso. Guarda
        // en el mismo sitio que el completo. A diferencia del resto de
        // sub-vistas, viene apagada: hay que asignarla al rol para que aparezca.
        ['key' => 'radicar-solicitud-seguimiento-basico', 'titulo' => 'Formulario básico Cotizaciones de Conceptos No Convenidos (Historial)', 'grupo' => 'Radicar Solicitud — Pestañas', 'acciones' => ['ver']],
        // Copia del formulario básico para Hemodinamia: mismos campos, mismo
        // endpoint y, como aquel, apagada hasta que se asigne al rol.
        ['key' => 'radicar-solicitud-seguimiento-hemo', 'titulo' => 'Formulario Aplicar Modificaciones (Historial) Hemo', 'grupo' => 'Radicar Solicitud — Pestañas', 'acciones' => ['ver']],
        // Copia del formulario Hemo para Cirugía Cardio Vascular: su grilla
        // trae solo el Estado QX "Programado Cirugia Cardio Vascular". Como el
        // de Hemo, apagado hasta que se asigne al rol.
        ['key' => 'radicar-solicitud-seguimiento-cvascular', 'titulo' => 'Formulario Aplicar Modificaciones (Historial) Cvascular', 'grupo' => 'Radicar Solicitud — Pestañas', 'acciones' => ['ver']],
        // Copia del formulario Hemo para Endoscopia: su grilla trae solo el
        // Estado QX "Programado x Endoscopia". Como el de Hemo, apagado hasta
        // que se asigne al rol.
        ['key' => 'radicar-solicitud-seguimiento-endo', 'titulo' => 'Formulario Aplicar Modificaciones (Historial) Endo', 'grupo' => 'Radicar Solicitud — Pestañas', 'acciones' => ['ver']],
        // Formulario reducido a Observaciones CCX: deja ver el acumulado y
        // anexarle texto, nada más. Si es el único formulario del rol, el
        // servidor descarta cualquier otro campo. Apagado hasta asignarlo.
        ['key' => 'radicar-solicitud-seguimiento-espe-programa', 'titulo' => 'Formulario Aplicar Modificaciones (Historial) Espe_Programa', 'grupo' => 'Radicar Solicitud — Pestañas', 'acciones' => ['ver']],
        ['key' => 'radicar-solicitud-seguimiento', 'titulo' => 'Formulario Aplicar Modificaciones (Historial)', 'grupo' => 'Radicar Solicitud — Pestañas', 'acciones' => ['ver']],
        ['key' => 'radicar-solicitud-grilla', 'titulo' => 'Grilla de Radicaciones (Historial)', 'grupo' => 'Radicar Solicitud — Pestañas', 'acciones' => ['ver']],
        // Botones por fila del modal "Radicaciones programadas para cirugía".
        // Cada acción manda sobre su propio botón: ver = Ver radicado,
        // editar = Editar programación, borrar = Borrar programación. Como el
        // formulario básico, viene apagada: sin asignarla al rol solo el Super
        // Admin ve los botones.
        ['key' => 'radicar-solicitud-programados', 'titulo' => 'Grilla ver programados', 'grupo' => 'Radicar Solicitud — Pestañas', 'acciones' => ['ver', 'editar', 'borrar']],
        // Botones "Ver programados" sueltos, en la barra de pestañas: dan la
        // consulta de cada grilla a quien no tiene el formulario que la lleva.
        // Vienen apagados; los botones de cada fila siguen rigiéndose por
        // "Grilla ver programados".
        ['key' => 'radicar-solicitud-ver-programados', 'titulo' => 'Botón Ver programados (Formulario Aplicar Modificaciones)', 'grupo' => 'Radicar Solicitud — Pestañas', 'acciones' => ['ver', 'editar', 'borrar']],
        ['key' => 'radicar-solicitud-ver-programados-hemo', 'titulo' => 'Botón Ver programados Hemo (Formulario Aplicar Modificaciones Hemo)', 'grupo' => 'Radicar Solicitud — Pestañas', 'acciones' => ['ver', 'editar', 'borrar']],
        ['key' => 'radicar-solicitud-ver-programados-cvascular', 'titulo' => 'Botón Ver prog Cvascular (Formulario Aplicar Modificaciones Cvascular)', 'grupo' => 'Radicar Solicitud — Pestañas', 'acciones' => ['ver', 'editar', 'borrar']],
        ['key' => 'radicar-solicitud-ver-programados-endo', 'titulo' => 'Botón Ver prog Endoscopia (Formulario Aplicar Modificaciones Endoscopia)', 'grupo' => 'Radicar Solicitud — Pestañas', 'acciones' => ['ver', 'editar', 'borrar']],
        // Columnas Firma Anestesia, Firma Prof y Firma Paciente de las grillas
        // "Ver programados": el QR con el que el anestesiólogo, el profesional
        // o el paciente firman el consentimiento desde su celular, y la firma
        // queda dentro del PDF del paquete. Vienen apagadas: hacen cambiar un
        // documento clínico, así que hay que asignarlas expresamente. Sin
        // asignar, la columna ni siquiera se muestra.
        //
        // Van por grilla y no de una vez para las cuatro: quien atiende
        // Hemodinamia no es quien atiende cirugía, y el consentimiento que se
        // firma en cada una es de un servicio distinto. La grilla de una
        // programación la fija su Estado QX, así que la llave que manda es la
        // de la grilla donde aparece la fila, no la de donde se pida.
        ['key' => 'radicar-solicitud-firma-anestesia', 'titulo' => 'Columna Firma Anestesia (Grilla Ver programados)', 'grupo' => 'Radicar Solicitud — Pestañas', 'acciones' => ['ver']],
        ['key' => 'radicar-solicitud-firma-profesional', 'titulo' => 'Columna Firma Prof (Grilla Ver programados)', 'grupo' => 'Radicar Solicitud — Pestañas', 'acciones' => ['ver']],
        ['key' => 'radicar-solicitud-firma-paciente', 'titulo' => 'Columna Firma Paciente (Grilla Ver programados)', 'grupo' => 'Radicar Solicitud — Pestañas', 'acciones' => ['ver']],
        ['key' => 'radicar-solicitud-firma-anestesia-hemo', 'titulo' => 'Columna Firma Anestesia (Grilla Ver programados Hemo)', 'grupo' => 'Radicar Solicitud — Pestañas', 'acciones' => ['ver']],
        ['key' => 'radicar-solicitud-firma-profesional-hemo', 'titulo' => 'Columna Firma Prof (Grilla Ver programados Hemo)', 'grupo' => 'Radicar Solicitud — Pestañas', 'acciones' => ['ver']],
        ['key' => 'radicar-solicitud-firma-paciente-hemo', 'titulo' => 'Columna Firma Paciente (Grilla Ver programados Hemo)', 'grupo' => 'Radicar Solicitud — Pestañas', 'acciones' => ['ver']],
        ['key' => 'radicar-solicitud-firma-anestesia-cvascular', 'titulo' => 'Columna Firma Anestesia (Grilla Ver prog Cvascular)', 'grupo' => 'Radicar Solicitud — Pestañas', 'acciones' => ['ver']],
        ['key' => 'radicar-solicitud-firma-profesional-cvascular', 'titulo' => 'Columna Firma Prof (Grilla Ver prog Cvascular)', 'grupo' => 'Radicar Solicitud — Pestañas', 'acciones' => ['ver']],
        ['key' => 'radicar-solicitud-firma-paciente-cvascular', 'titulo' => 'Columna Firma Paciente (Grilla Ver prog Cvascular)', 'grupo' => 'Radicar Solicitud — Pestañas', 'acciones' => ['ver']],
        ['key' => 'radicar-solicitud-firma-anestesia-endo', 'titulo' => 'Columna Firma Anestesia (Grilla Ver prog Endoscopia)', 'grupo' => 'Radicar Solicitud — Pestañas', 'acciones' => ['ver']],
        ['key' => 'radicar-solicitud-firma-profesional-endo', 'titulo' => 'Columna Firma Prof (Grilla Ver prog Endoscopia)', 'grupo' => 'Radicar Solicitud — Pestañas', 'acciones' => ['ver']],
        ['key' => 'radicar-solicitud-firma-paciente-endo', 'titulo' => 'Columna Firma Paciente (Grilla Ver prog Endoscopia)', 'grupo' => 'Radicar Solicitud — Pestañas', 'acciones' => ['ver']],
        // Botón "Subir paquete" del formulario Aplicar Modificaciones: deja
        // subir o reemplazar el PDF del paquete de un caso ya radicado (el
        // mismo de Nueva Radicación / Radicado Hospitalario). Viene apagado.
        ['key' => 'radicar-solicitud-subir-paquete', 'titulo' => 'Asignar subir paquete', 'grupo' => 'Radicar Solicitud — Pestañas', 'acciones' => ['ver']],
        // Botón "Importar Censo Hospitalario" de Gestión de Usuarios: carga los
        // pacientes del Excel del censo en users. Va justo debajo de "Asignar
        // subir paquete" y viene apagado: solo el Super Admin lo tiene hasta
        // que se asigne a un rol.
        ['key' => 'gestion-usuarios-importar-censo', 'titulo' => 'Boton Importar Censo Hospitalario', 'grupo' => 'Radicar Solicitud — Pestañas', 'acciones' => ['ver']],
        // Botón "Importar usuarios Nuevos" de Gestión de Usuarios: carga como
        // pacientes las filas de un archivo propio (NUMERO DE DOCUMENTO,
        // NOMBRE DEL PACIENTE, EPS, TIPO DE DOCUMENTO y NUMERO TELEFONICO).
        // Va justo debajo de "Boton Importar Censo Hospitalario" y viene
        // apagado: solo el Super Admin lo tiene hasta que se asigne a un rol.
        ['key' => 'gestion-usuarios-importar-usuarios', 'titulo' => 'Boton Importar usuarios Nuevos', 'grupo' => 'Radicar Solicitud — Pestañas', 'acciones' => ['ver']],
        // Filtro "Usuarios por rol" de Gestión de Usuarios: muestra cuántos
        // usuarios hay por rol y deja filtrar el listado por cada uno. Va justo
        // debajo de "Boton Importar Censo Hospitalario" y viene apagado: solo
        // el Super Admin lo tiene hasta que se asigne a un rol.
        ['key' => 'gestion-usuarios-conteo-roles', 'titulo' => 'Filtro Usuarios por Rol', 'grupo' => 'Radicar Solicitud — Pestañas', 'acciones' => ['ver']],
        ['key' => 'gestion-usuarios', 'titulo' => 'Gestión de Usuarios', 'grupo' => 'Herramientas', 'acciones' => ['ver', 'crear', 'editar', 'borrar']],
        ['key' => 'gestion-servicios', 'titulo' => 'Gestión Servicios', 'grupo' => 'Herramientas', 'acciones' => ['ver', 'crear', 'editar', 'borrar']],
        ['key' => 'gestion-quirofano-qx', 'titulo' => 'Gestión Quirófanos QX', 'grupo' => 'Herramientas', 'acciones' => ['ver', 'crear', 'editar', 'borrar']],
        ['key' => 'gestion-roles', 'titulo' => 'Gestión de Roles', 'grupo' => 'Herramientas', 'acciones' => ['ver', 'crear', 'editar', 'borrar']],
        ['key' => 'gestion-eps', 'titulo' => 'Gestión de EPS', 'grupo' => 'Herramientas', 'acciones' => ['ver', 'crear', 'editar', 'borrar']],
        ['key' => 'gestion-convenios', 'titulo' => 'Gestión Convenios', 'grupo' => 'Herramientas', 'acciones' => ['ver', 'crear', 'editar', 'borrar']],
        ['key' => 'gestion-regimen', 'titulo' => 'Gestión de Régimen', 'grupo' => 'Herramientas', 'acciones' => ['crear', 'editar', 'borrar']],
        ['key' => 'gestion-especialidades', 'titulo' => 'Gestión de Especialidades', 'grupo' => 'Herramientas', 'acciones' => ['ver', 'crear', 'editar', 'borrar']],
        ['key' => 'gestion-subespecialidades', 'titulo' => 'Gestión de Sub Especialidades', 'grupo' => 'Herramientas', 'acciones' => ['ver', 'crear', 'editar', 'borrar']],
        ['key' => 'gestion-tipo-documento', 'titulo' => 'Gestión Tipo Documento', 'grupo' => 'Herramientas', 'acciones' => ['ver', 'crear', 'editar', 'borrar']],
        ['key' => 'gestion-cups', 'titulo' => 'Gestión de CUPS', 'grupo' => 'Herramientas', 'acciones' => ['ver', 'crear', 'editar', 'borrar']],
        ['key' => 'gestion-cups-eps', 'titulo' => 'Gestión CUPS / EPS', 'grupo' => 'Herramientas', 'acciones' => ['ver', 'crear', 'editar', 'borrar']],
        ['key' => 'gestion-motivo', 'titulo' => 'Gestión de Motivo', 'grupo' => 'Herramientas', 'acciones' => ['ver', 'crear', 'editar', 'borrar']],
        ['key' => 'gestion-estado', 'titulo' => 'Gestión Estado', 'grupo' => 'Herramientas', 'acciones' => ['ver', 'crear', 'editar', 'borrar']],
        ['key' => 'gestion-estado-secundario', 'titulo' => 'Gestión Estado QX', 'grupo' => 'Herramientas', 'acciones' => ['ver', 'crear', 'editar', 'borrar']],
        ['key' => 'asignacion-estados', 'titulo' => 'Asignación Estados', 'grupo' => 'Herramientas', 'acciones' => ['ver', 'crear', 'editar', 'borrar']],
        // Bitácora de actividad. Solo se consulta: nadie la edita ni la borra
        // desde la interfaz, porque un registro de auditoría alterable no
        // sirve como evidencia.
        ['key' => 'herramientas-seguimiento', 'titulo' => 'Herramientas - Seguimiento', 'grupo' => 'Herramientas', 'acciones' => ['ver']],
    ];

    /**
     * Vistas que no se activan solas: mientras el rol no tenga fila guardada,
     * se dan por negadas. El resto conserva la regla histórica —sin
     * configurar, se permite—, que no puede aplicarse a una opción nueva sin
     * repartirla de golpe entre todos los roles.
     *
     * @var list<string>
     */
    public const VISTAS_OPT_IN = [
        'radicar-solicitud-hospitalario',
        'radicar-solicitud-consultas',
        'radicar-solicitud-consulta-general',
        'radicar-solicitud-programados',
        'radicar-solicitud-ver-programados',
        'radicar-solicitud-ver-programados-hemo',
        'radicar-solicitud-ver-programados-cvascular',
        'radicar-solicitud-seguimiento-cvascular',
        'radicar-solicitud-ver-programados-endo',
        'radicar-solicitud-seguimiento-endo',
        'radicar-solicitud-firma-anestesia',
        'radicar-solicitud-firma-profesional',
        'radicar-solicitud-firma-paciente',
        'radicar-solicitud-firma-anestesia-hemo',
        'radicar-solicitud-firma-profesional-hemo',
        'radicar-solicitud-firma-paciente-hemo',
        'radicar-solicitud-firma-anestesia-cvascular',
        'radicar-solicitud-firma-profesional-cvascular',
        'radicar-solicitud-firma-paciente-cvascular',
        'radicar-solicitud-firma-anestesia-endo',
        'radicar-solicitud-firma-profesional-endo',
        'radicar-solicitud-firma-paciente-endo',
        'radicar-solicitud-seguimiento-espe-programa',
        'radicar-solicitud-subir-paquete',
        'radicar-solicitud-sin-paquete',
        'radicar-solicitud-desactivadas',
        'radicar-solicitud-borrar-caso',
        'radicar-solicitud-seguimiento-radicados',
        'gestion-usuarios-importar-censo',
        'gestion-usuarios-importar-usuarios',
        'gestion-usuarios-conteo-roles',
    ];

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'role_id',
        'vista',
        'ver',
        'crear',
        'editar',
        'borrar',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'ver' => 'boolean',
            'crear' => 'boolean',
            'editar' => 'boolean',
            'borrar' => 'boolean',
        ];
    }

    /**
     * Rol al que pertenece el permiso.
     */
    public function role(): BelongsTo
    {
        return $this->belongsTo(Role::class);
    }

    /**
     * Claves de vistas administrables.
     *
     * @return array<int, string>
     */
    public static function vistasKeys(): array
    {
        return array_column(self::VISTAS, 'key');
    }

    /**
     * Nombres de roles que el usuario puede asignar al crear/editar usuarios.
     * Devuelve null cuando no hay restricción (Super Admin, o rol sin
     * configuración de roles asignables).
     *
     * @return array<int, string>|null
     */
    public static function rolesAsignablesPara(?User $user): ?array
    {
        if (! $user || $user->rol === User::SUPER_ADMIN) {
            return null;
        }

        $role = Role::where('Nombre', $user->rol)->first();

        if (! $role) {
            return [];
        }

        $nombres = $role->rolesAsignables()->pluck('Nombre')->all();

        return $nombres === [] ? null : $nombres;
    }
}
