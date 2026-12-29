<?php

namespace App\Http\Controllers;

use App\Models\Convenio;
use App\Models\CotizacionCaso;
use App\Models\Cups;
use App\Models\CupsAnezado;
use App\Models\Eps;
use App\Models\Especialidad;
use App\Models\EstRadicado;
use App\Models\EstRadisecundario;
use App\Models\FirmaConsentimiento;
use App\Models\Motivo;
use App\Models\Permiso;
use App\Models\ProgramacionCaso;
use App\Models\QuirofanoQx;
use App\Models\RadicarCaso;
use App\Models\Role;
use App\Models\SeguimientoCaso;
use App\Models\Serasignado;
use App\Models\SubEspecialidad;
use App\Models\TipoDocumento;
use App\Models\TrazabilidadCaso;
use App\Models\User;
use App\Support\Almacenamiento;
use App\Support\MenuUsuario;
use App\Support\Sede;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class RadicarCasoController extends Controller
{
    /**
     * Campos de la radicación cuyos cambios se registran en la bitácora, con
     * el nombre que llevan en la vista. Lo que no esté aquí (timestamps) no
     * genera registro.
     */
    /** Radicaciones que como máximo entran a un informe. */
    private const TOPE_CASOS_INFORME = 2000;

    /**
     * Radicaciones que como máximo se dibujan en CONSULTAS y CONSULTA GENERAL.
     *
     * Es mayor que el del informe porque cada radicación aporta una sola fila
     * —su último movimiento— y no una por cada cambio: pesa bastante menos por
     * caso. Pasado el tope la vista avisa que recortó, y exportar a Excel
     * vuelve a pedirlo sin tope.
     */
    private const TOPE_CASOS_CONSULTA = 5000;

    /** Filas de trazabilidad que como máximo entran a un informe. */
    private const TOPE_FILAS_INFORME = 5000;

    /** Radicaciones que la exportación procesa por lote (esa no tiene tope). */
    private const LOTE_CONSULTA = 1000;

    /**
     * Tamaño máximo del PDF del paquete, en MB. El PHP del servidor debe
     * aceptar al menos esto (upload_max_filesize y post_max_size, ver
     * public/.user.ini); si no, el archivo ni siquiera llega a la validación.
     */
    public const PAQUETE_MAX_MB = 100;

    /**
     * Tope del motivo con que se desactiva o se vuelve a activar una
     * radicación. Son los 500 caracteres de las columnas anterior/nuevo de
     * trazabilidad_caso: la bitácora es el único rastro que sobrevive a una
     * reactivación (que limpia desactivado_motivo), así que admitir más sería
     * guardar un motivo que luego se pierde recortado.
     */
    public const MOTIVO_MAX = 500;

    /**
     * Tipos de programación (grillas "Ver programados"), según el Estado QX
     * con que se programó: Programados (cirugía), Programado x Hemodinamia,
     * Programado Cirugia Cardio Vascular y Programado x Endoscopia.
     */
    private const TIPOS_PROGRAMACION = ['cirugia', 'hemo', 'cvascular', 'endo'];

    private const CAMPOS_TRAZABLES = [
        'Codesp' => 'Especialidad',
        'codsubesp' => 'Subespecialidad',
        'codMed' => 'Médico',
        'Ndocumento' => 'Identificación del paciente',
        'convenio' => 'Convenio',
        'copago' => 'Copago',
        'valor_copago' => 'Valor del copago',
        'paquete' => 'Paquete (PDF)',
        'maos' => 'MAOS',
        'estRad' => 'Estado Actual',
        'fentregapro' => 'Entrega al Serv',
        'codestsecundario' => 'Estado QX',
        'fecreci' => 'Fecha Recibido Serv',
        'estcod' => 'Motivo',
        'codservicio' => 'Servicio asignado',
        'ambito' => 'Ámbito',
        'fecAutorizacion' => 'Fecha Autorización',
        'fechavenautorizacion' => 'Fecha Vencimiento Autorización',
        'ObservacionTFX' => 'OB TFX',
        'ObservacionCCX' => 'Observación CCX',
        'obs_revision_hemo' => 'Observaciones Revisión Clínica Hemodinamia',
        'venc_anestesia' => 'Vencimiento Anestesia',
    ];

    /**
     * Vista de radicación de casos. Carga los catálogos para los selects.
     */
    public function index(Request $request): Response
    {
        // Los estados que se muestran dependen del rol del usuario: cada rol solo
        // ve los estados que tenga asignados en "Gestión de Roles". El rol
        // "Super Admin" no se filtra (ve todos los estados existentes).
        [$estados, $estadosSecundarios] = $this->estadosParaUsuario($request);

        $defaultEstadoId = optional(
            $estados->first(fn ($estado) => strtolower($estado->Nombre) === 'recibido')
        )->id;

        // Especialidades con las que aparece cada subespecialidad en los casos.
        // El filtro de INFORMES encadena Subespecialidad a Especialidad con
        // estos pares reales y no con subespecialidad.codespcodser: ese código
        // del catálogo no coincide con ningún espcodser, así que al elegir una
        // especialidad la lista de subespecialidades quedaba vacía. Se agrupa
        // en minúsculas porque MySQL compara los códigos sin distinguirlas.
        $espPorSubespecialidad = RadicarCaso::query()
            ->whereNotNull('codsubesp')->where('codsubesp', '!=', '')
            ->distinct()->get(['Codesp', 'codsubesp'])
            ->groupBy(fn ($c) => mb_strtolower($c->codsubesp));

        // Grilla de Radicaciones del Historial, con sus filtros.
        $filtrosGrilla = $this->filtrosGrillaCasos($request);
        $topeGrilla = $this->topeGrillaCasos($filtrosGrilla);
        $casosLista = $this->muestraGrillaCasos($request) ? $this->listaCasos($request) : [];

        return Inertia::render('tools/radicar-solicitud', [
            'especialidades' => Especialidad::orderBy('Nombre')->get(['id', 'espcodser', 'Nombre']),
            'subespecialidades' => SubEspecialidad::orderBy('Nombre')
                ->get(['id', 'cod_SubEspecialidad', 'Nombre', 'codespcodser']),
            'medicos' => User::where('rol', 'Medico')->orderBy('name')
                ->get(['id', 'name', 'Apellido1', 'apellido2']),
            'estados' => $estados,
            'estadosSecundarios' => $estadosSecundarios,
            'tiposDocumento' => TipoDocumento::where('Estado', true)
                ->orderBy('Nombre')->get(['id', 'Nombre']),
            'epsList' => Eps::orderBy('Nombre')->get(['id', 'Nombre']),
            'rolesList' => Role::where('Estado', true)
                ->when(
                    ! ($request->user()?->isSuperAdmin() ?? false),
                    fn ($query) => $query->where('Nombre', '!=', User::SUPER_ADMIN)
                )
                // Roles asignables configurados en el Gestor de Permisos.
                ->when(
                    ($asignables = Permiso::rolesAsignablesPara($request->user())) !== null,
                    fn ($query) => $query->whereIn('Nombre', $asignables)
                )
                ->orderBy('Nombre')->get(['id', 'Nombre']),
            // Catálogos para los filtros de INFORMES: solo lo que existe en casos.
            'especialidadesFiltro' => Especialidad::whereIn(
                'espcodser',
                RadicarCaso::query()->whereNotNull('Codesp')
                    ->where('Codesp', '!=', '')->distinct()->pluck('Codesp')
            )->orderBy('Nombre')->get(['espcodser', 'Nombre']),
            'subespecialidadesFiltro' => SubEspecialidad::whereIn(
                'cod_SubEspecialidad',
                $espPorSubespecialidad->flatten(1)->pluck('codsubesp')->unique()->values()
            )->orderBy('Nombre')->get(['cod_SubEspecialidad', 'Nombre'])
                ->map(fn (SubEspecialidad $s) => [
                    'cod_SubEspecialidad' => $s->cod_SubEspecialidad,
                    'Nombre' => $s->Nombre,
                    'especialidades' => ($espPorSubespecialidad->get(mb_strtolower((string) $s->cod_SubEspecialidad)) ?? collect())
                        ->pluck('Codesp')->filter(fn ($c) => $c !== null && $c !== '')->unique()->values()->all(),
                ])->values(),
            // Filtro de estado de INFORMES: catálogo completo, no el recortado
            // al rol. Esa grilla muestra todas las radicaciones sin importar
            // el estado, así que ofrecer solo los estados del rol dejaría
            // filas visibles que nadie podría filtrar.
            'estadosFiltro' => EstRadicado::orderBy('Nombre')->get(['id', 'Nombre']),
            'defaultEstadoId' => $defaultEstadoId,
            // Tope del PDF del paquete, para la etiqueta y el aviso previo del
            // formulario (el servidor lo valida igual).
            'paqueteMaxMb' => self::PAQUETE_MAX_MB,
            // Tope del motivo con que se desactiva o se reactiva una
            // radicación, para que los dos diálogos lo limiten igual que el
            // servidor y no se escriba un texto que se va a rechazar.
            'motivoMaxLargo' => self::MOTIVO_MAX,
            // Servicio Asignado de Nueva Radicación: solo los activos de la
            // sede activa (el modelo filtra por sede, también al Super Admin:
            // la radicación nace en la sede por la que se ingresó).
            'servicios' => Serasignado::where('estado', true)
                ->orderBy('nombre')
                ->get(['codigo', 'nombre']),
            // Quirófanos activos para el campo Quirófano de la programación.
            'quirofanos' => QuirofanoQx::where('estado', true)
                ->orderBy('nombre')
                ->get(['id', 'nombre']),
            'today' => now()->toDateString(),
            // Formulario de cotizaciones: administrable por rol en el Gestor de
            // Permisos (sub-vista radicar-solicitud-cotizaciones).
            'puedeGestionarCotizaciones' => $this->puedeGestionarCotizaciones($request),
            // Grilla de radicaciones: administrable por rol en el Gestor de
            // Permisos (sub-vista radicar-solicitud-grilla).
            'muestraGrillaCasos' => $this->muestraGrillaCasos($request),
            'casosLista' => $casosLista,
            // Filtros aplicados a la grilla y si el resultado llegó al tope de
            // filas (para avisar que hay más y conviene acotar).
            'casosListaFiltros' => $filtrosGrilla,
            'casosListaTope' => $topeGrilla,
            'casosListaTruncada' => count($casosLista) >= $topeGrilla,
            // Opciones del filtro Servicio asignado de la grilla: todos los de
            // la sede, también los inactivos, porque hay radicaciones con ellos.
            'serviciosFiltro' => Serasignado::orderBy('nombre')->get(['codigo', 'nombre', 'estado']),
        ]);
    }

    /**
     * ¿El usuario ve la grilla de radicaciones del Historial? Si su rol tiene
     * configurada la sub-vista en el Gestor de Permisos, esa configuración
     * manda; sin configurar, la ven Gestor Contratación y Super Admin.
     */
    private function muestraGrillaCasos(Request $request): bool
    {
        $user = $request->user();

        if (! $user) {
            return false;
        }

        if ($user->rol === User::SUPER_ADMIN) {
            return true;
        }

        $role = Role::where('Nombre', $user->rol)->first();
        if ($role) {
            $permiso = Permiso::where('role_id', $role->id)
                ->where('vista', 'radicar-solicitud-grilla')
                ->first();

            if ($permiso) {
                return (bool) $permiso->ver;
            }
        }

        return $user->rol === 'Gestor Contratación';
    }

    /**
     * ¿El rol del usuario tiene asignada una sub-vista de botón con esa
     * acción? Es la regla de las sub-vistas que se asignan expresamente: sin
     * fila guardada, no se autoriza. "ver" es la llave de las demás acciones,
     * así que se exige siempre. El Super Admin no se configura: lo tiene todo.
     *
     * Lo usan los botones "Borrar caso" y "Ver desactivadas" del Historial.
     * El middleware ya los filtra, pero la comprobación se repite aquí para
     * que el endpoint no dependa de que la ruta siga pasando por él.
     */
    private function botonAsignado(Request $request, string $vista, string $accion = 'ver'): bool
    {
        $user = $request->user();

        if (! $user) {
            return false;
        }

        if ($user->isSuperAdmin()) {
            return true;
        }

        $role = Role::where('Nombre', $user->rol)->first();

        if (! $role) {
            return false;
        }

        $permiso = Permiso::where('role_id', $role->id)
            ->where('vista', $vista)
            ->first();

        return $permiso !== null && $permiso->ver && (bool) $permiso->{$accion};
    }

    /**
     * ¿Puede abrir el PDF de una cotización?
     *
     * Lo autoriza cualquiera de las tres pantallas donde ese archivo se
     * ofrece: el formulario de cotizaciones, la grilla del Historial y la
     * grilla de Informes. Si no se comprobaran las tres, alguna de ellas
     * mostraría un enlace que responde 403 al pulsarlo.
     */
    private function puedeVerAdjuntoCotizacion(Request $request): bool
    {
        if ($this->puedeGestionarCotizaciones($request) || $this->muestraGrillaCasos($request)) {
            return true;
        }

        $user = $request->user();

        if (! $user) {
            return false;
        }

        if ($user->rol === User::SUPER_ADMIN) {
            return true;
        }

        $role = Role::where('Nombre', $user->rol)->first();
        if (! $role) {
            return false;
        }

        // La pestaña Informes sigue la regla del resto de sub-vistas: sin
        // configurar se permite, y solo se cierra apagándola expresamente.
        //
        // Es la puerta que deja abrir el PDF del concepto cotizado desde la
        // grilla de INFORMES a cualquier rol, sin necesidad del permiso de
        // cotizaciones ni de la grilla del Historial: quien ve esa grilla ve
        // sus PDF. El resto de vistas sigue mostrando el enlace solo a quien
        // tiene su propio permiso.
        $permiso = Permiso::where('role_id', $role->id)
            ->where('vista', 'radicar-solicitud-informes')
            ->first();

        if (! $permiso || $permiso->ver) {
            return true;
        }

        // Las pestañas Consultas y Consulta General muestran los mismos
        // enlaces; como vienen apagadas, solo cuentan si están asignadas
        // expresamente al rol.
        return Permiso::where('role_id', $role->id)
            ->whereIn('vista', ['radicar-solicitud-consultas', 'radicar-solicitud-consulta-general'])
            ->where('ver', true)
            ->exists();
    }

    /**
     * ¿El usuario activo puede gestionar las cotizaciones de conceptos no
     * convenidos? Si su rol tiene configurada la sub-vista en el Gestor de
     * Permisos, esa configuración manda; sin configurar, la ven Gestor
     * Contratación y Super Admin.
     */
    private function puedeGestionarCotizaciones(Request $request): bool
    {
        $user = $request->user();

        if (! $user) {
            return false;
        }

        if ($user->rol === User::SUPER_ADMIN) {
            return true;
        }

        $role = Role::where('Nombre', $user->rol)->first();
        if ($role) {
            $permiso = Permiso::where('role_id', $role->id)
                ->where('vista', 'radicar-solicitud-cotizaciones')
                ->first();

            if ($permiso) {
                return (bool) $permiso->ver;
            }
        }

        return $user->rol === 'Gestor Contratación';
    }

    /**
     * Restringe una consulta de radicaciones a los estados que el rol tiene
     * autorizados en el Gestor de Permisos. Sin configuración, o siendo Super
     * Admin, no limita nada.
     *
     * Solo se filtra por el ESTADO ACTUAL. El estado secundario no interviene:
     * ese campo tiene otras funciones todavía por definir y no se diligencia
     * al radicar, así que filtrar por él dejaba la grilla vacía. Su
     * configuración se conserva en role_estados_sec_grilla para cuando se
     * establezca su uso.
     *
     * Lo usa la grilla del Historial. La pestaña de INFORMES NO lo usa: esa es
     * la vista de auditoría y muestra todas las radicaciones, esté el caso en
     * el estado que esté y consulte el rol que consulte.
     *
     * @param  \Illuminate\Database\Eloquent\Builder<RadicarCaso>  $query
     */
    private function limitarPorEstadosDelRol($query, Request $request): void
    {
        $user = $request->user();

        if (! $user || $user->rol === User::SUPER_ADMIN) {
            return;
        }

        $role = Role::where('Nombre', $user->rol)->first();

        $estadoIds = $role
            ? $role->estadosGrilla()->pluck('EstRadicado.id')
            : collect();

        if ($estadoIds->isNotEmpty()) {
            $query->whereIn(
                'estRad',
                $estadoIds->map(fn ($id) => (string) $id)->all(),
            );
        }
    }

    /**
     * Grilla de radicaciones del Historial (las más recientes). Las
     * radicaciones se filtran por los estados de grilla configurados para el
     * rol en el Gestor de Permisos: con estados configurados solo ve los
     * casos en esos estados; sin configuración (o Super Admin), los ve todos.
     * Solo interviene el estado actual; el estado secundario no filtra.
     *
     * Esta restricción es propia del Historial. La grilla de INFORMES no la
     * aplica: ahí se ven todas las radicaciones sin importar el estado.
     *
     * @return array<int, array<string, mixed>>
     */
    private function listaCasos(Request $request, bool $todo = false): array
    {
        $filtros = $this->filtrosGrillaCasos($request);

        // Las hospitalarias en Solicitud Cotización son de trámite inmediato:
        // van de primeras, y el resto en su orden de siempre (más reciente
        // primero). Se ordena en SQL para que el tope de filas no las deje
        // fuera.
        $urgentes = $this->estadosSolicitudCotizacion();

        $query = RadicarCaso::query()
            ->when($urgentes !== [], fn ($q) => $q->orderByRaw(
                'CASE WHEN ambito = ? AND estRad IN ('.implode(',', array_fill(0, count($urgentes), '?')).') THEN 0 ELSE 1 END',
                [RadicarCaso::HOSPITALARIO, ...$urgentes],
            ))
            ->orderByDesc('codrad');
        $this->limitarPorEstadosDelRol($query, $request);

        // Filtros de la grilla: fecha de creación, servicio asignado y ámbito.
        // Se aplican aquí y no en el navegador porque la grilla solo carga las
        // más recientes: filtrando allá no se alcanzarían las antiguas.
        $query
            ->when($filtros['desde'] !== '', fn ($q) => $q->whereDate('created_at', '>=', $filtros['desde']))
            ->when($filtros['hasta'] !== '', fn ($q) => $q->whereDate('created_at', '<=', $filtros['hasta']))
            ->when($filtros['servicio'] === 'sin', fn ($q) => $q->whereNull('codservicio'))
            ->when(ctype_digit($filtros['servicio']), fn ($q) => $q->where('codservicio', (int) $filtros['servicio']))
            ->when($filtros['ambito'] !== '', fn ($q) => $q->where('ambito', $filtros['ambito']))
            ->when($filtros['especialidad'] !== '', fn ($q) => $q->where('Codesp', $filtros['especialidad']))
            ->when($filtros['medico'] !== '', fn ($q) => $q->where('codMed', $filtros['medico']));

        $columnas = ['codrad', 'Ndocumento', 'estRad', 'convenio', 'codservicio', 'ambito', 'paquete', 'created_at'];

        if (! $todo) {
            return $this->filasGrilla($query->limit($this->topeGrillaCasos($filtros))->get($columnas), $urgentes);
        }

        // Exportar a Excel: todas las radicaciones del filtro, sin tope. Se
        // arman por lotes para no armar consultas con miles de ids.
        $filas = [];
        foreach ($query->select($columnas)->lazy(1000)->chunk(1000) as $lote) {
            array_push($filas, ...$this->filasGrilla($lote->collect(), $urgentes));
        }

        return $filas;
    }

    /**
     * Filas de la grilla del Historial para las radicaciones dadas.
     *
     * @param  \Illuminate\Support\Collection<int, RadicarCaso>  $casos
     * @param  list<string>  $urgentes  estados "Solicitud Cotización"
     * @return array<int, array<string, mixed>>
     */
    private function filasGrilla(\Illuminate\Support\Collection $casos, array $urgentes): array
    {

        // Nombre del servicio asignado de cada fila. Sin el filtro de sede: el
        // caso ya es de la sede activa, y su servicio también.
        $servicios = Serasignado::withoutGlobalScope('sede')
            ->whereIn('codigo', $casos->pluck('codservicio')->filter()->unique())
            ->pluck('nombre', 'codigo');

        $pacientes = User::whereIn('Numero_D', $casos->pluck('Ndocumento')->filter())
            ->get(['Numero_D', 'name', 'Apellido1', 'apellido2', 'tipo_Docu', 'Eps'])
            ->keyBy('Numero_D');
        $estados = EstRadicado::pluck('Nombre', 'id');
        $convenios = Convenio::pluck('nombre', 'nit_Convenio');

        // PDFs que Contratación adjunta a los conceptos cotizados. Se traen de
        // una sola consulta para las 200 filas: uno por caso sería un N+1.
        //
        // Van para todo el que ve la grilla, no solo para quien gestiona las
        // cotizaciones: el objetivo es que cualquiera pueda verificar qué se
        // cotizó. La ruta que entrega el archivo aplica esa misma regla.
        $adjuntos = CotizacionCaso::whereIn('codrad', $casos->pluck('codrad'))
            ->whereNotNull('adjunto')
            ->orderBy('id')
            ->get(['id', 'codrad', 'tercero'])
            ->groupBy('codrad');

        // Códigos CUPS y procedimientos de cada caso, como en el detalle del
        // caso. Dos consultas para las 200 filas: codRadicado es texto, de ahí
        // el casteo.
        $anexados = CupsAnezado::whereIn('codRadicado', $casos->pluck('codrad')->map(fn ($c) => (string) $c)->all())
            ->orderBy('id')
            ->get(['codRadicado', 'cusv_id'])
            ->groupBy('codRadicado');
        $cups = Cups::whereIn('id', $anexados->flatten(1)->pluck('cusv_id')->unique())
            ->get(['id', 'CodCupsHuv', 'Nombre'])
            ->keyBy('id');

        return $casos->map(function ($caso) use ($pacientes, $estados, $convenios, $adjuntos, $anexados, $cups, $servicios, $urgentes) {
            $p = $pacientes->get($caso->Ndocumento);
            $ambito = $caso->ambito ?? RadicarCaso::AMBULATORIO;

            return [
                'codrad' => $caso->codrad,
                'ambito' => $ambito,
                // Hospitalaria en Solicitud Cotización: la grilla la pone de
                // primera y en negrilla.
                'urgente' => $ambito === RadicarCaso::HOSPITALARIO
                    && in_array((string) $caso->estRad, $urgentes, true),
                'fecha' => optional($caso->created_at)->format('Y-m-d'),
                'paciente' => $p
                    ? trim(implode(' ', array_filter([$p->name, $p->Apellido1, $p->apellido2])))
                    : '—',
                'documento' => $caso->Ndocumento,
                'eps' => $p?->Eps ?? '—',
                'procedimientos' => ($anexados->get((string) $caso->codrad) ?? collect())
                    ->map(function (CupsAnezado $a) use ($cups) {
                        $c = $cups->get($a->cusv_id);

                        return [
                            'codigo' => $c?->CodCupsHuv ?? (string) $a->cusv_id,
                            'descripcion' => $c?->Nombre ?? '',
                        ];
                    })->values()->all(),
                'convenio' => $caso->convenio
                    ? ($convenios[$caso->convenio] ?? $caso->convenio)
                    : '—',
                // Las radicaciones anteriores al campo no tienen servicio.
                'servicio' => $caso->codservicio ? ($servicios[$caso->codservicio] ?? '—') : '—',
                'estado' => $estados[(int) $caso->estRad] ?? '—',
                'paqueteUrl' => self::urlPaquete($caso->paquete, $caso->codrad),
                'cotizaciones' => ($adjuntos->get($caso->codrad) ?? collect())
                    ->map(fn (CotizacionCaso $c) => [
                        'id' => $c->id,
                        'tercero' => $c->tercero,
                        'url' => route('tools.radicar-solicitud.cotizacion-adjunto', $c->id),
                    ])->values()->all(),
            ];
        })->values()->all();
    }

    /**
     * Filtros de la Grilla de Radicaciones del Historial, saneados: fechas
     * aaaa-mm-dd válidas (o vacías); servicio '' (todos), 'sin' (sin servicio
     * asignado) o el código de un servicio; y ámbito '' (todos), 'ambulatorio'
     * u 'hospitalario'; especialidad '' (todas) o un espcodser; y médico ''
     * (todos) o el id de un usuario. Lo que no cumple se ignora.
     *
     * @return array{desde: string, hasta: string, servicio: string, ambito: string, especialidad: string, medico: string}
     */
    private function filtrosGrillaCasos(Request $request): array
    {
        $fecha = function (string $clave) use ($request): string {
            $valor = trim((string) $request->query($clave, ''));

            return preg_match('/^\d{4}-\d{2}-\d{2}$/', $valor) && strtotime($valor) !== false ? $valor : '';
        };

        $servicio = trim((string) $request->query('grid_servicio', ''));
        $ambito = trim((string) $request->query('grid_ambito', ''));
        $especialidad = mb_substr(trim((string) $request->query('grid_especialidad', '')), 0, 50);
        $medico = trim((string) $request->query('grid_medico', ''));

        return [
            'desde' => $fecha('grid_desde'),
            'hasta' => $fecha('grid_hasta'),
            'servicio' => $servicio === 'sin' || ctype_digit($servicio) ? $servicio : '',
            'ambito' => array_key_exists($ambito, RadicarCaso::AMBITOS) ? $ambito : '',
            'especialidad' => $especialidad,
            'medico' => ctype_digit($medico) ? $medico : '',
        ];
    }

    /**
     * Cuántas filas trae la grilla: las 200 más recientes sin filtros; con
     * filtros, hasta 2000, para que el rango pedido salga completo (y completo
     * se exporte a Excel).
     *
     * @param  array{desde: string, hasta: string, servicio: string, ambito: string, especialidad: string, medico: string}  $filtros
     */
    private function topeGrillaCasos(array $filtros): int
    {
        return $filtros['desde'] !== '' || $filtros['hasta'] !== ''
            || $filtros['servicio'] !== '' || $filtros['ambito'] !== ''
            || $filtros['especialidad'] !== '' || $filtros['medico'] !== ''
            ? 2000
            : 200;
    }

    /**
     * Ids (como texto, igual que RadicarCaso.estRad) de los estados "Solicitud
     * Cotización". Se buscan por nombre, sin tildes ni mayúsculas, porque el id
     * cambia entre la base local y la del servidor.
     *
     * @return list<string>
     */
    private function estadosSolicitudCotizacion(): array
    {
        return EstRadicado::all(['id', 'Nombre'])
            ->filter(fn (EstRadicado $e) => str_starts_with(
                strtolower(trim(\Illuminate\Support\Str::ascii((string) $e->Nombre))),
                'solicitud cotizacion',
            ))
            ->map(fn (EstRadicado $e) => (string) $e->id)
            ->values()
            ->all();
    }

    /**
     * Devuelve los estados primario y secundario visibles para el usuario actual
     * según su rol. "Super Admin" ve todos; cualquier otro rol solo ve los
     * estados que tenga asignados (lista vacía si no tiene ninguno).
     *
     * @return array{0: \Illuminate\Support\Collection, 1: \Illuminate\Support\Collection}
     */
    private function estadosParaUsuario(Request $request): array
    {
        $user = $request->user();

        if ($user && $user->isSuperAdmin()) {
            return [
                EstRadicado::orderBy('Nombre')->get(['id', 'Nombre']),
                EstRadisecundario::orderBy('Nombre')->get(['id', 'Nombre']),
            ];
        }

        $role = $user ? Role::where('Nombre', $user->rol)->first() : null;

        $primaryIds = $role ? $role->estadosRadicado()->pluck('EstRadicado.id') : collect();
        $secondaryIds = $role ? $role->estadosSecundarios()->pluck('EstRadisecundario.id') : collect();

        return [
            EstRadicado::whereIn('id', $primaryIds)->orderBy('Nombre')->get(['id', 'Nombre']),
            EstRadisecundario::whereIn('id', $secondaryIds)->orderBy('Nombre')->get(['id', 'Nombre']),
        ];
    }

    /**
     * Búsqueda de CUPS (por código o nombre) para el bloque de procedimientos.
     * Consulta directamente la tabla cups (solo activos).
     */
    public function buscarCups(Request $request): JsonResponse
    {
        $q = trim((string) $request->query('q', ''));

        if (mb_strlen($q) < 2) {
            return response()->json(['cups' => []]);
        }

        $cups = Cups::where('Estado', true)
            ->where(function ($query) use ($q) {
                $query->where('CodCupsHuv', 'like', "%{$q}%")
                    ->orWhere('CodCupsHo', 'like', "%{$q}%")
                    ->orWhere('Nombre', 'like', "%{$q}%")
                    ->orWhere('descrip_Normativa', 'like', "%{$q}%");
            })
            ->orderBy('CodCupsHuv')
            ->limit(50)
            ->get(['id', 'CodCupsHuv', 'Nombre', 'descrip_Normativa', 'tipofactor']);

        return response()->json(['cups' => $cups]);
    }

    /**
     * Búsqueda automática del paciente por número de documento en la tabla users.
     */
    public function buscarPaciente(Request $request): JsonResponse
    {
        $documento = trim((string) $request->query('documento', ''));

        if ($documento === '') {
            return response()->json(['found' => false]);
        }

        $user = User::where('Numero_D', $documento)->first();

        if (! $user) {
            return response()->json(['found' => false]);
        }

        return response()->json($this->pacientePayload($user));
    }

    /**
     * Crear un paciente (usuario) sin salir de la radicación y devolver sus datos.
     */
    public function crearPaciente(Request $request): JsonResponse
    {
        $rolRules = ['required', 'string', 'exists:roles,Nombre'];
        if (($asignables = Permiso::rolesAsignablesPara($request->user())) !== null) {
            $rolRules[] = Rule::in($asignables);
        }

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'rol' => $rolRules,
            'Apellido1' => ['nullable', 'string', 'max:50'],
            'apellido2' => ['nullable', 'string', 'max:50'],
            'tipo_Docu' => ['nullable', 'string', 'max:120'],
            'Numero_D' => ['nullable', 'string', 'max:20'],
            // El médico no inicia sesión: el correo es opcional para ese rol y
            // obligatorio para todos los demás, paciente incluido.
            'email' => [
                'required_unless:rol,Medico',
                'nullable',
                'string',
                'email',
                'max:255',
                Rule::unique('users', 'email'),
            ],
            'Telefono1' => ['nullable', 'string', 'max:50'],
            'telefono2' => ['nullable', 'string', 'max:50'],
            'Direccion' => ['nullable', 'string', 'max:80'],
            'Eps' => ['nullable', 'string', 'max:120'],
            // La especialidad ya no se pide en el formulario; se conserva la
            // columna y se acepta si llega, pero nunca es obligatoria.
            'codesp' => [
                'nullable',
                'exclude_unless:rol,Medico',
                'string',
                'max:10',
                'exists:especialidad,espcodser',
            ],
            // Médico y paciente no inician sesión: no se les exige contraseña.
            'password' => ['required_unless:rol,Medico,paciente', 'nullable', 'confirmed', Password::defaults()],
        ]);

        // Sin contraseña (médicos) el usuario queda sin acceso al sistema.
        $validated['password'] = ! empty($validated['password'])
            ? Hash::make($validated['password'])
            : null;
        // La especialidad solo aplica a médicos; en otros roles no se guarda.
        if (($validated['rol'] ?? null) !== 'Medico') {
            $validated['codesp'] = null;
        }

        $user = User::create($validated);
        if (! empty($user->email)) {
            $user->email_verified_at = now();
            $user->save();
        }

        return response()->json($this->pacientePayload($user));
    }

    /**
     * Crear una especialidad desde el botón + del campo Especialidad de la
     * radicación, sin salir de la vista.
     *
     * El código de servicio (espcodser) es obligatorio aquí porque es la llave
     * que guarda el caso en RadicarCaso.Codesp y lo que lista el combobox: una
     * especialidad sin ese código no se podría seleccionar.
     */
    public function crearEspecialidad(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'espcodser' => [
                'required',
                'string',
                'max:10',
                Rule::unique('especialidad', 'espcodser'),
            ],
            'codminsal' => ['nullable', 'string', 'max:10'],
            'Nombre' => ['required', 'string', 'max:120'],
            'Observacion' => ['nullable', 'string', 'max:300'],
        ], [
            'espcodser.unique' => 'Ya existe una especialidad con ese código Servinte.',
        ], [
            'espcodser' => 'código Servinte',
            'codminsal' => 'código MinSalud',
            'Nombre' => 'nombre',
            'Observacion' => 'observación',
        ]);

        $especialidad = Especialidad::create($validated + ['Estado' => true]);

        return response()->json([
            'found' => true,
            'especialidad' => [
                'id' => $especialidad->id,
                'espcodser' => $especialidad->espcodser,
                'Nombre' => $especialidad->Nombre,
            ],
        ]);
    }

    /**
     * Devolver los datos editables de un paciente existente (buscado por documento)
     * para precargar el modal de edición desde la radicación.
     */
    public function editarPaciente(Request $request): JsonResponse
    {
        $documento = trim((string) $request->query('documento', ''));

        if ($documento === '') {
            return response()->json(['found' => false]);
        }

        $user = User::where('Numero_D', $documento)->first();

        if (! $user) {
            return response()->json(['found' => false]);
        }

        return response()->json([
            'found' => true,
            'usuario' => [
                'id' => $user->id,
                'name' => $user->name,
                'rol' => $user->rol,
                'Apellido1' => $user->Apellido1,
                'apellido2' => $user->apellido2,
                'tipo_Docu' => $user->tipo_Docu,
                'Numero_D' => $user->Numero_D,
                'email' => $user->email,
                'Telefono1' => $user->Telefono1,
                'telefono2' => $user->telefono2,
                'Direccion' => $user->Direccion,
                'Eps' => $user->Eps,
                'codesp' => $user->codesp,
            ],
        ]);
    }

    /**
     * Actualizar un paciente (usuario) existente sin salir de la radicación y
     * devolver sus datos para recargarlo como paciente del caso.
     */
    public function actualizarPaciente(Request $request, User $user): JsonResponse
    {
        // Como en Gestión de Usuarios: para un no-Super-Admin un Super Admin
        // no existe, y sin "Cambiar cuenta" / "Cambiar contraseña" en el
        // Gestor de Permisos (menú de usuario) esas acciones solo valen sobre
        // pacientes. Este modal abre cualquier usuario por su documento.
        abort_if(! ($request->user()?->isSuperAdmin() ?? false) && $user->isSuperAdmin(), 404);
        $rolNuevo = $request->filled('rol') ? (string) $request->input('rol') : null;
        abort_unless(
            MenuUsuario::permiteSobre($request->user(), $user, MenuUsuario::PERFIL, $rolNuevo),
            403,
            'Tu rol no tiene permitido cambiar la cuenta de este usuario: solo puedes editar pacientes.',
        );
        if ($request->filled('password')
            && ! MenuUsuario::permiteSobre($request->user(), $user, MenuUsuario::PASSWORD, $rolNuevo)) {
            throw ValidationException::withMessages([
                'password' => 'Tu rol no tiene permitido cambiar contraseñas: solo puedes hacerlo con pacientes.',
            ]);
        }

        // El rol actual del usuario editado siempre es válido (permite guardar
        // sin cambiar el rol aunque no esté entre los asignables).
        $rolRules = ['required', 'string', 'exists:roles,Nombre'];
        if (($asignables = Permiso::rolesAsignablesPara($request->user())) !== null) {
            if (! in_array($user->rol, $asignables, true)) {
                $asignables[] = $user->rol;
            }
            $rolRules[] = Rule::in($asignables);
        }

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'rol' => $rolRules,
            'Apellido1' => ['nullable', 'string', 'max:50'],
            'apellido2' => ['nullable', 'string', 'max:50'],
            'tipo_Docu' => ['nullable', 'string', 'max:120'],
            'Numero_D' => ['nullable', 'string', 'max:20'],
            // El médico no inicia sesión: el correo es opcional para ese rol.
            'email' => [
                'required_unless:rol,Medico',
                'nullable',
                'string',
                'email',
                'max:255',
                Rule::unique('users', 'email')->ignore($user->id),
            ],
            'Telefono1' => ['nullable', 'string', 'max:50'],
            'telefono2' => ['nullable', 'string', 'max:50'],
            'Direccion' => ['nullable', 'string', 'max:80'],
            'Eps' => ['nullable', 'string', 'max:120'],
            // La especialidad ya no se pide en el formulario; se conserva la
            // columna y se acepta si llega, pero nunca es obligatoria.
            'codesp' => [
                'nullable',
                'exclude_unless:rol,Medico',
                'string',
                'max:10',
                'exists:especialidad,espcodser',
            ],
            // En edición la contraseña es opcional: solo se cambia si se diligencia.
            'password' => ['nullable', 'confirmed', Password::defaults()],
        ]);

        if (! empty($validated['password'])) {
            $validated['password'] = Hash::make($validated['password']);
        } else {
            unset($validated['password']);
        }

        // La especialidad solo aplica a médicos; en otros roles se limpia.
        if (($validated['rol'] ?? null) !== 'Medico') {
            $validated['codesp'] = null;
        }

        $user->update($validated);

        return response()->json($this->pacientePayload($user->fresh()));
    }

    /**
     * Estructura de respuesta con los datos del paciente y los acuerdos de su EPS.
     *
     * @return array<string, mixed>
     */
    private function pacientePayload(User $user): array
    {
        return [
            'found' => true,
            // id y rol permiten que la vista sepa qué acaba de crear: si es un
            // médico, lo agrega al selector de Médico en lugar de cargarlo
            // como paciente de la radicación.
            'id' => $user->id,
            'rol' => $user->rol,
            'nombres' => $user->name,
            'apellido1' => $user->Apellido1,
            'apellido2' => $user->apellido2,
            'documento' => $user->Numero_D,
            'tipo_Docu' => $user->tipo_Docu,
            'nombre' => trim(implode(' ', array_filter([$user->name, $user->Apellido1, $user->apellido2]))),
            'telefonos' => trim(implode(' / ', array_filter([$user->Telefono1, $user->telefono2]))),
            'eps' => $user->Eps,
            'acuerdos' => $this->acuerdosDeEps($user->Eps),
            'convenios' => $this->conveniosDeEps($user->Eps),
        ];
    }

    /**
     * Convenios activos de la EPS del paciente (relación eps.nit_empresa →
     * convenio.nit_empresa; la EPS del usuario se guarda por nombre).
     */
    private function conveniosDeEps(?string $epsNombre)
    {
        $eps = $epsNombre
            ? Eps::where('Nombre', $epsNombre)->first(['nit_empresa'])
            : null;

        if (! $eps || ! $eps->nit_empresa) {
            return collect();
        }

        return Convenio::where('nit_empresa', $eps->nit_empresa)
            ->where('Estado', true)
            ->orderBy('nombre')
            ->get(['id', 'nit_Convenio', 'nombre', 'regimen', 'tarifa']);
    }

    /**
     * Convenios que se ofrecen al modificar un radicado: los activos de la EPS
     * del paciente y, si el caso tiene uno que ya no está entre ellos
     * (inactivo o de otra EPS), también ese, para poder conservarlo.
     */
    private function conveniosParaModificar(RadicarCaso $caso, ?string $epsNombre)
    {
        $convenios = $this->conveniosDeEps($epsNombre);

        if ($caso->convenio && ! $convenios->contains('nit_Convenio', $caso->convenio)) {
            $actual = Convenio::where('nit_Convenio', $caso->convenio)
                ->first(['id', 'nit_Convenio', 'nombre', 'regimen', 'tarifa']);
            if ($actual) {
                $convenios->prepend($actual);
            }
        }

        return $convenios->values();
    }

    /**
     * Convenios que ofrece el modal Modificar Radicado al escoger otra EPS
     * para el paciente: los activos de esa EPS más el que ya tenía el caso.
     * deLaEps dice cuáles son de la EPS, para que el modal no deje escogido
     * por descuido el convenio de la EPS anterior.
     */
    public function conveniosModificar(Request $request, RadicarCaso $caso): JsonResponse
    {
        $request->validate(['eps' => ['nullable', 'string', 'max:255']]);
        $eps = $request->query('eps');

        return response()->json([
            'convenios' => $this->conveniosParaModificar($caso, $eps),
            'deLaEps' => $this->conveniosDeEps($eps)->pluck('nit_Convenio')->values(),
        ]);
    }

    /**
     * CUPS (tipos de acuerdo) asociados a una EPS (por nombre) vía cuvs_eps.
     */
    private function acuerdosDeEps(?string $epsNombre)
    {
        $eps = $epsNombre ? Eps::where('Nombre', $epsNombre)->first(['id']) : null;

        if (! $eps) {
            return collect();
        }

        return Cups::whereIn('id', function ($q) use ($eps) {
            $q->select('cuvs_id')
                ->from('cuvs_eps')
                ->where('eps_id', $eps->id)
                ->where('Estado', true);
        })
            ->where('Estado', true)
            ->orderBy('Nombre')
            ->get(['id', 'CodCupsHuv', 'Nombre', 'descrip_Normativa', 'tipofactor']);
    }

    /**
     * Radicar (guardar) un caso junto con sus procedimientos / autorizaciones EPS.
     */
    public function store(Request $request): RedirectResponse
    {
        $this->normalizarCopago($request);

        // Radicado Hospitalario cambia algunas reglas respecto de Nueva
        // Radicación: el servicio lo asigna el servidor (siempre CONTRATACION),
        // y Fecha Autorización, Fecha Vencimiento Autorización, Convenio, OB
        // TFX y los procedimientos no son obligatorios en esa pestaña.
        $esHospitalario = $request->input('pestana') === 'hospitalario';

        // Todos los campos diligenciables de la vista de Nueva Radicación son
        // obligatorios para cualquier rol. Subespecialidad, Motivo, Estado
        // Secundario y Fecha Recibido no se exigen porque no
        // están en la vista.
        $data = $request->validate([
            // Servicio que tramita la radicación: uno activo de la sede en la
            // que queda el caso. Uno de la otra sede o desactivado se rechaza,
            // aunque llegue en la petición. En Radicado Hospitalario no se
            // valida: lo asigna el servidor (CONTRATACION).
            'codservicio' => $esHospitalario
                ? ['nullable']
                : [
                    'required',
                    'integer',
                    Rule::exists('serasignado', 'codigo')
                        ->where('sede', Sede::activa() ?? Sede::CALI)
                        ->where('estado', true),
                ],
            'Codesp' => ['required', 'string', 'max:10'],
            'codMed' => ['required', 'string', 'max:20'],
            // El paciente debe existir: de él se llenan tipo de documento,
            // nombre, teléfonos y EPS de la vista.
            'Ndocumento' => ['required', 'string', 'max:20', Rule::exists('users', 'Numero_D')],
            // En Radicado Hospitalario el convenio es opcional; si se escoge,
            // debe existir igual que en Nueva Radicación.
            'convenio' => [
                $esHospitalario ? 'nullable' : 'required',
                'string',
                'max:25',
                Rule::exists('convenio', 'nit_Convenio'),
            ],
            // Copago: el valor solo se exige (y solo se guarda) si está marcado.
            'copago' => ['boolean'],
            'valor_copago' => [
                'exclude_if:copago,false',
                'required_if:copago,true',
                'numeric',
                'min:0',
                'max:99999999999.99',
            ],
            // Paquete: documento PDF opcional adjunto a la radicación.
            'paquete' => $this->reglasPaquete(),
            'estRad' => ['required', 'string', 'max:5'],
            // Entrega al Servicio (fentregapro) no se pide ni se acepta: la
            // pone sola la radicación cuando su Estado Actual lleva la palabra
            // "Entregado" (ver RadicarCaso::booted()). Lo que venga en la
            // petición se ignora, y la columna tampoco es asignable.
            //
            // Las demás fechas llegan del calendario del navegador
            // (aaaa-mm-dd), que deja digitar años de más de 4 dígitos (p. ej.
            // 20226). La regla date los acepta pero MySQL no, y el guardado
            // terminaba en un error SQL: date_format:Y-m-d exige el año de 4
            // dígitos y lo reporta en el campo.
            // Estado secundario se retiró de la vista de Nueva Radicación: lo
            // diligencia otro rol desde el seguimiento del caso.
            'codestsecundario' => ['nullable', 'string', 'max:5'],
            // Fecha Recibido Serv (fecreci) tampoco se pide ni se acepta, por
            // lo mismo que la Entrega al Servicio: la pone sola la radicación
            // cuando su Estado Actual lleva la palabra "Recibido".
            // En Radicado Hospitalario estas dos fechas no se piden.
            'fecAutorizacion' => $esHospitalario
                ? ['nullable', 'date', 'date_format:Y-m-d']
                : ['required', 'date', 'date_format:Y-m-d'],
            'fechavenautorizacion' => $esHospitalario
                ? ['nullable', 'date', 'date_format:Y-m-d']
                : ['required', 'date', 'date_format:Y-m-d'],
            // Subespecialidad y Motivo se excluyeron de la vista: quedan opcionales.
            'codsubesp' => ['nullable', 'string', 'max:10'],
            'estcod' => ['nullable', 'string', 'max:5'],
            // En Radicado Hospitalario OB TFX es opcional.
            'ObservacionTFX' => [$esHospitalario ? 'nullable' : 'required', 'string', 'max:65535'],
            // Observaciones CCX solo se anexa: esta es la primera entrada y se
            // acota al mismo tramo que las siguientes, para que la columna no
            // quede llena desde la radicación y sin espacio para los anexos.
            'ObservacionCCX' => ['required', 'string', 'max:10000'],
            // Debe registrarse al menos un procedimiento (CUPS) con su
            // autorización. En Radicado Hospitalario el bloque es opcional:
            // puede ir vacío o con filas a medio diligenciar.
            'procedimientos' => $esHospitalario ? ['nullable', 'array'] : ['required', 'array', 'min:1'],
            'procedimientos.*.cusv_id' => $esHospitalario
                ? ['nullable', 'integer', 'exists:cups,id']
                : ['required', 'integer', 'exists:cups,id'],
            'procedimientos.*.N_Autorizacion' => $esHospitalario
                ? ['nullable', 'string', 'max:20']
                : ['required', 'string', 'max:20'],
        ], [
            ...$this->mensajesPaquete(),
            'Ndocumento.exists' => 'El paciente no está registrado. Créelo con el botón + antes de radicar.',
            'date_format' => 'La :attribute no es válida: revise el año, debe tener 4 dígitos.',
            'procedimientos.required' => 'Debe agregar al menos un procedimiento (CUPS).',
            'procedimientos.min' => 'Debe agregar al menos un procedimiento (CUPS).',
            'procedimientos.*.cusv_id.required' => 'Seleccione el código CUPS.',
            'procedimientos.*.N_Autorizacion.required' => 'Digite el N° de autorización EPS.',
        ], [
            'codservicio' => 'servicio asignado',
            'Codesp' => 'especialidad',
            'codMed' => 'médico',
            'Ndocumento' => 'identificación',
            'convenio' => 'convenio',
            'valor_copago' => 'valor del copago',
            'estRad' => 'estado actual',
            'codestsecundario' => 'estado QX',
            'fecAutorizacion' => 'fecha autorización',
            'fechavenautorizacion' => 'fecha vencimiento autorización',
            'ObservacionTFX' => 'OB TFX',
            'ObservacionCCX' => 'observación CCX',
        ]);

        // Ámbito según la pestaña desde la que se radica: Radicado
        // Hospitalario → hospitalario; Nueva Radicación → ambulatorio. El
        // middleware ya comprobó que el rol tiene permiso sobre esa pestaña.
        $data['ambito'] = $esHospitalario
            ? RadicarCaso::HOSPITALARIO
            : RadicarCaso::AMBULATORIO;

        // En Radicado Hospitalario el servicio asignado es siempre
        // CONTRATACION: se toma el servicio de ese nombre en la sede activa si
        // existe (nunca de la petición). Si la sede no lo tiene, queda sin
        // servicio, como las radicaciones anteriores al campo.
        if ($esHospitalario) {
            $data['codservicio'] = Serasignado::where('estado', true)
                ->whereRaw('UPPER(nombre) = ?', ['CONTRATACION'])
                ->value('codigo');
        }

        // Sin copago no se guarda ningún valor asociado.
        if (! $request->boolean('copago')) {
            $data['copago'] = false;
            $data['valor_copago'] = null;
        }

        // El PDF se guarda en disco y en la columna queda solo su ruta.
        $data['paquete'] = $this->guardarPaquete($request, null, null, $data['Ndocumento'] ?? null);

        // Observaciones CCX es un campo de solo-anexar en todo el sistema: la
        // primera entrada también se firma, para que el historial tenga un
        // único formato y se sepa quién escribió cada tramo.
        $data['ObservacionCCX'] = $this->entradaObservacionCcx($data['ObservacionCCX'] ?? null, $request) ?? '';
        // OB TFX también es acumulable: su primera entrada se firma igual.
        $data['ObservacionTFX'] = $this->entradaObservacionCcx($data['ObservacionTFX'] ?? null, $request) ?? '';

        // El caso, sus procedimientos y su bitácora se guardan o fallan juntos:
        // una radicación sin su registro de creación quedaría fuera del informe.
        try {
            $caso = DB::transaction(function () use ($data, $request, $esHospitalario) {
                // Consecutivo propio de los hospitalarios (1, 2, 3…), que la
                // vista muestra como «1H». Se calcula dentro de la transacción
                // para no repetir número si entran dos radicaciones a la vez;
                // es global a las dos sedes, independiente del codrad.
                //
                // Cuenta también las desactivadas (withoutGlobalScope('activo')):
                // una radicación dada de baja conserva su consecutivo y puede
                // volver desde "Ver desactivadas", así que si no se contara se
                // reutilizaría su número y al reactivarla habría dos «5H».
                if ($esHospitalario) {
                    $data['consec_hosp'] = (int) RadicarCaso::withoutGlobalScope('sede')
                        ->withoutGlobalScope('activo')
                        ->where('ambito', RadicarCaso::HOSPITALARIO)
                        ->lockForUpdate()
                        ->max('consec_hosp') + 1;
                }

                // La sede no viaja en la petición: el modelo pone la sede
                // activa de la sesión, la de la opción por la que se ingresó.
                $caso = RadicarCaso::create(Arr::except($data, ['procedimientos']));

                foreach ($request->input('procedimientos', []) as $proc) {
                    if (empty($proc['cusv_id'])) {
                        continue;
                    }

                    CupsAnezado::create([
                        'codRadicado' => (string) $caso->codrad,
                        'cusv_id' => (int) $proc['cusv_id'],
                        'N_Autorizacion' => $proc['N_Autorizacion'] ?? '',
                    ]);
                }

                // Trazabilidad: deja el evento de creación para que la radicación
                // aparezca en el informe desde el primer día, con o sin cambios.
                $this->registrarEvento(
                    $caso->codrad,
                    $request,
                    'creacion',
                    'Radicación creada',
                    null,
                    'Estado inicial: '.$this->valorLegible('estRad', $caso->estRad),
                );

                return $caso;
            });
        } catch (\Throwable $e) {
            // Radicación fallida: el PDF subido no debe quedar en el disco.
            $this->limpiarPaquete($data['paquete'], null);

            throw $e;
        }

        // Ya existe el consecutivo: el PDF puede tomar su nombre definitivo.
        $this->completarNombrePaquete($caso);

        // En las hospitalarias el número que ve el usuario es su consecutivo
        // propio con la letra «H» (1H, 2H…); en las ambulatorias, el codrad.
        $numeroCaso = $caso->ambito === RadicarCaso::HOSPITALARIO && $caso->consec_hosp
            ? $caso->consec_hosp.'H'
            : $caso->codrad;

        return to_route('tools.radicar-solicitud')
            ->with('success', 'Caso radicado correctamente en la '.Sede::nombre($caso->sede)
                .', ámbito '.RadicarCaso::AMBITOS[$caso->ambito ?? RadicarCaso::AMBULATORIO]
                .". Caso N° {$numeroCaso}.")
            ->with('casoRadicado', $numeroCaso);
    }

    /**
     * Modificar los datos principales de un radicado (botón Modificar
     * Radicado del Historial). El permiso lo controla el Gestor de Permisos
     * (acción editar de Radicar Solicitud + sub-vista del botón).
     */
    public function actualizarCaso(Request $request, RadicarCaso $caso): JsonResponse
    {
        $this->normalizarCopago($request);

        $paciente = $caso->Ndocumento
            ? User::where('Numero_D', $caso->Ndocumento)->first()
            : null;
        $epsAnterior = $paciente?->Eps;

        // EPS: cuando el paciente se cambió de EPS se corrige desde aquí, y se
        // guarda en el paciente (la radicación no la guarda: la toma de él).
        // Vacía o sin paciente, se conserva la que tenía.
        $request->validate([
            'eps' => ['nullable', 'string', 'max:255', Rule::exists('eps', 'Nombre')],
        ], [], ['eps' => 'EPS']);
        $epsNueva = $paciente && $request->filled('eps') ? (string) $request->input('eps') : $epsAnterior;
        $cambiaEps = $paciente && $epsNueva !== $epsAnterior;

        // Cambiar la EPS es editar la cuenta del paciente: misma restricción
        // del menú de usuario que en Gestión de Usuarios.
        if ($cambiaEps && ! MenuUsuario::permiteSobre($request->user(), $paciente, MenuUsuario::PERFIL)) {
            throw ValidationException::withMessages([
                'eps' => 'Tu rol no tiene permitido cambiar la cuenta de este usuario: solo puedes editar pacientes.',
            ]);
        }

        // Convenio: solo se acepta uno de los que ofrece el modal (los de la
        // EPS escogida o el que ya tenía el caso). Si no hay ninguno
        // disponible no se exige, para no bloquear la edición del resto.
        $conveniosValidos = $this->conveniosParaModificar($caso, $epsNueva)
            ->pluck('nit_Convenio')
            ->all();

        $data = $request->validate([
            // Servicio asignado: obligatorio también al modificar, para que
            // las radicaciones anteriores al campo lo completen. Debe ser de la
            // sede del caso y estar activo; se acepta conservar el que ya tiene
            // aunque lo hayan desactivado después, para no bloquear la edición
            // del resto del radicado.
            'codservicio' => [
                'required',
                'integer',
                Rule::exists('serasignado', 'codigo')
                    ->where('sede', $caso->sede)
                    ->where(fn ($q) => $q->where('estado', true)
                        ->orWhere('codigo', (int) $caso->codservicio)),
            ],
            // Especialidad: obligatoria también al modificar, para que las
            // radicaciones anteriores al campo la completen. Mismas reglas que
            // al radicar (store()).
            'Codesp' => ['required', 'string', 'max:10'],
            // Si no llega, el caso conserva el convenio que tenía. En una
            // radicación hospitalaria es opcional, como al radicarla.
            'convenio' => $conveniosValidos === []
                ? ['sometimes', 'nullable', 'string', 'max:25', Rule::in([$caso->convenio])]
                : [
                    'sometimes',
                    $caso->ambito === RadicarCaso::HOSPITALARIO ? 'nullable' : 'required',
                    'string',
                    'max:25',
                    Rule::in($conveniosValidos),
                ],
            'codMed' => ['required', 'string', 'max:20'],
            'estRad' => ['required', 'string', 'max:5'],
            // Copago: el valor solo se exige (y solo se guarda) si está marcado.
            'copago' => ['boolean'],
            'valor_copago' => [
                'exclude_if:copago,false',
                'required_if:copago,true',
                'numeric',
                'min:0',
                'max:99999999999.99',
            ],
            // Paquete: si no se sube uno nuevo, se conserva el que ya tenía.
            'paquete' => $this->reglasPaquete(),
            // Entrega al Servicio (fentregapro) y Fecha Recibido Serv
            // (fecreci) no se aceptan de la petición —no se validan ni se
            // guardan, así que lo que llegue se ignora—, pero ojo: este
            // endpoint SÍ puede moverlas. Si el Estado Actual cambia a uno que
            // lleve la palabra "Entregado" o la palabra "Recibido", la
            // radicación sella la fecha que corresponda con el día de hoy
            // dentro del update de más abajo (ver RadicarCaso::booted()). No
            // las pone el usuario —no hay forma de escribirles un valor—, las
            // pone el cambio de estado.
            // Año de 4 dígitos, igual que al radicar (ver store()).
            'fecAutorizacion' => ['required', 'date', 'date_format:Y-m-d'],
            'fechavenautorizacion' => ['required', 'date', 'date_format:Y-m-d'],
            // OB TFX es de solo-anexar: llega únicamente el texto nuevo.
            'ObservacionTFX' => ['nullable', 'string', 'max:10000'],
            'procedimientos' => ['required', 'array', 'min:1'],
            'procedimientos.*.cusv_id' => ['required', 'integer', 'exists:cups,id'],
            'procedimientos.*.N_Autorizacion' => ['nullable', 'string', 'max:20'],
        ], [
            'date_format' => 'La :attribute no es válida: revise el año, debe tener 4 dígitos.',
            ...$this->mensajesPaquete(),
            'procedimientos.required' => 'Debe conservar al menos un procedimiento (CUPS).',
            'procedimientos.min' => 'Debe conservar al menos un procedimiento (CUPS).',
            'procedimientos.*.cusv_id.required' => 'Seleccione el código CUPS.',
        ], [
            'codservicio' => 'servicio asignado',
            'Codesp' => 'especialidad',
            'convenio' => 'convenio',
            'codMed' => 'médico',
            'estRad' => 'estado actual',
            'valor_copago' => 'valor del copago',
            'fecAutorizacion' => 'fecha autorización',
            'fechavenautorizacion' => 'fecha vencimiento autorización',
        ]);

        // Un convenio vacío no borra el que ya tenía el caso.
        if (array_key_exists('convenio', $data) && $data['convenio'] === null) {
            unset($data['convenio']);
        }

        // Sin copago no se conserva un valor viejo: quedaría un monto colgado
        // en un caso que dice no tener copago.
        if (! $request->boolean('copago')) {
            $data['copago'] = false;
            $data['valor_copago'] = null;
        }

        // OB TFX: el texto nuevo se firma y se agrega al final de lo que ya
        // tenía el caso; sin texto nuevo, el campo queda como estaba.
        $data['ObservacionTFX'] = $this->acumularObservacion(
            $caso->ObservacionTFX,
            $data['ObservacionTFX'] ?? null,
            $request,
            'ObservacionTFX',
            'Las observaciones OB TFX del caso',
        ) ?? $caso->ObservacionTFX;

        // Sin archivo nuevo se mantiene el que ya estaba.
        $paqueteAnterior = $caso->paquete;
        $data['paquete'] = $this->guardarPaquete($request, $paqueteAnterior, $caso->codrad, $caso->Ndocumento);

        // El cambio y su registro en la bitácora van juntos: si algo falla, no
        // puede quedar un dato modificado sin rastro de quién lo modificó.
        try {
            DB::transaction(function () use ($caso, $data, $request, $paciente, $cambiaEps, $epsAnterior, $epsNueva) {
                // Foto previa para poder registrar qué cambió exactamente.
                $antes = $caso->getRawOriginal();
                $procsAntes = $this->firmaProcedimientos($caso->codrad);

                if ($cambiaEps) {
                    $paciente->update(['Eps' => $epsNueva]);
                    $this->registrarEvento(
                        $caso->codrad,
                        $request,
                        'modificacion',
                        'EPS del paciente',
                        $epsAnterior ?: '—',
                        $epsNueva,
                    );
                }

                $caso->update(Arr::except($data, ['procedimientos']));
                $this->registrarCambios($caso, $antes, $request, 'modificacion');

                // Reemplazar los procedimientos (CUPS) del caso por los enviados.
                CupsAnezado::where('codRadicado', (string) $caso->codrad)->delete();
                foreach ($data['procedimientos'] as $proc) {
                    CupsAnezado::create([
                        'codRadicado' => (string) $caso->codrad,
                        'cusv_id' => (int) $proc['cusv_id'],
                        'N_Autorizacion' => $proc['N_Autorizacion'] ?? '',
                    ]);
                }

                $procsDespues = $this->firmaProcedimientos($caso->codrad);
                if ($procsAntes !== $procsDespues) {
                    $this->registrarEvento(
                        $caso->codrad,
                        $request,
                        'modificacion',
                        'Procedimientos (CUPS)',
                        $procsAntes,
                        $procsDespues,
                    );
                }
            });
        } catch (\Throwable $e) {
            // El guardado falló: se descarta el PDF recién subido para no
            // dejarlo huérfano, y se conserva intacto el anterior.
            $this->limpiarPaquete($data['paquete'], $paqueteAnterior);

            throw $e;
        }

        // Confirmado el guardado, ya se puede borrar el PDF reemplazado.
        $this->limpiarPaquete($paqueteAnterior, $caso->paquete);

        return response()->json([
            'ok' => true,
            'caso' => $this->casoDetalle($caso->fresh()),
        ]);
    }

    /**
     * Consultar un caso por consecutivo (codrad) o por cédula del paciente.
     */
    public function buscarCaso(Request $request): JsonResponse
    {
        $q = trim((string) $request->query('q', ''));

        if ($q === '') {
            return response()->json(['found' => false]);
        }

        $caso = null;
        if (ctype_digit($q)) {
            $caso = RadicarCaso::find((int) $q);
        }
        if (! $caso) {
            $caso = RadicarCaso::where('Ndocumento', $q)
                ->orderByDesc('codrad')->first();
        }

        if (! $caso) {
            // No está activa, pero puede estar desactivada: se dice en vez de
            // responder "no existe", que es lo que confundía a quien busca una
            // radicación que alguien dio de baja.
            return response()->json([
                'found' => false,
                'desactivado' => $this->resumenDesactivado($request, $q),
            ]);
        }

        return response()->json([
            'found' => true,
            'caso' => $this->casoDetalle($caso),
        ]);
    }

    /**
     * ¿Lo que se buscó corresponde a una radicación desactivada? Devuelve su
     * consecutivo, cuándo se desactivó y el motivo, para avisarlo en la
     * búsqueda del Historial. null si no hay ninguna.
     *
     * @return array<string, mixed>|null
     */
    private function resumenDesactivado(Request $request, string $q): ?array
    {
        $query = RadicarCaso::withoutGlobalScope('activo')->whereNotNull('desactivado_en');

        $caso = ctype_digit($q)
            ? (clone $query)->whereKey((int) $q)->first()
            : null;

        $caso ??= $query->where('Ndocumento', $q)->orderByDesc('codrad')->first();

        if (! $caso) {
            return null;
        }

        return [
            'codrad' => $caso->codrad,
            'desactivadoEn' => optional($caso->desactivado_en)->format('Y-m-d H:i'),
            'desactivadoPor' => $this->autorVisible(
                $caso->desactivadoPor,
                $request->user()?->isSuperAdmin() ?? false,
            ),
            'motivo' => trim((string) $caso->desactivado_motivo) ?: '—',
        ];
    }

    /**
     * Registrar una modificación (segmento 5) y dejar la trazabilidad.
     */
    public function aplicarModificacion(Request $request, RadicarCaso $caso): JsonResponse
    {
        // El estado solo puede cambiarse a uno de los asignados al rol: la
        // vista ya los limita, pero la petición podría traer cualquier otro.
        [$estadosPermitidos] = $this->estadosParaUsuario($request);

        $data = $request->validate([
            'estRad' => [
                'nullable',
                'string',
                'max:5',
                Rule::in($estadosPermitidos->pluck('id')->map(fn ($id) => (string) $id)->all()),
            ],
            'codsubesp' => ['nullable', 'string', 'max:10'],
            // Fecha Recibido Serv (fecreci) no se pide ni se acepta: la sella
            // sola la radicación cuando el Estado Actual que se escoge aquí
            // lleva la palabra "Recibido" (ver RadicarCaso::booted()). Lo que
            // venga en la petición se ignora, y la columna tampoco es
            // asignable. No es la fecha de radicación (created_at), que la
            // pestaña Nueva Radicación auto diligencia.
            // Motivo se retiró del formulario: ya no se diligencia aquí.
            'maos' => ['boolean'],
            'venc_anestesia' => ['nullable', 'date'],
            // Estado QX: se escoge del catálogo (tabla EstRadisecundario).
            'codestsecundario' => ['nullable', 'string', 'max:5'],
            // Programación de cirugía: solo aplica cuando el Estado QX es
            // "Programados". Los tres campos son opcionales y no viven en el
            // caso ni en el seguimiento, sino en su propia tabla.
            'fecha_programacion' => ['nullable', 'date'],
            // El especialista se escoge del banco de médicos (users con rol
            // Medico); el modal de crear médico lo alimenta.
            'especialista_medico_id' => ['nullable', 'integer', Rule::exists('users', 'id')->where('rol', 'Medico')],
            // Quirófano: del catálogo quirofanoQx (Gestión Quirófanos QX).
            'quirofano_id' => ['nullable', 'integer', Rule::exists('quirofanoQx', 'id')],
            'observaciones_prg' => ['nullable', 'string', 'max:10000'],
            // Observaciones CCX es de solo-anexar: aquí llega únicamente el
            // texto nuevo, nunca el contenido completo del campo. Se limita a
            // un tramo razonable para que el acumulado no reviente la columna.
            'ObservacionCCX' => ['nullable', 'string', 'max:10000'],
            // Observaciones de la Revisión Clínica Hemodinamia (formulario
            // Hemo): también de solo-anexar, llega solo el texto nuevo.
            'obs_revision_hemo' => ['nullable', 'string', 'max:10000'],
        ], [
            'estRad.in' => 'El estado seleccionado no está asignado a tu rol.',
        ], [
            'obs_revision_hemo' => 'observaciones de revisión clínica hemodinamia',
            'estRad' => 'estado actual',
            'fecha_programacion' => 'fecha de programación',
            'especialista_medico_id' => 'especialista médico',
            'quirofano_id' => 'quirófano',
            'observaciones_prg' => 'observaciones de programación',
            'ObservacionCCX' => 'observaciones CCX',
        ]);

        // Rol que solo tiene el formulario Espe_Programa: únicamente puede
        // anexar Observaciones CCX. Cualquier otro campo que traiga la
        // petición se descarta, aunque la vista no lo ofrezca.
        if ($this->soloObservacionesCcx($request)) {
            $data = Arr::only($data, ['ObservacionCCX']);

            if (trim((string) ($data['ObservacionCCX'] ?? '')) === '') {
                throw ValidationException::withMessages([
                    'ObservacionCCX' => 'Escribe la observación CCX que deseas anexar.',
                ]);
            }
        }

        // Los campos de programación viajan aparte: no son columnas del caso ni
        // del seguimiento, así que se sacan de $data antes de esas escrituras y
        // se guardan en programacion_caso solo si el Estado QX es "Programados".
        $camposProgramacion = ['fecha_programacion', 'especialista_medico_id', 'quirofano_id', 'observaciones_prg'];
        $datosProgramacion = Arr::only($data, $camposProgramacion);
        $data = Arr::except($data, $camposProgramacion);

        // Observaciones de la Revisión Clínica Hemodinamia: tampoco es columna
        // del seguimiento. Solo se anexa cuando el Estado QX escogido es esa
        // revisión; con cualquier otro estado el texto se descarta.
        $textoRevisionHemo = $data['obs_revision_hemo'] ?? null;
        unset($data['obs_revision_hemo']);
        $estadoQxNombre = ! empty($data['codestsecundario'])
            ? EstRadisecundario::find($data['codestsecundario'])?->Nombre
            : null;
        $acumuladoRevisionHemo = null;
        if ($this->esEstadoRevisionHemo($estadoQxNombre)) {
            $entradaRevision = $this->entradaObservacionCcx($textoRevisionHemo, $request);
            if ($entradaRevision !== null) {
                $acumuladoRevisionHemo = $this->anexarObservacionCcx($caso->obs_revision_hemo, $entradaRevision);

                if (strlen($acumuladoRevisionHemo) > 64000) {
                    throw ValidationException::withMessages([
                        'obs_revision_hemo' => 'Las observaciones de revisión clínica hemodinamia del caso llegaron a su tope de capacidad y no admiten más texto.',
                    ]);
                }
            }
        }

        // El texto nuevo se firma con quien lo anexa y se agrega al final de
        // lo que ya tenía el caso. Nadie puede borrar ni reescribir lo que
        // registró otro: el contenido anterior no viaja en la petición.
        $entradaCcx = $this->entradaObservacionCcx($data['ObservacionCCX'] ?? null, $request);
        $acumuladoCcx = $entradaCcx !== null
            ? $this->anexarObservacionCcx($caso->ObservacionCCX, $entradaCcx)
            : null;

        // El tope se mide en bytes y no en caracteres: la columna es TEXT
        // (65.535 bytes) y el español acentuado gasta más de uno por letra.
        if ($acumuladoCcx !== null && strlen($acumuladoCcx) > 64000) {
            throw ValidationException::withMessages([
                'ObservacionCCX' => 'Las observaciones CCX del caso llegaron a su tope de capacidad y no admiten más texto.',
            ]);
        }

        // ¿El Estado QX escogido es "Programados"? Se resuelve por el nombre del
        // catálogo (no por un id fijo, que cambia entre bases) y solo entonces
        // se registra la programación de cirugía.
        $esProgramado = false;
        if (! empty($data['codestsecundario'])) {
            $estadoQx = EstRadisecundario::find($data['codestsecundario']);
            $esProgramado = $estadoQx !== null && $this->esEstadoProgramado($estadoQx->Nombre);
        }

        // Lo escrito ahora, sin lo acumulado: es lo que dice si la programación
        // trae algo distinto de la que ya existe.
        $tramosNuevosPrg = $this->tramosObservacion($datosProgramacion['observaciones_prg'] ?? null);

        // Observaciones de la programación: acumulables. La nueva programación
        // arranca con lo ya registrado en el caso para su misma grilla y le
        // anexa, firmado, el texto nuevo.
        if ($esProgramado) {
            $previas = $this->observacionesPrgDelCaso(
                $caso->codrad,
                ProgramacionCaso::tipoDeEstadoQx($data['codestsecundario']),
            );
            $datosProgramacion['observaciones_prg'] = $this->acumularObservacion(
                $previas,
                $datosProgramacion['observaciones_prg'] ?? null,
                $request,
                'observaciones_prg',
                'Las observaciones de programación del caso',
            ) ?? $previas;
        }

        // Fecha Recibido Serv: la sella el cambio de estado, no el usuario. Al
        // caso se la pone el modelo (RadicarCaso::booted()), pero la foto del
        // seguimiento guarda su propia copia y seguimiento_caso no pasa por
        // ese hook: de ahí que se resuelva también aquí.
        //
        // La condición repite el isDirty del modelo —solo sella si el estado
        // de verdad cambia— para que la foto no se quede con una fecha que el
        // caso no tiene: volver a aplicar el mismo estado no es una recepción
        // nueva. El patrón del nombre no se repite: lo resuelve el modelo.
        $estadoCambia = ! empty($data['estRad'])
            && (string) $caso->estRad !== (string) $data['estRad'];

        $fechaRecibidoServ = $estadoCambia
            && RadicarCaso::esEstadoRecibido(EstRadicado::find($data['estRad'])?->Nombre)
                ? now()->toDateString()
                : null;

        DB::transaction(function () use ($caso, $data, $request, $entradaCcx, $acumuladoCcx, $acumuladoRevisionHemo, $esProgramado, $datosProgramacion, $tramosNuevosPrg, $fechaRecibidoServ) {
            // Antes de escribir nada: si la programación ya existe, se rechaza
            // todo el movimiento y el usuario conserva lo que diligenció.
            if ($esProgramado) {
                $this->rechazarProgramacionExistente(
                    $caso->codrad,
                    ProgramacionCaso::tipoDeEstadoQx($data['codestsecundario']),
                    $datosProgramacion,
                    $tramosNuevosPrg,
                );
            }

            // Foto del seguimiento. Estado y MAOS no se guardan aquí porque
            // seguimiento_caso no tiene esas columnas: sus cambios quedan en
            // la bitácora, que además registra el valor anterior y el nuevo.
            // En Observaciones CCX queda solo lo que se anexó en este
            // movimiento; el acumulado vive en el caso.
            $data['ObservacionCCX'] = $entradaCcx;
            SeguimientoCaso::create(array_merge(Arr::except($data, ['estRad', 'maos']), [
                'codrad' => $caso->codrad,
                'user_id' => $request->user()?->id,
                // Ya no llega del formulario: va la que sella este movimiento,
                // o null si el estado escogido no dice "Recibido" (es lo que
                // pasaba antes cuando el usuario dejaba el campo en blanco).
                'fecreci' => $fechaRecibidoServ,
            ]));

            // Aplicar al caso solo los campos diligenciados (no vaciar con blancos).
            $aplicar = array_filter($data, fn ($v) => $v !== null && $v !== '');
            // Observaciones CCX se aplica ya acumulado, no como el tramo suelto.
            if ($acumuladoCcx !== null) {
                $aplicar['ObservacionCCX'] = $acumuladoCcx;
            }
            if ($acumuladoRevisionHemo !== null) {
                $aplicar['obs_revision_hemo'] = $acumuladoRevisionHemo;
            }
            if (! empty($aplicar)) {
                $antes = $caso->getRawOriginal();
                $caso->update($aplicar);
                // Además de la foto en seguimiento_caso, queda el detalle campo
                // a campo con el valor anterior y el nuevo.
                $this->registrarCambios($caso, $antes, $request, 'seguimiento');
            }

            // Cada vez que el caso pasa a "Programados" queda una fila en la
            // tabla de programaciones con lo diligenciado (los tres campos son
            // opcionales) más quién y cuándo. Es una bitácora de la cirugía
            // programada, independiente del caso.
            if ($esProgramado) {
                ProgramacionCaso::create(array_merge($datosProgramacion, [
                    'codrad' => $caso->codrad,
                    'codestsecundario' => $data['codestsecundario'],
                    'user_id' => $request->user()?->id,
                ]));
            }
        });

        return response()->json([
            'ok' => true,
            'caso' => $this->casoDetalle($caso->fresh()),
        ]);
    }

    /**
     * ¿El rol del usuario solo tiene el formulario Espe_Programa? Es así
     * cuando lo tiene asignado y ninguno de los otros formularios del
     * seguimiento lo autoriza (el completo cuenta como permitido mientras no
     * se apague, igual que en el middleware).
     */
    private function soloObservacionesCcx(Request $request): bool
    {
        $user = $request->user();

        if (! $user || $user->rol === User::SUPER_ADMIN) {
            return false;
        }

        $role = Role::where('Nombre', $user->rol)->first();
        if (! $role) {
            return false;
        }

        $permisos = Permiso::where('role_id', $role->id)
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

        $espePrograma = $permisos->get('radicar-solicitud-seguimiento-espe-programa');
        if (! $espePrograma || ! $espePrograma->ver) {
            return false;
        }

        $completo = $permisos->get('radicar-solicitud-seguimiento');
        $otro = (! $completo || $completo->ver)
            || (bool) $permisos->get('radicar-solicitud-seguimiento-basico')?->ver
            || (bool) $permisos->get('radicar-solicitud-seguimiento-hemo')?->ver
            || (bool) $permisos->get('radicar-solicitud-seguimiento-cvascular')?->ver
            || (bool) $permisos->get('radicar-solicitud-seguimiento-endo')?->ver;

        return ! $otro;
    }

    /**
     * ¿El nombre de un Estado QX corresponde a "Programados"? Se compara sin
     * tildes, sin mayúsculas y por prefijo para que valga tanto "Programado"
     * como "Programados" o "PROGRAMADA", sin depender de un id fijo del
     * catálogo (que cambia entre la base local y la del servidor).
     */
    private function esEstadoProgramado(?string $nombre): bool
    {
        $normalizado = strtolower(trim(\Illuminate\Support\Str::ascii((string) $nombre)));

        return str_starts_with($normalizado, 'programad');
    }

    /**
     * ¿El nombre de un Estado QX es "Revisión Clínica Hemodinamia"? Sin
     * tildes, mayúsculas ni espacios, para no depender de cómo se escribió en
     * el catálogo.
     */
    private function esEstadoRevisionHemo(?string $nombre): bool
    {
        $normalizado = str_replace(' ', '', strtolower(\Illuminate\Support\Str::ascii((string) $nombre)));

        return str_contains($normalizado, 'revision') && str_contains($normalizado, 'hemodinamia');
    }

    /**
     * Ids de los Estados QX de Hemodinamia ("Programado x Hemodinamia"). Se
     * buscan por nombre, como "Programados", porque el id cambia entre bases.
     *
     * @return list<string>
     */
    private function estadosQxHemodinamia(): array
    {
        return $this->estadosQxQueContienen('hemodinamia');
    }

    /**
     * Ids de los Estados QX de Cirugía Cardio Vascular ("Programado Cirugia
     * Cardio Vascular"). Se buscan por nombre, sin espacios, para que valga
     * "Cardio Vascular" o "Cardiovascular".
     *
     * @return list<string>
     */
    private function estadosQxCardiovascular(): array
    {
        return $this->estadosQxQueContienen('cardiovascular');
    }

    /**
     * Ids de los Estados QX de Endoscopia ("Programado x Endoscopia").
     *
     * @return list<string>
     */
    private function estadosQxEndoscopia(): array
    {
        return $this->estadosQxQueContienen('endoscopia');
    }

    /**
     * Ids de los Estados QX cuyo nombre —sin tildes, mayúsculas ni espacios—
     * contiene el texto dado.
     *
     * @return list<string>
     */
    private function estadosQxQueContienen(string $texto): array
    {
        return EstRadisecundario::all(['id', 'Nombre'])
            ->filter(fn (EstRadisecundario $e) => str_contains(
                str_replace(' ', '', strtolower(\Illuminate\Support\Str::ascii((string) $e->Nombre))),
                $texto,
            ))
            ->map(fn (EstRadisecundario $e) => (string) $e->id)
            ->values()
            ->all();
    }

    /**
     * Limita una consulta de ProgramacionCaso a las de una grilla: 'hemo',
     * 'cvascular', 'endo' (por su Estado QX) o 'cirugia' (el resto, incluidas
     * las anteriores a que se guardara el Estado QX). Un tipo desconocido no
     * trae nada. Lo comparten la grilla "Ver programados" y CONSULTA GENERAL,
     * para que un caso cuente como del mismo tipo en las dos.
     */
    private function filtrarTipoProgramacion($query, string $tipo)
    {
        $porTipo = [
            'hemo' => $this->estadosQxHemodinamia(),
            'cvascular' => $this->estadosQxCardiovascular(),
            'endo' => $this->estadosQxEndoscopia(),
        ];

        if ($tipo === 'cirugia') {
            $propias = array_values(array_unique(array_merge(...array_values($porTipo))));

            return $query->where(fn ($q) => $q
                ->whereNull('codestsecundario')
                ->orWhereNotIn('codestsecundario', $propias));
        }

        return $query->whereIn('codestsecundario', $porTipo[$tipo] ?? []);
    }

    /**
     * Grilla de radicaciones programadas para cirugía. Alimenta el modal
     * "Ver Programados": cada fila cruza una programación con su radicación,
     * el paciente, la especialidad, el especialista y los PDFs (paquete y
     * cotizaciones). Las consultas se hacen por lote —una por relación, no una
     * por fila— para no multiplicar el acceso a la base.
     *
     * Con ?tipo=hemo trae solo las programaciones hechas con Estado QX
     * "Programado x Hemodinamia" (formulario Hemo); con ?tipo=cvascular, las
     * de "Programado Cirugia Cardio Vascular" (formulario Cvascular); con
     * ?tipo=endo, las de "Programado x Endoscopia" (formulario Endo); sin él,
     * las demás (cirugía), incluidas las anteriores a que se guardara el
     * Estado QX.
     */
    public function programados(Request $request): JsonResponse
    {
        $exportar = $this->prepararExportacion($request);
        $tipo = $request->query('tipo');

        $programaciones = ProgramacionCaso::query()
            ->tap(fn ($q) => $this->filtrarTipoProgramacion(
                $q,
                $tipo === null || $tipo === '' ? 'cirugia' : (is_string($tipo) ? $tipo : '?'),
            ))
            ->orderByDesc('fecha_programacion')
            ->orderByDesc('id')
            // Exportar a Excel trae todas; la grilla, hasta el tope.
            ->when(! $exportar, fn ($q) => $q->limit(self::TOPE_FILAS_INFORME))
            ->get();
        $truncado = ! $exportar && $programaciones->count() >= self::TOPE_FILAS_INFORME;

        $codrads = $programaciones->pluck('codrad')->filter()->unique();

        $casos = RadicarCaso::whereIn('codrad', $codrads)
            // OB TFX y Observaciones CCX se traen para el Excel de la grilla.
            ->get(['codrad', 'Ndocumento', 'Codesp', 'codMed', 'paquete', 'ambito', 'ObservacionTFX', 'ObservacionCCX'])
            ->keyBy('codrad');

        $pacientes = User::whereIn('Numero_D', $casos->pluck('Ndocumento')->filter()->unique())
            ->get(['Numero_D', 'name', 'Apellido1', 'apellido2', 'Telefono1', 'telefono2'])
            ->keyBy('Numero_D');

        // Médico tratante de la radicación (codMed) y especialista de la
        // cirugía (especialista_medico_id) se resuelven juntos, en una sola
        // consulta a users.
        $medicosIds = $casos->pluck('codMed')
            ->merge($programaciones->pluck('especialista_medico_id'))
            ->filter()
            ->unique();
        $medicos = User::whereIn('id', $medicosIds)
            ->get(['id', 'name', 'Apellido1', 'apellido2'])
            ->keyBy('id');
        $especialistas = $medicos;

        $especialidades = Especialidad::pluck('Nombre', 'espcodser');

        $quirofanos = QuirofanoQx::whereIn('id', $programaciones->pluck('quirofano_id')->filter()->unique())
            ->pluck('nombre', 'id');

        $adjuntosCotizacion = CotizacionCaso::whereIn('codrad', $codrads)
            ->whereNotNull('adjunto')
            ->orderBy('id')
            ->get(['id', 'codrad', 'tercero'])
            ->groupBy('codrad');

        // Estado de las columnas Firma Anestesia y Firma Prof. Va por codrad y
        // no por programación porque lo que se firma es el consentimiento del
        // paquete, que es de la radicación: si un caso aparece en dos grillas,
        // en las dos sale firmado.
        $firmas = $this->firmasDeConsentimiento($codrads);

        $rows = $programaciones->map(function (ProgramacionCaso $prog) use ($casos, $pacientes, $especialistas, $medicos, $especialidades, $quirofanos, $adjuntosCotizacion, $firmas) {
            $caso = $casos->get($prog->codrad);
            $pac = $caso && $caso->Ndocumento ? $pacientes->get($caso->Ndocumento) : null;
            $esp = $prog->especialista_medico_id ? $especialistas->get($prog->especialista_medico_id) : null;
            $med = $caso && $caso->codMed ? $medicos->get($caso->codMed) : null;

            return [
                'id' => $prog->id,
                'codrad' => $prog->codrad,
                'ambito' => $caso?->ambito ?? RadicarCaso::AMBULATORIO,
                'paciente' => $this->nombreUsuario($pac) ?? '—',
                'documento' => $caso?->Ndocumento ?? '—',
                // Teléfonos del paciente, para contactarlo por la cirugía.
                'telefonos' => $pac
                    ? (trim(implode(' / ', array_filter([$pac->Telefono1, $pac->telefono2]))) ?: '—')
                    : '—',
                'especialidad' => $caso ? ($especialidades[$caso->Codesp] ?? '—') : '—',
                'medico' => $this->nombreUsuario($med) ?? '—',
                'especialista' => $this->nombreUsuario($esp) ?? '—',
                'fechaProgramacion' => optional($prog->fecha_programacion)->format('Y-m-d H:i'),
                // Valores crudos para el formulario de edición de la fila: el
                // input datetime-local y el selector de especialista no
                // trabajan con el texto que se muestra en la grilla.
                'fechaProgramacionInput' => optional($prog->fecha_programacion)->format('Y-m-d\TH:i'),
                'especialistaId' => $prog->especialista_medico_id,
                'quirofano' => $prog->quirofano_id ? ($quirofanos[$prog->quirofano_id] ?? '—') : '—',
                'quirofanoId' => $prog->quirofano_id,
                'paqueteUrl' => $caso ? self::urlPaquete($caso->paquete, $caso->codrad) : null,
                'cotizaciones' => ($adjuntosCotizacion->get($prog->codrad) ?? collect())
                    ->map(fn (CotizacionCaso $c) => [
                        'id' => $c->id,
                        'tercero' => $c->tercero,
                        'url' => route('tools.radicar-solicitud.cotizacion-adjunto', $c->id),
                    ])->values()->all(),
                'firmas' => $firmas[$prog->codrad] ?? $this->firmasVacias(),
                'observaciones' => $prog->observaciones_prg ?? '',
                // Observaciones de la RADICACIÓN, no las de la programación
                // ('observaciones'): van solo al Excel de la grilla, que es
                // donde se auditan junto a la cirugía programada.
                'observacionTfx' => $caso?->ObservacionTFX,
                'observacionCcxCaso' => $caso?->ObservacionCCX,
            ];
        })->values()->all();

        return response()->json(['rows' => $rows, 'truncado' => $truncado]);
    }

    /**
     * Firmas del consentimiento informado de cada radicación, para las
     * columnas Firma Anestesia y Firma Prof de "Ver programados".
     *
     * De cada tipo vale la última: la firmada si la hay y, si no, el turno
     * pendiente que todavía no ha vencido. Las reemplazadas no se muestran.
     *
     * @param  \Illuminate\Support\Collection<int, int>  $codrads
     * @return array<int, array<string, array<string, mixed>>>
     */
    private function firmasDeConsentimiento($codrads): array
    {
        if ($codrads->isEmpty()) {
            return [];
        }

        $filas = FirmaConsentimiento::whereIn('codrad', $codrads)
            ->vigentes()
            ->orderBy('id')
            ->get(['id', 'codrad', 'tipo', 'estado', 'nombre', 'documento', 'firmado_at', 'estampada_at', 'expira_at']);

        $porCaso = [];

        foreach ($filas as $fila) {
            $actual = $porCaso[$fila->codrad][$fila->tipo] ?? null;

            // La firmada manda sobre la pendiente, y entre iguales la última.
            if ($actual !== null
                && $actual['estado'] === FirmaConsentimiento::FIRMADA
                && $fila->estado !== FirmaConsentimiento::FIRMADA) {
                continue;
            }

            if ($fila->estado === FirmaConsentimiento::PENDIENTE && $fila->expirada()) {
                continue;
            }

            $porCaso[$fila->codrad][$fila->tipo] = [
                'estado' => $fila->estado,
                'nombre' => $fila->nombre,
                'documento' => $fila->documento,
                'firmadoAt' => optional($fila->firmado_at)->format('d/m/Y H:i'),
                // Firmada pero todavía fuera del PDF: la firma se escribe en el
                // documento desde el navegador, y puede haber quedado a medias
                // si cerraron la pantalla antes de que terminara.
                'estampada' => $fila->estampada_at !== null,
            ];
        }

        // Cada caso lleva siempre todos los tipos, aunque no tenga firmas:
        // la grilla no debe preguntarse si la clave existe.
        return array_map(
            fn (array $delCaso) => [...$this->firmasVacias(), ...$delCaso],
            $porCaso,
        );
    }

    /**
     * Las columnas de firma sin nada todavía, una por tipo.
     *
     * @return array<string, array<string, mixed>>
     */
    private function firmasVacias(): array
    {
        $vacia = [
            'estado' => null,
            'nombre' => null,
            'documento' => null,
            'firmadoAt' => null,
            'estampada' => false,
        ];

        return array_fill_keys(array_keys(FirmaConsentimiento::TIPOS), $vacia);
    }

    /**
     * Editar una programación desde la grilla "Ver programados". Solo toca los
     * tres campos de la cirugía programada —fecha, especialista y
     * observaciones—: la radicación en sí no se modifica desde aquí.
     *
     * Quién puede hacerlo lo decide la sub-vista "Grilla ver programados" del
     * Gestor de Permisos (acción editar), que valida el middleware.
     */
    public function actualizarProgramacion(Request $request, ProgramacionCaso $programacion): JsonResponse
    {
        $data = $request->validate([
            'fecha_programacion' => ['nullable', 'date'],
            'especialista_medico_id' => ['nullable', 'integer', Rule::exists('users', 'id')->where('rol', 'Medico')],
            'quirofano_id' => ['nullable', 'integer', Rule::exists('quirofanoQx', 'id')],
            'observaciones_prg' => ['nullable', 'string', 'max:10000'],
        ], [], [
            'fecha_programacion' => 'fecha de programación',
            'especialista_medico_id' => 'especialista médico',
            'quirofano_id' => 'quirófano',
            'observaciones_prg' => 'observaciones de programación',
        ]);

        $etiquetas = [
            'fecha_programacion' => 'Fecha y Hora de Programación',
            'especialista_medico_id' => 'Especialista Médico',
            'quirofano_id' => 'Quirófano',
            'observaciones_prg' => 'Observaciones Prg',
        ];

        // El antes se congela en texto legible antes de escribir: después del
        // update ya no hay forma de reconstruirlo.
        $antes = [];
        foreach ($etiquetas as $campo => $etiqueta) {
            $antes[$campo] = $this->valorProgramacion($campo, $programacion->$campo);
        }

        // Corregir una fila tampoco puede dejarla igual a otra de su grilla.
        DB::transaction(function () use ($programacion, $data, $request) {
            $this->rechazarProgramacionExistente(
                $programacion->codrad,
                $programacion->tipoGrilla(),
                $data,
                [
                    ...$this->tramosObservacion($programacion->observaciones_prg),
                    ...$this->tramosObservacion($data['observaciones_prg'] ?? null),
                ],
                $programacion->id,
            );

            // Fecha, especialista y quirófano se corrigen: un campo que el usuario
            // dejó vacío se guarda vacío. Las observaciones, en cambio, son
            // acumulables: el texto nuevo se firma y se anexa a lo registrado.
            $programacion->update([
                'fecha_programacion' => ($data['fecha_programacion'] ?? '') !== '' ? $data['fecha_programacion'] : null,
                'especialista_medico_id' => ($data['especialista_medico_id'] ?? '') !== '' ? $data['especialista_medico_id'] : null,
                'quirofano_id' => ($data['quirofano_id'] ?? '') !== '' ? $data['quirofano_id'] : null,
                'observaciones_prg' => $this->acumularObservacion(
                    $programacion->observaciones_prg,
                    $data['observaciones_prg'] ?? null,
                    $request,
                    'observaciones_prg',
                    'Las observaciones de programación',
                ) ?? $programacion->observaciones_prg,
            ]);
        });

        // La corrección queda en la bitácora del caso, igual que los cambios
        // del formulario de seguimiento: una programación reescrita sin rastro
        // dejaría el historial contando algo distinto de lo que ve la grilla.
        foreach ($etiquetas as $campo => $etiqueta) {
            $despues = $this->valorProgramacion($campo, $programacion->$campo);

            if ($antes[$campo] === $despues) {
                continue;
            }

            $this->registrarEvento(
                $programacion->codrad,
                $request,
                'programacion',
                $etiqueta,
                $antes[$campo],
                $despues,
            );
        }

        return response()->json(['ok' => true]);
    }

    /**
     * Borrar una programación desde la grilla "Ver programados". Se elimina la
     * fila de la bitácora de programaciones; el caso y su Estado QX quedan
     * como están, porque lo que se corrige es el registro de la cirugía
     * programada y no el estado de la radicación.
     */
    public function destroyProgramacion(Request $request, ProgramacionCaso $programacion): JsonResponse
    {
        // Lo borrado queda descrito en la bitácora: sin la fila, el caso no
        // conservaría ninguna huella de que estuvo programado.
        $resumen = sprintf(
            'Fecha: %s — Especialista: %s',
            $this->valorProgramacion('fecha_programacion', $programacion->fecha_programacion),
            $this->valorProgramacion('especialista_medico_id', $programacion->especialista_medico_id),
        );

        $codrad = $programacion->codrad;
        $programacion->delete();

        $this->registrarEvento(
            $codrad,
            $request,
            'programacion',
            'Programación de cirugía eliminada',
            $resumen,
            null,
        );

        return response()->json(['ok' => true]);
    }

    /**
     * Rechaza una programación con los mismos datos de otra ya registrada en
     * su grilla: mismo paciente, especialidad y médico tratante, mismo día
     * (la hora no cuenta), especialista y quirófano, y sin observaciones que
     * la otra no tenga. Se compara por los datos del caso y no por su número
     * para alcanzar también al paciente radicado dos veces. Bloquea esas
     * radicaciones hasta el final de la transacción, para que dos programadores
     * a la vez no pasen ambos la revisión.
     *
     * @param  array<string, mixed>  $datos
     * @param  list<string>  $tramos  Observaciones que aporta, de tramosObservacion().
     */
    private function rechazarProgramacionExistente(int $codrad, string $tipo, array $datos, array $tramos, ?int $exceptoId = null): void
    {
        $caso = RadicarCaso::find($codrad);

        $codrads = $caso && $caso->Ndocumento
            ? RadicarCaso::where('Ndocumento', $caso->Ndocumento)
                ->where('Codesp', $caso->Codesp)
                ->where('codMed', $caso->codMed)
                ->lockForUpdate()
                ->pluck('codrad')
            : collect([$codrad]);

        $fecha = $datos['fecha_programacion'] ?? null;

        $existente = ProgramacionCaso::query()
            ->tap(fn ($q) => $this->filtrarTipoProgramacion($q, $tipo))
            ->whereIn('codrad', $codrads)
            ->when($exceptoId, fn ($q) => $q->whereKeyNot($exceptoId))
            ->when(
                $fecha,
                fn ($q) => $q->whereDate('fecha_programacion', \Illuminate\Support\Carbon::parse($fecha)->toDateString()),
                fn ($q) => $q->whereNull('fecha_programacion'),
            )
            ->where('especialista_medico_id', ($datos['especialista_medico_id'] ?? null) ?: null)
            ->where('quirofano_id', ($datos['quirofano_id'] ?? null) ?: null)
            ->orderByDesc('id')
            ->get()
            ->first(fn (ProgramacionCaso $p) => array_diff($tramos, $this->tramosObservacion($p->observaciones_prg)) === []);

        if ($existente) {
            throw ValidationException::withMessages([
                'programacion_existente' => sprintf(
                    'Radicación existente o programada: el caso #%d ya está programado para el %s con los mismos datos. Revísalo en la grilla de programados antes de registrar otra.',
                    $existente->codrad,
                    $this->valorProgramacion('fecha_programacion', $existente->fecha_programacion),
                ),
            ]);
        }
    }

    /**
     * Tramos de unas observaciones acumuladas, sin la firma que entradaObservacionCcx
     * les agrega, para comparar lo que se escribió y no quién ni cuándo lo firmó.
     * Las mayúsculas y las diferencias de espacios tampoco cuentan.
     *
     * @return list<string>
     */
    private function tramosObservacion(?string $observaciones): array
    {
        $tramos = preg_split('/\n— [^\n]* · \d{4}-\d{2}-\d{2} \d{2}:\d{2}(?:\n+|$)/u', (string) $observaciones) ?: [];

        return array_values(array_filter(array_map(
            fn (string $tramo) => mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $tramo))),
            $tramos,
        ), fn (string $tramo) => $tramo !== ''));
    }

    /**
     * Texto legible de un campo de la programación para la bitácora: el nombre
     * del especialista en lugar de su id, la fecha con hora y un guion cuando
     * el campo quedó vacío.
     */
    private function valorProgramacion(string $campo, mixed $valor): string
    {
        if ($valor === null || $valor === '') {
            return '—';
        }

        return match ($campo) {
            'fecha_programacion' => $valor instanceof \DateTimeInterface
                ? $valor->format('Y-m-d H:i')
                : (string) $valor,
            'especialista_medico_id' => $this->nombreUsuario(User::find($valor)) ?? (string) $valor,
            'quirofano_id' => QuirofanoQx::find($valor)?->nombre ?? (string) $valor,
            default => (string) $valor,
        };
    }

    /**
     * Eliminar un caso (solo Super Admin). Borra también sus procedimientos
     * y su trazabilidad.
     */
    public function destroyCaso(Request $request, RadicarCaso $caso): JsonResponse
    {
        abort_unless($this->botonAsignado($request, 'radicar-solicitud-borrar-caso'), 403);

        // El tope son los 500 caracteres que caben en la bitácora (columnas
        // anterior/nuevo de trazabilidad_caso): al reactivar se limpia
        // desactivado_motivo y el único rastro que queda es el de la bitácora,
        // así que un motivo más largo perdería la cola para siempre.
        $data = $request->validate(
            ['motivo' => ['required', 'string', 'min:5', 'max:'.self::MOTIVO_MAX]],
            [
                'motivo.required' => 'Escribe el motivo por el cual se desactiva la radicación.',
                'motivo.min' => 'El motivo es muy corto: explica en pocas palabras por qué se desactiva.',
                'motivo.max' => 'El motivo no puede pasar de '.self::MOTIVO_MAX.' caracteres.',
            ],
        );

        $caso->desactivar($data['motivo'], $request->user()?->id);

        // Queda en la bitácora del caso como un evento más, con el motivo: el
        // informe de trazabilidad ya no la alcanza (el alcance 'activo' la
        // excluye), pero la fila está ahí si la radicación se reactiva y la
        // auditoría la sigue viendo.
        $this->registrarEvento(
            $caso->codrad,
            $request,
            'desactivacion',
            'Radicación desactivada',
            null,
            $data['motivo'],
        );

        return response()->json([
            'ok' => true,
            'desactivado' => [
                'codrad' => $caso->codrad,
                'desactivadoEn' => optional($caso->desactivado_en)->format('Y-m-d H:i'),
                'desactivadoPor' => $this->nombreUsuario($request->user()) ?? '—',
                'motivo' => $caso->desactivado_motivo,
            ],
        ]);
    }

    /**
     * Modal "Radicaciones desactivadas" del Historial: las radicaciones que se
     * desactivaron con el botón "Borrar caso", de la más reciente a la más
     * antigua, con la fecha y hora de la desactivación, quién la hizo y el
     * motivo que escribió.
     *
     * Es la única consulta que quita el alcance global 'activo'. El de sede se
     * conserva: cada sede ve las suyas, igual que el resto del Historial.
     *
     * Va completa, sin tope de filas: son las bajas, no el día a día, y la
     * grilla se filtra y se exporta desde el navegador.
     */
    public function desactivadas(Request $request): JsonResponse
    {
        abort_unless($this->botonAsignado($request, 'radicar-solicitud-desactivadas'), 403);
        $this->ampliarLimites();

        $casos = RadicarCaso::withoutGlobalScope('activo')
            ->whereNotNull('desactivado_en')
            ->orderByDesc('desactivado_en')
            ->orderByDesc('codrad')
            ->get([
                'codrad', 'ambito', 'consec_hosp', 'Ndocumento', 'Codesp',
                'codservicio', 'estRad', 'created_at',
                'desactivado_en', 'desactivado_por', 'desactivado_motivo',
            ]);

        if ($casos->isEmpty()) {
            return response()->json(['rows' => []]);
        }

        $especialidades = Especialidad::pluck('Nombre', 'espcodser');
        $servicios = Serasignado::pluck('nombre', 'codigo');
        $estados = EstRadicado::pluck('Nombre', 'id');

        $pacientes = User::whereIn('Numero_D', $casos->pluck('Ndocumento')->filter()->unique())
            ->get(['Numero_D', 'name', 'Apellido1', 'apellido2', 'tipo_Docu', 'Eps', 'Telefono1', 'telefono2'])
            ->keyBy('Numero_D');

        // 'rol' va en la consulta porque lo que hizo un Super Admin es
        // invisible para los demás roles, igual que en la grilla "Rad sin
        // Paquetes" y en los informes.
        $autores = User::whereIn('id', $casos->pluck('desactivado_por')->filter()->unique())
            ->get(['id', 'name', 'Apellido1', 'apellido2', 'rol'])
            ->keyBy('id');
        $viewerIsSuperAdmin = $request->user()?->isSuperAdmin() ?? false;

        $filas = $casos->map(function (RadicarCaso $caso) use ($especialidades, $servicios, $estados, $pacientes, $autores, $viewerIsSuperAdmin) {
            $p = $pacientes->get($caso->Ndocumento);
            $autor = $autores->get($caso->desactivado_por);

            return [
                'codrad' => $caso->codrad,
                // Los hospitalarios se muestran con su consecutivo propio y la
                // «H», igual que en su pestaña (1H, 2H…).
                'radicado' => $caso->ambito === RadicarCaso::HOSPITALARIO && $caso->consec_hosp
                    ? $caso->consec_hosp.'H'
                    : (string) $caso->codrad,
                'ambito' => RadicarCaso::AMBITOS[$caso->ambito] ?? '—',
                'paciente' => $this->nombreUsuario($p) ?? '—',
                'tipoDocumento' => $p?->tipo_Docu ?: '—',
                'documento' => $caso->Ndocumento ?? '—',
                'eps' => $p?->Eps ?: '—',
                'telefonos' => $p
                    ? (trim(implode(' / ', array_filter([$p->Telefono1, $p->telefono2]))) ?: '—')
                    : '—',
                'especialidad' => $caso->Codesp ? ($especialidades[$caso->Codesp] ?? $caso->Codesp) : '—',
                // '—' y no el código crudo, que es un entero: la vista espera
                // texto en esta columna y la filtra y la ordena como tal.
                'servicio' => $caso->codservicio ? ($servicios[$caso->codservicio] ?? '—') : '—',
                // Un estado que ya no está en el catálogo va '—', igual que en
                // la grilla del Historial y en los informes.
                'estado' => $estados[(int) $caso->estRad] ?? '—',
                'fechaRadicacion' => optional($caso->created_at)->format('Y-m-d H:i'),
                'desactivadoEn' => optional($caso->desactivado_en)->format('Y-m-d H:i'),
                'desactivadoPor' => $this->autorVisible($autor, $viewerIsSuperAdmin),
                'motivo' => trim((string) $caso->desactivado_motivo) ?: '—',
            ];
        })->values()->all();

        return response()->json(['rows' => $filas]);
    }

    /**
     * Botón "Activar" de cada fila del modal "Radicaciones desactivadas":
     * devuelve la radicación al sistema. Queda igual que antes de la baja
     * —nada se había borrado— y vuelve a aparecer en el Historial, los
     * informes, las consultas y Ver programados.
     *
     * El motivo es opcional: la reactivación se puede justificar, pero lo que
     * hay que explicar es la baja, no el deshacerla. Pase o no motivo, queda
     * un evento en la bitácora del caso con el de la desactivación que se
     * revierte, para que el rastro no se pierda al limpiar las columnas.
     *
     * El caso se resuelve a mano y no por la ruta: el alcance global 'activo'
     * del modelo haría que una radicación desactivada no se encontrara nunca.
     * El de sede se conserva, así que no se reactiva una de la otra sede.
     */
    public function activarCaso(Request $request, int $codrad): JsonResponse
    {
        abort_unless(
            $this->botonAsignado($request, 'radicar-solicitud-desactivadas', 'editar'),
            403,
        );

        $data = $request->validate(
            ['motivo' => ['nullable', 'string', 'max:'.self::MOTIVO_MAX]],
            ['motivo.max' => 'El motivo no puede pasar de '.self::MOTIVO_MAX.' caracteres.'],
        );

        $caso = RadicarCaso::withoutGlobalScope('activo')
            ->whereNotNull('desactivado_en')
            ->whereKey($codrad)
            ->first();

        abort_if($caso === null, 404);

        $motivoBaja = trim((string) $caso->desactivado_motivo);
        $caso->reactivar();

        $this->registrarEvento(
            $caso->codrad,
            $request,
            'activacion',
            'Radicación activada nuevamente',
            $motivoBaja !== '' ? $motivoBaja : null,
            trim((string) ($data['motivo'] ?? '')) ?: null,
        );

        return response()->json([
            'ok' => true,
            'caso' => $this->casoDetalle($caso->refresh()),
        ]);
    }

    /**
     * ¿El nombre de un estado cierra el proceso de la radicación?
     *
     * Son los estados que empiezan por "Operado" y los que llevan la palabra
     * "fallecido": con ellos la radicación ya no está esperando a que un área
     * la diligencie, así que el tiempo deja de contarse. El tiempo que ya pasó
     * en los estados anteriores no se toca —ese sí se gastó—, lo que no se
     * cuenta es el que lleva en el estado final.
     *
     * Se compara por nombre y no por id porque el catálogo (Gestión Estado) lo
     * administran los usuarios: pueden crear "Operado Ambulatorio" u "Operado
     * QX" cuando quieran y la regla tiene que seguir valiendo. Sin tildes,
     * mayúsculas ni espacios de sobra, igual que esEstadoProgramado().
     */
    private function esEstadoTerminal(?string $nombre): bool
    {
        $normalizado = strtolower(trim(\Illuminate\Support\Str::ascii((string) $nombre)));

        if ($normalizado === '') {
            return false;
        }

        // 'fallecid' cubre fallecido y fallecida, en cualquier posición.
        return str_starts_with($normalizado, 'operado')
            || str_contains($normalizado, 'fallecid');
    }

    /**
     * ¿El cambio a este estado es uno de los hitos del traslado al servicio?
     *
     * Son los dos movimientos con los que la radicación sella fecha sola: la
     * entrega al servicio (estado con la palabra "Entregado") y la recepción
     * por el servicio (estado con la palabra "Recibido"). Nombrarlos en su
     * propia columna del modal "Seguimiento Radicados" es lo que permite
     * auditar entregas y recibidas sin ir leyendo uno a uno los nombres del
     * catálogo de estados, que los administran los usuarios y cambian.
     *
     * La fecha y la hora exactas del hito no se repiten aquí: son las de la
     * misma fila (Fecha y Hora del Cambio), junto con el usuario que lo hizo.
     * Por eso la columna vale también para los movimientos anteriores a que
     * las fechas se sellaran solas: dice qué fue el movimiento, no qué quedó
     * guardado en la columna del caso.
     *
     * Las dos reglas se evalúan en el orden del proceso —primero la entrega,
     * después la recepción— y gana la primera que coincida; un estado que
     * llevara las dos palabras se nombraría como entrega.
     */
    private function hitoDelEstado(?string $nombre): string
    {
        if (RadicarCaso::esEstadoEntregado($nombre)) {
            return 'Entregado al servicio';
        }

        if (RadicarCaso::esEstadoRecibido($nombre)) {
            return 'Recibido por el servicio';
        }

        return '—';
    }

    /**
     * Cuánto duró un tramo, en palabras: "3 d 4 h 12 m". Devuelve '—' cuando
     * no se puede calcular (una radicación antigua sin fecha de creación).
     */
    private function duracionLegible(?int $minutos): string
    {
        if ($minutos === null) {
            return '—';
        }

        if ($minutos < 1) {
            return 'menos de 1 m';
        }

        $dias = intdiv($minutos, 1440);
        $horas = intdiv($minutos % 1440, 60);
        $resto = $minutos % 60;

        $partes = [];
        if ($dias > 0) {
            $partes[] = $dias.' d';
        }
        if ($horas > 0) {
            $partes[] = $horas.' h';
        }
        // Los minutos solo se muestran si aportan algo: en 5 días sobran.
        if ($resto > 0 && $dias === 0) {
            $partes[] = $resto.' m';
        }

        return implode(' ', $partes);
    }

    /**
     * Modal "Seguimiento Radicados": auditoría de cuánto tiempo pasa cada
     * radicación en cada estado.
     *
     * Devuelve una fila por cada cambio de Estado Actual, con la fecha y hora
     * del cambio, quién lo hizo, de qué estado venía, a cuál pasó y cuánto
     * tiempo estuvo en el anterior. El primer tramo se cuenta desde que se
     * radicó el caso.
     *
     * Las radicaciones que siguen en su estado llevan además una fila "en
     * curso" con el tiempo acumulado hasta ahora: son justamente las que la
     * auditoría busca (las que llevan días esperando a que un área las
     * diligencie). Esa fila no sale cuando el estado actual cierra el proceso
     * (ver esEstadoTerminal).
     *
     * Los cambios hechos por un Super Admin no aparecen, para ningún rol: son
     * movimientos administrativos y no la gestión de un área, así que contarlos
     * distorsionaría el tiempo que se le atribuye a cada una. Su fecha sí se
     * usa como frontera entre tramos (ver el detalle dentro del bucle).
     *
     * No lee ninguna tabla nueva: los cambios de estado ya quedaban en la
     * bitácora del caso (trazabilidad_caso, campo estRad) desde que existe.
     * Los alcances globales del modelo se encargan de la sede y de dejar fuera
     * las radicaciones desactivadas.
     */
    public function seguimientoRadicados(Request $request): JsonResponse
    {
        abort_unless($this->botonAsignado($request, 'radicar-solicitud-seguimiento-radicados'), 403);
        $this->ampliarLimites();

        $filtros = $request->validate(
            [
                'desde' => ['nullable', 'date_format:Y-m-d'],
                'hasta' => ['nullable', 'date_format:Y-m-d'],
            ],
            [
                'desde.date_format' => 'La fecha inicial debe venir como AAAA-MM-DD.',
                'hasta.date_format' => 'La fecha final debe venir como AAAA-MM-DD.',
            ],
        );

        // El período filtra por la fecha en que se radicó el caso, no por la
        // del cambio: así cada radicación llega con su cadena de cambios
        // completa y los tiempos salen bien. Recortar por cambio partiría la
        // cadena y el primer tramo quedaría sin principio.
        $casos = RadicarCaso::query()
            ->when(
                $filtros['desde'] ?? null,
                fn ($q, $d) => $q->whereDate('created_at', '>=', $d)
            )
            ->when(
                $filtros['hasta'] ?? null,
                fn ($q, $d) => $q->whereDate('created_at', '<=', $d)
            )
            ->orderByDesc('codrad')
            // Una más que el tope, solo para saber si hay más y avisarlo.
            ->limit(self::TOPE_CASOS_INFORME + 1)
            // OB TFX y Observaciones CCX se traen para el Excel de la grilla.
            ->get(['codrad', 'ambito', 'consec_hosp', 'Ndocumento', 'Codesp', 'codservicio', 'estRad', 'created_at', 'ObservacionTFX', 'ObservacionCCX']);

        $truncado = $casos->count() > self::TOPE_CASOS_INFORME;
        $casos = $casos->take(self::TOPE_CASOS_INFORME);

        if ($casos->isEmpty()) {
            return response()->json(['rows' => [], 'truncado' => false]);
        }

        $codrads = $casos->pluck('codrad');

        $cambios = TrazabilidadCaso::query()
            ->with('user:id,name,Apellido1,apellido2,rol')
            ->whereIn('codrad', $codrads)
            ->where('campo', 'estRad')
            ->orderBy('codrad')
            ->orderBy('id')
            ->get(['id', 'codrad', 'user_id', 'anterior', 'nuevo', 'created_at'])
            ->groupBy('codrad');

        $especialidades = Especialidad::pluck('Nombre', 'espcodser');
        $servicios = Serasignado::withoutGlobalScope('sede')->pluck('nombre', 'codigo');
        $estados = EstRadicado::pluck('Nombre', 'id');

        $pacientes = User::whereIn('Numero_D', $casos->pluck('Ndocumento')->filter()->unique())
            ->get(['Numero_D', 'name', 'Apellido1', 'apellido2', 'tipo_Docu'])
            ->keyBy('Numero_D');

        // Aquí no hace falta saber si quien consulta es Super Admin: los
        // cambios que hizo un Super Admin no se muestran a nadie, así que la
        // grilla es la misma para todos los roles.
        $ahora = now();
        $filas = [];

        foreach ($casos as $caso) {
            $p = $pacientes->get($caso->Ndocumento);
            $datosCaso = [
                'codrad' => $caso->codrad,
                'radicado' => $caso->ambito === RadicarCaso::HOSPITALARIO && $caso->consec_hosp
                    ? $caso->consec_hosp.'H'
                    : (string) $caso->codrad,
                'paciente' => $this->nombreUsuario($p) ?? '—',
                'documento' => $caso->Ndocumento ?? '—',
                'especialidad' => $caso->Codesp ? ($especialidades[$caso->Codesp] ?? $caso->Codesp) : '—',
                // '—' y no el código crudo cuando el servicio ya no está en el
                // catálogo: codservicio es un entero, así que devolverlo
                // mandaría un número donde la vista espera texto.
                'servicio' => $caso->codservicio ? ($servicios[$caso->codservicio] ?? '—') : '—',
                // Observaciones acumuladas de la radicación. Acompañan a todos
                // los tramos del caso porque son del caso, no del tramo, y la
                // grilla las lleva solo al Excel: en pantalla no caben.
                'observacionTfx' => $caso->ObservacionTFX,
                'observacionCcxCaso' => $caso->ObservacionCCX,
            ];

            // Principio del primer tramo: cuando se radicó el caso. Las
            // radicaciones antiguas sin created_at dejan ese tramo sin medir.
            $inicioTramo = $caso->created_at;
            // Un estRad que ya no está en el catálogo (lo borraron de Gestión
            // Estado) se muestra como '—', igual que en la grilla del
            // Historial y en los informes, y no como el número crudo. Al no
            // tener nombre tampoco cuenta como estado final, así que el tramo
            // sigue contando: es lo correcto, porque el proceso no terminó.
            $estadoActual = $estados[(int) $caso->estRad] ?? null;
            $delCaso = $cambios->get($caso->codrad) ?? collect();

            foreach ($delCaso as $cambio) {
                // Lo que movió un Super Admin no se evidencia en este informe:
                // su cambio no sale como fila, para nadie, ni siquiera para
                // otro Super Admin. Son movimientos administrativos y no la
                // gestión de un área, así que auditarlos distorsionaría el
                // tiempo que se le atribuye a cada una.
                //
                // Su fecha sí se conserva como frontera del tramo: marca
                // cuándo acabó el estado anterior y cuándo empezó el
                // siguiente. Si se descartara también como frontera, el
                // tiempo de su tramo se sumaría al tramo siguiente y el
                // informe diría que la radicación estuvo en ese estado más
                // tiempo del que de verdad estuvo.
                //
                // Un cambio sin autor (user_id nulo, o el usuario ya borrado)
                // no es atribuible a un Super Admin: ese sí se muestra.
                if ($cambio->user && $cambio->user->rol === User::SUPER_ADMIN) {
                    $inicioTramo = $cambio->created_at;

                    continue;
                }

                // Un tramo que EMPIEZA en un estado que cierra el proceso no
                // se mide: ahí el radicado dejó de auditarse. La fila se
                // muestra igual —el cambio existió y hay que poder verlo—,
                // pero sin tiempo, para que no infle los promedios si alguien
                // saca la radicación de "Operado" o "fallecido" más adelante.
                // El tramo que TERMINA en un estado final sí se mide: esa
                // espera fue real.
                $terminal = $this->esEstadoTerminal($cambio->anterior);

                $minutos = ! $terminal && $inicioTramo
                    ? max(0, (int) $inicioTramo->diffInMinutes($cambio->created_at, absolute: true))
                    : null;

                $filas[] = [
                    ...$datosCaso,
                    'estadoAnterior' => trim((string) $cambio->anterior) ?: '—',
                    'estadoNuevo' => trim((string) $cambio->nuevo) ?: '—',
                    // Hito del traslado al servicio, si este cambio es uno de
                    // ellos: es lo que permite auditar entregas y recibidas.
                    'hito' => $this->hitoDelEstado($cambio->nuevo),
                    'inicio' => optional($inicioTramo)->format('Y-m-d H:i'),
                    'fechaCambio' => optional($cambio->created_at)->format('Y-m-d H:i'),
                    // Aquí ya no puede haber un Super Admin: su cambio se
                    // descartó arriba.
                    'usuario' => $this->nombreUsuario($cambio->user) ?? '—',
                    'duracion' => $this->duracionLegible($minutos),
                    'duracionMinutos' => $minutos,
                    'enCurso' => false,
                ];

                $inicioTramo = $cambio->created_at;
            }

            // Tramo abierto: lo que lleva en el estado en que está ahora. No
            // se cuenta si ese estado ya cierra el proceso.
            if (! $this->esEstadoTerminal($estadoActual)) {
                $minutos = $inicioTramo
                    ? max(0, (int) $inicioTramo->diffInMinutes($ahora, absolute: true))
                    : null;

                $filas[] = [
                    ...$datosCaso,
                    'estadoAnterior' => $estadoActual ?: '—',
                    'estadoNuevo' => '—',
                    // El tramo abierto no es un movimiento: nadie cambió nada
                    // todavía, así que no sella ninguna fecha. El hito del
                    // estado en que está ya salió en la fila del cambio que lo
                    // puso ahí.
                    'hito' => '—',
                    'inicio' => optional($inicioTramo)->format('Y-m-d H:i'),
                    'fechaCambio' => null,
                    'usuario' => '—',
                    'duracion' => $this->duracionLegible($minutos),
                    'duracionMinutos' => $minutos,
                    'enCurso' => true,
                ];
            }
        }

        return response()->json(['rows' => $filas, 'truncado' => $truncado]);
    }

    /**
     * Grilla de radicaciones del Historial completa, sin el tope de filas,
     * con los mismos filtros. La usa el botón Exportar a Excel.
     */
    public function grillaExportar(Request $request): JsonResponse
    {
        abort_unless($this->muestraGrillaCasos($request), 403);
        $this->ampliarLimites();

        return response()->json(['rows' => $this->listaCasos($request, true)]);
    }

    /**
     * Botón "Rad sin Paquetes" del Historial: radicaciones ambulatorias de la
     * sede activa que no tienen el PDF del paquete adjunto, de la más reciente
     * a la más antigua. Va completa, sin tope: la grilla se exporta a Excel.
     *
     * Quién radicó sale del evento de creación de la trazabilidad. Las
     * radicaciones anteriores a la bitácora no lo tienen, y lo hecho por un
     * Super Admin no se muestra a otros roles: en ambos casos va '—'.
     */
    public function sinPaquete(Request $request): JsonResponse
    {
        $this->ampliarLimites();
        $viewerIsSuperAdmin = $request->user()?->isSuperAdmin() ?? false;

        $query = RadicarCaso::query()
            ->where('ambito', RadicarCaso::AMBULATORIO)
            ->where(fn ($q) => $q->whereNull('paquete')->orWhere('paquete', ''))
            ->orderByDesc('codrad')
            ->select(['codrad', 'Ndocumento', 'Codesp', 'created_at']);

        $especialidades = Especialidad::pluck('Nombre', 'espcodser');

        $filas = [];
        foreach ($query->lazy(1000)->chunk(1000) as $lote) {
            $casos = $lote->collect();

            $pacientes = User::whereIn('Numero_D', $casos->pluck('Ndocumento')->filter()->unique())
                ->get(['Numero_D', 'name', 'Apellido1', 'apellido2', 'tipo_Docu', 'Eps', 'Telefono1', 'telefono2'])
                ->keyBy('Numero_D');

            $radicadores = TrazabilidadCaso::query()
                ->with('user:id,name,Apellido1,apellido2,rol')
                ->whereIn('codrad', $casos->pluck('codrad'))
                ->where('evento', 'creacion')
                ->orderBy('id')
                ->get(['id', 'codrad', 'user_id'])
                ->unique('codrad')
                ->keyBy('codrad');

            foreach ($casos as $caso) {
                $p = $pacientes->get($caso->Ndocumento);
                $autor = $radicadores->get($caso->codrad)?->user;
                $autorVisible = $autor && ($viewerIsSuperAdmin || $autor->rol !== User::SUPER_ADMIN);

                $filas[] = [
                    'codrad' => $caso->codrad,
                    'paciente' => $this->nombreUsuario($p) ?? '—',
                    'tipoDocumento' => $p?->tipo_Docu ?: '—',
                    'documento' => $caso->Ndocumento ?? '—',
                    'eps' => $p?->Eps ?: '—',
                    'telefonos' => $p
                        ? (trim(implode(' / ', array_filter([$p->Telefono1, $p->telefono2]))) ?: '—')
                        : '—',
                    'especialidad' => $caso->Codesp ? ($especialidades[$caso->Codesp] ?? $caso->Codesp) : '—',
                    'fechaRadicacion' => optional($caso->created_at)->format('Y-m-d H:i'),
                    'radicadoPor' => $autorVisible ? ($this->nombreUsuario($autor) ?? '—') : '—',
                ];
            }
        }

        return response()->json(['rows' => $filas]);
    }

    /**
     * ¿La petición es para exportar a Excel (?exportar=1)? Exportar no lleva
     * los topes de filas de las grillas, así que se le da el tiempo y la
     * memoria que necesite un volumen grande.
     */
    private function prepararExportacion(Request $request): bool
    {
        if (! $request->boolean('exportar')) {
            return false;
        }

        $this->ampliarLimites();

        return true;
    }

    /** Tiempo y memoria para exportar un volumen grande. */
    private function ampliarLimites(): void
    {
        @set_time_limit(0);
        $actual = ini_get('memory_limit');
        if ($actual !== '-1' && $this->bytes((string) $actual) < 1024 * 1024 * 1024) {
            @ini_set('memory_limit', '1024M');
        }
    }

    /** '512M' → bytes. */
    private function bytes(string $valor): int
    {
        $valor = trim($valor);
        $numero = (int) $valor;

        return match (strtolower(substr($valor, -1))) {
            'g' => $numero * 1024 ** 3,
            'm' => $numero * 1024 ** 2,
            'k' => $numero * 1024,
            default => $numero,
        };
    }

    /**
     * Informe de trazabilidad de modificaciones por caso.
     */
    public function informe(Request $request): JsonResponse
    {
        return $this->generarInforme($request, false);
    }

    /**
     * Pestaña CONSULTAS: el mismo informe, pero con una sola fila por
     * radicación, la de su último movimiento (de cualquier usuario o área).
     * Admite además el filtro por EPS del paciente.
     */
    public function consulta(Request $request): JsonResponse
    {
        return $this->generarInforme($request, true);
    }

    /**
     * Pestaña CONSULTA GENERAL: igual a CONSULTAS, más dos filtros propios:
     *  - tipoProgramado: con qué Estado QX se programó (cirugía, Hemodinamia,
     *    Cirugía Cardio Vascular o Endoscopia). Se combina con Fecha Inicial /
     *    Final Programados: el período cuenta solo para ese tipo.
     *  - vencimientoInicial / vencimientoFinal: la Fecha Vencimiento
     *    Autorización de Nueva Radicación.
     */
    public function consultaGeneral(Request $request): JsonResponse
    {
        return $this->generarInforme($request, true, true);
    }

    /**
     * Arma el informe de trazabilidad. Con $soloUltimo cada radicación aporta
     * solo su movimiento más reciente (pestaña CONSULTAS); sin él, todos sus
     * movimientos (pestaña INFORMES). Con $general suma los filtros de
     * CONSULTA GENERAL y dice de qué tipo es cada programación.
     */
    private function generarInforme(Request $request, bool $soloUltimo, bool $general = false): JsonResponse
    {
        // Las modificaciones hechas por un Super Admin son invisibles para
        // cualquier otro rol: sus filas de trazabilidad se omiten por completo.
        $viewerIsSuperAdmin = $request->user()?->isSuperAdmin() ?? false;

        $medicoF = trim((string) $request->query('medico', ''));
        $espF = trim((string) $request->query('especialidad', ''));
        $subF = trim((string) $request->query('subespecialidad', ''));
        $estadoF = trim((string) $request->query('estado', ''));
        $documentoF = trim((string) $request->query('documento', ''));
        $consecutivoF = trim((string) $request->query('consecutivo', ''));
        // Ámbito: 'ambulatorio' u 'hospitalario'; cualquier otro valor no filtra.
        $ambitoF = trim((string) $request->query('ambito', ''));
        $ambitoF = array_key_exists($ambitoF, RadicarCaso::AMBITOS) ? $ambitoF : '';
        // EPS del paciente (users.Eps guarda el nombre de la EPS).
        $epsF = trim((string) $request->query('eps', ''));
        // Exportar a Excel: sin topes de radicaciones ni de movimientos.
        $exportar = $this->prepararExportacion($request);

        // Los dos períodos se validan porque se comparan como fecha en SQL: una
        // fecha mal formada no daba error, solo un informe incoherente.
        // - Fecha Inicial / Final: el momento de cada movimiento.
        // - Programados: la Fecha y Hora Prog. de la cirugía, la misma de la
        //   grilla "Ver programados".
        $periodo = $request->validate([
            'fechaInicial' => ['nullable', 'date'],
            'fechaFinal' => ['nullable', 'date'],
            'programadoInicial' => ['nullable', 'date'],
            'programadoFinal' => ['nullable', 'date'],
            // Solo CONSULTA GENERAL: Fecha Vencimiento Autorización.
            'vencimientoInicial' => ['nullable', 'date'],
            'vencimientoFinal' => ['nullable', 'date'],
        ], [], [
            'fechaInicial' => 'fecha inicial',
            'fechaFinal' => 'fecha final',
            'programadoInicial' => 'fecha inicial programados',
            'programadoFinal' => 'fecha final programados',
            'vencimientoInicial' => 'fecha inicial vencimiento autorización',
            'vencimientoFinal' => 'fecha final vencimiento autorización',
        ]);
        // Filtros propios de CONSULTA GENERAL; las demás pestañas los ignoran.
        $tipoProgF = $general ? trim((string) $request->query('tipoProgramado', '')) : '';
        $tipoProgF = in_array($tipoProgF, self::TIPOS_PROGRAMACION, true) ? $tipoProgF : '';
        $vencInicialF = $general ? ($periodo['vencimientoInicial'] ?? null) : null;
        $vencFinalF = $general ? ($periodo['vencimientoFinal'] ?? null) : null;
        // Normalizadas a Y-m-d: más abajo se comparan como texto contra la
        // fecha de radicación.
        $desde = isset($periodo['fechaInicial']) ? \Illuminate\Support\Carbon::parse($periodo['fechaInicial'])->toDateString() : null;
        $hasta = isset($periodo['fechaFinal']) ? \Illuminate\Support\Carbon::parse($periodo['fechaFinal'])->toDateString() : null;
        $progInicialF = $periodo['programadoInicial'] ?? null;
        $progFinalF = $periodo['programadoFinal'] ?? null;

        // El médico se busca palabra por palabra: cada una debe estar en el
        // nombre o en alguno de los apellidos. Comparando el texto completo
        // contra cada columna por separado, "ALEXANDER OBANDO" no encontraba
        // al médico que sí aparecía buscando solo "OBANDO".
        $palabrasMedico = preg_split('/\s+/u', $medicoF, -1, PREG_SPLIT_NO_EMPTY);
        // Médico escogido de la lista del filtro: va por su id, exacto. Por
        // palabras, "ANA RUIZ" traería también a "ANA MARIA RUIZ LOPEZ".
        $medicoIdF = trim((string) $request->query('medicoId', ''));
        if (ctype_digit($medicoIdF)) {
            $palabrasMedico = [];
        } else {
            $medicoIdF = '';
        }

        // 1) Radicaciones que entran al informe. El filtrado por atributos del
        //    caso (estado, especialidad, subespecialidad, médico, documento)
        //    se hace aquí, en SQL, y no fila por fila después del límite.
        $casos = RadicarCaso::query()
            // Con período de programación solo entran las radicaciones con
            // alguna cirugía programada dentro de él. Vale cualquiera de sus
            // programaciones, no solo la última: la grilla "Ver programados"
            // también las muestra todas.
            // En CONSULTA GENERAL el tipo de programado (Estado QX) acota esas
            // programaciones: con período, debe ser una del tipo dentro de él;
            // sin período, basta con alguna del tipo.
            ->when($progInicialF !== null || $progFinalF !== null || $tipoProgF !== '', fn ($q) => $q->whereIn(
                'codrad',
                ProgramacionCaso::query()
                    ->when($progInicialF !== null, fn ($p) => $p->whereDate('fecha_programacion', '>=', $progInicialF))
                    ->when($progFinalF !== null, fn ($p) => $p->whereDate('fecha_programacion', '<=', $progFinalF))
                    ->when($tipoProgF !== '', fn ($p) => $this->filtrarTipoProgramacion($p, $tipoProgF))
                    ->select('codrad'),
            ))
            ->when($vencInicialF !== null, fn ($q) => $q->whereDate('fechavenautorizacion', '>=', $vencInicialF))
            ->when($vencFinalF !== null, fn ($q) => $q->whereDate('fechavenautorizacion', '<=', $vencFinalF))
            ->when($consecutivoF !== '', fn ($q) => $q->where('codrad', (int) $consecutivoF))
            ->when($ambitoF !== '', fn ($q) => $q->where('ambito', $ambitoF))
            ->when($documentoF !== '', fn ($q) => $q->where('Ndocumento', $documentoF))
            ->when($epsF !== '', fn ($q) => $q->whereIn(
                'Ndocumento',
                User::query()->where('Eps', $epsF)->whereNotNull('Numero_D')->select('Numero_D'),
            ))
            ->when($estadoF !== '', fn ($q) => $q->where('estRad', $estadoF))
            ->when($espF !== '', fn ($q) => $q->where('Codesp', $espF))
            ->when($subF !== '', fn ($q) => $q->where('codsubesp', $subF))
            ->when($medicoIdF !== '', fn ($q) => $q->where('codMed', $medicoIdF))
            ->when($palabrasMedico !== [], fn ($q) => $q->whereIn(
                'codMed',
                User::query()
                    ->where(function ($u) use ($palabrasMedico) {
                        foreach ($palabrasMedico as $palabra) {
                            $u->where(fn ($w) => $w->where('name', 'like', "%{$palabra}%")
                                ->orWhere('Apellido1', 'like', "%{$palabra}%")
                                ->orWhere('apellido2', 'like', "%{$palabra}%")
                            );
                        }
                    })
                    ->pluck('id')
                    ->map(fn ($id) => (string) $id),
            ))
            // Con Fecha Inicial / Final solo entran las radicaciones que pueden
            // aportar filas en ese período: creadas dentro de él o con algún
            // movimiento dentro de él. Sin este filtro en SQL, el tope de casos
            // se llenaba con las radicaciones más recientes y las más antiguas
            // con movimientos en el período quedaban fuera del informe.
            ->when($desde !== null || $hasta !== null, function ($q) use ($desde, $hasta) {
                $enPeriodo = fn ($m) => $m
                    ->when($desde !== null, fn ($f) => $f->whereDate('created_at', '>=', $desde))
                    ->when($hasta !== null, fn ($f) => $f->whereDate('created_at', '<=', $hasta));

                $q->where(fn ($w) => $w
                    ->where(fn ($c) => $enPeriodo($c))
                    ->orWhereIn('codrad', TrazabilidadCaso::query()->tap($enPeriodo)->select('codrad'))
                    ->orWhereIn('codrad', SeguimientoCaso::query()->tap($enPeriodo)->select('codrad'))
                );
            })
            ->orderByDesc('codrad');

        // A diferencia de la grilla del Historial, el informe NO se recorta
        // por los estados asignados al rol: es la vista de auditoría y debe
        // mostrar todas las radicaciones sin importar en qué estado estén ni
        // qué rol consulte. El resto de vistas conserva su restricción.
        // Lo único que sigue oculto aquí es lo que hizo un Super Admin.

        if ($exportar) {
            // La exportación a Excel es el camino para ver el resultado
            // completo, así que no lleva tope; por eso prepararExportacion()
            // le amplía tiempo y memoria. Se recorre por lotes para no cargar
            // la tabla entera de una vez ni armar consultas con miles de ids.
            $lotes = $casos->reorder()
                ->lazyByIdDesc(self::LOTE_CONSULTA, 'codrad')
                ->chunk(self::LOTE_CONSULTA)
                ->map(fn ($lote) => $lote->keyBy('codrad'));
            $truncado = false;
        } else {
            // Tope de seguridad para lo que se dibuja en pantalla, INFORMES y
            // CONSULTAS por igual.
            //
            // CONSULTAS y CONSULTA GENERAL no lo tenían, porque traen una sola
            // fila por radicación y parecía poco: con las radicaciones de unos
            // meses son miles de filas armadas en memoria y enviadas como un
            // JSON de megas, y la petición se queda sin tiempo o sin memoria
            // —el 500 al abrir CONSULTA GENERAL—. En desarrollo no se veía:
            // con sesenta radicaciones responde en milisegundos.
            //
            // Se corta por las radicaciones más recientes y la vista lo avisa;
            // quien necesite el universo completo exporta a Excel, que lo
            // vuelve a pedir sin tope.
            $tope = $soloUltimo ? self::TOPE_CASOS_CONSULTA : self::TOPE_CASOS_INFORME;
            $totalCasos = (clone $casos)->count();
            $lotes = [$casos->limit($tope)->get()->keyBy('codrad')];
            $truncado = $totalCasos > $tope;
        }

        $rows = [];
        $recortadoPorFilas = false;

        foreach ($lotes as $casos) {
            if ($casos->isEmpty()) {
                continue;
            }

            $codrads = $casos->keys();

            // 2) Catálogos completos de una sola vez: antes se resolvían con hasta
            //    seis consultas por fila.
            $estados = EstRadicado::pluck('Nombre', 'id');
            $estadosSec = EstRadisecundario::pluck('Nombre', 'id');
            $motivos = Motivo::pluck('Nombre', 'id');
            $subesp = SubEspecialidad::pluck('Nombre', 'cod_SubEspecialidad');
            $especialidades = Especialidad::pluck('Nombre', 'espcodser');
            $convenios = Convenio::pluck('nombre', 'nit_Convenio');
            // Del paciente se traen también aseguradora y teléfonos: el informe
            // muestra la radicación completa, no solo el nombre.
            $pacientes = User::whereIn('Numero_D', $casos->pluck('Ndocumento')->filter()->unique())
                ->get(['Numero_D', 'name', 'Apellido1', 'apellido2', 'Eps', 'Telefono1', 'telefono2'])
                ->keyBy('Numero_D');
            $usuarios = User::whereIn('id', $casos->pluck('codMed')->filter()->unique())
                ->get(['id', 'name', 'Apellido1', 'apellido2'])
                ->keyBy('id');

            // CUPS y autorizaciones de cada radicación. Se resuelven en dos
            // consultas para todos los casos: dentro del bucle de filas serían dos
            // por movimiento. codRadicado es columna de texto, de ahí el casteo.
            $anexados = CupsAnezado::whereIn('codRadicado', $codrads->map(fn ($c) => (string) $c)->all())
                ->orderBy('id')
                ->get(['codRadicado', 'cusv_id', 'N_Autorizacion'])
                ->groupBy('codRadicado');
            $codigosCups = Cups::whereIn('id', $anexados->flatten(1)->pluck('cusv_id')->unique())
                ->pluck('CodCupsHuv', 'id');

            // PDFs de los conceptos cotizados, para verificar desde el informe qué
            // se cotizó. Una sola consulta para todos los casos: dentro del bucle
            // de filas sería una por movimiento.
            $adjuntosCotizacion = CotizacionCaso::whereIn('codrad', $codrads)
                ->whereNotNull('adjunto')
                ->orderBy('id')
                ->get(['id', 'codrad', 'tercero'])
                ->groupBy('codrad');

            // Fechas de cirugía programada de cada radicación, la más reciente
            // primero. Van todas —también las de fuera del período filtrado—: una
            // reprogramación posterior es justo lo que interesa ver.
            $fechasProgramacion = ProgramacionCaso::whereIn('codrad', $codrads)
                ->whereNotNull('fecha_programacion')
                ->orderByDesc('fecha_programacion')
                ->get(['codrad', 'fecha_programacion', 'codestsecundario'])
                ->groupBy('codrad');

            $rangoFecha = function ($query) use ($desde, $hasta) {
                return $query
                    ->when($desde !== null, fn ($q) => $q->whereDate('created_at', '>=', $desde))
                    ->when($hasta !== null, fn ($q) => $q->whereDate('created_at', '<=', $hasta));
            };

            // Lo que hizo un Super Admin es invisible para los demás roles. Se
            // descarta en SQL y no después: si se filtrara en PHP, el tope de
            // filas se consumiría con registros que el usuario no va a ver y el
            // informe podría salir vacío teniendo movimientos visibles más atrás.
            $ocultarSuperAdmin = function ($query) use ($viewerIsSuperAdmin) {
                if ($viewerIsSuperAdmin) {
                    return $query;
                }

                return $query->where(fn ($q) => $q
                    ->whereNull('user_id')
                    ->orWhereDoesntHave('user')
                    ->orWhereHas('user', fn ($u) => $u->where('rol', '!=', User::SUPER_ADMIN))
                );
            };

            // 3) Las dos fuentes de trazabilidad: la bitácora campo a campo y las
            //    fotos históricas del formulario Aplicar Modificaciones.
            // En CONSULTAS solo interesa el último movimiento de cada radicación:
            // se trae directamente el más reciente por caso (id más alto) en lugar
            // de todos con tope, que podría dejar fuera el último de algún caso.
            $ultimoPorCaso = fn (string $modelo) => $modelo::query()
                ->whereIn('codrad', $codrads)
                ->tap($rangoFecha)
                ->tap($ocultarSuperAdmin)
                ->selectRaw('MAX(id)')
                ->groupBy('codrad');

            $bitacora = TrazabilidadCaso::query()
                ->with('user:id,name,Apellido1,apellido2,rol')
                ->when(
                    $soloUltimo,
                    fn ($q) => $q->whereIn('id', $ultimoPorCaso(TrazabilidadCaso::class)),
                    fn ($q) => $q->whereIn('codrad', $codrads)
                        ->tap($rangoFecha)
                        ->tap($ocultarSuperAdmin)
                        ->when(! $exportar, fn ($l) => $l->limit(self::TOPE_FILAS_INFORME)),
                )
                ->orderByDesc('created_at')
                ->get();

            $seguimientos = SeguimientoCaso::query()
                ->with('user:id,name,Apellido1,apellido2,rol')
                ->when(
                    $soloUltimo,
                    fn ($q) => $q->whereIn('id', $ultimoPorCaso(SeguimientoCaso::class)),
                    fn ($q) => $q->whereIn('codrad', $codrads)
                        ->tap($rangoFecha)
                        ->tap($ocultarSuperAdmin)
                        ->when(! $exportar, fn ($l) => $l->limit(self::TOPE_FILAS_INFORME)),
                )
                ->orderByDesc('created_at')
                ->get();

            // Qué radicaciones tienen realmente algún movimiento visible. Se
            // consulta aparte y SIN tope: decidirlo con las filas ya traídas haría
            // que un caso cuyos cambios quedaron fuera del corte apareciera
            // rotulado como "Sin cambios registrados", que es justo lo contrario
            // de la verdad en un informe de auditoría.
            $conMovimiento = TrazabilidadCaso::query()
                ->whereIn('codrad', $codrads)
                ->tap($rangoFecha)
                ->tap($ocultarSuperAdmin)
                ->distinct()
                ->pluck('codrad')
                ->merge(
                    SeguimientoCaso::query()
                        ->whereIn('codrad', $codrads)
                        ->tap($rangoFecha)
                        ->tap($ocultarSuperAdmin)
                        ->distinct()
                        ->pluck('codrad')
                )
                ->unique()
                ->flip();

            $datosCaso = function (RadicarCaso $caso) use ($estados, $estadosSec, $usuarios, $subesp, $especialidades, $pacientes, $adjuntosCotizacion, $convenios, $anexados, $codigosCups, $fechasProgramacion, $general) {
                $med = $caso->codMed ? $usuarios->get($caso->codMed) : null;
                $pac = $caso->Ndocumento ? $pacientes->get($caso->Ndocumento) : null;
                $procs = $anexados->get((string) $caso->codrad) ?? collect();

                return [
                    'codrad' => $caso->codrad,
                    'ambito' => $caso->ambito ?? RadicarCaso::AMBULATORIO,
                    'fechaRecibido' => optional($caso->created_at)->format('Y-m-d'),
                    'documento' => $caso->Ndocumento ?? '—',
                    'paciente' => $pac
                        ? trim(implode(' ', array_filter([$pac->name, $pac->Apellido1, $pac->apellido2])))
                        : '—',
                    'telefonos' => $pac
                        ? trim(implode(' / ', array_filter([$pac->Telefono1, $pac->telefono2])))
                        : '',
                    'eps' => $pac?->Eps ?? '',
                    'convenio' => $caso->convenio
                        ? ($convenios[$caso->convenio] ?? $caso->convenio)
                        : '',
                    'estado' => $estados[(int) $caso->estRad] ?? '—',
                    // Fecha Recibido Serv vigente del caso. Va en el bloque común
                    // para que acompañe a TODA fila del informe (cambios de la
                    // bitácora incluidos) y no solo a las de seguimiento.
                    'fechaRecibidoDev' => optional($caso->fecreci)->format('Y-m-d'),
                    'especialidad' => $especialidades[$caso->Codesp] ?? '—',
                    'medico' => $this->nombreUsuario($med) ?? '—',
                    'subespecialidad' => $subesp[$caso->codsubesp] ?? '—',
                    'copago' => (bool) $caso->copago,
                    'valorCopago' => $caso->valor_copago,
                    'maos' => (bool) $caso->maos,
                    'paqueteUrl' => self::urlPaquete($caso->paquete, $caso->codrad),
                    // Van en el bloque común: son del caso, así que acompañan a
                    // todas sus filas, igual que el estado o el paquete.
                    'cotizaciones' => ($adjuntosCotizacion->get($caso->codrad) ?? collect())
                        ->map(fn (CotizacionCaso $c) => [
                            'id' => $c->id,
                            'tercero' => $c->tercero,
                            'url' => route('tools.radicar-solicitud.cotizacion-adjunto', $c->id),
                        ])->values()->all(),
                    // Resto de campos de la radicación: el informe muestra el caso
                    // completo, no un resumen.
                    'entregaProg' => optional($caso->fentregapro)->format('Y-m-d'),
                    'fechaAutorizacion' => optional($caso->fecAutorizacion)->format('Y-m-d'),
                    'vencimientoAut' => optional($caso->fechavenautorizacion)->format('Y-m-d'),
                    'observacionTfx' => $caso->ObservacionTFX,
                    // Acumulado de Observaciones CCX del caso. Va aparte de la
                    // columna 'observacion', que es el tramo de cada seguimiento.
                    'observacionCcxCaso' => $caso->ObservacionCCX,
                    'cups' => $procs
                        ->map(fn ($p) => $codigosCups[$p->cusv_id] ?? (string) $p->cusv_id)
                        ->filter()->unique()->values()->all(),
                    'autorizacionesCups' => $procs
                        ->pluck('N_Autorizacion')->filter()->unique()->values()->all(),
                    'fechasProgramacion' => ($fechasProgramacion->get($caso->codrad) ?? collect())
                        ->map(fn (ProgramacionCaso $p) => $p->fecha_programacion->format('Y-m-d H:i'))
                        ->unique()->values()->all(),
                    // CONSULTA GENERAL: cada programación con su tipo (cirugia,
                    // hemo, cvascular o endo), para ver por qué entró el caso.
                    ...($general ? [
                        'programaciones' => ($fechasProgramacion->get($caso->codrad) ?? collect())
                            ->map(fn (ProgramacionCaso $p) => [
                                'fecha' => $p->fecha_programacion->format('Y-m-d H:i'),
                                'tipo' => ProgramacionCaso::tipoDeNombreEstadoQx(
                                    $p->codestsecundario ? ($estadosSec[(int) $p->codestsecundario] ?? null) : null,
                                ),
                            ])
                            ->unique(fn ($p) => $p['fecha'].'|'.$p['tipo'])
                            ->values()->all(),
                    ] : []),
                ];
            };

            $visible = fn (?User $autor) => $viewerIsSuperAdmin || ! $autor || $autor->rol !== User::SUPER_ADMIN;

            // Radicaciones que ya aportaron al menos una fila VISIBLE. Se calcula
            // sobre lo realmente emitido y no sobre lo consultado: si todos los
            // movimientos de un caso los hizo un Super Admin y quien consulta no
            // lo es, el caso debe seguir apareciendo como radicación sin cambios
            // en lugar de desaparecer del informe.
            $conFilas = [];

            // 3.a) Una fila por cada cambio registrado en la bitácora.
            foreach ($bitacora as $t) {
                if (! $visible($t->user)) {
                    continue;
                }

                $caso = $casos->get($t->codrad);
                if (! $caso) {
                    continue;
                }

                $conFilas[$t->codrad] = true;
                $rows[] = array_merge($datosCaso($caso), [
                    'id' => 'T'.$t->id,
                    'tipo' => $t->evento === 'creacion' ? 'Radicación' : 'Cambio',
                    'campo' => $t->etiqueta ?? '—',
                    'anterior' => $t->anterior ?? '—',
                    'nuevo' => $t->nuevo ?? '—',
                    'motivo' => '—',
                    'vencAnestesia' => null,
                    'observacion' => null,
                    'estadoQx' => '—',
                    'usuario' => $this->nombreUsuario($t->user) ?? '—',
                    'modificadoEn' => optional($t->created_at)->format('Y-m-d H:i'),
                ]);
            }

            // 3.b) Una fila por cada seguimiento aplicado (incluye el histórico
            //      registrado antes de que existiera la bitácora).
            foreach ($seguimientos as $s) {
                if (! $visible($s->user)) {
                    continue;
                }

                $caso = $casos->get($s->codrad);
                if (! $caso) {
                    continue;
                }

                $base = $datosCaso($caso);
                $conFilas[$s->codrad] = true;

                $rows[] = array_merge($base, [
                    'id' => 'S'.$s->id,
                    'tipo' => 'Seguimiento',
                    'campo' => 'Seguimiento aplicado',
                    'anterior' => '—',
                    'nuevo' => '—',
                    'motivo' => $motivos[(int) $s->estcod] ?? '—',
                    // La subespecialidad del seguimiento manda sobre la del caso.
                    'subespecialidad' => $subesp[$s->codsubesp] ?? $base['subespecialidad'],
                    // Igual que la subespecialidad: la foto del seguimiento manda,
                    // y si ese campo se dejó en blanco queda la del caso.
                    'fechaRecibidoDev' => optional($s->fecreci)->format('Y-m-d') ?? $base['fechaRecibidoDev'],
                    'vencAnestesia' => optional($s->venc_anestesia)->format('Y-m-d'),
                    'observacion' => $s->ObservacionCCX,
                    // Estado QX es el estado secundario del catálogo.
                    'estadoQx' => $estadosSec[(int) $s->codestsecundario] ?? '—',
                    'usuario' => $this->nombreUsuario($s->user) ?? '—',
                    'modificadoEn' => optional($s->created_at)->format('Y-m-d H:i'),
                ]);
            }

            // 3.c) Toda radicación aparece aunque no tenga ni un solo movimiento:
            //      sin esto, una radicación recién creada sería invisible.
            foreach ($casos as $caso) {
                // Se usa el conteo real, no las filas que alcanzaron a traerse.
                if ($conMovimiento->has($caso->codrad) || isset($conFilas[$caso->codrad])) {
                    continue;
                }

                // Con filtro de fechas se usa la fecha de radicación del caso, para
                // que una radicación creada dentro del rango y todavía sin cambios
                // no quede fuera del informe.
                $fechaCaso = optional($caso->created_at)->format('Y-m-d');
                if ($desde !== null && ($fechaCaso === null || $fechaCaso < $desde)) {
                    continue;
                }
                if ($hasta !== null && ($fechaCaso === null || $fechaCaso > $hasta)) {
                    continue;
                }

                $rows[] = array_merge($datosCaso($caso), [
                    'id' => 'C'.$caso->codrad,
                    'tipo' => 'Radicación',
                    'campo' => 'Sin cambios registrados',
                    'anterior' => '—',
                    'nuevo' => '—',
                    'motivo' => $motivos[(int) $caso->estcod] ?? '—',
                    'vencAnestesia' => optional($caso->venc_anestesia)->format('Y-m-d'),
                    'observacion' => $caso->ObservacionCCX,
                    'estadoQx' => $estadosSec[(int) $caso->codestsecundario] ?? '—',
                    'usuario' => '—',
                    'modificadoEn' => optional($caso->created_at)->format('Y-m-d H:i'),
                ]);
            }

            $recortadoPorFilas = $recortadoPorFilas
                || $bitacora->count() >= self::TOPE_FILAS_INFORME
                || $seguimientos->count() >= self::TOPE_FILAS_INFORME;
        }

        // Más reciente primero; a igual momento, agrupadas por radicación.
        usort($rows, function ($a, $b) {
            $cmp = strcmp((string) $b['modificadoEn'], (string) $a['modificadoEn']);

            return $cmp !== 0 ? $cmp : ($b['codrad'] <=> $a['codrad']);
        });

        // CONSULTAS: una sola fila por radicación. Ya vienen ordenadas de la
        // más reciente a la más antigua, así que la primera de cada caso es su
        // última modificación (entre bitácora y seguimientos).
        if ($soloUltimo) {
            $vistos = [];
            $rows = array_values(array_filter($rows, function ($r) use (&$vistos) {
                if (isset($vistos[$r['codrad']])) {
                    return false;
                }

                return $vistos[$r['codrad']] = true;
            }));
        }

        return response()->json([
            'rows' => $rows,
            // La vista avisa cuando el informe se recortó, para que nadie lo
            // lea como si fuera el universo completo.
            'truncado' => $truncado || (! $soloUltimo && ! $exportar && $recortadoPorFilas),
        ]);
    }

    /**
     * Normaliza un valor a texto plano para poder compararlo entre el antes y
     * el después sin que el casteo de fechas produzca falsos cambios.
     */
    private function valorPlano(mixed $valor): string
    {
        if ($valor === null) {
            return '';
        }

        if ($valor instanceof \DateTimeInterface) {
            return $valor->format('Y-m-d');
        }

        $texto = trim((string) $valor);

        // '2026-07-30 00:00:00' y '2026-07-30' son la misma fecha.
        if (preg_match('/^(\d{4}-\d{2}-\d{2})[ T]00:00:00/', $texto, $m)) {
            return $m[1];
        }

        return $texto;
    }

    /**
     * Traduce el valor guardado de un campo al texto que ve el usuario: el
     * nombre del estado, del médico, del convenio, etc. Se congela en la
     * bitácora para que renombrar un catálogo después no altere la historia.
     */
    private function valorLegible(string $campo, mixed $valor): string
    {
        $plano = $this->valorPlano($valor);

        // En un booleano, "No" es un valor con significado y no un vacío: se
        // resuelve antes de tratar la cadena vacía como "sin dato".
        if (in_array($campo, ['copago', 'maos'], true)) {
            return in_array($plano, ['1', 'true'], true) ? 'Sí' : 'No';
        }

        if ($plano === '') {
            return '—';
        }

        $nombre = match ($campo) {
            'valor_copago' => '$'.number_format((float) $plano, 2, ',', '.'),
            // De la ruta guardada solo interesa el nombre del archivo.
            'paquete' => basename($plano),
            'estRad' => EstRadicado::find($plano)?->Nombre,
            'codestsecundario' => EstRadisecundario::find($plano)?->Nombre,
            'estcod' => Motivo::find($plano)?->Nombre,
            'codservicio' => Serasignado::withoutGlobalScope('sede')->whereKey($plano)->value('nombre'),
            'ambito' => RadicarCaso::AMBITOS[$plano] ?? $plano,
            'Codesp' => Especialidad::where('espcodser', $plano)->value('Nombre'),
            'codsubesp' => SubEspecialidad::where('cod_SubEspecialidad', $plano)->value('Nombre'),
            'convenio' => Convenio::where('nit_Convenio', $plano)->value('nombre'),
            'codMed' => $this->nombreUsuario(User::find($plano)),
            'Ndocumento' => $this->nombreUsuario(User::where('Numero_D', $plano)->first()),
            default => null,
        };

        return $nombre !== null && $nombre !== '' ? (string) $nombre : $plano;
    }

    /**
     * Nombre del autor de una acción tal como lo puede ver quien consulta.
     *
     * Lo que hizo un Super Admin es invisible para los demás roles —la misma
     * regla que aplican la grilla "Rad sin Paquetes", los informes y las
     * consultas—, así que para ellos va '—'.
     */
    private function autorVisible(?User $autor, bool $viewerIsSuperAdmin): string
    {
        if (! $autor || (! $viewerIsSuperAdmin && $autor->rol === User::SUPER_ADMIN)) {
            return '—';
        }

        return $this->nombreUsuario($autor) ?? '—';
    }

    /**
     * Nombre completo de un usuario, o null si no existe.
     */
    private function nombreUsuario(?User $user): ?string
    {
        if (! $user) {
            return null;
        }

        $nombre = trim(implode(' ', array_filter([$user->name, $user->Apellido1, $user->apellido2])));

        return $nombre !== '' ? $nombre : null;
    }

    /**
     * Registra en la bitácora cada campo de la radicación que haya cambiado.
     *
     * @param  array<string, mixed>  $antes  valores crudos previos al update
     */
    private function registrarCambios(RadicarCaso $caso, array $antes, Request $request, string $evento): void
    {
        foreach ($caso->getChanges() as $campo => $nuevo) {
            if (! isset(self::CAMPOS_TRAZABLES[$campo])) {
                continue;
            }

            $anterior = $antes[$campo] ?? null;

            // Eloquent puede marcar como cambiado un valor equivalente
            // (fecha con hora vs. sin hora): solo se registra el cambio real.
            if ($this->valorPlano($anterior) === $this->valorPlano($nuevo)) {
                continue;
            }

            TrazabilidadCaso::create([
                'codrad' => $caso->codrad,
                'user_id' => $request->user()?->id,
                'evento' => $evento,
                'campo' => $campo,
                'etiqueta' => self::CAMPOS_TRAZABLES[$campo],
                'anterior' => mb_substr($this->valorLegible($campo, $anterior), 0, 500),
                'nuevo' => mb_substr($this->valorLegible($campo, $nuevo), 0, 500),
            ]);
        }
    }

    /**
     * Una entrada de Observaciones CCX firmada por quien la anexa. Devuelve
     * null cuando no se escribió nada: sin texto no hay nada que anexar y una
     * firma suelta solo ensuciaría el historial.
     */
    private function entradaObservacionCcx(?string $texto, Request $request): ?string
    {
        $texto = trim((string) $texto);

        if ($texto === '') {
            return null;
        }

        $usuario = $request->user();
        $nombre = $usuario
            ? trim(implode(' ', array_filter([$usuario->name, $usuario->Apellido1, $usuario->apellido2])))
            : '';

        if ($nombre === '') {
            $nombre = $usuario?->email ?? 'Usuario del sistema';
        }

        // La firma va después del texto para que quien lea sepa de inmediato
        // quién escribió el tramo que acaba de terminar.
        return $texto."\n— ".$nombre.' · '.now()->format('Y-m-d H:i');
    }

    /**
     * Observaciones CCX solo crece. El tramo nuevo se agrega al final y lo que
     * ya estaba queda intacto: ningún usuario puede borrar ni reescribir lo
     * que registró otro.
     */
    private function anexarObservacionCcx(?string $actual, string $entrada): string
    {
        $actual = rtrim((string) $actual);

        return $actual === '' ? $entrada : $actual."\n\n".$entrada;
    }

    /**
     * Observaciones acumulables (OB TFX, Observaciones Prg / Hemo / Cvascular / Endo):
     * firma el texto nuevo y lo agrega al final de lo ya registrado, como
     * Observaciones CCX. Devuelve null si no se escribió nada. El tope se mide
     * en bytes porque las columnas son TEXT.
     */
    private function acumularObservacion(?string $actual, ?string $texto, Request $request, string $campo, string $descripcion): ?string
    {
        $entrada = $this->entradaObservacionCcx($texto, $request);

        if ($entrada === null) {
            return null;
        }

        $acumulado = $this->anexarObservacionCcx($actual, $entrada);

        if (strlen($acumulado) > 64000) {
            throw ValidationException::withMessages([
                $campo => $descripcion.' llegaron a su tope de capacidad y no admiten más texto.',
            ]);
        }

        return $acumulado;
    }

    /**
     * Observaciones de programación ya registradas en el caso para una grilla
     * (cirugía, Hemo, Cvascular o Endo): las de su programación más reciente, que
     * lleva el acumulado de las anteriores.
     */
    private function observacionesPrgDelCaso(int $codrad, string $tipo): ?string
    {
        return ProgramacionCaso::where('codrad', $codrad)
            ->orderByDesc('id')
            ->get(['id', 'codestsecundario', 'observaciones_prg'])
            ->first(fn (ProgramacionCaso $p) => $p->tipoGrilla() === $tipo)
            ?->observaciones_prg;
    }

    /**
     * Registra un evento de la radicación que no corresponde a un campo
     * concreto (creación, cambio de procedimientos, cotizaciones…).
     */
    private function registrarEvento(
        int $codrad,
        Request $request,
        string $evento,
        string $etiqueta,
        ?string $anterior = null,
        ?string $nuevo = null,
    ): void {
        TrazabilidadCaso::create([
            'codrad' => $codrad,
            'user_id' => $request->user()?->id,
            'evento' => $evento,
            'campo' => null,
            'etiqueta' => $etiqueta,
            'anterior' => $anterior !== null ? mb_substr($anterior, 0, 500) : null,
            'nuevo' => $nuevo !== null ? mb_substr($nuevo, 0, 500) : null,
        ]);
    }

    /**
     * Firma legible de los procedimientos (CUPS) de un caso, para poder
     * comparar el antes y el después cuando se reemplazan en bloque.
     */
    private function firmaProcedimientos(int $codrad): string
    {
        $procs = CupsAnezado::where('codRadicado', (string) $codrad)
            ->orderBy('cusv_id')
            ->get(['cusv_id', 'N_Autorizacion']);

        if ($procs->isEmpty()) {
            return '—';
        }

        $nombres = Cups::whereIn('id', $procs->pluck('cusv_id'))->pluck('Nombre', 'id');

        return $procs->map(function ($p) use ($nombres) {
            $etiqueta = $nombres[$p->cusv_id] ?? ('CUPS '.$p->cusv_id);

            return $p->N_Autorizacion
                ? $etiqueta.' (Aut. '.$p->N_Autorizacion.')'
                : $etiqueta;
        })->implode(', ');
    }

    /**
     * Deja 'copago' como booleano real en la petición.
     *
     * El formulario viaja como multipart porque lleva el PDF del paquete, y
     * ahí un booleano llega como '1' o '0'. Las reglas exclude_if/required_if
     * solo convierten sus parámetros a booleano cuando el campo comparado ya
     * lo es: sin esta normalización, 'required_if:copago,true' nunca se
     * dispararía y se podría guardar un copago sin valor.
     */
    private function normalizarCopago(Request $request): void
    {
        $request->merge(['copago' => $request->boolean('copago')]);
    }

    /**
     * Enlace con el que la pantalla abre el paquete de una radicación.
     *
     * La ruta es siempre la misma —/{caso}/paquete— pero el archivo que hay
     * detrás cambia: al firmar un consentimiento o al anexar documentos se
     * sube un PDF nuevo y la radicación pasa a apuntar a él. Para el
     * navegador eso es la misma dirección con otro contenido, así que volvía
     * a mostrar la copia que ya tenía y la firma recién puesta no aparecía
     * por ningún lado. Pegándole la versión del archivo, el enlace cambia en
     * cuanto cambia el documento, que es justo lo que el caché necesita
     * saber. La ruta ignora el parámetro: solo está para distinguirlos.
     */
    public static function urlPaquete(?string $paquete, int $codrad): ?string
    {
        if (! $paquete) {
            return null;
        }

        return route('tools.radicar-solicitud.paquete', $codrad)
            .'?v='.substr(md5(basename($paquete)), 0, 8);
    }

    /**
     * Muestra el PDF del paquete dentro del navegador.
     *
     * El enlace siempre pasa por esta ruta, para que el archivo quede sujeto a
     * los mismos permisos que la vista y la consulta quede en el seguimiento.
     * Con el bucket en S3, quien lo abre en una pestaña sigue de aquí a la URL
     * del propio S3, firmada y de vigencia corta porque el bucket es privado.
     * Va con Content-Disposition inline para que el navegador lo muestre en
     * lugar de descargarlo.
     *
     * Las lecturas que hace la pantalla con fetch (anexar al paquete, ubicar
     * la firma) se siguen transmitiendo desde aquí: el navegador las
     * bloquearía en S3 por ser otro dominio. Se distinguen por el Accept y no
     * por Sec-Fetch-Dest, que los navegadores no envían en sitios sin HTTPS.
     *
     * No lleva más restricción a propósito: desde la grilla de INFORMES el PDF
     * adjunto a la radicación lo abre cualquier rol, esté el caso en el estado
     * que esté. Las demás vistas solo enseñan el enlace a quien corresponde.
     */
    public function verPaquete(Request $request, RadicarCaso $caso)
    {
        abort_unless($caso->paquete, 404);
        abort_unless(Almacenamiento::existe($caso->paquete), 404);

        return $this->abrirPdf($request, $caso->paquete);
    }

    /**
     * Entrega un PDF guardado: a quien lo abre en una pestaña lo manda a la URL
     * firmada de S3, y a las lecturas con fetch se lo transmite (ver
     * verPaquete). Quien llama ya revisó los permisos.
     */
    private function abrirPdf(Request $request, string $ruta)
    {
        if (Almacenamiento::esNube() && str_contains((string) $request->header('Accept'), 'text/html')) {
            $url = Almacenamiento::url($ruta, opciones: [
                'ResponseContentType' => 'application/pdf',
                'ResponseContentDisposition' => 'inline; filename="'.basename($ruta).'"',
                'ResponseCacheControl' => 'no-store, max-age=0',
            ]);

            if ($url) {
                return redirect()->away($url)->header('Cache-Control', 'no-store, max-age=0');
            }
        }

        return Almacenamiento::respuesta(
            $ruta,
            basename($ruta),
            'application/pdf',
            'inline',
        );
    }

    /**
     * Sube el PDF del paquete de un caso ya radicado o le anexa documentos
     * (botón "Subir paquete" / "Anexar al paquete" del formulario Aplicar
     * Modificaciones). El permiso lo valida el middleware con la sub-vista
     * "Asignar subir paquete".
     *
     * Para anexar, el navegador une el paquete vigente con los PDF nuevos y
     * manda el resultado con modo=anexar y paquete_base (el paquete sobre el
     * que unió). Si mientras tanto otro usuario cambió el paquete, se rechaza
     * con 409: guardar la unión borraría lo que el otro anexó.
     */
    public function subirPaquete(Request $request, RadicarCaso $caso): JsonResponse
    {
        $request->validate([
            'paquete' => ['required', ...array_slice($this->reglasPaquete(), 1)],
            'modo' => ['nullable', Rule::in(['anexar'])],
            'paquete_base' => ['nullable', 'string', 'max:255'],
            'anexos' => ['nullable', 'array', 'max:50'],
            'anexos.*' => ['string', 'max:255'],
            'paginas_anexadas' => ['nullable', 'integer', 'min:1'],
        ], [
            'paquete.required' => 'Seleccione el PDF del paquete.',
            ...$this->mensajesPaquete(),
        ]);

        $anexar = $request->input('modo') === 'anexar';
        if ($anexar && basename((string) $caso->paquete) !== (string) $request->input('paquete_base')) {
            return response()->json([
                'message' => 'El paquete del caso cambió mientras se preparaba el anexo (otro usuario lo modificó). Vuelva a anexar los documentos sobre la versión actual.',
            ], 409);
        }

        $paqueteAnterior = $caso->paquete;
        $nuevo = $this->guardarPaquete($request, $paqueteAnterior, $caso->codrad, $caso->Ndocumento);

        // Igual que al modificar el radicado: el cambio y su rastro en la
        // bitácora van juntos.
        try {
            DB::transaction(function () use ($caso, $nuevo, $request, $anexar) {
                $antes = $caso->getRawOriginal();
                $caso->update(['paquete' => $nuevo]);
                $this->registrarCambios($caso, $antes, $request, 'modificacion');

                // Qué documentos se sumaron: el cambio de archivo solo dice
                // que el paquete es otro.
                if ($anexar) {
                    $anexos = implode(', ', $request->input('anexos', [])) ?: 'PDF anexado';
                    $paginas = $request->integer('paginas_anexadas');
                    $this->registrarEvento(
                        $caso->codrad,
                        $request,
                        'modificacion',
                        'Anexo al paquete',
                        null,
                        $paginas > 0 ? "{$anexos} ({$paginas} ".($paginas === 1 ? 'página' : 'páginas').')' : $anexos,
                    );
                }
            });
        } catch (\Throwable $e) {
            $this->limpiarPaquete($nuevo, $paqueteAnterior);

            throw $e;
        }

        $this->limpiarPaquete($paqueteAnterior, $caso->paquete);

        return response()->json([
            'ok' => true,
            'caso' => $this->casoDetalle($caso->fresh()),
        ]);
    }

    /**
     * Muestra el PDF adjunto a una cotización dentro del navegador.
     *
     * Funciona como verPaquete: el enlace pasa por esta ruta para que solo lo
     * abra quien tiene habilitada la pestaña de cotizaciones, y de aquí sigue a
     * la URL firmada de S3.
     */
    public function verAdjuntoCotizacion(Request $request, CotizacionCaso $cotizacion)
    {
        abort_unless($this->puedeVerAdjuntoCotizacion($request), 403);
        abort_unless($cotizacion->adjunto, 404);
        abort_unless(Almacenamiento::existe($cotizacion->adjunto), 404);

        return $this->abrirPdf($request, $cotizacion->adjunto);
    }

    /**
     * Regla de validación del PDF del paquete. El tope va en kilobytes, que es
     * la unidad que espera la regla 'max' de Laravel para archivos.
     *
     * @return array<int, string>
     */
    private function reglasPaquete(): array
    {
        return ['nullable', 'file', 'mimes:pdf', 'max:'.(self::PAQUETE_MAX_MB * 1024)];
    }

    /**
     * Mensajes de la validación del paquete, iguales al radicar y al modificar.
     *
     * @return array<string, string>
     */
    private function mensajesPaquete(): array
    {
        return [
            'paquete.max' => 'El paquete no puede superar '.self::PAQUETE_MAX_MB.' MB.',
            'paquete.mimes' => 'El paquete debe ser un archivo PDF.',
            'paquete.uploaded' => 'No se pudo subir el paquete: revise que no supere '.self::PAQUETE_MAX_MB.' MB.',
        ];
    }

    /**
     * Guarda el PDF del paquete si viene en la petición y devuelve su ruta.
     *
     * No borra el archivo anterior: el disco no participa de la transacción
     * de base de datos, así que si el guardado falla después, el PDF viejo ya
     * no existiría y la fila seguiría apuntando a él. El reemplazo se
     * confirma con limpiarPaquete() una vez que el update terminó bien.
     */
    private function guardarPaquete(Request $request, ?string $anterior, ?int $codrad, ?string $documento): ?string
    {
        $archivo = $request->file('paquete');

        if (! $archivo) {
            return $anterior;
        }

        return Almacenamiento::guardarComo($archivo, 'paquetes', Almacenamiento::nombreDocumento($codrad, $documento));
    }

    /**
     * Renombra el PDF de una radicación recién creada para incluir su
     * consecutivo.
     *
     * Al crear el caso el PDF ya está subido pero el consecutivo todavía no
     * existe, así que el archivo nace como 'rad-nuevo_...'. Aquí se corrige.
     *
     * Es un arreglo cosmético y no puede tumbar una radicación ya guardada: si
     * falla, se conserva el nombre original —que es válido y está bien
     * referenciado— y queda la advertencia en el log.
     */
    private function completarNombrePaquete(RadicarCaso $caso): void
    {
        if (! $caso->paquete || ! str_contains(basename($caso->paquete), 'rad-nuevo')) {
            return;
        }

        $anterior = $caso->paquete;
        $extension = pathinfo($anterior, PATHINFO_EXTENSION);
        $destino = 'paquetes/'.Almacenamiento::nombreDocumento($caso->codrad, $caso->Ndocumento)
            .($extension !== '' ? '.'.$extension : '');

        try {
            Almacenamiento::copiar($anterior, $destino);

            // Se escribe por el constructor de consultas y no con $caso->update():
            // así no se dispara el AuditoriaObserver ni se toca updated_at. Es el
            // mismo archivo con otro nombre, no un cambio hecho por el usuario, y
            // no tiene por qué aparecer en la bitácora.
            DB::table($caso->getTable())
                ->where('codrad', $caso->codrad)
                ->update(['paquete' => $destino]);
            $caso->paquete = $destino;
            $caso->syncOriginal();

            // El original se borra solo después de que la fila apunta a la copia.
            Almacenamiento::eliminar($anterior);
        } catch (\Throwable $e) {
            Log::warning('No se pudo renombrar el paquete con su consecutivo', [
                'codrad' => $caso->codrad,
                'ruta' => $anterior,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Borra del disco un PDF que dejó de estar referenciado, sin tocar el que
     * quedó vigente. Se usa tanto para confirmar un reemplazo como para
     * deshacer una subida cuyo guardado falló.
     */
    private function limpiarPaquete(?string $sobrante, ?string $vigente): void
    {
        if ($sobrante && $sobrante !== $vigente) {
            Almacenamiento::eliminar($sobrante);
        }
    }

    /**
     * Firma legible de las cotizaciones de un caso, para comparar el antes y
     * el después cuando se guardan en bloque.
     */
    private function firmaCotizaciones(int $codrad): string
    {
        $cots = CotizacionCaso::where('codrad', $codrad)
            ->orderBy('id')
            ->get(['id', 'tercero', 'valor', 'fecha_cotizacion', 'estado', 'observacion', 'adjunto']);

        if ($cots->isEmpty()) {
            return '—';
        }

        // La firma incluye TODOS los campos auditables y el id de la fila: si
        // solo comparara tercero y valor, cambiar la fecha, el estado, la
        // observación o el PDF adjunto pasaría sin registro, y reemplazar una
        // cotización por otra igual en tercero y valor tampoco se notaría.
        return $cots->map(function ($c) {
            $partes = [
                $c->tercero,
                '$'.number_format((float) $c->valor, 2, ',', '.'),
                optional($c->fecha_cotizacion)->format('Y-m-d') ?? '—',
                $c->estado ?: '—',
                $c->observacion ?: '—',
                $c->adjunto ? 'con adjunto' : 'sin adjunto',
            ];

            return '#'.$c->id.' '.implode(' · ', $partes);
        })->implode(' | ');
    }

    /**
     * Resolver los datos de un caso para mostrarlos en el historial.
     *
     * @return array<string, mixed>
     */
    private function casoDetalle(RadicarCaso $caso): array
    {
        $paciente = $caso->Ndocumento
            ? User::where('Numero_D', $caso->Ndocumento)->first()
            : null;
        $esp = $caso->Codesp ? Especialidad::where('espcodser', $caso->Codesp)->first() : null;
        $sub = $caso->codsubesp ? SubEspecialidad::where('cod_SubEspecialidad', $caso->codsubesp)->first() : null;
        $med = $caso->codMed ? User::find($caso->codMed) : null;
        $estado = $caso->estRad ? EstRadicado::find($caso->estRad) : null;

        // Fecha Recibido Serv. Manda la columna del caso, que es la que sella
        // el cambio de estado; si está vacía se busca en el último seguimiento
        // que la trae. Ese respaldo es por las radicaciones de antes: cuando
        // la fecha se digitaba a mano podía quedar solo en la foto del
        // seguimiento, y sin él se consultarían como si nunca hubieran sido
        // recibidas.
        $fechaRecibidoServ = $caso->fecreci ?? SeguimientoCaso::where('codrad', $caso->codrad)
            ->whereNotNull('fecreci')
            ->orderByDesc('id')
            ->value('fecreci');

        // Vencimiento Anestesia: mismo respaldo que Fecha Recibido Serv. Si la
        // columna del caso está vacía se toma del último seguimiento que sí lo
        // diligenció, para que la consulta no lo muestre en blanco.
        $vencAnestesia = $caso->venc_anestesia ?? SeguimientoCaso::where('codrad', $caso->codrad)
            ->whereNotNull('venc_anestesia')
            ->orderByDesc('id')
            ->value('venc_anestesia');

        $procs = CupsAnezado::where('codRadicado', (string) $caso->codrad)->get();
        $procedimientos = $procs->map(function ($p) {
            $cups = Cups::find($p->cusv_id);

            return [
                'cusv_id' => $p->cusv_id,
                'codigo' => $cups?->CodCupsHuv ?? (string) $p->cusv_id,
                'descripcion' => $cups?->Nombre ?? '',
                'encontrada' => (bool) $cups,
                'N_Autorizacion' => $p->N_Autorizacion,
            ];
        })->values();

        return [
            'codrad' => $caso->codrad,
            'paciente' => $paciente
                ? trim(implode(' ', array_filter([$paciente->name, $paciente->Apellido1, $paciente->apellido2])))
                : '—',
            'tipo_Docu' => $paciente?->tipo_Docu ?? '',
            'Ndocumento' => $caso->Ndocumento,
            'ambito' => $caso->ambito ?? RadicarCaso::AMBULATORIO,
            'telefonos' => $paciente
                ? trim(implode(' / ', array_filter([$paciente->Telefono1, $paciente->telefono2])))
                : '',
            // Las radicaciones anteriores al campo no tienen servicio.
            'servicio' => $caso->codservicio
                ? (Serasignado::withoutGlobalScope('sede')->whereKey($caso->codservicio)->value('nombre') ?? '—')
                : '—',
            'eps' => $paciente?->Eps ?? '',
            'convenio' => $caso->convenio
                ? (Convenio::where('nit_Convenio', $caso->convenio)->value('nombre') ?? $caso->convenio)
                : '',
            'especialidad' => $esp?->Nombre ?? ($caso->Codesp ?? '—'),
            'subespecialidad' => $sub?->Nombre ?? ($caso->codsubesp ?? '—'),
            'medico' => $med
                ? trim(implode(' ', array_filter([$med->name, $med->Apellido1, $med->apellido2])))
                : '—',
            'fechaRecibido' => optional($caso->created_at)->format('Y-m-d'),
            'estadoActual' => $estado?->Nombre ?? '—',
            'copago' => (bool) $caso->copago,
            'valorCopago' => $caso->valor_copago,
            'maos' => (bool) $caso->maos,
            'paquete' => $caso->paquete ? basename($caso->paquete) : null,
            // Se sirve por la ruta protegida, no por la URL pública del disco.
            'paqueteUrl' => self::urlPaquete($caso->paquete, $caso->codrad),
            // Valores crudos para el modal de Modificar Radicado.
            'codMed' => $caso->codMed,
            // Especialidad (código espcodser) para el select de Modificar Radicado.
            'Codesp' => $caso->Codesp,
            // Valor crudo para el select de Modificar Radicado.
            'codservicio' => $caso->codservicio !== null ? (string) $caso->codservicio : null,
            // Si el servicio del caso ya no está activo, el select no lo trae en
            // su lista: se envía para poder mostrarlo como opción.
            'servicioInactivo' => $caso->codservicio !== null
                && ! Serasignado::withoutGlobalScope('sede')->whereKey($caso->codservicio)->where('estado', true)->exists(),
            'estRad' => $caso->estRad,
            // Convenio (nit_Convenio) y sus opciones para el select de
            // Modificar Radicado.
            'codConvenio' => $caso->convenio,
            'conveniosDisponibles' => $this->conveniosParaModificar($caso, $paciente?->Eps),
            // Se formatean aquí: el casteo 'date:Y-m-d' solo aplica cuando se
            // serializa el modelo entero. Al meter el Carbon suelto en este
            // arreglo saldría como 2026-07-30T00:00:00.000000Z, que además
            // deja vacío el <input type="date"> de Modificar Radicado.
            //
            // 'fecreci' es la Fecha Recibido Serv: la sella sola la radicación
            // el día en que su Estado Actual pasa a uno que lleve la palabra
            // "Recibido". No confundirla con 'fechaRecibido' (created_at), la
            // fecha de radicación. Vacía significa que el servicio todavía no
            // ha recibido la radicación.
            'fecreci' => optional($fechaRecibidoServ)->format('Y-m-d'),
            'entregaProg' => optional($caso->fentregapro)->format('Y-m-d'),
            'fechaAutorizacion' => optional($caso->fecAutorizacion)->format('Y-m-d'),
            'vencimientoAut' => optional($caso->fechavenautorizacion)->format('Y-m-d'),
            'ObservacionTFX' => $caso->ObservacionTFX,
            // Vencimiento Anestesia: se diligencia desde Aplicar
            // Modificaciones y se consulta aquí junto al resto del caso.
            'vencAnestesia' => optional($vencAnestesia)->format('Y-m-d'),
            // Acumulado de Observaciones CCX. Viaja completo porque la vista
            // lo muestra en modo lectura: es lo único que se puede hacer con
            // lo ya registrado.
            'ObservacionCCX' => $caso->ObservacionCCX,
            // Acumulado de Observaciones de la Revisión Clínica Hemodinamia.
            'obsRevisionHemo' => $caso->obs_revision_hemo,
            // Observaciones de programación ya registradas, por grilla: las
            // muestran en solo lectura los formularios completo, Hemo,
            // Cvascular y Endo.
            'obsPrg' => [
                'cirugia' => $this->observacionesPrgDelCaso($caso->codrad, 'cirugia'),
                'hemo' => $this->observacionesPrgDelCaso($caso->codrad, 'hemo'),
                'cvascular' => $this->observacionesPrgDelCaso($caso->codrad, 'cvascular'),
                'endo' => $this->observacionesPrgDelCaso($caso->codrad, 'endo'),
            ],
            'procedimientos' => $procedimientos,
            'autorizaciones' => $procs->pluck('N_Autorizacion')->filter()->values(),
            'cotizaciones' => $this->cotizacionesDeCaso($caso->codrad),
        ];
    }

    /**
     * Cotizaciones registradas de una radicación, listas para la vista.
     *
     * @return array<int, array<string, mixed>>
     */
    private function cotizacionesDeCaso(int $codrad): array
    {
        return CotizacionCaso::where('codrad', $codrad)
            ->orderBy('id')
            ->get()
            ->map(fn (CotizacionCaso $cot) => [
                'id' => $cot->id,
                'tercero' => $cot->tercero,
                'estado' => $cot->estado ?? '',
                'fecha_cotizacion' => optional($cot->fecha_cotizacion)->format('Y-m-d'),
                'valor' => (string) $cot->valor,
                'observacion' => $cot->observacion ?? '',
                'adjunto_url' => $cot->adjunto
                    ? route('tools.radicar-solicitud.cotizacion-adjunto', $cot->id)
                    : null,
            ])
            ->values()
            ->all();
    }

    /**
     * Guardar (crear/editar/eliminar en bloque) las cotizaciones de una
     * radicación. Solo para los roles habilitados en la sub-vista
     * radicar-solicitud-cotizaciones del Gestor de Permisos.
     */
    public function guardarCotizaciones(Request $request, RadicarCaso $caso): JsonResponse
    {
        abort_unless($this->puedeGestionarCotizaciones($request), 403);

        $data = $request->validate([
            'cotizaciones' => ['required', 'array', 'min:1'],
            'cotizaciones.*.id' => ['nullable', 'integer'],
            'cotizaciones.*.tercero' => ['required', 'string', 'max:200'],
            'cotizaciones.*.estado' => ['nullable', 'string', 'max:5'],
            'cotizaciones.*.fecha_cotizacion' => ['required', 'date'],
            'cotizaciones.*.valor' => ['required', 'numeric', 'min:0'],
            'cotizaciones.*.observacion' => ['nullable', 'string', 'max:1200'],
            'cotizaciones.*.adjunto' => ['nullable', 'file', 'mimes:pdf', 'max:10240'],
        ], [
            'cotizaciones.*.tercero.required' => 'El tercero o proveedor es obligatorio.',
            'cotizaciones.*.valor.required' => 'El valor de la cotización es obligatorio.',
            'cotizaciones.*.adjunto.mimes' => 'El adjunto debe ser un archivo PDF.',
        ]);

        $existentes = CotizacionCaso::where('codrad', $caso->codrad)->get()->keyBy('id');
        $conservados = [];
        $cotizacionesAntes = $this->firmaCotizaciones($caso->codrad);

        foreach ($data['cotizaciones'] as $i => $fila) {
            $id = $fila['id'] ?? null;
            $cot = $id && $existentes->has((int) $id)
                ? $existentes->get((int) $id)
                : new CotizacionCaso([
                    'codrad' => $caso->codrad,
                    'user_id' => $request->user()?->id,
                ]);

            $cot->fill([
                'tercero' => $fila['tercero'],
                'estado' => $fila['estado'] ?? null,
                'fecha_cotizacion' => $fila['fecha_cotizacion'],
                'valor' => $fila['valor'],
                'observacion' => $fila['observacion'] ?? null,
            ]);

            // Adjuntar / reemplazar el PDF de la cotización.
            if ($archivo = $request->file("cotizaciones.{$i}.adjunto")) {
                if ($cot->adjunto) {
                    Almacenamiento::eliminar($cot->adjunto);
                }
                $cot->adjunto = Almacenamiento::guardarComo(
                    $archivo,
                    'cotizaciones',
                    Almacenamiento::nombreDocumento($caso->codrad, $caso->Ndocumento),
                );
            }

            $cot->save();
            $conservados[] = $cot->id;
        }

        // Filas eliminadas en la edición: se borran junto con su PDF.
        foreach ($existentes as $cot) {
            if (! in_array($cot->id, $conservados, true)) {
                if ($cot->adjunto) {
                    Almacenamiento::eliminar($cot->adjunto);
                }
                $cot->delete();
            }
        }

        $cotizacionesDespues = $this->firmaCotizaciones($caso->codrad);
        if ($cotizacionesAntes !== $cotizacionesDespues) {
            $this->registrarEvento(
                $caso->codrad,
                $request,
                'cotizacion',
                'Cotizaciones',
                $cotizacionesAntes,
                $cotizacionesDespues,
            );
        }

        return response()->json([
            'ok' => true,
            'cotizaciones' => $this->cotizacionesDeCaso($caso->codrad),
        ]);
    }
}
