import type { UbicacionFirma } from '@/components/UbicadorFirmaPdf';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { Textarea } from '@/components/ui/textarea';
import { usePermisosVista } from '@/hooks/use-permisos-vista';
import AppLayout from '@/layouts/app-layout';
import { copiarTexto } from '@/lib/copiar-texto';
import { camposParaRol, esRolPaciente, permiteSobreUsuario } from '@/lib/roles';
import { dashboard } from '@/routes';
import { type BreadcrumbItem, type SharedData } from '@/types';
import { Head, router, useForm, usePage } from '@inertiajs/react';
import {
    AlertTriangle,
    Archive,
    ArchiveRestore,
    ArrowDown,
    ArrowUp,
    ArrowUpDown,
    BarChart3,
    CalendarClock,
    CalendarDays,
    CheckCircle2,
    ChevronDown,
    ChevronLeft,
    ChevronRight,
    ExternalLink,
    Eye,
    FilePlus2,
    FileSpreadsheet,
    FileText,
    History,
    Hospital,
    ListChecks,
    ListFilter,
    LoaderCircle,
    Lock,
    MapPin,
    PackageX,
    Pencil,
    Plus,
    QrCode,
    RefreshCw,
    Save,
    Search,
    Trash2,
    Upload,
    UserPlus,
    X,
} from 'lucide-react';
import {
    FormEvent,
    ReactNode,
    Suspense,
    lazy,
    useEffect,
    useMemo,
    useRef,
    useState,
} from 'react';

// Señalar la firma sobre la página trae consigo pdf.js, que pesa. Se carga
// solo cuando hace falta —paquetes escaneados— y no en cada visita a la vista.
const UbicadorFirmaPdf = lazy(() => import('@/components/UbicadorFirmaPdf'));

interface Option {
    id: number;
    Nombre: string;
}

interface EspecialidadOpt {
    id: number;
    espcodser: string | null;
    Nombre: string;
}

interface SubEspecialidadOpt {
    id: number;
    cod_SubEspecialidad: string | null;
    Nombre: string;
    codespcodser: string;
}

interface MedicoOpt {
    id: number;
    name: string;
    Apellido1: string | null;
    apellido2: string | null;
}

interface CupsOpt {
    id: number;
    CodCupsHuv: string | null;
    Nombre: string;
    descrip_Normativa: string | null;
    tipofactor: string | null;
}

interface CasoListaRow {
    codrad: number;
    ambito: Ambito;
    // Hospitalaria en Solicitud Cotización: va de primera y en negrilla.
    urgente: boolean;
    fecha: string | null;
    paciente: string;
    documento: string | null;
    eps: string;
    // Códigos CUPS & procedimientos registrados en el caso.
    procedimientos: { codigo: string; descripcion: string }[];
    convenio: string;
    // Nombre del servicio asignado ('—' si la radicación no tiene).
    servicio: string;
    estado: string;
    // PDF del paquete; null si la radicación todavía no tiene.
    paqueteUrl: string | null;
    // PDFs de los conceptos cotizados. Llega vacío para los roles que no
    // pueden ver las cotizaciones.
    cotizaciones: { id: number; tercero: string; url: string }[];
}

interface CotizacionServidor {
    id: number;
    tercero: string;
    estado: string;
    fecha_cotizacion: string;
    valor: string;
    observacion: string;
    adjunto_url: string | null;
}

interface CotizacionItem {
    id: number | null;
    tercero: string;
    estado: string;
    fecha_cotizacion: string;
    valor: string;
    observacion: string;
    adjunto_url: string | null;
    file: File | null;
}

interface ProgramadoRow {
    ambito: Ambito;
    id: number;
    codrad: number;
    paciente: string;
    documento: string;
    // Teléfonos del paciente ('—' si no tiene).
    telefonos: string;
    especialidad: string;
    medico: string;
    especialista: string;
    fechaProgramacion: string | null;
    // Valores crudos de la fila, para el formulario de edición: el input
    // datetime-local y el selector de especialista no trabajan con el texto
    // que se muestra en la grilla.
    fechaProgramacionInput: string | null;
    especialistaId: number | null;
    // Quirófano donde se atenderá ('—' si no se indicó).
    quirofano: string;
    quirofanoId: number | null;
    paqueteUrl: string | null;
    cotizaciones: { id: number; tercero: string; url: string }[];
    // Estado de las columnas Firma Anestesia, Firma Prof y Firma Paciente.
    // Siempre vienen las tres llaves, firmadas o no.
    firmas: Record<TipoFirma, EstadoFirma>;
    observaciones: string;
    // OB TFX y Observaciones CCX de la RADICACIÓN (las de la programación van
    // en 'observaciones'). Solo se usan al exportar a Excel.
    observacionTfx: string | null;
    observacionCcxCaso: string | null;
}

/** Las firmas del consentimiento informado que se piden desde la grilla. */
type TipoFirma = 'anestesia' | 'profesional' | 'paciente';

/** Cómo va una firma en el Excel de la grilla, donde no caben los botones. */
const textoFirmaExcel = (f: EstadoFirma | undefined): string =>
    f?.estado === 'firmada'
        ? `${f.nombre ?? ''}${f.documento ? ` — ${f.documento}` : ''}${
              f.firmadoAt ? ` (${f.firmadoAt})` : ''
          }`.trim()
        : f?.estado === 'pendiente'
          ? 'Esperando firma'
          : 'Sin firmar';

/**
 * Cómo va una de esas firmas: sin pedir (estado null), con un turno abierto
 * esperando a que firmen, o ya firmada.
 */
interface EstadoFirma {
    estado: 'pendiente' | 'firmada' | null;
    nombre: string | null;
    documento: string | null;
    firmadoAt: string | null;
    /**
     * Si la firma ya está escrita dentro del PDF. Firmar y entrar al documento
     * son dos pasos: el profesional firma desde su celular y el paquete lo
     * rehace el navegador de quien mostró el QR.
     */
    estampada: boolean;
}

/**
 * Título de cada columna de firma, a quién le toca, con qué permiso y bajo
 * qué llave se ordena. Van en este orden en la grilla, antes de Cotización.
 *
 * 'permiso' es la sub-vista de la grilla de cirugía; las otras tres llevan
 * la grilla pegada al final ('-hemo', '-cvascular', '-endo'), que es como
 * se asignan por separado en el Gestor de Permisos.
 */
const FIRMAS: {
    tipo: TipoFirma;
    col: ColProgramados;
    columna: string;
    quien: string;
    permiso: string;
}[] = [
    {
        tipo: 'anestesia',
        col: 'firmaAnestesia',
        columna: 'Firma Anestesia',
        quien: 'anestesiólogo responsable del procedimiento anestésico',
        permiso: 'radicar-solicitud-firma-anestesia',
    },
    {
        tipo: 'profesional',
        col: 'firmaProfesional',
        columna: 'Firma Prof',
        quien: 'profesional que realiza el procedimiento',
        permiso: 'radicar-solicitud-firma-profesional',
    },
    {
        tipo: 'paciente',
        col: 'firmaPaciente',
        columna: 'Firma Paciente',
        quien: 'paciente',
        permiso: 'radicar-solicitud-firma-paciente',
    },
];

/** Fila del modal "Rad sin Paquetes": radicación ambulatoria sin PDF. */
interface SinPaqueteRow {
    codrad: number;
    paciente: string;
    tipoDocumento: string;
    documento: string;
    eps: string;
    telefonos: string;
    especialidad: string;
    // 'AAAA-MM-DD HH:mm'.
    fechaRadicacion: string | null;
    radicadoPor: string;
    // El servidor solo manda casos sin paquete (null); se llena al subirlo
    // desde la grilla, para verlo sin recargar.
    paqueteUrl: string | null;
}

/**
 * Fila del modal "Radicaciones desactivadas": una radicación que se desactivó
 * con el botón "Borrar caso", con la fecha y hora de la baja, quién la hizo y
 * el motivo que escribió.
 */
interface DesactivadaRow {
    codrad: number;
    // El consecutivo como se muestra: '15' o '2H' en los hospitalarios.
    radicado: string;
    ambito: string;
    paciente: string;
    tipoDocumento: string;
    documento: string;
    eps: string;
    telefonos: string;
    especialidad: string;
    servicio: string;
    estado: string;
    // 'AAAA-MM-DD HH:mm'.
    fechaRadicacion: string | null;
    desactivadoEn: string | null;
    desactivadoPor: string;
    motivo: string;
}

/**
 * Fila del modal "Seguimiento Radicados": un tramo de la vida de una
 * radicación en un estado. Las filas cerradas corresponden a un cambio de
 * Estado Actual; la fila con enCurso=true es el tiempo que la radicación lleva
 * en el estado en que está ahora (no existe cuando ese estado cierra el
 * proceso: los que empiezan por "Operado" o llevan "fallecido").
 */
interface SeguimientoRow {
    codrad: number;
    // El consecutivo como se muestra: '15' o '2H' en los hospitalarios.
    radicado: string;
    paciente: string;
    documento: string;
    especialidad: string;
    servicio: string;
    // Estado en el que estuvo durante el tramo.
    estadoAnterior: string;
    // Estado al que pasó; '—' en el tramo que sigue abierto.
    estadoNuevo: string;
    // Hito del traslado al servicio que sella este cambio ('Entregado al
    // servicio', 'Recibido por el servicio') o '—' si no sella ninguno.
    hito: string;
    // 'AAAA-MM-DD HH:mm'. inicio = cuándo entró al estado (al radicar, en el
    // primer tramo); fechaCambio = cuándo salió (null si sigue en él).
    inicio: string | null;
    fechaCambio: string | null;
    usuario: string;
    // Texto legible ('3 d 4 h') y los minutos crudos, para ordenar y sumar.
    duracion: string;
    duracionMinutos: number | null;
    enCurso: boolean;
    // OB TFX y Observaciones CCX acumuladas de la radicación: son del caso, así
    // que se repiten en todos sus tramos. Solo se usan al exportar a Excel.
    observacionTfx: string | null;
    observacionCcxCaso: string | null;
}

/** Aviso de la búsqueda del Historial cuando el caso está desactivado. */
interface AvisoDesactivado {
    codrad: number;
    desactivadoEn: string | null;
    desactivadoPor: string;
    motivo: string;
}

interface SubEspecialidadFiltroOpt {
    cod_SubEspecialidad: string | null;
    Nombre: string;
    // Especialidades (espcodser) con las que la subespecialidad aparece en los
    // casos. Encadena el filtro de INFORMES; codespcodser del catálogo no
    // sirve para eso porque no coincide con ninguna especialidad.
    especialidades: string[];
}

/**
 * ¿El nombre de un estado dice que la radicación se entregó al servicio?
 *
 * Basta con que lleve la palabra "entregado", sin importar el resto del
 * texto. Misma regla que RadicarCaso::esEstadoEntregado() en el servidor, que
 * es quien manda: aquí solo sirve para adelantar en la vista la fecha que va a
 * quedar guardada.
 */
const esEstadoEntregado = (nombre: string | null | undefined) =>
    (nombre ?? '')
        .normalize('NFD')
        .replace(/[̀-ͯ]/g, '')
        .trim()
        .toLowerCase()
        .includes('entregado');

/**
 * ¿El nombre de un estado dice que el servicio recibió la radicación?
 *
 * Misma idea que esEstadoEntregado() con la palabra "recibido". Espeja
 * RadicarCaso::esEstadoRecibido() en el servidor, que es quien sella la Fecha
 * Recibido Serv; aquí solo sirve para adelantar en la vista la fecha que va a
 * quedar guardada.
 */
const esEstadoRecibido = (nombre: string | null | undefined) =>
    (nombre ?? '')
        .normalize('NFD')
        .replace(/[̀-ͯ]/g, '')
        .trim()
        .toLowerCase()
        .includes('recibido');

// ¿La subespecialidad aparece en casos de esa especialidad? Sin distinguir
// mayúsculas, igual que la base al filtrar.
const subDeEspecialidad = (s: SubEspecialidadFiltroOpt, especialidad: string) =>
    s.especialidades.some(
        (e) => e.toLowerCase() === especialidad.toLowerCase(),
    );

interface PageProps {
    especialidades: EspecialidadOpt[];
    subespecialidades: SubEspecialidadOpt[];
    medicos: MedicoOpt[];
    estados: Option[];
    estadosSecundarios: Option[];
    tiposDocumento: Option[];
    epsList: Option[];
    rolesList: Option[];
    especialidadesFiltro: { espcodser: string | null; Nombre: string }[];
    subespecialidadesFiltro: SubEspecialidadFiltroOpt[];
    // Catálogo completo de estados, solo para el filtro de INFORMES: esa
    // grilla muestra todas las radicaciones sin importar el estado, así que su
    // filtro no puede quedar recortado a los estados del rol.
    estadosFiltro: Option[];
    defaultEstadoId: number | null;
    // Tamaño máximo del PDF del paquete, en MB.
    paqueteMaxMb: number;
    // Tope del motivo de desactivar / activar una radicación (lo valida igual
    // el servidor; es el largo que la bitácora guarda sin recortar).
    motivoMaxLargo: number;
    // Servicios activos de la sede activa (campo Servicio Asignado).
    servicios: { codigo: number; nombre: string }[];
    // Quirófanos activos (Gestión Quirófanos QX) para la programación.
    quirofanos: { id: number; nombre: string }[];
    today: string;
    puedeGestionarCotizaciones: boolean;
    muestraGrillaCasos: boolean;
    casosLista: CasoListaRow[];
    // Filtros de la grilla del Historial que aplicó el servidor.
    casosListaFiltros: {
        desde: string;
        hasta: string;
        servicio: string;
        ambito: string;
        especialidad: string;
        medico: string;
    };
    casosListaTope: number;
    casosListaTruncada: boolean;
    // Servicios de la sede (también los inactivos) para filtrar la grilla.
    serviciosFiltro: { codigo: number; nombre: string; estado: boolean }[];
}

interface PacienteInfo {
    tipo_Docu: string;
    nombre: string;
    telefonos: string;
    eps: string;
}

interface ConvenioOpt {
    id: number;
    nit_Convenio: string;
    nombre: string;
    regimen: string;
    tarifa: string;
}

interface ProcDetalle {
    cusv_id: number;
    codigo: string;
    descripcion: string;
    encontrada: boolean;
    N_Autorizacion: string | null;
}

interface CasoDetalle {
    ambito: Ambito;
    codrad: number;
    paciente: string;
    tipo_Docu: string;
    Ndocumento: string;
    telefonos: string;
    // Servicio asignado ('—' en radicaciones anteriores al campo).
    servicio: string;
    eps: string;
    convenio: string;
    especialidad: string;
    subespecialidad: string;
    medico: string;
    fechaRecibido: string | null;
    estadoActual: string;
    copago: boolean;
    valorCopago: string | number | null;
    maos: boolean;
    paquete: string | null;
    paqueteUrl: string | null;
    // Acumulado de Observaciones de la Revisión Clínica Hemodinamia.
    obsRevisionHemo?: string | null;
    // Observaciones de programación ya registradas, por grilla.
    obsPrg?: {
        cirugia: string | null;
        hemo: string | null;
        cvascular: string | null;
        endo: string | null;
    };
    codMed: string | null;
    // Especialidad (código espcodser) para el select de Modificar Radicado.
    Codesp: string | null;
    codservicio: string | null;
    servicioInactivo: boolean;
    // Convenio (nit_Convenio) y opciones para el select de Modificar Radicado.
    codConvenio?: string | null;
    conveniosDisponibles?: ConvenioOpt[];
    estRad: string | null;
    fecreci: string | null;
    entregaProg: string | null;
    fechaAutorizacion: string | null;
    vencimientoAut: string | null;
    vencAnestesia: string | null;
    ObservacionTFX: string | null;
    // Acumulado de Observaciones CCX. Solo se lee: lo registrado no se puede
    // modificar ni borrar, únicamente anexarle texto nuevo.
    ObservacionCCX: string | null;
    procedimientos: ProcDetalle[];
    autorizaciones: string[];
    cotizaciones: CotizacionServidor[];
}

interface InformeRow {
    ambito: Ambito;
    // Cadena porque una fila puede venir de la bitácora (T), de un
    // seguimiento (S) o de la radicación sin movimientos (C).
    id: string;
    codrad: number;
    tipo: string;
    campo: string;
    anterior: string;
    nuevo: string;
    documento: string;
    paciente: string;
    fechaRecibido: string | null;
    estado: string;
    copago: boolean;
    valorCopago: string | number | null;
    maos: boolean;
    paqueteUrl: string | null;
    medico: string;
    especialidad: string;
    motivo: string;
    subespecialidad: string;
    fechaRecibidoDev: string | null;
    vencAnestesia: string | null;
    observacion: string | null;
    estadoQx: string;
    usuario: string;
    modificadoEn: string | null;
    // Resto de la radicación: el informe la muestra completa.
    telefonos: string;
    eps: string;
    convenio: string;
    entregaProg: string | null;
    fechaAutorizacion: string | null;
    vencimientoAut: string | null;
    observacionTfx: string | null;
    // Acumulado de Observaciones CCX del caso, distinto de 'observacion', que
    // es el tramo anexado en cada seguimiento.
    observacionCcxCaso: string | null;
    cups: string[];
    autorizacionesCups: string[];
    // PDFs de los conceptos cotizados del caso. Se repiten en todas las filas
    // del mismo caso, igual que el estado o el paquete.
    cotizaciones: { id: number; tercero: string; url: string }[];
    // Fecha y Hora Prog. de cada cirugía programada del caso, la más reciente
    // primero. Vacío si nunca se programó.
    fechasProgramacion: string[];
    // Solo CONSULTA GENERAL: las mismas programaciones con su tipo (el Estado
    // QX con que se programó).
    programaciones?: { fecha: string; tipo: TipoProgramados }[];
}

type ProcRow = { cusv_id: string; N_Autorizacion: string };

type RadicarForm = {
    codservicio: string;
    Codesp: string;
    codsubesp: string;
    codMed: string;
    Ndocumento: string;
    convenio: string;
    estRad: string;
    copago: boolean;
    valor_copago: string;
    paquete: File | null;
    estcod: string;
    fecAutorizacion: string;
    fechavenautorizacion: string;
    ObservacionTFX: string;
    ObservacionCCX: string;
    procedimientos: ProcRow[];
};

/**
 * Ámbito de la radicación: ambulatorio (Nueva Radicación) u hospitalario
 * (Radicado Hospitalario, extrema prioridad).
 */
type Ambito = 'ambulatorio' | 'hospitalario';

const AMBITOS: { clave: Ambito; nombre: string }[] = [
    { clave: 'ambulatorio', nombre: 'Ambulatorio' },
    { clave: 'hospitalario', nombre: 'Hospitalario' },
];

const nombreAmbito = (a: Ambito | undefined) =>
    a === 'hospitalario' ? 'Hospitalario' : 'Ambulatorio';

/**
 * Clase de una fila (<tr>) según su ámbito: las hospitalarias con todo su
 * texto en rojo encendido, para que se tramiten de inmediato; las urgentes
 * (hospitalarias en Solicitud Cotización) además en negrilla y con fondo
 * rojizo. Se fuerza sobre las celdas porque cada una trae su propio color.
 */
const claseFilaAmbito = (a: Ambito | undefined, urgente = false) =>
    a !== 'hospitalario'
        ? ''
        : urgente
          ? 'bg-red-50 dark:bg-red-950/40 [&>td]:font-bold! [&>td]:text-red-600! dark:[&>td]:text-red-400!'
          : '[&>td]:font-medium! [&>td]:text-red-600! dark:[&>td]:text-red-400!';

/** Etiqueta del ámbito para las grillas y el detalle. */
function AmbitoBadge({ ambito }: { ambito: Ambito | undefined }) {
    return ambito === 'hospitalario' ? (
        <span className="inline-flex items-center rounded-full bg-red-600 px-2 py-0.5 text-[10px] font-bold tracking-wide whitespace-nowrap text-white uppercase">
            Hospitalario
        </span>
    ) : (
        <span className="inline-flex items-center rounded-full bg-muted px-2 py-0.5 text-[10px] font-semibold tracking-wide whitespace-nowrap text-muted-foreground uppercase">
            Ambulatorio
        </span>
    );
}

/** Pestañas de la vista, en el orden en que se muestran. */
const PESTANAS = [
    'nueva',
    'hospitalario',
    'historial',
    'informes',
    'consultas',
    'consulta-general',
] as const;
type Pestana = (typeof PESTANAS)[number];

const breadcrumbs: BreadcrumbItem[] = [
    { title: 'Inicio', href: dashboard().url },
    { title: 'Radicar Solicitud', href: '/tools/radicar-solicitud' },
];

const BRAND = '#2d3e83';

const EMPTY_USUARIO = {
    name: '',
    rol: 'paciente',
    Apellido1: '',
    apellido2: '',
    tipo_Docu: '',
    Numero_D: '',
    email: '',
    Telefono1: '',
    telefono2: '',
    Direccion: '',
    Eps: '',
    codesp: '',
    password: '',
    password_confirmation: '',
};

const EMPTY_ESPECIALIDAD = {
    espcodser: '',
    codminsal: '',
    Nombre: '',
    Observacion: '',
};

const EMPTY_SEG = {
    // Estado actual del caso: el mismo campo de Nueva Radicación.
    estRad: '',
    maos: false,
    // Estado QX: se guarda en codestsecundario (catálogo EstRadisecundario).
    codestsecundario: '',
    codsubesp: '',
    // "Fecha Recibido Serv" no viaja en el formulario: la sella el servidor
    // cuando el Estado Actual pasa a uno con la palabra "Recibido" y no se
    // puede alterar (ver fechaRecibidoServ, más abajo).
    venc_anestesia: '',
    ObservacionCCX: '',
    // Programación de cirugía: solo se diligencia cuando el Estado QX es
    // "Programados". Se guardan en su propia tabla (programacion_caso), no en
    // el caso ni en el seguimiento. El especialista se escoge del banco de
    // médicos, así que aquí va su id.
    fecha_programacion: '',
    especialista_medico_id: '',
    // Quirófano (catálogo quirofanoQx) donde se atenderá: va su id.
    quirofano_id: '',
    observaciones_prg: '',
};

/**
 * ¿El nombre de un Estado QX corresponde a "Programados"? Se compara sin
 * tildes, sin mayúsculas y por prefijo, para que active los campos de
 * programación tanto con "Programado" como con "Programados", sin depender de
 * un id fijo del catálogo.
 */
/**
 * ¿El nombre de un Estado QX es "Revisión Clínica Hemodinamia"? Sin tildes,
 * mayúsculas ni espacios, igual que en el servidor.
 */
function esEstadoRevisionHemo(nombre: string | null | undefined): boolean {
    const n = (nombre ?? '')
        .normalize('NFD')
        .replace(/[̀-ͯ]/g, '')
        .toLowerCase()
        .replace(/\s+/g, '');

    return n.includes('revision') && n.includes('hemodinamia');
}

function esEstadoProgramado(nombre: string | null | undefined): boolean {
    return (nombre ?? '')
        .normalize('NFD')
        .replace(/[̀-ͯ]/g, '')
        .trim()
        .toLowerCase()
        .startsWith('programad');
}

const HORAS_24 = Array.from({ length: 24 }, (_, i) =>
    String(i).padStart(2, '0'),
);
const MINUTOS_60 = Array.from({ length: 60 }, (_, i) =>
    String(i).padStart(2, '0'),
);
const DIAS_SEMANA = ['DO', 'LU', 'MA', 'MI', 'JU', 'VI', 'SA'];

/** Fecha local como "aaaa-mm-dd" (sin pasar por UTC, que cambia el día). */
function isoLocal(d: Date): string {
    return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
}

/**
 * Fecha y Hora de Programación con hora militar (00 a 23).
 *
 * Replica el control nativo datetime-local —un solo campo y, al abrirlo, el
 * calendario con las columnas de hora y minutos al lado—, porque el nativo
 * muestra la hora en a. m./p. m. según la configuración regional del equipo y
 * no se puede forzar a 24 h.
 *
 * Maneja el mismo valor que datetime-local ("aaaa-mm-ddTHH:mm"), así que el
 * servidor recibe lo de siempre. Como el nativo, mientras falte la fecha o la
 * hora entrega '' (sin valor).
 */
function FechaHora24({
    value,
    onChange,
}: {
    value: string;
    onChange: (valor: string) => void;
}) {
    const partir = (v: string) => {
        const m = /^(\d{4}-\d{2}-\d{2})T(\d{2}):(\d{2})/.exec(v);
        return m
            ? { fecha: m[1], hora: m[2], min: m[3] }
            : { fecha: '', hora: '', min: '' };
    };

    const [partes, setPartes] = useState(() => partir(value));
    const [abierto, setAbierto] = useState(false);
    const [mes, setMes] = useState(() => {
        const base = partes.fecha
            ? new Date(`${partes.fecha}T00:00`)
            : new Date();
        return new Date(base.getFullYear(), base.getMonth(), 1);
    });
    const [pos, setPos] = useState({ top: 0, left: 0 });
    const campo = useRef<HTMLButtonElement>(null);
    const panel = useRef<HTMLDivElement>(null);
    const colHoras = useRef<HTMLDivElement>(null);
    const colMinutos = useRef<HTMLDivElement>(null);

    // Cambio desde afuera: se carga el valor; si llega vacío y aquí había una
    // fecha completa, es que el formulario se limpió después de guardar.
    useEffect(() => {
        if (value) {
            setPartes(partir(value));
        } else {
            setPartes((prev) =>
                prev.fecha && prev.hora && prev.min
                    ? { fecha: '', hora: '', min: '' }
                    : prev,
            );
        }
    }, [value]);

    const actualizar = (sig: typeof partes) => {
        setPartes(sig);
        onChange(
            sig.fecha && sig.hora && sig.min
                ? `${sig.fecha}T${sig.hora}:${sig.min}`
                : '',
        );
    };

    // El panel va con posición fija para que no lo recorte el borde de la
    // tarjeta; se ubica bajo el campo o encima si abajo no cabe.
    const ubicar = () => {
        const r = campo.current?.getBoundingClientRect();
        if (!r) return;
        const alto = 300;
        const top =
            r.bottom + 4 + alto > window.innerHeight && r.top > alto
                ? r.top - alto - 4
                : r.bottom + 4;
        setPos({ top, left: Math.min(r.left, window.innerWidth - 340) });
    };

    useEffect(() => {
        if (!abierto) return;

        ubicar();
        // Lo escogido queda a la vista en las columnas, como en el nativo.
        colHoras.current
            ?.querySelector('[data-activo="true"]')
            ?.scrollIntoView({ block: 'start' });
        colMinutos.current
            ?.querySelector('[data-activo="true"]')
            ?.scrollIntoView({ block: 'start' });

        const fuera = (e: MouseEvent) => {
            const t = e.target as Node;
            if (!panel.current?.contains(t) && !campo.current?.contains(t)) {
                setAbierto(false);
            }
        };
        const tecla = (e: KeyboardEvent) => {
            if (e.key === 'Escape') setAbierto(false);
        };
        document.addEventListener('mousedown', fuera);
        document.addEventListener('keydown', tecla);
        window.addEventListener('scroll', ubicar, true);
        window.addEventListener('resize', ubicar);

        return () => {
            document.removeEventListener('mousedown', fuera);
            document.removeEventListener('keydown', tecla);
            window.removeEventListener('scroll', ubicar, true);
            window.removeEventListener('resize', ubicar);
        };
    }, [abierto]);

    // Días del mes en semanas de domingo a sábado, con los del mes anterior y
    // siguiente para completar las 6 filas.
    const primero = new Date(mes.getFullYear(), mes.getMonth(), 1);
    const dias = Array.from(
        { length: 42 },
        (_, i) =>
            new Date(
                mes.getFullYear(),
                mes.getMonth(),
                1 - primero.getDay() + i,
            ),
    );
    const hoy = isoLocal(new Date());
    const tituloMes = mes.toLocaleDateString('es-CO', {
        month: 'long',
        year: 'numeric',
    });

    const texto = partes.fecha
        ? `${partes.fecha.slice(8, 10)}/${partes.fecha.slice(5, 7)}/${partes.fecha.slice(0, 4)}`
        : 'dd/mm/aaaa';
    const hora = `${partes.hora || '--'}:${partes.min || '--'}`;

    return (
        <>
            <button
                ref={campo}
                type="button"
                onClick={() => setAbierto((v) => !v)}
                className="flex h-9 w-full min-w-0 items-center justify-between rounded-md border border-input bg-transparent px-3 py-1 text-left text-base shadow-xs transition-[color,box-shadow] outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50 md:text-sm dark:bg-input/30"
            >
                <span
                    className={
                        partes.fecha || partes.hora
                            ? 'text-foreground'
                            : 'text-muted-foreground'
                    }
                >
                    {texto} {hora}
                </span>
                <CalendarDays className="size-4 text-foreground/80" />
            </button>

            {abierto && (
                <div
                    ref={panel}
                    style={{ top: pos.top, left: pos.left }}
                    className="fixed z-50 flex rounded-md border bg-popover text-sm text-popover-foreground shadow-lg"
                >
                    {/* Calendario */}
                    <div className="w-[16.5rem] p-3">
                        <div className="mb-2 flex items-center justify-between">
                            <span className="font-semibold first-letter:uppercase">
                                {tituloMes}
                            </span>
                            <div className="flex gap-1">
                                <button
                                    type="button"
                                    title="Mes anterior"
                                    onClick={() =>
                                        setMes(
                                            new Date(
                                                mes.getFullYear(),
                                                mes.getMonth() - 1,
                                                1,
                                            ),
                                        )
                                    }
                                    className="rounded p-1 hover:bg-muted"
                                >
                                    <ArrowUp className="size-4" />
                                </button>
                                <button
                                    type="button"
                                    title="Mes siguiente"
                                    onClick={() =>
                                        setMes(
                                            new Date(
                                                mes.getFullYear(),
                                                mes.getMonth() + 1,
                                                1,
                                            ),
                                        )
                                    }
                                    className="rounded p-1 hover:bg-muted"
                                >
                                    <ArrowDown className="size-4" />
                                </button>
                            </div>
                        </div>
                        <div className="grid grid-cols-7 text-center text-xs">
                            {DIAS_SEMANA.map((d) => (
                                <span
                                    key={d}
                                    className="py-1 font-semibold text-muted-foreground"
                                >
                                    {d}
                                </span>
                            ))}
                            {dias.map((d) => {
                                const iso = isoLocal(d);
                                const delMes = d.getMonth() === mes.getMonth();
                                const activo = iso === partes.fecha;
                                return (
                                    <button
                                        key={iso}
                                        type="button"
                                        onClick={() =>
                                            actualizar({
                                                ...partes,
                                                fecha: iso,
                                            })
                                        }
                                        className={`m-0.5 rounded py-1 ${
                                            activo
                                                ? 'bg-blue-600 font-semibold text-white'
                                                : iso === hoy
                                                  ? 'font-semibold ring-1 ring-blue-600'
                                                  : 'hover:bg-muted'
                                        } ${!delMes && !activo ? 'text-muted-foreground/60' : ''}`}
                                    >
                                        {d.getDate()}
                                    </button>
                                );
                            })}
                        </div>
                        <div className="mt-2 flex justify-between text-xs">
                            <button
                                type="button"
                                onClick={() =>
                                    actualizar({ fecha: '', hora: '', min: '' })
                                }
                                className="text-blue-600 hover:underline"
                            >
                                Borrar
                            </button>
                            <button
                                type="button"
                                onClick={() => {
                                    const ahora = new Date();
                                    setMes(
                                        new Date(
                                            ahora.getFullYear(),
                                            ahora.getMonth(),
                                            1,
                                        ),
                                    );
                                    actualizar({ ...partes, fecha: hoy });
                                }}
                                className="text-blue-600 hover:underline"
                            >
                                Hoy
                            </button>
                        </div>
                    </div>

                    {/* Hora (00 a 23) y minutos */}
                    {[
                        {
                            ref: colHoras,
                            valores: HORAS_24,
                            actual: partes.hora,
                            campo: 'hora' as const,
                            titulo: 'Hora',
                        },
                        {
                            ref: colMinutos,
                            valores: MINUTOS_60,
                            actual: partes.min,
                            campo: 'min' as const,
                            titulo: 'Min',
                        },
                    ].map((col) => (
                        <div key={col.campo} className="flex flex-col border-l">
                            <span className="border-b py-1 text-center text-[11px] font-semibold text-muted-foreground">
                                {col.titulo}
                            </span>
                            <div
                                ref={col.ref}
                                className="h-[16.5rem] w-16 overflow-y-auto p-1 pr-2"
                            >
                                {col.valores.map((v) => (
                                    <button
                                        key={v}
                                        type="button"
                                        data-activo={v === col.actual}
                                        onClick={() =>
                                            actualizar({
                                                ...partes,
                                                [col.campo]: v,
                                            })
                                        }
                                        className={`block w-full rounded py-1 text-center ${
                                            v === col.actual
                                                ? 'bg-blue-600 font-semibold text-white'
                                                : 'hover:bg-muted'
                                        }`}
                                    >
                                        {v}
                                    </button>
                                ))}
                            </div>
                        </div>
                    ))}
                </div>
            )}
        </>
    );
}

/**
 * Formulario básico del Historial: solo lo que registra el servicio al recibir
 * la radicación. Deliberadamente NO lleva MAOS: al no viajar en la petición,
 * el caso conserva el valor que ya tenía.
 */
const EMPTY_SEG_BASICO = {
    estRad: '',
    // La Fecha Recibido Serv tampoco viaja aquí: la sella el cambio de estado.
    ObservacionCCX: '',
};

/**
 * Formulario Hemo del Historial: el básico más el Estado QX y, cuando este es
 * "Programados", los datos de la cirugía programada, igual que el completo.
 */
const EMPTY_SEG_HEMO = {
    ...EMPTY_SEG_BASICO,
    codestsecundario: '',
    fecha_programacion: '',
    especialista_medico_id: '',
    observaciones_prg: '',
    // Solo con Estado QX "Revisión Clínica Hemodinamia": texto que se anexa
    // al acumulado del caso.
    obs_revision_hemo: '',
};

/**
 * Formulario Cvascular del Historial: copia del Hemo para Cirugía Cardio
 * Vascular (Estado QX "Programado Cirugia Cardio Vascular").
 */
const EMPTY_SEG_CVASCULAR = { ...EMPTY_SEG_HEMO };

/**
 * Formulario Endo del Historial: copia del Hemo para Endoscopia (Estado QX
 * "Programado x Endoscopia").
 */
const EMPTY_SEG_ENDO = { ...EMPTY_SEG_HEMO };

/** Qué grilla muestra el modal "Ver programados". */
type TipoProgramados = 'cirugia' | 'hemo' | 'cvascular' | 'endo';

/**
 * Filtro "Tipo de programado" de CONSULTA GENERAL: el Estado QX con que se
 * programó el caso. 'nombre' va en el selector; 'corto', junto a cada fecha
 * de la grilla y del Excel.
 */
const TIPOS_PROGRAMADO: {
    clave: TipoProgramados;
    nombre: string;
    corto: string;
}[] = [
    { clave: 'cirugia', nombre: 'Programados (cirugía)', corto: 'Cirugía' },
    {
        clave: 'hemo',
        nombre: 'Programado x Hemodinamia',
        corto: 'Hemodinamia',
    },
    {
        clave: 'cvascular',
        nombre: 'Programado Cirugía Cardio Vascular',
        corto: 'Cardio Vascular',
    },
    { clave: 'endo', nombre: 'Programado x Endoscopia', corto: 'Endoscopia' },
];

const nombreCortoTipoProgramado = (tipo: string) =>
    TIPOS_PROGRAMADO.find((t) => t.clave === tipo)?.corto ?? tipo;

/** Orden elegido en los encabezados de una grilla (null = el original). */
type Orden<C extends string> = { col: C; dir: 'asc' | 'desc' } | null;

/** Valor de una celda para ordenar. null = vacío, siempre al final. */
type ValorOrden = string | number | null;

/**
 * Texto para ordenar: '' y '—' cuentan como vacío.
 *
 * El String() no es decorativo: si una columna llegara del servidor con un
 * número donde se espera texto, un .trim() directo lanzaría y, como no hay
 * límite de error en la página, la vista entera quedaría en blanco. Ordenar
 * una grilla no debe poder tumbar la pantalla.
 */
const textoOrden = (v: string | null | undefined): ValorOrden => {
    const t = String(v ?? '').trim();
    return t === '' || t === '—' ? null : t;
};

/** Clic en un encabezado: ascendente → descendente → orden original. */
const siguienteOrden = <C extends string>(o: Orden<C>, col: C): Orden<C> =>
    o?.col !== col
        ? { col, dir: 'asc' }
        : o.dir === 'asc'
          ? { col, dir: 'desc' }
          : null;

/**
 * Filas en el orden elegido. Sin orden se devuelven tal cual (el orden del
 * servidor). Los vacíos quedan al final en ambos sentidos; los textos se
 * comparan sin distinguir mayúsculas ni tildes y con los números en orden
 * natural.
 */
function ordenarFilas<T, C extends string>(
    rows: T[],
    orden: Orden<C>,
    valor: (r: T, col: C) => ValorOrden,
): T[] {
    if (!orden) return rows;
    const { col, dir } = orden;
    const signo = dir === 'asc' ? 1 : -1;
    return [...rows].sort((a, b) => {
        const va = valor(a, col);
        const vb = valor(b, col);
        if (va === null && vb === null) return 0;
        if (va === null) return 1;
        if (vb === null) return -1;
        const cmp =
            typeof va === 'number' && typeof vb === 'number'
                ? va - vb
                : String(va).localeCompare(String(vb), 'es', {
                      numeric: true,
                      sensitivity: 'base',
                  });
        return cmp * signo;
    });
}

/** Columnas por las que se puede ordenar la grilla de "Ver programados". */
type ColProgramados =
    | 'codrad'
    | 'paciente'
    | 'documento'
    | 'telefonos'
    | 'especialidad'
    | 'medico'
    | 'especialista'
    | 'fechaProgramacion'
    | 'quirofano'
    | 'paquete'
    | 'firmaAnestesia'
    | 'firmaProfesional'
    | 'firmaPaciente'
    | 'cotizacion'
    | 'observaciones';

const valorOrdenProgramado = (
    r: ProgramadoRow,
    col: ColProgramados,
): ValorOrden => {
    switch (col) {
        case 'codrad':
            return r.codrad;
        case 'fechaProgramacion':
            // 'AAAA-MM-DD HH:mm' ordena bien como texto.
            return textoOrden(r.fechaProgramacionInput ?? r.fechaProgramacion);
        case 'paquete':
            return r.paqueteUrl ? 1 : null;
        // Las firmadas van antes que las pendientes y estas antes que las que
        // nadie ha pedido: así se ve de un vistazo qué falta por firmar.
        case 'firmaAnestesia':
            return textoOrden(r.firmas?.anestesia?.estado);
        case 'firmaProfesional':
            return textoOrden(r.firmas?.profesional?.estado);
        case 'firmaPaciente':
            return textoOrden(r.firmas?.paciente?.estado);
        case 'cotizacion':
            return textoOrden(
                r.cotizaciones.map((c) => c.tercero || 'Ver PDF').join(', '),
            );
        default:
            return textoOrden(r[col]);
    }
};

/** Columnas de la grilla "Rad sin Paquetes", con su título. */
const COLS_SIN_PAQUETE = [
    ['codrad', 'N° Caso'],
    ['paciente', 'Paciente'],
    ['tipoDocumento', 'Tipo Doc.'],
    ['documento', 'Identificación'],
    ['eps', 'EPS'],
    ['telefonos', 'Teléfono'],
    ['especialidad', 'Especialidad'],
    ['fechaRadicacion', 'Fecha Radicación'],
    ['radicadoPor', 'Radicado por'],
    ['paquete', 'Paquete'],
] as const;

type ColSinPaquete = (typeof COLS_SIN_PAQUETE)[number][0];

const valorOrdenSinPaquete = (
    r: SinPaqueteRow,
    col: ColSinPaquete,
): ValorOrden =>
    col === 'codrad'
        ? r.codrad
        : col === 'paquete'
          ? r.paqueteUrl
              ? 1
              : null
          : textoOrden(r[col]);

/** Columnas de la grilla "Radicaciones desactivadas", con su título. */
const COLS_DESACTIVADAS = [
    ['radicado', 'N° Caso'],
    ['ambito', 'Ámbito'],
    ['paciente', 'Paciente'],
    ['tipoDocumento', 'Tipo Doc.'],
    ['documento', 'Identificación'],
    ['eps', 'EPS'],
    ['telefonos', 'Teléfono'],
    ['especialidad', 'Especialidad'],
    ['servicio', 'Servicio Asignado'],
    ['estado', 'Estado'],
    ['fechaRadicacion', 'Fecha Radicación'],
    ['desactivadoEn', 'Fecha y Hora Desactivación'],
    ['desactivadoPor', 'Desactivado por'],
    ['motivo', 'Motivo'],
] as const;

type ColDesactivada = (typeof COLS_DESACTIVADAS)[number][0];

const valorOrdenDesactivada = (
    r: DesactivadaRow,
    col: ColDesactivada,
): ValorOrden =>
    // El consecutivo ordena por número y no como texto ('2H' va antes de '10H').
    col === 'radicado' ? r.codrad : textoOrden(r[col]);

/** Columnas de la grilla "Seguimiento Radicados", con su título. */
const COLS_SEGUIMIENTO = [
    ['radicado', 'N° Caso'],
    ['paciente', 'Paciente'],
    ['documento', 'Identificación'],
    ['especialidad', 'Especialidad'],
    ['servicio', 'Servicio Asignado'],
    ['estadoAnterior', 'Estado'],
    ['estadoNuevo', 'Cambió a'],
    // Dice cuáles de esos cambios son la entrega al servicio y la recepción
    // por el servicio: con esta columna se auditan entregas y recibidas sin
    // tener que interpretar el nombre de cada estado del catálogo.
    ['hito', 'Entrega / Recibido'],
    ['inicio', 'Entró al Estado'],
    ['fechaCambio', 'Fecha y Hora del Cambio'],
    ['usuario', 'Usuario que Cambió'],
    ['duracion', 'Tiempo en el Estado'],
] as const;

type ColSeguimiento = (typeof COLS_SEGUIMIENTO)[number][0];

const valorOrdenSeguimiento = (
    r: SeguimientoRow,
    col: ColSeguimiento,
): ValorOrden =>
    col === 'radicado'
        ? r.codrad
        : // El tiempo ordena por minutos, no por el texto: '2 h' no va después
          // de '10 d' por orden alfabético.
          col === 'duracion'
          ? r.duracionMinutos
          : textoOrden(r[col]);

/**
 * Columnas de la grilla de INFORMES / CONSULTAS, en el orden en que se
 * muestran: clave para ordenar y título del encabezado.
 */
const COLS_INFORME = [
    ['codrad', 'N° Caso'],
    ['fechaRecibido', 'Fecha Recibido'],
    // Va junto a Fecha Recibido y no al final: es la columna que filtran
    // Fecha Inicial y Final Programados.
    ['fechasProgramacion', 'Fecha y Hora de Programación'],
    ['documento', 'Documento'],
    ['paciente', 'Paciente'],
    ['telefonos', 'Teléfonos'],
    ['tipo', 'Tipo'],
    ['campo', 'Campo'],
    ['nuevo', 'Cambio'],
    ['estado', 'Estado'],
    ['eps', 'Aseguradora (EPS)'],
    ['convenio', 'Convenio'],
    ['copago', 'Copago'],
    ['maos', 'MAOS'],
    ['paquete', 'Paquete'],
    ['cotizacion', 'Cotización'],
    ['medico', 'Médico'],
    ['especialidad', 'Especialidad'],
    ['motivo', 'Motivo'],
    ['subespecialidad', 'Subespecialidad'],
    ['cups', 'CUPS'],
    ['autorizacionesCups', 'Autorizaciones'],
    ['entregaProg', 'Entrega al Serv'],
    ['fechaRecibidoDev', 'Fec. Recibido Serv'],
    ['fechaAutorizacion', 'Fecha Autorización'],
    ['vencimientoAut', 'Venc. Aut.'],
    ['vencAnestesia', 'Venc. Anest.'],
    ['observacion', 'Observación'],
    ['observacionTfx', 'OB TFX'],
    ['observacionCcxCaso', 'Observaciones CCX'],
    ['estadoQx', 'Estado QX'],
    ['usuario', 'Usuario'],
    ['modificadoEn', 'Modificado'],
] as const;

type ColInforme = (typeof COLS_INFORME)[number][0];

const valorOrdenInforme = (r: InformeRow, col: ColInforme): ValorOrden => {
    switch (col) {
        case 'codrad':
            return r.codrad;
        // Con copago se ordena por su valor; sin copago, al final.
        case 'copago':
            return r.copago ? Number(r.valorCopago) || 0 : null;
        case 'maos':
            return r.maos ? 1 : null;
        case 'paquete':
            return r.paqueteUrl ? 1 : null;
        case 'cotizacion':
            return textoOrden(r.cotizaciones.map((c) => c.tercero).join(', '));
        case 'fechasProgramacion':
            return textoOrden(r.fechasProgramacion[0]);
        case 'cups':
        case 'autorizacionesCups':
            return textoOrden(r[col].join(', '));
        default:
            return textoOrden(r[col]);
    }
};

/** Columnas de la grilla de radicaciones del Historial, en su orden. */
const COLS_HISTORIAL = [
    ['codrad', 'Caso N°'],
    ['fecha', 'Fecha'],
    ['paciente', 'Paciente'],
    ['documento', 'Identificación'],
    ['eps', 'EPS'],
    ['procedimientos', 'Códigos CUPS & procedimientos'],
    ['convenio', 'Convenio'],
    ['servicio', 'Servicio asignado'],
    ['estado', 'Estado'],
    ['paquete', 'Paquete'],
    // Los PDF de los conceptos cotizados los ve todo el que ve la grilla:
    // sirven para verificar qué se cotizó.
    ['cotizacion', 'Cotización'],
] as const;

type ColHistorial = (typeof COLS_HISTORIAL)[number][0];

const valorOrdenHistorial = (
    c: CasoListaRow,
    col: ColHistorial,
): ValorOrden => {
    switch (col) {
        case 'codrad':
            return c.codrad;
        case 'procedimientos':
            return textoOrden(c.procedimientos.map((p) => p.codigo).join(', '));
        case 'paquete':
            return c.paqueteUrl ? 1 : null;
        case 'cotizacion':
            return textoOrden(c.cotizaciones.map((t) => t.tercero).join(', '));
        default:
            return textoOrden(c[col]);
    }
};

/**
 * Celda de las columnas Firma Anestesia y Firma Prof.
 *
 * Muestra quién firmó y cuándo, o el botón que abre el QR para que firme. Sin
 * paquete PDF no hay consentimiento donde estampar la firma, así que ahí el
 * botón no se ofrece.
 */
function CeldaFirma({
    firma,
    hayPaquete,
    quien,
    onFirmar,
}: {
    firma: EstadoFirma | undefined;
    hayPaquete: boolean;
    quien: string;
    onFirmar: () => void;
}) {
    if (!hayPaquete) {
        return (
            <span
                title="La radicación no tiene paquete PDF: no hay consentimiento que firmar"
                className="text-muted-foreground"
            >
                —
            </span>
        );
    }

    if (firma?.estado === 'firmada') {
        return (
            <div className="flex flex-col items-start gap-0.5">
                {firma.estampada ? (
                    <span className="inline-flex items-center gap-1 font-medium text-green-700 dark:text-green-400">
                        <CheckCircle2 className="size-4 shrink-0" />
                        Firmado
                    </span>
                ) : (
                    // Firmó, pero el PDF todavía no lo tiene: el documento se
                    // rehace desde esta pantalla y puede haber quedado a medias.
                    <button
                        type="button"
                        onClick={onFirmar}
                        title="La firma está dada pero aún no está dentro del PDF. Clic para terminarlo."
                        className="inline-flex items-center gap-1 font-medium text-amber-700 hover:underline dark:text-amber-400"
                    >
                        <AlertTriangle className="size-4 shrink-0" />
                        Falta aplicar al PDF
                    </button>
                )}
                <span className="text-xs text-muted-foreground">
                    {firma.nombre}
                </span>
                {firma.firmadoAt && (
                    <span className="text-xs text-muted-foreground">
                        {firma.firmadoAt}
                    </span>
                )}
                <button
                    type="button"
                    onClick={onFirmar}
                    title={`Volver a generar el QR para que el ${quien} firme de nuevo`}
                    className="text-xs text-[#2d3e83] hover:underline dark:text-white"
                >
                    Volver a firmar
                </button>
            </div>
        );
    }

    return (
        <button
            type="button"
            onClick={onFirmar}
            title={`Mostrar el QR para que el ${quien} firme el consentimiento`}
            className={`inline-flex items-center gap-1 rounded-md border px-2 py-1 text-xs font-medium transition-colors hover:bg-muted ${
                firma?.estado === 'pendiente'
                    ? 'border-amber-300 text-amber-700 dark:text-amber-400'
                    : 'text-[#2d3e83] dark:text-white'
            }`}
        >
            <QrCode className="size-3.5 shrink-0" />
            {firma?.estado === 'pendiente' ? 'Esperando firma' : 'Firmar'}
        </button>
    );
}

/**
 * Encabezado de grilla que ordena al hacer clic: ascendente → descendente →
 * orden original. Lo usan "Ver programados", INFORMES / CONSULTAS y la
 * grilla del Historial.
 */
function ThOrdenable<C extends string>({
    col,
    orden,
    onOrdenar,
    children,
    className = 'px-3 py-2',
}: {
    col: C;
    orden: Orden<C>;
    onOrdenar: (col: C) => void;
    children: ReactNode;
    className?: string;
}) {
    const dir = orden?.col === col ? orden.dir : null;
    return (
        <th
            className={className}
            aria-sort={
                dir === 'asc'
                    ? 'ascending'
                    : dir === 'desc'
                      ? 'descending'
                      : 'none'
            }
        >
            <button
                type="button"
                onClick={() => onOrdenar(col)}
                title={
                    dir === 'asc'
                        ? 'Orden ascendente. Clic para ordenar descendente'
                        : dir === 'desc'
                          ? 'Orden descendente. Clic para quitar el orden'
                          : 'Clic para ordenar ascendente'
                }
                className={`inline-flex items-center gap-1 text-left uppercase hover:text-foreground ${dir ? 'text-[#2d3e83] dark:text-white' : ''}`}
            >
                {children}
                {dir === 'asc' ? (
                    <ArrowUp className="size-3.5 shrink-0" />
                ) : dir === 'desc' ? (
                    <ArrowDown className="size-3.5 shrink-0" />
                ) : (
                    <ArrowUpDown className="size-3.5 shrink-0 opacity-40" />
                )}
            </button>
        </th>
    );
}

const EMPTY_INF = {
    fechaInicial: '',
    fechaFinal: '',
    consecutivo: '',
    documento: '',
    // Médico: el texto digitado (se busca por palabras) y, si se escogió de
    // la lista, su id (se filtra exacto).
    medico: '',
    medicoId: '',
    especialidad: '',
    subespecialidad: '',
    estado: '',
    // 'ambulatorio' u 'hospitalario'; vacío = todos.
    ambito: '',
    // Período de la cirugía programada (Fecha y Hora Prog.), distinto del de
    // Fecha Inicial / Fecha Final, que es el de los movimientos.
    programadoInicial: '',
    programadoFinal: '',
    // EPS del paciente (nombre). Solo lo ofrecen CONSULTAS y CONSULTA GENERAL.
    eps: '',
    // Solo CONSULTA GENERAL: tipo de programado (TipoProgramados; vacío =
    // todos), que acota el período de programados, y el período de la Fecha
    // Vencimiento Autorización.
    tipoProgramado: '',
    vencimientoInicial: '',
    vencimientoFinal: '',
};

/** Filtros que solo envía CONSULTA GENERAL. */
const FILTROS_CONSULTA_GENERAL = [
    'tipoProgramado',
    'vencimientoInicial',
    'vencimientoFinal',
];

/** Muestra un monto en pesos; '—' cuando no hay valor. */
function formatoMoneda(valor: string | number | null | undefined): string {
    if (valor === null || valor === undefined || valor === '') return '—';
    const n = Number(valor);
    if (Number.isNaN(n)) return String(valor);

    return new Intl.NumberFormat('es-CO', {
        style: 'currency',
        currency: 'COP',
        minimumFractionDigits: 0,
    }).format(n);
}

/**
 * La página avisa por aquí de que el servidor dejó de reconocer la sesión.
 * Se hace con un evento del navegador y no con un estado porque los avisos
 * nacen en cualquier punto del archivo —incluidos los componentes sueltos de
 * más arriba, que no pueden tocar el estado de la vista.
 */
const EVENTO_SESION_CADUCADA = 'radicar-solicitud:sesion-caducada';

/**
 * ¿El servidor respondió que la sesión ya no vale? 401 es una petición sin
 * sesión y 419 un token expirado: en ambos casos la página está consultando
 * contra un servidor que ya no la reconoce.
 *
 * Devuelve true y levanta el aviso general para que quien llama corte ahí
 * mismo. Sin esto, una sesión caída se disfrazaba de "no se encontró el caso"
 * o de grilla vacía, y el usuario volvía a intentarlo una y otra vez.
 */
function sesionCaducada(r: Response): boolean {
    if (r.status !== 401 && r.status !== 419) {
        return false;
    }

    window.dispatchEvent(new Event(EVENTO_SESION_CADUCADA));

    return true;
}

/** Problema con un PDF al unir el paquete: su mensaje se muestra tal cual. */
class ErrorPdfPaquete extends Error {}

/**
 * Convierte una respuesta fallida en un mensaje que diga qué pasó.
 *
 * Un texto genérico obliga a ir al log del servidor para saber si fue la
 * sesión, el tamaño del archivo o un error de la aplicación; aquí se
 * distinguen los casos que el usuario puede resolver por su cuenta.
 */
async function mensajeDeError(r: Response): Promise<string> {
    // Además del mensaje, una sesión caída levanta el aviso general: el texto
    // suelto de un formulario se pierde de vista y el resto de la página
    // seguiría fallando sin explicación.
    sesionCaducada(r);

    if (r.status === 419) {
        return 'Tu sesión expiró. Recarga la página (F5) e intenta de nuevo.';
    }
    if (r.status === 413) {
        return 'El archivo es demasiado grande para el servidor. Sube un PDF más liviano o pide que aumenten el límite de subida.';
    }
    if (r.status === 403) {
        return 'No tienes permiso para realizar esta acción.';
    }
    if (r.status === 401) {
        return 'Tu sesión se cerró. Vuelve a iniciar sesión.';
    }

    // El servidor puede responder JSON con un mensaje útil.
    try {
        const d = await r.clone().json();
        if (typeof d?.message === 'string' && d.message !== '') {
            return `${d.message} (error ${r.status})`;
        }
    } catch {
        // La respuesta no era JSON: se usa el mensaje por código.
    }

    if (r.status >= 500) {
        return `El servidor respondió con un error ${r.status}. Revisa storage/logs/laravel.log para el detalle.`;
    }

    return `No fue posible completar la operación (error ${r.status}).`;
}

/** Lee el token XSRF de la cookie para enviarlo en peticiones POST por fetch. */
function getXsrfToken(): string {
    const m = document.cookie.match(/XSRF-TOKEN=([^;]+)/);
    return m ? decodeURIComponent(m[1]) : '';
}

/**
 * Combobox digitable de Código CUPS: busca en la tabla cups (por código o
 * nombre) contra el servidor mientras el usuario escribe.
 */
function CupsCombobox({
    selectedLabel,
    onSelect,
}: {
    selectedLabel: string;
    onSelect: (c: CupsOpt) => void;
}) {
    const [query, setQuery] = useState('');
    const [results, setResults] = useState<CupsOpt[]>([]);
    const [open, setOpen] = useState(false);
    const [loading, setLoading] = useState(false);
    const ref = useRef<HTMLDivElement>(null);

    useEffect(() => {
        const handler = (ev: MouseEvent) => {
            if (ref.current && !ref.current.contains(ev.target as Node)) {
                setOpen(false);
                setQuery('');
            }
        };
        document.addEventListener('mousedown', handler);
        return () => document.removeEventListener('mousedown', handler);
    }, []);

    useEffect(() => {
        const q = query.trim();
        if (q.length < 2) {
            setResults([]);
            return;
        }
        const timer = setTimeout(() => {
            setLoading(true);
            fetch(
                `/tools/radicar-solicitud/buscar-cups?q=${encodeURIComponent(q)}`,
                { headers: { Accept: 'application/json' } },
            )
                // Sin sesión, la lista vacía haría creer que el CUPS no existe.
                .then((r) => (sesionCaducada(r) ? null : r.json()))
                .then((d) => setResults(d?.cups ?? []))
                .catch(() => setResults([]))
                .finally(() => setLoading(false));
        }, 300);
        return () => clearTimeout(timer);
    }, [query]);

    return (
        <div ref={ref} className="relative lg:w-44">
            <Input
                value={open ? query : selectedLabel}
                onFocus={() => setOpen(true)}
                onChange={(e) => {
                    setQuery(e.target.value);
                    setOpen(true);
                }}
                placeholder={open ? 'Digite código o nombre…' : 'Código CUPS *'}
            />
            {open && (
                <div className="absolute z-50 mt-1 max-h-64 w-[30rem] max-w-[85vw] overflow-y-auto rounded-md border bg-popover p-1 shadow-md">
                    {query.trim().length < 2 ? (
                        <div className="px-2 py-1.5 text-xs text-muted-foreground">
                            Digite al menos 2 caracteres del código o nombre del
                            CUPS.
                        </div>
                    ) : loading ? (
                        <div className="flex items-center gap-2 px-2 py-1.5 text-xs text-muted-foreground">
                            <LoaderCircle className="size-3.5 animate-spin" />
                            Buscando…
                        </div>
                    ) : results.length === 0 ? (
                        <div className="px-2 py-1.5 text-xs text-muted-foreground">
                            No se encontraron CUPS con «{query.trim()}».
                        </div>
                    ) : (
                        results.map((c) => (
                            <button
                                key={c.id}
                                type="button"
                                onClick={() => {
                                    onSelect(c);
                                    setOpen(false);
                                    setQuery('');
                                }}
                                className="flex w-full items-start gap-2 rounded-sm px-2 py-1.5 text-left text-sm hover:bg-muted"
                            >
                                <span className="mt-0.5 inline-flex shrink-0 rounded-md bg-muted px-2 py-0.5 font-mono text-xs font-medium text-foreground">
                                    {c.CodCupsHuv ?? '—'}
                                </span>
                                <span className="min-w-0">
                                    <span className="block truncate text-foreground">
                                        {c.Nombre}
                                    </span>
                                    {c.descrip_Normativa && (
                                        <span className="block truncate text-xs text-muted-foreground">
                                            {c.descrip_Normativa}
                                        </span>
                                    )}
                                </span>
                            </button>
                        ))
                    )}
                </div>
            )}
        </div>
    );
}

/**
 * Selector de EPS digitable: al escribir se filtra la lista (sin distinguir
 * mayúsculas ni tildes) para ubicar la EPS sin recorrerla con el scroll.
 * Flechas + Enter para elegir; Escape cierra. value = nombre de la EPS,
 * '' = todas.
 */
function EpsCombobox({
    opciones,
    value,
    onChange,
}: {
    opciones: string[];
    value: string;
    onChange: (eps: string) => void;
}) {
    const [query, setQuery] = useState('');
    const [open, setOpen] = useState(false);
    const [activo, setActivo] = useState(0);
    const ref = useRef<HTMLDivElement>(null);
    const listaRef = useRef<HTMLDivElement>(null);

    useEffect(() => {
        const handler = (ev: MouseEvent) => {
            if (ref.current && !ref.current.contains(ev.target as Node)) {
                setOpen(false);
                setQuery('');
            }
        };
        document.addEventListener('mousedown', handler);
        return () => document.removeEventListener('mousedown', handler);
    }, []);

    const normalizar = (t: string) =>
        t.normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase();

    // '' encabeza la lista: es la opción "Todas".
    const filtradas = useMemo(() => {
        const q = normalizar(query.trim());
        const coinciden =
            q === ''
                ? opciones
                : opciones.filter((o) => normalizar(o).includes(q));
        return q === '' ? ['', ...coinciden] : coinciden;
    }, [opciones, query]);

    useEffect(() => setActivo(0), [query]);

    // La opción resaltada con el teclado se mantiene a la vista.
    useEffect(() => {
        listaRef.current
            ?.querySelector<HTMLElement>(`[data-idx="${activo}"]`)
            ?.scrollIntoView({ block: 'nearest' });
    }, [activo]);

    const elegir = (eps: string) => {
        onChange(eps);
        setOpen(false);
        setQuery('');
    };

    return (
        <div ref={ref} className="relative">
            <Input
                value={open ? query : value || 'Todas'}
                onFocus={(e) => {
                    setOpen(true);
                    e.currentTarget.select();
                }}
                onChange={(e) => {
                    setQuery(e.target.value);
                    setOpen(true);
                }}
                onKeyDown={(e) => {
                    if (e.key === 'ArrowDown') {
                        e.preventDefault();
                        setOpen(true);
                        setActivo((i) => Math.min(i + 1, filtradas.length - 1));
                    } else if (e.key === 'ArrowUp') {
                        e.preventDefault();
                        setActivo((i) => Math.max(i - 1, 0));
                    } else if (e.key === 'Enter' && open) {
                        // Enter elige la EPS, no envía el formulario.
                        e.preventDefault();
                        if (filtradas[activo] !== undefined) {
                            elegir(filtradas[activo]);
                        }
                    } else if (e.key === 'Escape') {
                        setOpen(false);
                        setQuery('');
                    }
                }}
                placeholder="Digite o seleccione la EPS…"
                autoComplete="off"
                className={!open && !value ? 'text-muted-foreground' : ''}
            />
            <ChevronDown className="pointer-events-none absolute top-1/2 right-3 size-4 -translate-y-1/2 opacity-50" />
            {open && (
                <div
                    ref={listaRef}
                    className="absolute z-50 mt-1 max-h-64 w-full min-w-[16rem] overflow-y-auto rounded-md border bg-popover p-1 shadow-md"
                >
                    {filtradas.length === 0 ? (
                        <div className="px-2 py-1.5 text-xs text-muted-foreground">
                            No hay EPS que coincidan con «{query.trim()}».
                        </div>
                    ) : (
                        filtradas.map((o, i) => (
                            <button
                                key={o || '__todas'}
                                type="button"
                                data-idx={i}
                                onMouseEnter={() => setActivo(i)}
                                onClick={() => elegir(o)}
                                className={`flex w-full rounded-sm px-2 py-1.5 text-left text-sm ${i === activo ? 'bg-muted' : ''} ${o === value ? 'font-semibold text-[#2d3e83] dark:text-white' : ''}`}
                            >
                                {o || 'Todas'}
                            </button>
                        ))
                    )}
                </div>
            )}
        </div>
    );
}

/** Nombre completo de un médico, como lo muestran los selectores. */
function nombreMedico(m: MedicoOpt): string {
    return [m.name, m.Apellido1, m.apellido2].filter(Boolean).join(' ');
}

/** Tope de sugerencias a la vista: el resto aparece al seguir digitando. */
const TOPE_SUGERENCIAS_MEDICO = 100;

/**
 * Filtro Médico de INFORMES y CONSULTAS: se digita libremente y, a la vez,
 * despliega los usuarios con rol Médico que coinciden con lo escrito (cada
 * palabra en el nombre o los apellidos, sin distinguir mayúsculas ni tildes,
 * igual que el servidor). Lo digitado se busca por palabras; el médico
 * escogido de la lista se filtra exacto, por su id. Flechas + Enter para
 * elegir; Escape cierra.
 */
function MedicoCombobox({
    medicos,
    texto,
    medicoId,
    onChange,
}: {
    medicos: MedicoOpt[];
    texto: string;
    medicoId: string;
    onChange: (texto: string, medicoId: string) => void;
}) {
    const [open, setOpen] = useState(false);
    // -1 = ninguna resaltada: Enter deja el texto digitado y genera la consulta.
    const [activo, setActivo] = useState(-1);
    const ref = useRef<HTMLDivElement>(null);
    const listaRef = useRef<HTMLDivElement>(null);

    useEffect(() => {
        const handler = (ev: MouseEvent) => {
            if (ref.current && !ref.current.contains(ev.target as Node)) {
                setOpen(false);
            }
        };
        document.addEventListener('mousedown', handler);
        return () => document.removeEventListener('mousedown', handler);
    }, []);

    const normalizar = (t: string) =>
        t.normalize('NFD').replace(/\p{M}/gu, '').toLowerCase();

    const opciones = useMemo(
        () =>
            medicos
                .map((m) => ({ id: String(m.id), nombre: nombreMedico(m) }))
                .sort((a, b) => a.nombre.localeCompare(b.nombre, 'es')),
        [medicos],
    );

    // Con un médico ya escogido se ofrece la lista completa, para cambiarlo.
    const coincidentes = useMemo(() => {
        const palabras = medicoId
            ? []
            : normalizar(texto).split(/\s+/).filter(Boolean);
        return palabras.length === 0
            ? opciones
            : opciones.filter((o) => {
                  const nombre = normalizar(o.nombre);
                  return palabras.every((p) => nombre.includes(p));
              });
    }, [opciones, texto, medicoId]);
    const visibles = coincidentes.slice(0, TOPE_SUGERENCIAS_MEDICO);

    useEffect(() => setActivo(-1), [texto]);

    // La opción resaltada con el teclado se mantiene a la vista.
    useEffect(() => {
        listaRef.current
            ?.querySelector<HTMLElement>(`[data-idx="${activo}"]`)
            ?.scrollIntoView({ block: 'nearest' });
    }, [activo]);

    const elegir = (id: string, nombre: string) => {
        onChange(nombre, id);
        setOpen(false);
    };

    return (
        <div ref={ref} className="relative">
            <Input
                value={texto}
                onFocus={(e) => {
                    setOpen(true);
                    e.currentTarget.select();
                }}
                onChange={(e) => {
                    // Al digitar deja de ser un médico escogido: vuelve a
                    // buscarse por palabras.
                    onChange(e.target.value, '');
                    setOpen(true);
                }}
                onKeyDown={(e) => {
                    if (e.key === 'ArrowDown') {
                        e.preventDefault();
                        setOpen(true);
                        setActivo((i) => Math.min(i + 1, visibles.length - 1));
                    } else if (e.key === 'ArrowUp') {
                        e.preventDefault();
                        setActivo((i) => Math.max(i - 1, -1));
                    } else if (e.key === 'Enter' && open && activo >= 0) {
                        // Enter elige el médico resaltado, no envía el
                        // formulario; sin resaltado, genera la consulta.
                        e.preventDefault();
                        const o = visibles[activo];
                        if (o) elegir(o.id, o.nombre);
                    } else if (e.key === 'Escape' || e.key === 'Tab') {
                        setOpen(false);
                    }
                }}
                placeholder="Digite o seleccione el médico…"
                autoComplete="off"
                className="pr-8"
            />
            {texto ? (
                <button
                    type="button"
                    onClick={() => {
                        onChange('', '');
                        setOpen(false);
                    }}
                    title="Quitar el filtro de médico"
                    className="absolute top-1/2 right-2.5 -translate-y-1/2 rounded-sm opacity-60 hover:opacity-100"
                >
                    <X className="size-4" />
                </button>
            ) : (
                <ChevronDown className="pointer-events-none absolute top-1/2 right-3 size-4 -translate-y-1/2 opacity-50" />
            )}
            {open && (
                <div
                    ref={listaRef}
                    className="absolute z-50 mt-1 max-h-64 w-full min-w-[16rem] overflow-y-auto rounded-md border bg-popover p-1 shadow-md"
                >
                    {visibles.length === 0 ? (
                        <div className="px-2 py-1.5 text-xs text-muted-foreground">
                            {opciones.length === 0
                                ? 'No hay médicos registrados.'
                                : `Ningún médico coincide con «${texto.trim()}»; se buscará lo digitado.`}
                        </div>
                    ) : (
                        <>
                            {visibles.map((o, i) => (
                                <button
                                    key={o.id}
                                    type="button"
                                    data-idx={i}
                                    onMouseEnter={() => setActivo(i)}
                                    onClick={() => elegir(o.id, o.nombre)}
                                    className={`flex w-full rounded-sm px-2 py-1.5 text-left text-sm ${i === activo ? 'bg-muted' : ''} ${o.id === medicoId ? 'font-semibold text-[#2d3e83] dark:text-white' : ''}`}
                                >
                                    {o.nombre}
                                </button>
                            ))}
                            {coincidentes.length > visibles.length && (
                                <div className="px-2 py-1.5 text-xs text-muted-foreground">
                                    {coincidentes.length - visibles.length}{' '}
                                    médicos más: siga digitando para acotar.
                                </div>
                            )}
                        </>
                    )}
                </div>
            )}
        </div>
    );
}

/**
 * Pide al servidor todas las filas de una grilla para exportarlas a Excel.
 * Si falla avisa y devuelve null: un Excel incompleto se leería como si
 * fuera el universo completo.
 */
async function traerParaExportar(
    url: string,
): Promise<{ rows: unknown[] } | null> {
    try {
        const r = await fetch(url, { headers: { Accept: 'application/json' } });
        if (sesionCaducada(r)) return null;
        if (!r.ok) {
            window.alert(
                `No se pudo exportar a Excel: ${await mensajeDeError(r)}`,
            );
            return null;
        }
        return await r.json();
    } catch {
        window.alert(
            'No se pudo exportar a Excel: falló la conexión con el servidor.',
        );
        return null;
    }
}

/**
 * Ancho de cada columna de Excel: aproximado a su contenido más largo, con
 * tope. Se recorre con un bucle y no con Math.max(...filas): con decenas de
 * miles de filas, esparcirlas como argumentos desborda la pila del navegador.
 */
function anchosExcel(filas: Record<string, unknown>[], tope: number) {
    return Object.keys(filas[0]).map((clave) => {
        let max = clave.length + 2;
        for (const f of filas) {
            max = Math.max(max, String(f[clave] ?? '').length);
        }
        return { wch: Math.min(tope, max) };
    });
}

/** Campo con etiqueta en mayúsculas (estilo del mockup). */
function Field({
    label,
    children,
    className = '',
    action,
}: {
    label: string;
    children: ReactNode;
    className?: string;
    action?: ReactNode;
}) {
    return (
        <div className={`grid gap-1.5 ${className}`}>
            <span className="flex items-center gap-1.5 text-[11px] font-semibold tracking-wide text-muted-foreground uppercase">
                {label}
                {action}
            </span>
            {children}
        </div>
    );
}

/** Dato de solo lectura (etiqueta + valor) para el historial. */
function Dato({
    label,
    value,
    className = '',
}: {
    label: string;
    value: ReactNode;
    className?: string;
}) {
    return (
        <div className={className}>
            <div className="text-[11px] font-semibold tracking-wide text-muted-foreground uppercase">
                {label}
            </div>
            <div className="text-sm font-medium text-foreground">
                {value || '—'}
            </div>
        </div>
    );
}

/**
 * Observaciones CCX: campo de solo-anexar. Lo ya registrado se muestra en modo
 * lectura y el usuario únicamente escribe el texto nuevo; el servidor lo firma
 * con su nombre y lo agrega al final. Así nadie puede borrar ni reescribir lo
 * que dejó otro, y quien lea sabe quién anexó cada tramo.
 */
function ObservacionesCcx({
    registrado,
    value,
    onChange,
    className = '',
    label = 'Observaciones CCX',
}: {
    registrado: string | null | undefined;
    value: string;
    onChange: (valor: string) => void;
    className?: string;
    label?: string;
}) {
    const historial = (registrado ?? '').trim();

    return (
        <Field label={label} className={className}>
            <div className="grid gap-2">
                {historial !== '' && (
                    <div className="rounded-md border bg-muted/40 p-2">
                        <div className="mb-1 flex items-center gap-1.5 text-[10px] font-semibold tracking-wide text-muted-foreground uppercase">
                            <Lock className="size-3" />
                            Registrado — no se puede modificar ni borrar
                        </div>
                        {/* Solo lectura de verdad: no es un input, así que no
                            hay forma de editarlo desde la vista. */}
                        <div className="max-h-40 overflow-y-auto text-xs leading-relaxed break-words whitespace-pre-wrap text-foreground">
                            {historial}
                        </div>
                    </div>
                )}
                <Textarea
                    value={value}
                    onChange={(e) => onChange(e.target.value)}
                    rows={2}
                    placeholder="Escriba aquí lo que desea anexar…"
                />
                <p className="text-[11px] text-muted-foreground">
                    El texto se agrega al final y queda firmado con su nombre y
                    la fecha. Lo ya registrado no se modifica.
                </p>
            </div>
        </Field>
    );
}

export default function RadicarSolicitud({
    especialidades,
    subespecialidades,
    medicos,
    estados,
    estadosSecundarios,
    tiposDocumento,
    epsList,
    rolesList,
    especialidadesFiltro,
    subespecialidadesFiltro,
    estadosFiltro,
    defaultEstadoId,
    paqueteMaxMb,
    motivoMaxLargo,
    servicios,
    quirofanos,
    today,
    puedeGestionarCotizaciones,
    muestraGrillaCasos,
    casosLista,
    casosListaFiltros,
    casosListaTope,
    casosListaTruncada,
    serviciosFiltro,
}: PageProps) {
    const { flash, auth } = usePage<SharedData>().props;
    const esSuperAdmin = auth?.user?.rol === 'Super Admin';
    const accionesRadicar = usePermisosVista('radicar-solicitud');
    // La pestaña activa se recuerda en la sesión del navegador: al radicar la
    // página se recarga, y sin esto quien radica desde Radicado Hospitalario
    // volvía a caer en Nueva Radicación.
    const [tab, setTabState] = useState<Pestana>(() => {
        try {
            const guardada = sessionStorage.getItem('radicar-solicitud.tab');
            if (
                guardada &&
                (PESTANAS as readonly string[]).includes(guardada)
            ) {
                return guardada as Pestana;
            }
        } catch {
            // Sin acceso al almacenamiento: se arranca en Nueva Radicación.
        }
        return 'nueva';
    });
    const setTab = (t: Pestana) => {
        setTabState(t);
        try {
            sessionStorage.setItem('radicar-solicitud.tab', t);
        } catch {
            // Sin almacenamiento solo se pierde recordarla.
        }
    };
    const [paciente, setPaciente] = useState<PacienteInfo | null>(null);
    const [acuerdos, setAcuerdos] = useState<CupsOpt[]>([]);
    const [convenios, setConvenios] = useState<ConvenioOpt[]>([]);
    const [casoCreado, setCasoCreado] = useState<number | string | null>(null);
    const [crearOpen, setCrearOpen] = useState(false);
    // Origen del modal: 'paciente' (botón + de Identificación) o 'medico'
    // (botón + de Médico). Define qué se hace con el usuario ya creado.
    const [modoUsuario, setModoUsuario] = useState<'paciente' | 'medico'>(
        'paciente',
    );
    // Cuando el modal se abre en modo 'medico', dice a qué campo va el médico
    // recién creado: al de Nueva Radicación ('codMed') o al de Especialista de
    // la programación de cirugía ('especialista'). Así el mismo modal sirve a
    // los dos selectores sin pisarse.
    const [medicoDestino, setMedicoDestino] = useState<
        | 'codMed'
        | 'especialista'
        | 'especialistaHemo'
        | 'especialistaCvascular'
        | 'especialistaEndo'
    >('codMed');
    // Lista de médicos del selector: parte de la prop del servidor y crece
    // cuando se crea uno desde el modal, sin recargar la página.
    const [medicosList, setMedicosList] = useState<MedicoOpt[]>(medicos);
    // Igual para las especialidades: alimenta el combobox de Especialidad y el
    // selector de especialidad del modal de médicos.
    const [especialidadesList, setEspecialidadesList] =
        useState<EspecialidadOpt[]>(especialidades);
    const [espCrearOpen, setEspCrearOpen] = useState(false);
    const [espCreando, setEspCreando] = useState(false);
    const [espErrors, setEspErrors] = useState<Record<string, string>>({});
    const [nuevaEsp, setNuevaEsp] = useState({ ...EMPTY_ESPECIALIDAD });
    const [nuevoUsuario, setNuevoUsuario] = useState({ ...EMPTY_USUARIO });
    // Campos que se piden según el rol elegido en el modal de usuario.
    const camposUsuario = camposParaRol(nuevoUsuario.rol);
    const [userErrors, setUserErrors] = useState<Record<string, string>>({});
    const [creando, setCreando] = useState(false);
    // Id del usuario en edición (null = modo creación de un nuevo usuario).
    const [editandoId, setEditandoId] = useState<number | null>(null);
    // Rol que tenía el usuario al abrirlo en edición: decide si está protegido.
    const [editandoRol, setEditandoRol] = useState<string | null>(null);
    // Gestor de Permisos (menú de usuario): sin Cambiar cuenta / Cambiar
    // contraseña, el rol solo puede hacerlo con pacientes. Este modal abre
    // cualquier usuario por su documento, así que aplica la misma regla que
    // Gestión de Usuarios.
    const menuUsuario = auth?.menuUsuario;
    const edicionUsuarioBloqueada =
        editandoId !== null &&
        !permiteSobreUsuario(menuUsuario, 'perfil', editandoRol);
    const pideContrasenaUsuario =
        camposUsuario.contrasena &&
        (editandoId === null ||
            permiteSobreUsuario(
                menuUsuario,
                'password',
                editandoRol,
                nuevoUsuario.rol,
            ));
    const rolesModalUsuario =
        editandoId !== null && menuUsuario?.perfil === false
            ? rolesList.filter((r) => esRolPaciente(r.Nombre))
            : rolesList;
    // Historial / Búsqueda
    const [histQuery, setHistQuery] = useState('');
    const [caso, setCaso] = useState<CasoDetalle | null>(null);
    const [histLoading, setHistLoading] = useState(false);
    const [histError, setHistError] = useState<string | null>(null);
    const [seg, setSeg] = useState({ ...EMPTY_SEG });
    const [aplicando, setAplicando] = useState(false);
    const [segOk, setSegOk] = useState(false);
    // Sin esto un rechazo del servidor (validación, permisos) no dejaba rastro
    // en pantalla y el formulario parecía haber guardado.
    const [segError, setSegError] = useState<string | null>(null);
    // Botón "Subir paquete" / "Anexar al paquete" del formulario Aplicar
    // Modificaciones. La etapa es el texto del botón mientras trabaja (unir
    // los PDF o subir); null = libre. El aviso de éxito dice qué se guardó.
    const [paqueteEtapa, setPaqueteEtapa] = useState<string | null>(null);
    const subiendoPaquete = paqueteEtapa !== null;
    const [paqueteOk, setPaqueteOk] = useState<string | null>(null);
    const [paqueteError, setPaqueteError] = useState<string | null>(null);
    // Formulario básico: estado propio para que, cuando un rol tenga los dos
    // formularios, lo que se escriba en uno no se mezcle con el otro ni sus
    // avisos de guardado se enciendan a la vez.
    const [segBasico, setSegBasico] = useState({ ...EMPTY_SEG_BASICO });
    const [aplicandoBasico, setAplicandoBasico] = useState(false);
    const [segBasicoOk, setSegBasicoOk] = useState(false);
    const [segBasicoError, setSegBasicoError] = useState<string | null>(null);
    // Formulario Hemo: igual al básico, con su propio estado por la misma razón.
    const [segHemo, setSegHemo] = useState({ ...EMPTY_SEG_HEMO });
    const [aplicandoHemo, setAplicandoHemo] = useState(false);
    const [segHemoOk, setSegHemoOk] = useState(false);
    const [segHemoError, setSegHemoError] = useState<string | null>(null);
    // Formulario Cvascular: copia del Hemo, con su propio estado.
    const [segCvascular, setSegCvascular] = useState({
        ...EMPTY_SEG_CVASCULAR,
    });
    const [aplicandoCvascular, setAplicandoCvascular] = useState(false);
    const [segCvascularOk, setSegCvascularOk] = useState(false);
    const [segCvascularError, setSegCvascularError] = useState<string | null>(
        null,
    );
    // Formulario Endo: copia del Hemo, con su propio estado.
    const [segEndo, setSegEndo] = useState({ ...EMPTY_SEG_ENDO });
    const [aplicandoEndo, setAplicandoEndo] = useState(false);
    const [segEndoOk, setSegEndoOk] = useState(false);
    const [segEndoError, setSegEndoError] = useState<string | null>(null);
    // Formulario Espe_Programa: solo anexa Observaciones CCX.
    const [segEspePrograma, setSegEspePrograma] = useState({
        ObservacionCCX: '',
    });
    const [aplicandoEspePrograma, setAplicandoEspePrograma] = useState(false);
    const [segEspeProgramaOk, setSegEspeProgramaOk] = useState(false);
    const [segEspeProgramaError, setSegEspeProgramaError] = useState<
        string | null
    >(null);
    const [borrarOpen, setBorrarOpen] = useState(false);
    const [borrarError, setBorrarError] = useState<string | null>(null);
    // Motivo por el cual se desactiva la radicación: lo escribe el usuario en
    // el diálogo y queda guardado con la fecha y hora de la baja.
    const [borrarMotivo, setBorrarMotivo] = useState('');
    // Modal "Radicaciones desactivadas": las radicaciones dadas de baja, con
    // su fecha, hora, autor y motivo. Exportable a Excel.
    const [desactOpen, setDesactOpen] = useState(false);
    const [desactRows, setDesactRows] = useState<DesactivadaRow[]>([]);
    const [desactLoading, setDesactLoading] = useState(false);
    const [desactError, setDesactError] = useState<string | null>(null);
    const [desactFiltro, setDesactFiltro] = useState('');
    const [desactDesde, setDesactDesde] = useState('');
    const [desactHasta, setDesactHasta] = useState('');
    const [desactOrden, setDesactOrden] = useState<Orden<ColDesactivada>>(null);
    const [desactOk, setDesactOk] = useState<string | null>(null);
    // Fila cuyo botón Activar se pulsó: abre la confirmación. El motivo es
    // opcional (lo que hay que justificar es la baja, no deshacerla).
    const [activarFila, setActivarFila] = useState<DesactivadaRow | null>(null);
    const [activarMotivo, setActivarMotivo] = useState('');
    const [activarError, setActivarError] = useState<string | null>(null);
    const [activando, setActivando] = useState(false);
    // Modal "Seguimiento Radicados": auditoría de cuánto tiempo pasa cada
    // radicación en cada estado. Se abre desde las seis pestañas.
    const [tiemposOpen, setTiemposOpen] = useState(false);
    const [tiemposRows, setTiemposRows] = useState<SeguimientoRow[]>([]);
    const [tiemposLoading, setTiemposLoading] = useState(false);
    const [tiemposError, setTiemposError] = useState<string | null>(null);
    const [tiemposTruncado, setTiemposTruncado] = useState(false);
    const [tiemposFiltro, setTiemposFiltro] = useState('');
    const [tiemposDesde, setTiemposDesde] = useState('');
    const [tiemposHasta, setTiemposHasta] = useState('');
    // Solo los tramos abiertos: las radicaciones que ahora mismo llevan tiempo
    // esperando en un estado, que es lo que la auditoría persigue.
    const [tiemposSoloEnCurso, setTiemposSoloEnCurso] = useState(false);
    const [tiemposOrden, setTiemposOrden] =
        useState<Orden<ColSeguimiento>>(null);
    // Caso que se buscó en el Historial y resultó estar desactivado: se avisa
    // con su motivo en vez de responder que no existe.
    const [histDesactivado, setHistDesactivado] =
        useState<AvisoDesactivado | null>(null);
    // El servidor dejó de reconocer la sesión (401 o 419). Se avisa en un
    // diálogo y una sola vez: cada consulta que falle por lo mismo levanta el
    // mismo aviso en lugar de inventar un mensaje sobre los datos.
    const [sesionExpirada, setSesionExpirada] = useState(false);
    // Modal "Rad sin Paquetes": radicaciones ambulatorias sin el PDF del
    // paquete, exportables a Excel.
    const [sinPaqueteOpen, setSinPaqueteOpen] = useState(false);
    const [sinPaqueteRows, setSinPaqueteRows] = useState<SinPaqueteRow[]>([]);
    const [sinPaqueteLoading, setSinPaqueteLoading] = useState(false);
    const [sinPaqueteError, setSinPaqueteError] = useState<string | null>(null);
    const [sinPaqueteFiltro, setSinPaqueteFiltro] = useState('');
    const [sinPaqueteDesde, setSinPaqueteDesde] = useState('');
    const [sinPaqueteHasta, setSinPaqueteHasta] = useState('');
    const [sinPaqueteOrden, setSinPaqueteOrden] =
        useState<Orden<ColSinPaquete>>(null);
    // Caso cuyo paquete se está subiendo desde la grilla (uno a la vez).
    const [sinPaqueteSubiendo, setSinPaqueteSubiendo] = useState<number | null>(
        null,
    );
    const [sinPaqueteOk, setSinPaqueteOk] = useState<string | null>(null);
    // Modal "Ver Programados": grilla con todas las radicaciones que están en
    // Estado QX = Programados, con sus datos de programación de cirugía.
    const [programadosOpen, setProgramadosOpen] = useState(false);
    // Qué grilla muestra el modal: la de cirugía (formulario completo) o la de
    // Hemodinamia (formulario Hemo, Estado QX "Programado x Hemodinamia"), la
    // de Cirugía Cardio Vascular (formulario Cvascular) o la de Endoscopia
    // (formulario Endo, Estado QX "Programado x Endoscopia").
    const [programadosTipo, setProgramadosTipo] =
        useState<TipoProgramados>('cirugia');
    const [programadosRows, setProgramadosRows] = useState<ProgramadoRow[]>([]);
    const [programadosLoading, setProgramadosLoading] = useState(false);
    const [programadosError, setProgramadosError] = useState<string | null>(
        null,
    );
    // Filtro de texto del modal: busca en N° caso, documento, paciente,
    // especialidad y médico a la vez.
    const [programadosFiltro, setProgramadosFiltro] = useState('');
    // Período de la cirugía (Fecha y Hora Prog.), como en Informes. Se filtra
    // en el navegador junto con el texto: la grilla ya llega completa.
    const [programadosDesde, setProgramadosDesde] = useState('');
    const [programadosHasta, setProgramadosHasta] = useState('');
    // Filtro por quirófano: '' = todos, 'sin' = sin quirófano, o el id.
    const [programadosQuirofano, setProgramadosQuirofano] = useState('');
    // Orden elegido en los encabezados de la grilla (null = el del servidor).
    // El servidor avisa cuando recortó la grilla por volumen; exportar
    // entonces pide todas.
    const [programadosTruncado, setProgramadosTruncado] = useState(false);
    const [programadosExportando, setProgramadosExportando] = useState(false);
    const [programadosOrden, setProgramadosOrden] =
        useState<Orden<ColProgramados>>(null);
    // Aviso de lo último que se hizo sobre una fila (editar o borrar). Vive
    // aparte del error para que un guardado bueno no borre un mensaje de fallo
    // anterior ni al revés.
    const [programadosOk, setProgramadosOk] = useState<string | null>(null);
    // Observaciones Prg desplegadas en la grilla (por id de fila). Se recortan
    // a una línea para que una nota larga no estire la fila; el chevron abre
    // el texto completo dentro de la misma celda. Es en la celda y no en un
    // panel flotante como en Informes: dentro del modal, un panel fijo quedaría
    // debajo del overlay y el clic sobre él cerraría el modal.
    const [progObsAbiertas, setProgObsAbiertas] = useState<Set<number>>(
        () => new Set(),
    );
    // Editar una programación desde la grilla: el formulario trabaja sobre una
    // copia de la fila, así cancelar no deja la grilla a medio cambiar.
    const [progEditOpen, setProgEditOpen] = useState(false);
    const [progEditRow, setProgEditRow] = useState<ProgramadoRow | null>(null);
    const [progEdit, setProgEdit] = useState({
        fecha_programacion: '',
        especialista_medico_id: '',
        quirofano_id: '',
        observaciones_prg: '',
    });
    const [progEditSaving, setProgEditSaving] = useState(false);
    const [progEditError, setProgEditError] = useState<string | null>(null);
    // Alerta de "Radicación existente o programada": el aviso del formulario
    // queda arriba de todo y se pierde de vista al pulsar guardar.
    const [alertaProgramacion, setAlertaProgramacion] = useState<string | null>(
        null,
    );
    // Borrar una programación: la fila pendiente de confirmación.
    const [progBorrarRow, setProgBorrarRow] = useState<ProgramadoRow | null>(
        null,
    );
    const [progBorrando, setProgBorrando] = useState(false);
    const [progBorrarError, setProgBorrarError] = useState<string | null>(null);
    // Firma del consentimiento (columnas Firma Anestesia y Firma Prof): el
    // modal con el QR que abre quien firma desde su celular.
    const [firmaRow, setFirmaRow] = useState<ProgramadoRow | null>(null);
    const [firmaTipo, setFirmaTipo] = useState<TipoFirma>('anestesia');
    const [firmaCargando, setFirmaCargando] = useState(false);
    const [firmaError, setFirmaError] = useState<string | null>(null);
    const [firmaUrl, setFirmaUrl] = useState<string | null>(null);
    const [firmaQr, setFirmaQr] = useState<string | null>(null);
    const [firmaExpira, setFirmaExpira] = useState<string | null>(null);
    const [firmaHecha, setFirmaHecha] = useState<EstadoFirma | null>(null);
    // Enlace al paquete que acaba de quedar firmado. Lo devuelve el servidor
    // al recibirlo y lleva pegada la versión del archivo nuevo: el de la
    // grilla apunta al de antes, y abrirlo sacaría el PDF sin la firma.
    const [firmaPaqueteUrl, setFirmaPaqueteUrl] = useState<string | null>(null);
    // En qué va el escrito de las firmas dentro del PDF (null = no está en
    // ello). Se hace aquí, en el navegador, y puede tardar en un paquete
    // grande, así que se le cuenta al usuario.
    const [firmaEstampando, setFirmaEstampando] = useState<string | null>(null);
    // null = sin novedad; 'copiado' = quedó en el portapapeles; 'manual' = el
    // navegador no dejó y el enlace quedó seleccionado para copiarlo a mano.
    const [firmaCopia, setFirmaCopia] = useState<'copiado' | 'manual' | null>(
        null,
    );
    // El campo que muestra el enlace: copiar fuera de https necesita que el
    // texto esté seleccionado en un campo del documento, y dentro del modal
    // tiene que ser uno que ya esté en pantalla (el foco está atrapado).
    const campoEnlaceFirma = useRef<HTMLInputElement>(null);
    // Cuando el consentimiento viene escaneado no hay texto que buscar y hay
    // que preguntar en qué página está el bloque de firma. Es un paso normal
    // del trámite, no una falla: va en su propio aviso y no en el de error.
    const [firmaPidePagina, setFirmaPidePagina] = useState(false);
    const [firmaAviso, setFirmaAviso] = useState<string | null>(null);
    const [firmaPagina, setFirmaPagina] = useState('');
    const [firmaPaginasPaquete, setFirmaPaginasPaquete] = useState(0);
    // Página por la que abrir el visor: la que diga el servidor, que sabe
    // dónde se señaló la última vez.
    const [firmaPaginaSugerida, setFirmaPaginaSugerida] = useState(1);
    // Modificar radicado (botón del Historial)
    const [modifOpen, setModifOpen] = useState(false);
    const [modifSaving, setModifSaving] = useState(false);
    const [modifError, setModifError] = useState<string | null>(null);
    const [modif, setModif] = useState({
        codservicio: '',
        Codesp: '',
        // EPS del paciente: si se cambia, se guarda en el paciente.
        eps: '',
        convenio: '',
        codMed: '',
        estRad: '',
        copago: false,
        valor_copago: '',
        paquete: null as File | null,
        fecAutorizacion: '',
        fechavenautorizacion: '',
        ObservacionTFX: '',
        procedimientos: [] as ProcRow[],
    });
    // Convenios que ofrece el modal: los de la EPS escogida (más el que ya
    // tenía el caso). Se vuelven a pedir al cambiar la EPS.
    const [modifConvenios, setModifConvenios] = useState<ConvenioOpt[]>([]);
    const [modifConveniosLoading, setModifConveniosLoading] = useState(false);
    const [borrando, setBorrando] = useState(false);
    const [histOk, setHistOk] = useState<string | null>(null);
    // Cotizaciones de conceptos no convenidos
    const [cotRows, setCotRows] = useState<CotizacionItem[]>([]);
    const [cotSaving, setCotSaving] = useState(false);
    const [cotOk, setCotOk] = useState(false);
    const [cotError, setCotError] = useState<string | null>(null);
    const [gridFilter, setGridFilter] = useState('');
    // Filtros de la grilla que se consultan al servidor. Arrancan con lo que
    // trae la URL, para que recargar la página los conserve.
    const [gridDesde, setGridDesde] = useState(casosListaFiltros.desde);
    const [gridHasta, setGridHasta] = useState(casosListaFiltros.hasta);
    const [gridServicio, setGridServicio] = useState(
        casosListaFiltros.servicio || 'todos',
    );
    const [gridAmbito, setGridAmbito] = useState(
        casosListaFiltros.ambito || 'todos',
    );
    const [gridEspecialidad, setGridEspecialidad] = useState(
        casosListaFiltros.especialidad || 'todas',
    );
    const [gridMedico, setGridMedico] = useState(
        casosListaFiltros.medico || 'todos',
    );
    const [gridCargando, setGridCargando] = useState(false);
    const gridHayFiltros =
        gridDesde !== '' ||
        gridHasta !== '' ||
        gridServicio !== 'todos' ||
        gridAmbito !== 'todos' ||
        gridEspecialidad !== 'todas' ||
        gridMedico !== 'todos';
    const gridFechasInvertidas =
        gridDesde !== '' && gridHasta !== '' && gridDesde > gridHasta;
    const gridMontado = useRef(false);

    // Al cambiar un filtro se vuelve a pedir solo la grilla: la pestaña, el
    // caso abierto y lo demás de la página se conservan.
    useEffect(() => {
        if (!gridMontado.current) {
            gridMontado.current = true;
            return;
        }
        if (gridFechasInvertidas) return;

        const timer = setTimeout(() => {
            router.get(
                '/tools/radicar-solicitud',
                {
                    ...(gridDesde ? { grid_desde: gridDesde } : {}),
                    ...(gridHasta ? { grid_hasta: gridHasta } : {}),
                    ...(gridServicio !== 'todos'
                        ? { grid_servicio: gridServicio }
                        : {}),
                    ...(gridAmbito !== 'todos'
                        ? { grid_ambito: gridAmbito }
                        : {}),
                    ...(gridEspecialidad !== 'todas'
                        ? { grid_especialidad: gridEspecialidad }
                        : {}),
                    ...(gridMedico !== 'todos'
                        ? { grid_medico: gridMedico }
                        : {}),
                },
                {
                    only: [
                        'casosLista',
                        'casosListaFiltros',
                        'casosListaTope',
                        'casosListaTruncada',
                    ],
                    preserveState: true,
                    preserveScroll: true,
                    replace: true,
                    onStart: () => setGridCargando(true),
                    onFinish: () => setGridCargando(false),
                },
            );
        }, 300);

        return () => clearTimeout(timer);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [
        gridDesde,
        gridHasta,
        gridServicio,
        gridAmbito,
        gridEspecialidad,
        gridMedico,
    ]);

    const limpiarFiltrosGrilla = () => {
        setGridDesde('');
        setGridHasta('');
        setGridServicio('todos');
        setGridAmbito('todos');
        setGridEspecialidad('todas');
        setGridMedico('todos');
    };

    // Lo que muestra la grilla: lo que devolvió el servidor con sus filtros,
    // acotado además por el buscador de texto. Es también lo que se exporta.
    const filtrarCasosPorTexto = (rows: CasoListaRow[]) => {
        const f = gridFilter.trim().toLowerCase();
        if (!f) return rows;

        return rows.filter((c) =>
            [
                String(c.codrad),
                c.paciente,
                c.documento ?? '',
                c.eps,
                ...c.procedimientos.map((p) => `${p.codigo} ${p.descripcion}`),
                c.convenio,
                c.servicio,
                nombreAmbito(c.ambito),
                c.estado,
            ]
                .join(' ')
                .toLowerCase()
                .includes(f),
        );
    };
    const casosFiltrados = useMemo(
        () => filtrarCasosPorTexto(casosLista),
        // eslint-disable-next-line react-hooks/exhaustive-deps
        [casosLista, gridFilter],
    );

    // Orden elegido en los encabezados. Sin orden se respeta el del servidor
    // (hospitalarias urgentes primero, luego la más reciente).
    const [gridOrden, setGridOrden] = useState<Orden<ColHistorial>>(null);
    const casosOrdenados = useMemo(
        () => ordenarFilas(casosFiltrados, gridOrden, valorOrdenHistorial),
        [casosFiltrados, gridOrden],
    );
    const ordenarGrilla = (col: ColHistorial) =>
        setGridOrden((o) => siguienteOrden(o, col));

    // Descarga en Excel la grilla con todos sus filtros y en el mismo orden.
    // Si la grilla llegó recortada por el tope de filas, se pide al servidor
    // la lista completa: el Excel no lleva límite de registros.
    const [exportandoGrilla, setExportandoGrilla] = useState(false);
    const exportarGrillaExcel = async () => {
        if (casosOrdenados.length === 0) return;

        let rows = casosOrdenados;
        if (casosListaTruncada) {
            setExportandoGrilla(true);
            try {
                const params = new URLSearchParams();
                const f = casosListaFiltros;
                if (f.desde) params.set('grid_desde', f.desde);
                if (f.hasta) params.set('grid_hasta', f.hasta);
                if (f.servicio) params.set('grid_servicio', f.servicio);
                if (f.ambito) params.set('grid_ambito', f.ambito);
                if (f.especialidad) {
                    params.set('grid_especialidad', f.especialidad);
                }
                if (f.medico) params.set('grid_medico', f.medico);
                const d = await traerParaExportar(
                    `/tools/radicar-solicitud/grilla-exportar?${params.toString()}`,
                );
                if (!d) return;
                rows = ordenarFilas(
                    filtrarCasosPorTexto(d.rows as CasoListaRow[]),
                    gridOrden,
                    valorOrdenHistorial,
                );
            } finally {
                setExportandoGrilla(false);
            }
        }
        if (rows.length === 0) return;

        const XLSX = await import('xlsx');

        const filas = rows.map((c) => ({
            'Caso N°': c.codrad,
            Ámbito: nombreAmbito(c.ambito),
            Fecha: c.fecha ?? '',
            Paciente: c.paciente,
            Identificación: c.documento ?? '',
            EPS: c.eps,
            'Códigos CUPS & procedimientos': c.procedimientos
                .map((p) => `${p.codigo} | ${p.descripcion}`)
                .join('; '),
            Convenio: c.convenio,
            'Servicio asignado': c.servicio,
            Estado: c.estado,
            Paquete: c.paqueteUrl ? 'Sí' : 'No',
            'Cotizaciones (PDF)': c.cotizaciones.length,
        }));

        const hoja = XLSX.utils.json_to_sheet(filas);
        hoja['!cols'] = anchosExcel(filas, 60);

        const libro = XLSX.utils.book_new();
        XLSX.utils.book_append_sheet(libro, hoja, 'Radicaciones');

        // El nombre del archivo lleva el rango filtrado, si lo hay.
        const rango =
            gridDesde || gridHasta
                ? `${gridDesde || 'inicio'}_a_${gridHasta || 'hoy'}`
                : new Date().toISOString().slice(0, 10);
        XLSX.writeFile(libro, `radicaciones-${rango}.xlsx`);
    };
    // Informes
    const [inf, setInf] = useState({ ...EMPTY_INF });
    const [infRows, setInfRows] = useState<InformeRow[] | null>(null);
    // El servidor avisa cuando recortó el informe por volumen.
    const [infTruncado, setInfTruncado] = useState(false);
    const [infLoading, setInfLoading] = useState(false);
    // Filtros que el servidor rechazó (p. ej. una fecha inválida). Sin esto,
    // el rechazo se veía como un informe sin resultados.
    const [infError, setInfError] = useState<string | null>(null);
    // Paginación del informe. Se hace en el navegador porque las filas ya
    // vienen todas en la respuesta: paginar contra el servidor obligaría a
    // reconstruir y reordenar el informe entero en cada cambio de página.
    // De paso, la grilla deja de pintar miles de filas de golpe.
    const [infPorPagina, setInfPorPagina] = useState(12);
    const [infPagina, setInfPagina] = useState(1);
    // Orden elegido en los encabezados (null = el del servidor, más reciente
    // primero). Se aplica a todas las filas, no solo a la página visible.
    const [infOrden, setInfOrden] = useState<Orden<ColInforme>>(null);
    // URL con la que se generó el resultado que se está viendo: exportar
    // repite esa misma consulta, sin tope, aunque se hayan tocado los filtros.
    const [infUrl, setInfUrl] = useState('');
    const [infExportando, setInfExportando] = useState(false);
    // Período de programados con el que se generó el informe que se está
    // viendo. Se guarda aparte de los inputs: si el usuario los cambia sin
    // volver a generar, la grilla debe seguir resaltando según lo aplicado.
    const [infPeriodoProg, setInfPeriodoProg] = useState({
        inicial: '',
        final: '',
        // Tipo de programado aplicado (solo CONSULTA GENERAL; vacío = todos).
        tipo: '',
    });

    // Texto largo del informe (Cambio y Observación) mostrado en un panel
    // flotante. Antes se expandía dentro de la celda y estiraba la fila, que
    // es lo que descolocaba la grilla. Solo uno abierto a la vez: dos paneles
    // flotantes se solaparían.
    const [flotante, setFlotante] = useState<{
        key: string;
        titulo: string;
        texto: string;
        top: number;
        left: number;
    } | null>(null);

    const form = useForm<RadicarForm>({
        codservicio: '',
        Codesp: '',
        codsubesp: '',
        codMed: '',
        Ndocumento: '',
        convenio: '',
        estRad: defaultEstadoId ? String(defaultEstadoId) : '',
        copago: false,
        valor_copago: '',
        paquete: null as File | null,
        // "Entrega al Servicio" no viaja en el formulario: la pone el servidor
        // y no se puede alterar (ver entregaAlServicio, más abajo).
        estcod: '',
        fecAutorizacion: '',
        fechavenautorizacion: '',
        ObservacionTFX: '',
        ObservacionCCX: '',
        procedimientos: [{ cusv_id: '', N_Autorizacion: '' }],
    });

    /**
     * Lo que va a quedar en "Entrega al Servicio" al guardar. No es un campo
     * del formulario: el servidor la pone sola, con la fecha del día, cuando
     * el Estado Actual lleva la palabra "Entregado". Aquí solo se adelanta lo
     * que va a pasar, para que quien radica lo vea antes de guardar.
     */
    const entregaAlServicio = useMemo(() => {
        const nombre = estados.find(
            (e) => String(e.id) === form.data.estRad,
        )?.Nombre;

        return esEstadoEntregado(nombre) ? today : '';
    }, [estados, form.data.estRad, today]);

    // Búsqueda automática del paciente por documento (debounced).
    useEffect(() => {
        const doc = form.data.Ndocumento.trim();
        if (!doc) {
            setPaciente(null);
            setAcuerdos([]);
            setConvenios([]);
            return;
        }
        const timer = setTimeout(() => {
            fetch(
                `/tools/radicar-solicitud/buscar-paciente?documento=${encodeURIComponent(doc)}`,
                { headers: { Accept: 'application/json' } },
            )
                // Sin sesión no se borran los datos del paciente en pantalla:
                // parecería que la cédula dejó de existir.
                .then((r) => (sesionCaducada(r) ? null : r.json()))
                .then((d) => {
                    if (!d) return;

                    if (d.found) {
                        setPaciente({
                            tipo_Docu: d.tipo_Docu ?? '',
                            nombre: d.nombre ?? '',
                            telefonos: d.telefonos ?? '',
                            eps: d.eps ?? '',
                        });
                        setAcuerdos(d.acuerdos ?? []);
                        const convs: ConvenioOpt[] = d.convenios ?? [];
                        setConvenios(convs);
                        // Si la EPS tiene un solo convenio, se selecciona solo.
                        form.setData(
                            'convenio',
                            convs.length === 1 ? convs[0].nit_Convenio : '',
                        );
                    } else {
                        setPaciente(null);
                        setAcuerdos([]);
                        setConvenios([]);
                        form.setData('convenio', '');
                    }
                })
                .catch(() => {
                    setPaciente(null);
                    setAcuerdos([]);
                    setConvenios([]);
                });
        }, 400);
        return () => clearTimeout(timer);
    }, [form.data.Ndocumento]);

    // Combobox de Especialidad: el usuario digita el código (o nombre) y se
    // filtran las especialidades de la tabla en tiempo real.
    const [espQuery, setEspQuery] = useState('');
    const [espOpen, setEspOpen] = useState(false);
    const espRef = useRef<HTMLDivElement>(null);

    useEffect(() => {
        const handler = (ev: MouseEvent) => {
            if (espRef.current && !espRef.current.contains(ev.target as Node)) {
                setEspOpen(false);
            }
        };
        document.addEventListener('mousedown', handler);
        return () => document.removeEventListener('mousedown', handler);
    }, []);

    const espFiltered = useMemo(() => {
        const q = espQuery.trim().toLowerCase();
        const list = especialidadesList.filter((e) => e.espcodser);
        if (!q) return list.slice(0, 50);
        return list
            .filter(
                (e) =>
                    String(e.espcodser).toLowerCase().includes(q) ||
                    e.Nombre.toLowerCase().includes(q),
            )
            .slice(0, 50);
    }, [especialidadesList, espQuery]);

    const selectEspecialidad = (e: EspecialidadOpt) => {
        form.setData('Codesp', String(e.espcodser));
        form.setData('codsubesp', '');
        setEspQuery(`${e.espcodser} — ${e.Nombre}`);
        setEspOpen(false);
    };

    // Combobox de Subespecialidad para el segmento de modificaciones (Historial).
    const [subQuery, setSubQuery] = useState('');
    const [subOpen, setSubOpen] = useState(false);
    const subRef = useRef<HTMLDivElement>(null);

    useEffect(() => {
        const handler = (ev: MouseEvent) => {
            if (subRef.current && !subRef.current.contains(ev.target as Node)) {
                setSubOpen(false);
            }
        };
        document.addEventListener('mousedown', handler);
        return () => document.removeEventListener('mousedown', handler);
    }, []);

    const subFiltered = useMemo(() => {
        const q = subQuery.trim().toLowerCase();
        const list = subespecialidades.filter((s) => s.cod_SubEspecialidad);
        if (!q) return list.slice(0, 50);
        return list
            .filter(
                (s) =>
                    s.Nombre.toLowerCase().includes(q) ||
                    String(s.cod_SubEspecialidad).toLowerCase().includes(q),
            )
            .slice(0, 50);
    }, [subespecialidades, subQuery]);

    const selectSubSeg = (s: SubEspecialidadOpt) => {
        setSeg((prev) => ({
            ...prev,
            codsubesp: String(s.cod_SubEspecialidad),
        }));
        setSubQuery(s.Nombre);
        setSubOpen(false);
    };

    // Catálogo local de CUPS seleccionados en el bloque de procedimientos
    // (los resultados del combobox se registran aquí para resolver nombre,
    // descripción normativa y factor por id).
    const [cupsCatalogo, setCupsCatalogo] = useState<Record<string, CupsOpt>>(
        {},
    );

    const cupsDe = (id: string): CupsOpt | undefined =>
        cupsCatalogo[id] ?? acuerdos.find((c) => String(c.id) === id);

    const cupsNombre = (id: string) => cupsDe(id)?.Nombre ?? '';

    const cupsInfo = (id: string) => {
        const c = cupsDe(id);
        if (!c) return '';
        const partes: string[] = [];
        if (c.tipofactor) partes.push(`Factor: ${c.tipofactor}`);
        return partes.join(' · ');
    };

    const setProc = (i: number, key: keyof ProcRow, value: string) =>
        form.setData(
            'procedimientos',
            form.data.procedimientos.map((p, idx) =>
                idx === i ? { ...p, [key]: value } : p,
            ),
        );

    const addProc = () =>
        form.setData('procedimientos', [
            ...form.data.procedimientos,
            { cusv_id: '', N_Autorizacion: '' },
        ]);

    const removeProc = (i: number) =>
        form.setData(
            'procedimientos',
            form.data.procedimientos.filter((_, idx) => idx !== i),
        );

    /**
     * Revisa el PDF del paquete apenas se escoge. Si pasa del tope, avisa y
     * limpia el campo: subir un archivo que el servidor va a rechazar solo
     * haría esperar la carga completa para nada. Devuelve el archivo, null si
     * no se escogió ninguno, o undefined si se rechazó.
     */
    const paqueteValido = (
        input: HTMLInputElement,
        avisar: (mensaje: string) => void,
    ): File | null | undefined => {
        const archivo = input.files?.[0] ?? null;
        if (!archivo) return null;

        if (archivo.size > paqueteMaxMb * 1024 * 1024) {
            const pesa = (archivo.size / (1024 * 1024)).toFixed(1);
            avisar(
                `El paquete pesa ${pesa} MB y el máximo permitido es ${paqueteMaxMb} MB.`,
            );
            input.value = '';
            return undefined;
        }

        return archivo;
    };

    const submit = (e: FormEvent) => {
        e.preventDefault();
        form.transform((data) => ({
            ...data,
            // Con ella el servidor sabe qué pestaña radica y qué permiso aplica.
            pestana: tab === 'hospitalario' ? 'hospitalario' : 'nueva',
            // Se envían los renglones con algún dato; el Código CUPS es obligatorio,
            // por eso un renglón con autorización pero sin CUPS se marca como error.
            procedimientos: data.procedimientos
                .filter((p) => p.cusv_id || p.N_Autorizacion)
                .map((p) => ({
                    cusv_id: p.cusv_id ? Number(p.cusv_id) : null,
                    N_Autorizacion: p.N_Autorizacion,
                })),
        }));
        form.post('/tools/radicar-solicitud', {
            preserveScroll: true,
            onSuccess: (page) => {
                const num = (page.props.flash as SharedData['flash'])
                    ?.casoRadicado;
                setCasoCreado(num ?? null);
                setPaciente(null);
                setEspQuery('');
                form.reset();
            },
        });
    };

    const setU = (campo: string, valor: string) =>
        setNuevoUsuario((prev) => ({ ...prev, [campo]: valor }));

    // Si el servidor manda listas nuevas, se adoptan.
    useEffect(() => {
        setMedicosList(medicos);
    }, [medicos]);

    useEffect(() => {
        setEspecialidadesList(especialidades);
    }, [especialidades]);

    // Cualquier consulta de la vista que reciba un 401 o un 419 avisa por aquí.
    useEffect(() => {
        const alCaducar = () => setSesionExpirada(true);
        window.addEventListener(EVENTO_SESION_CADUCADA, alCaducar);

        return () =>
            window.removeEventListener(EVENTO_SESION_CADUCADA, alCaducar);
    }, []);

    // Botón + del campo Especialidad: abre el modal con lo ya digitado en el
    // combobox precargado como nombre, para no volver a escribirlo.
    const openCrearEspecialidad = () => {
        setEspErrors({});
        setNuevaEsp({ ...EMPTY_ESPECIALIDAD, Nombre: espQuery.trim() });
        setEspCrearOpen(true);
        setEspOpen(false);
    };

    const submitNuevaEspecialidad = (e: FormEvent) => {
        e.preventDefault();
        setEspCreando(true);
        setEspErrors({});
        fetch('/tools/radicar-solicitud/crear-especialidad', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                Accept: 'application/json',
                'X-XSRF-TOKEN': getXsrfToken(),
            },
            body: JSON.stringify(nuevaEsp),
        })
            .then(async (r) => {
                if (r.status === 422) {
                    const data = await r.json();
                    const errs: Record<string, string> = {};
                    Object.entries(data.errors ?? {}).forEach(([k, v]) => {
                        errs[k] = Array.isArray(v) ? String(v[0]) : String(v);
                    });
                    setEspErrors(errs);
                    return null;
                }
                if (!r.ok) {
                    // El formulario solo tiene sitio para errores por campo;
                    // una sesión caída se avisa por su cuenta.
                    sesionCaducada(r);

                    return null;
                }

                return r.json();
            })
            .then((d) => {
                if (!d || !d.found) return;
                const esp: EspecialidadOpt = d.especialidad;
                // Entra a la lista y queda seleccionada en la radicación.
                setEspecialidadesList((prev) => [
                    ...prev.filter((x) => x.id !== esp.id),
                    esp,
                ]);
                selectEspecialidad(esp);
                setEspCrearOpen(false);
                setNuevaEsp({ ...EMPTY_ESPECIALIDAD });
            })
            .finally(() => setEspCreando(false));
    };

    // Botón + del campo Médico: abre el mismo modal de crear usuario, ya
    // posicionado en el rol Medico. Siempre es creación (no hay cédula que
    // buscar como en Identificación).
    const openCrearMedico = () => {
        setUserErrors({});
        setEditandoId(null);
        setModoUsuario('medico');
        setMedicoDestino('codMed');
        setNuevoUsuario({ ...EMPTY_USUARIO, rol: 'Medico' });
        setCrearOpen(true);
    };

    // Botón + del campo Especialista Médico (programación de cirugía): mismo
    // modal de crear médico, pero el médico creado queda seleccionado en el
    // campo de programación, no en el de Nueva Radicación.
    const openCrearEspecialista = (
        destino:
            | 'especialista'
            | 'especialistaHemo'
            | 'especialistaCvascular'
            | 'especialistaEndo' = 'especialista',
    ) => {
        setUserErrors({});
        setEditandoId(null);
        setModoUsuario('medico');
        setMedicoDestino(destino);
        setNuevoUsuario({ ...EMPTY_USUARIO, rol: 'Medico' });
        setCrearOpen(true);
    };

    const openCrearUsuario = () => {
        setUserErrors({});
        setModoUsuario('paciente');
        const doc = form.data.Ndocumento.trim();

        // Campo de identificación vacío → crear un nuevo usuario.
        if (!doc) {
            setEditandoId(null);
            setNuevoUsuario({ ...EMPTY_USUARIO });
            setCrearOpen(true);
            return;
        }

        // Hay una cédula: si el usuario existe se abre en modo edición con sus
        // datos precargados; si no existe se abre en modo creación.
        fetch(
            `/tools/radicar-solicitud/editar-paciente?documento=${encodeURIComponent(doc)}`,
            { headers: { Accept: 'application/json' } },
        )
            // Sin sesión no se abre el modal: se abriría en blanco, como si la
            // cédula no estuviera registrada, y guardar crearía un duplicado.
            .then((r) => (sesionCaducada(r) ? null : r.json()))
            .then((d) => {
                if (!d) return;

                if (d.found && d.usuario) {
                    setEditandoId(d.usuario.id);
                    setEditandoRol(d.usuario.rol ?? null);
                    setNuevoUsuario({
                        name: d.usuario.name ?? '',
                        rol: d.usuario.rol ?? 'paciente',
                        Apellido1: d.usuario.Apellido1 ?? '',
                        apellido2: d.usuario.apellido2 ?? '',
                        tipo_Docu: d.usuario.tipo_Docu ?? '',
                        Numero_D: d.usuario.Numero_D ?? doc,
                        email: d.usuario.email ?? '',
                        Telefono1: d.usuario.Telefono1 ?? '',
                        telefono2: d.usuario.telefono2 ?? '',
                        Direccion: d.usuario.Direccion ?? '',
                        Eps: d.usuario.Eps ?? '',
                        codesp: d.usuario.codesp ?? '',
                        password: '',
                        password_confirmation: '',
                    });
                } else {
                    setEditandoId(null);
                    setNuevoUsuario({ ...EMPTY_USUARIO, Numero_D: doc });
                }
                setCrearOpen(true);
            })
            .catch(() => {
                setEditandoId(null);
                setNuevoUsuario({ ...EMPTY_USUARIO, Numero_D: doc });
                setCrearOpen(true);
            });
    };

    const submitNuevoUsuario = (e: FormEvent) => {
        e.preventDefault();
        setCreando(true);
        setUserErrors({});
        const esEdicion = editandoId !== null;
        const url = esEdicion
            ? `/tools/radicar-solicitud/paciente/${editandoId}`
            : '/tools/radicar-solicitud/crear-paciente';
        fetch(url, {
            method: esEdicion ? 'PUT' : 'POST',
            headers: {
                'Content-Type': 'application/json',
                Accept: 'application/json',
                'X-XSRF-TOKEN': getXsrfToken(),
            },
            body: JSON.stringify(nuevoUsuario),
        })
            .then(async (r) => {
                if (r.status === 422) {
                    const data = await r.json();
                    const errs: Record<string, string> = {};
                    Object.entries(data.errors ?? {}).forEach(([k, v]) => {
                        errs[k] = Array.isArray(v) ? String(v[0]) : String(v);
                    });
                    setUserErrors(errs);
                    return null;
                }
                if (r.status === 403) {
                    // Sin "Cambiar cuenta" para ese usuario (Gestor de
                    // Permisos): se dice en el modal en lugar de no hacer nada.
                    setUserErrors({ general: await mensajeDeError(r) });
                    return null;
                }
                if (!r.ok) {
                    // Igual que en especialidades: el modal solo muestra
                    // errores por campo, así que la sesión se avisa aparte.
                    sesionCaducada(r);

                    return null;
                }

                return r.json();
            })
            .then((d) => {
                if (!d || !d.found) return;

                // Modal abierto desde el campo Médico y el usuario guardado es
                // un médico: entra al selector y queda seleccionado, sin tocar
                // los datos del paciente de la radicación.
                if (modoUsuario === 'medico' && d.rol === 'Medico') {
                    const medico: MedicoOpt = {
                        id: d.id,
                        name: d.nombres ?? '',
                        Apellido1: d.apellido1 ?? '',
                        apellido2: d.apellido2 ?? '',
                    };
                    setMedicosList((prev) => [
                        ...prev.filter((m) => m.id !== medico.id),
                        medico,
                    ]);
                    // Según de dónde se abrió el modal, el médico creado entra
                    // al selector de Nueva Radicación o al de Especialista de la
                    // programación de cirugía.
                    if (medicoDestino === 'especialista') {
                        setSegField(
                            'especialista_medico_id',
                            String(medico.id),
                        );
                    } else if (medicoDestino === 'especialistaHemo') {
                        setSegHemoField(
                            'especialista_medico_id',
                            String(medico.id),
                        );
                    } else if (medicoDestino === 'especialistaCvascular') {
                        setSegCvascularField(
                            'especialista_medico_id',
                            String(medico.id),
                        );
                    } else if (medicoDestino === 'especialistaEndo') {
                        setSegEndoField(
                            'especialista_medico_id',
                            String(medico.id),
                        );
                    } else {
                        form.setData('codMed', String(medico.id));
                    }
                    setCrearOpen(false);
                    setEditandoId(null);
                    setNuevoUsuario({ ...EMPTY_USUARIO });
                    return;
                }

                // Flujo de paciente: se carga en la radicación.
                setPaciente({
                    tipo_Docu: d.tipo_Docu ?? '',
                    nombre: d.nombre ?? '',
                    telefonos: d.telefonos ?? '',
                    eps: d.eps ?? '',
                });
                setAcuerdos(d.acuerdos ?? []);
                const convs: ConvenioOpt[] = d.convenios ?? [];
                setConvenios(convs);
                form.setData(
                    'convenio',
                    convs.length === 1 ? convs[0].nit_Convenio : '',
                );
                if (d.documento) form.setData('Ndocumento', d.documento);
                setCrearOpen(false);
                setEditandoId(null);
                setNuevoUsuario({ ...EMPTY_USUARIO });

                // Consulta e Historial de Casos resuelve el paciente de cada
                // radicación al leerla, así que basta con volver a pedir los
                // datos para que el nombre —o la cédula, que el servidor ya
                // repuntó en las radicaciones— aparezca actualizado sin
                // recargar la vista. Los demás usuarios lo ven en su próxima
                // consulta, sin importar su rol.
                if (esEdicion) {
                    router.reload({ only: ['casosLista'] });
                    // El caso abierto se vuelve a pedir por su consecutivo y
                    // no por lo que hay en el buscador: si lo que cambió fue
                    // justamente la cédula, buscar por la vieja ya no daría
                    // con él.
                    if (caso) consultarCaso(String(caso.codrad));
                }
            })
            .finally(() => setCreando(false));
    };

    const consultarCaso = (qOverride?: string) => {
        const q = (qOverride ?? histQuery).trim();
        if (!q) return;
        setHistLoading(true);
        setHistError(null);
        setHistOk(null);
        setHistDesactivado(null);
        setSegOk(false);
        fetch(
            `/tools/radicar-solicitud/buscar-caso?q=${encodeURIComponent(q)}`,
            { headers: { Accept: 'application/json' } },
        )
            // Una consulta que falla no es un caso inexistente: con la sesión
            // caída se respondía "no se encontró", y el usuario reintentaba
            // convencido de que el problema era el número que digitó.
            .then(async (r) => {
                if (!r.ok) {
                    setHistError(await mensajeDeError(r));
                    return null;
                }

                return r.json();
            })
            .then((d) => {
                if (!d) return;

                if (d.found) {
                    setCaso(d.caso);
                    // MAOS refleja lo que ya tiene el caso; el resto del
                    // formulario arranca en blanco para diligenciar el cambio.
                    setSeg({ ...EMPTY_SEG, maos: d.caso.maos ?? false });
                    setSubQuery('');
                } else {
                    setCaso(null);
                    // Puede no estar porque alguien la desactivó: decirlo
                    // evita que el usuario reintente creyendo que digitó mal.
                    if (d.desactivado) {
                        setHistDesactivado(d.desactivado as AvisoDesactivado);
                    } else {
                        setHistError(
                            'No se encontró ningún caso con ese consecutivo o cédula.',
                        );
                    }
                }
            })
            .catch(() => setHistError('Ocurrió un error al consultar.'))
            .finally(() => setHistLoading(false));
    };

    const setSegField = (campo: string, valor: string) =>
        setSeg((prev) => ({ ...prev, [campo]: valor }));

    /**
     * Lo que va a quedar en "Fecha Recibido Serv" al aplicar el movimiento. No
     * es un campo de los formularios del Historial: la sella el servidor, con
     * la fecha del día, cuando el Estado Actual pasa a uno que lleve la palabra
     * "Recibido". Aquí solo se adelanta lo que va a pasar.
     *
     * Con cualquier otro estado se muestra la que ya tiene el caso —el
     * movimiento no la toca—, y vacío si el servicio todavía no la ha recibido.
     */
    const fechaRecibidoServ = (estRadEscogido: string) => {
        const nombre = estados.find(
            (e) => String(e.id) === estRadEscogido,
        )?.Nombre;

        return esEstadoRecibido(nombre) ? today : (caso?.fecreci ?? '');
    };

    /** ¿El movimiento que se está diligenciando sella hoy la Fecha Recibido Serv? */
    const sellaRecibidoServ = (estRadEscogido: string) =>
        esEstadoRecibido(
            estados.find((e) => String(e.id) === estRadEscogido)?.Nombre,
        );

    // El Estado QX escogido en "Aplicar Modificaciones" corresponde a
    // "Programados": solo entonces se piden los datos de la cirugía programada.
    const segEsProgramado = useMemo(
        () =>
            esEstadoProgramado(
                estadosSecundarios.find(
                    (s) => String(s.id) === String(seg.codestsecundario),
                )?.Nombre,
            ),
        [estadosSecundarios, seg.codestsecundario],
    );

    // Cambiar el Estado QX. Al dejar de ser "Programados" se limpian los tres
    // campos de programación para que no viajen valores de un estado anterior.
    // La usan el formulario completo y el de Hemo.
    const cambiosEstadoQx = (valor: string) => {
        const programado = esEstadoProgramado(
            estadosSecundarios.find((s) => String(s.id) === valor)?.Nombre,
        );

        return {
            codestsecundario: valor,
            ...(programado
                ? {}
                : {
                      fecha_programacion: '',
                      especialista_medico_id: '',
                      quirofano_id: '',
                      observaciones_prg: '',
                  }),
        };
    };

    const setEstadoQx = (valor: string) =>
        setSeg((prev) => ({ ...prev, ...cambiosEstadoQx(valor) }));

    // Formulario Hemo: mismo Estado QX y misma programación que el completo.
    const setSegHemoField = (campo: string, valor: string) =>
        setSegHemo((prev) => ({ ...prev, [campo]: valor }));

    // Al dejar "Revisión Clínica Hemodinamia" se descarta el texto escrito en
    // sus observaciones, para que no viaje con otro estado.
    const setEstadoQxHemo = (valor: string) =>
        setSegHemo((prev) => ({
            ...prev,
            ...cambiosEstadoQx(valor),
            ...(esEstadoRevisionHemo(
                estadosSecundarios.find((s) => String(s.id) === valor)?.Nombre,
            )
                ? {}
                : { obs_revision_hemo: '' }),
        }));

    const segHemoEsRevision = useMemo(
        () =>
            esEstadoRevisionHemo(
                estadosSecundarios.find(
                    (s) => String(s.id) === String(segHemo.codestsecundario),
                )?.Nombre,
            ),
        [estadosSecundarios, segHemo.codestsecundario],
    );

    const segHemoEsProgramado = useMemo(
        () =>
            esEstadoProgramado(
                estadosSecundarios.find(
                    (s) => String(s.id) === String(segHemo.codestsecundario),
                )?.Nombre,
            ),
        [estadosSecundarios, segHemo.codestsecundario],
    );

    // Formulario Cvascular: igual que el Hemo.
    const setSegCvascularField = (campo: string, valor: string) =>
        setSegCvascular((prev) => ({ ...prev, [campo]: valor }));

    const setEstadoQxCvascular = (valor: string) =>
        setSegCvascular((prev) => ({ ...prev, ...cambiosEstadoQx(valor) }));

    const segCvascularEsProgramado = useMemo(
        () =>
            esEstadoProgramado(
                estadosSecundarios.find(
                    (s) =>
                        String(s.id) === String(segCvascular.codestsecundario),
                )?.Nombre,
            ),
        [estadosSecundarios, segCvascular.codestsecundario],
    );

    // Formulario Endo: igual que el Hemo.
    const setSegEndoField = (campo: string, valor: string) =>
        setSegEndo((prev) => ({ ...prev, [campo]: valor }));

    const setEstadoQxEndo = (valor: string) =>
        setSegEndo((prev) => ({ ...prev, ...cambiosEstadoQx(valor) }));

    const segEndoEsProgramado = useMemo(
        () =>
            esEstadoProgramado(
                estadosSecundarios.find(
                    (s) => String(s.id) === String(segEndo.codestsecundario),
                )?.Nombre,
            ),
        [estadosSecundarios, segEndo.codestsecundario],
    );

    // Trae la grilla desde el servidor. Se usa al abrir el modal y después de
    // editar o borrar una fila: como el orden depende de la fecha programada,
    // corregirla puede mover la fila de sitio y solo el servidor sabe dónde.
    const cargarProgramados = (tipo = programadosTipo) => {
        setProgramadosLoading(true);
        setProgramadosError(null);
        const url =
            tipo === 'cirugia'
                ? '/tools/radicar-solicitud/programados'
                : `/tools/radicar-solicitud/programados?tipo=${tipo}`;
        fetch(url, {
            headers: { Accept: 'application/json' },
        })
            .then(async (r) => {
                // El motivo real (sesión caída, permisos, error del servidor)
                // vale más que un "no fue posible" que no dice qué hacer.
                if (!r.ok) {
                    setProgramadosError(await mensajeDeError(r));
                    return null;
                }

                return r.json();
            })
            .then((d) => {
                if (d === null) return;

                if (Array.isArray(d.rows)) {
                    setProgramadosRows(d.rows);
                    setProgramadosTruncado(Boolean(d.truncado));
                } else {
                    setProgramadosError(
                        'No fue posible cargar las programaciones.',
                    );
                }
            })
            .catch(() =>
                setProgramadosError(
                    'Ocurrió un error al cargar las programaciones.',
                ),
            )
            .finally(() => setProgramadosLoading(false));
    };

    // Abre el modal "Ver Programados" y trae la grilla desde el servidor.
    const abrirProgramados = (tipo: TipoProgramados = 'cirugia') => {
        setProgramadosTipo(tipo);
        // Sin esto se veían un instante las filas de la otra grilla.
        setProgramadosRows([]);
        setProgramadosTruncado(false);
        setProgramadosOpen(true);
        setProgramadosFiltro('');
        setProgramadosDesde('');
        setProgramadosHasta('');
        setProgramadosQuirofano('');
        setProgramadosOrden(null);
        setProgramadosOk(null);
        setProgObsAbiertas(new Set());
        cargarProgramados(tipo);
    };

    const alternarProgObs = (id: number) =>
        setProgObsAbiertas((prev) => {
            const sig = new Set(prev);
            if (sig.has(id)) {
                sig.delete(id);
            } else {
                sig.add(id);
            }
            return sig;
        });

    // Botón "Ver radicado" de la fila: cierra el modal y deja el caso abierto
    // en el Historial, que es donde se consulta y se modifica.
    const verRadicadoProgramado = (r: ProgramadoRow) => {
        setProgramadosOpen(false);
        setTab('historial');
        setHistQuery(String(r.codrad));
        consultarCaso(String(r.codrad));
    };

    // Botón "Editar" de la fila: abre el formulario con lo que hoy tiene la
    // programación.
    const abrirEditarProgramacion = (r: ProgramadoRow) => {
        setProgEditRow(r);
        setProgEdit({
            fecha_programacion: r.fechaProgramacionInput ?? '',
            especialista_medico_id: r.especialistaId
                ? String(r.especialistaId)
                : '',
            quirofano_id: r.quirofanoId ? String(r.quirofanoId) : '',
            // Las observaciones son acumulables: lo registrado se muestra
            // aparte y aquí solo se escribe lo nuevo.
            observaciones_prg: '',
        });
        setProgEditError(null);
        setProgEditOpen(true);
    };

    const guardarProgramacion = () => {
        if (!progEditRow) return;
        setProgEditSaving(true);
        setProgEditError(null);
        fetch(`/tools/radicar-solicitud/programacion/${progEditRow.id}`, {
            method: 'PUT',
            headers: {
                Accept: 'application/json',
                'Content-Type': 'application/json',
                'X-XSRF-TOKEN': getXsrfToken(),
            },
            body: JSON.stringify(progEdit),
        })
            .then(async (r) => {
                if (r.status === 422) {
                    const d = await r.json();
                    const primero = Object.values(
                        (d.errors ?? {}) as Record<string, string[]>,
                    )[0]?.[0];
                    setProgEditError(
                        primero ?? 'Revisa los datos de la programación.',
                    );
                    setAlertaProgramacion(
                        d.errors?.programacion_existente?.[0] ?? null,
                    );
                    return null;
                }
                if (!r.ok) {
                    setProgEditError(await mensajeDeError(r));
                    return null;
                }
                return r.json();
            })
            .then((d) => {
                if (d && d.ok) {
                    const num = progEditRow.codrad;
                    setProgEditOpen(false);
                    setProgEditRow(null);
                    setProgramadosOk(
                        `La programación del caso #${num} fue actualizada.`,
                    );
                    cargarProgramados();
                }
            })
            .catch(() =>
                setProgEditError('No fue posible guardar la programación.'),
            )
            .finally(() => setProgEditSaving(false));
    };

    const borrarProgramacion = () => {
        if (!progBorrarRow) return;
        setProgBorrando(true);
        setProgBorrarError(null);
        fetch(`/tools/radicar-solicitud/programacion/${progBorrarRow.id}`, {
            method: 'DELETE',
            headers: {
                Accept: 'application/json',
                'X-XSRF-TOKEN': getXsrfToken(),
            },
        })
            .then(async (r) => {
                if (!r.ok) {
                    setProgBorrarError(await mensajeDeError(r));
                    return null;
                }
                return r.json();
            })
            .then((d) => {
                if (d && d.ok) {
                    const num = progBorrarRow.codrad;
                    setProgBorrarRow(null);
                    setProgramadosOk(
                        `Se eliminó la programación del caso #${num}.`,
                    );
                    cargarProgramados();
                }
            })
            .catch(() =>
                setProgBorrarError('No fue posible eliminar la programación.'),
            )
            .finally(() => setProgBorrando(false));
    };

    // Abre el modal de una de las columnas de firma.
    //
    // Si la firma ya está dada pero todavía no entró al PDF —cerraron la
    // pantalla antes de que terminara— no se pide una firma nueva: se termina
    // de escribir la que ya hay. En los demás casos nace un turno nuevo, de
    // modo que un QR que quedó en pantalla de alguien más deja de servir.
    const abrirFirma = (r: ProgramadoRow, tipo: TipoFirma) => {
        setFirmaRow(r);
        setFirmaTipo(tipo);
        setFirmaError(null);
        setFirmaUrl(null);
        setFirmaQr(null);
        setFirmaExpira(null);
        setFirmaCopia(null);
        setFirmaHecha(null);
        setFirmaPaqueteUrl(null);
        setFirmaPidePagina(false);
        setFirmaAviso(null);
        setFirmaPagina('');
        setFirmaPaginasPaquete(0);
        setFirmaPaginaSugerida(1);

        const firma = r.firmas?.[tipo];
        if (firma?.estado === 'firmada' && !firma.estampada) {
            aplicarFirmasAlPdf(r, tipo, firma);
            return;
        }

        pedirTurnoFirma(r, tipo, {});
    };

    /**
     * Escribe dentro del paquete PDF las firmas que ya están dadas.
     *
     * El dibujo se hace aquí, en el navegador, y no en el servidor: la
     * librería de PHP que reescribe PDF no abre los PDF 1.5+ con referencias
     * comprimidas, que es como viene buena parte de los escaneos del hospital.
     * pdf-lib sí los abre, y es la misma librería con la que ya se unen los
     * paquetes al anexar documentos.
     *
     * Se parte siempre del paquete original y se vuelven a poner todas las
     * firmas vigentes: así, repetir una firma borra de verdad la anterior en
     * lugar de taparla.
     */
    const aplicarFirmasAlPdf = async (
        r: ProgramadoRow,
        tipo: TipoFirma,
        firma: EstadoFirma,
    ) => {
        setFirmaEstampando('Preparando el documento…');
        setFirmaError(null);
        try {
            const res = await fetch(`/tools/radicar-solicitud/firma/${r.id}`, {
                headers: { Accept: 'application/json' },
            });
            if (!res.ok) {
                setFirmaError(await mensajeDeError(res));
                return;
            }
            const datos = await res.json();
            if (!datos.firmas?.length) {
                setFirmaError('No hay firmas que aplicar a este paquete.');
                return;
            }

            setFirmaEstampando('Descargando el paquete…');
            const base = await fetch(datos.base);
            if (!base.ok) {
                setFirmaError(
                    `No se pudo leer el PDF del paquete: ${await mensajeDeError(base)}`,
                );
                return;
            }
            const bytesBase = await base.arrayBuffer();

            const firmas = await Promise.all(
                datos.firmas.map(
                    async (f: {
                        id: number;
                        imagen: string;
                        [k: string]: unknown;
                    }) => ({
                        ...f,
                        imagen: await (await fetch(f.imagen)).arrayBuffer(),
                    }),
                ),
            );

            setFirmaEstampando('Escribiendo las firmas…');
            const { estamparConsentimientos, ErrorEstampado } = await import(
                '@/lib/estampar-consentimiento'
            );

            let estampado: { incremental: boolean; bytes: Uint8Array };
            try {
                estampado = await estamparConsentimientos(bytesBase, firmas);
            } catch (e) {
                setFirmaError(
                    e instanceof ErrorEstampado
                        ? e.message
                        : 'No fue posible escribir las firmas en el PDF.',
                );
                return;
            }

            setFirmaEstampando('Guardando el paquete firmado…');

            // Lo normal es mandar solo el incremento (unos KB): el servidor lo
            // pega al original sin que este vuelva a viajar. Si esa vía falla
            // del lado del servidor, se manda el PDF completo, que es el
            // original con el incremento pegado.
            const enviar = (incremental: boolean) => {
                const cuerpo = new FormData();
                // El cast es solo de tipos (TS 5.7+ no acepta el Uint8Array
                // de pdf-lib como BlobPart); evita copiar bytes de más.
                if (incremental) {
                    cuerpo.append(
                        'incremento',
                        new File(
                            [estampado.bytes as BlobPart],
                            'incremento.bin',
                            { type: 'application/octet-stream' },
                        ),
                    );
                    cuerpo.append('paquete_original', datos.paqueteOriginal);
                    cuerpo.append('base_bytes', String(bytesBase.byteLength));
                } else {
                    const partes: BlobPart[] = estampado.incremental
                        ? [bytesBase, estampado.bytes as BlobPart]
                        : [estampado.bytes as BlobPart];
                    cuerpo.append(
                        'paquete',
                        new File(partes, 'paquete.pdf', {
                            type: 'application/pdf',
                        }),
                    );
                }
                cuerpo.append('paquete_base', datos.paqueteActual);
                datos.firmas.forEach((f: { id: number }) =>
                    cuerpo.append('firmas[]', String(f.id)),
                );

                return fetch(`/tools/radicar-solicitud/firma/${r.id}`, {
                    method: 'POST',
                    headers: {
                        Accept: 'application/json',
                        'X-XSRF-TOKEN': getXsrfToken(),
                    },
                    body: cuerpo,
                });
            };

            const porIncremento =
                estampado.incremental && Boolean(datos.paqueteOriginal);
            let guardado = await enviar(porIncremento);
            // Un 409 (el paquete cambió) o un 422 de validación valen igual
            // para el PDF completo; solo un fallo del servidor merece reintento.
            if (porIncremento && guardado.status >= 500) {
                guardado = await enviar(false);
            }

            if (!guardado.ok) {
                setFirmaError(await mensajeDeError(guardado));
                return;
            }

            const nuevo = await guardado
                .json()
                .catch(() => null as { paqueteUrl?: string | null } | null);

            setFirmaHecha({ ...firma, estampada: true });
            setFirmaPaqueteUrl(nuevo?.paqueteUrl ?? null);
            marcarFirmaEnGrilla(
                r.codrad,
                tipo,
                { ...firma, estampada: true },
                nuevo?.paqueteUrl ?? null,
            );
        } catch {
            setFirmaError(
                'No fue posible escribir las firmas en el PDF. Revise su conexión e intente de nuevo.',
            );
        } finally {
            setFirmaEstampando(null);
        }
    };

    // Deja la grilla al día sin volver a pedirla entera. El enlace del
    // paquete también cambia al estampar —lleva la versión del archivo— y hay
    // que renovarlo en todas las filas del caso, o el botón "Ver PDF" seguiría
    // abriendo el paquete de antes de la firma.
    const marcarFirmaEnGrilla = (
        codrad: number,
        tipo: TipoFirma,
        estado: EstadoFirma,
        paqueteUrl?: string | null,
    ) =>
        setProgramadosRows((rows) =>
            rows.map((f) =>
                f.codrad === codrad
                    ? {
                          ...f,
                          firmas: { ...f.firmas, [tipo]: estado },
                          paqueteUrl: paqueteUrl ?? f.paqueteUrl,
                      }
                    : f,
            ),
        );

    const pedirTurnoFirma = async (
        r: ProgramadoRow,
        tipo: TipoFirma,
        donde: { pagina_manual?: number | null; ubicacion?: UbicacionFirma },
    ) => {
        setFirmaCargando(true);
        setFirmaError(null);
        try {
            const res = await fetch(
                `/tools/radicar-solicitud/firma/${r.id}/${tipo}`,
                {
                    method: 'POST',
                    headers: {
                        Accept: 'application/json',
                        'Content-Type': 'application/json',
                        'X-XSRF-TOKEN': getXsrfToken(),
                    },
                    body: JSON.stringify(donde),
                },
            );

            const d = await res.json().catch(() => null);

            if (!res.ok) {
                setFirmaError(d?.message ?? (await mensajeDeError(res)));
                return;
            }

            // El paquete vino escaneado: no hay texto donde buscar el bloque
            // de firma, así que hay que señalarlo sobre la imagen de la hoja.
            // No es un error —es como llega la mayoría de los paquetes—, de
            // modo que se muestra como la indicación que es.
            if (d?.requiereUbicacion) {
                setFirmaPidePagina(true);
                setFirmaAviso(d.message ?? null);
                setFirmaPaginasPaquete(Number(d.paginasPaquete) || 0);
                setFirmaPaginaSugerida(
                    Math.max(1, Number(d.paginaSugerida) || 1),
                );
                setFirmaUrl(null);
                setFirmaQr(null);
                return;
            }

            setFirmaPidePagina(false);
            setFirmaAviso(null);
            setFirmaUrl(d.url);
            setFirmaExpira(d.expiraAt);
            setFirmaQr(d.url ? await generarQr(d.url) : null);
            // Por si hay que volver a señalar: el visor abre en la página
            // donde quedó esta firma, no en la aproximada del formato.
            if (d.pagina) setFirmaPaginaSugerida(Number(d.pagina));
        } catch {
            setFirmaError('No fue posible generar el código QR.');
        } finally {
            setFirmaCargando(false);
        }
    };

    /**
     * Vuelve a abrir el visor para señalar dónde va la firma, aunque ya se
     * haya señalado antes.
     *
     * Hace falta porque lo señalado se guarda y se reutiliza en cada QR de ese
     * caso: sin esto, un punto marcado en el sitio equivocado se quedaba así y
     * la única salida era borrar la programación y volver a crearla.
     */
    const reubicarFirma = () => {
        setFirmaError(null);
        setFirmaUrl(null);
        setFirmaQr(null);
        setFirmaAviso(
            'Señale otra vez sobre la hoja dónde van el nombre, el documento y la firma. Lo que marque reemplaza lo anterior y se usa de aquí en adelante para este caso.',
        );
        setFirmaPidePagina(true);
    };

    // El QR se dibuja en el navegador y la librería se carga solo al abrir el
    // modal, para no engordar la vista con algo que casi nunca se usa.
    const generarQr = async (url: string) => {
        const QRCode = (await import('qrcode')).default;
        return QRCode.toDataURL(url, {
            width: 320,
            margin: 1,
            errorCorrectionLevel: 'M',
        });
    };

    // Se copia con copiarTexto porque navigator.clipboard no existe mientras
    // el sitio se sirva por http. Y un fallo al copiar no se avisa por
    // setFirmaError: ese aviso reemplaza el cuerpo del modal, así que borraba
    // de la pantalla el QR, el enlace y la espera de la firma, y terminaba
    // pidiendo copiar a mano un enlace que ya no se veía.
    const copiarEnlaceFirma = async () => {
        if (!firmaUrl) return;

        const copiado = await copiarTexto(firmaUrl, campoEnlaceFirma.current);
        setFirmaCopia(copiado ? 'copiado' : 'manual');

        if (copiado) {
            window.setTimeout(() => setFirmaCopia(null), 2500);
        }
    };

    // Mientras el QR está en pantalla se pregunta cada pocos segundos si ya
    // firmaron: quien atiende la grilla ve el resultado sin recargar nada.
    useEffect(() => {
        if (!firmaRow || !firmaUrl || firmaHecha) return;

        const fila = firmaRow;
        const tipo = firmaTipo;
        let vivo = true;

        const preguntar = async () => {
            try {
                const res = await fetch(
                    `/tools/radicar-solicitud/firma/${fila.id}/${tipo}`,
                    { headers: { Accept: 'application/json' } },
                );
                if (!res.ok || !vivo) return;
                const d = await res.json();
                if (!vivo || d.estado !== 'firmada') return;

                const firmada: EstadoFirma = {
                    estado: 'firmada',
                    nombre: d.nombre,
                    documento: d.documento,
                    firmadoAt: d.firmadoAt,
                    estampada: d.estampada === true,
                };
                marcarFirmaEnGrilla(fila.codrad, tipo, firmada);

                // Ya firmó: ahora hay que escribirlo dentro del PDF, que es lo
                // que hace esta pantalla. Mientras tanto el modal muestra en
                // qué va.
                if (!firmada.estampada) {
                    setFirmaUrl(null);
                    await aplicarFirmasAlPdf(fila, tipo, firmada);
                    return;
                }

                setFirmaHecha(firmada);
            } catch {
                // Un fallo suelto de red no debe cerrar el modal: se vuelve a
                // preguntar en el siguiente turno.
            }
        };

        const id = window.setInterval(preguntar, 4000);
        return () => {
            vivo = false;
            window.clearInterval(id);
        };
    }, [firmaRow, firmaTipo, firmaUrl, firmaHecha]);

    const hayFiltroProgramados =
        programadosFiltro.trim() !== '' ||
        programadosDesde !== '' ||
        programadosHasta !== '' ||
        programadosQuirofano !== '';
    // Con las fechas al revés ninguna fila puede coincidir: se dice por qué en
    // lugar del genérico "ningún registro coincide".
    const periodoProgramadosInvertido =
        programadosDesde !== '' &&
        programadosHasta !== '' &&
        programadosDesde > programadosHasta;

    // Filas del modal ya filtradas. El texto coincide si aparece en el N° de
    // caso, documento, paciente, especialidad o médico; el período, por el
    // día de la Fecha y Hora Prog. con ambos extremos incluidos.
    const filtrarProgramados = (rows: ProgramadoRow[]) => {
        const q = programadosFiltro.trim().toLowerCase();
        if (
            q === '' &&
            programadosDesde === '' &&
            programadosHasta === '' &&
            programadosQuirofano === ''
        ) {
            return rows;
        }

        return rows.filter((r) => {
            if (programadosQuirofano === 'sin' && r.quirofanoId !== null) {
                return false;
            }
            if (
                programadosQuirofano !== '' &&
                programadosQuirofano !== 'sin' &&
                String(r.quirofanoId) !== programadosQuirofano
            ) {
                return false;
            }
            if (programadosDesde !== '' || programadosHasta !== '') {
                // 'AAAA-MM-DD HH:mm' → 'AAAA-MM-DD'. Una programación sin
                // fecha no cae en ningún período.
                const dia = r.fechaProgramacion?.slice(0, 10);
                if (!dia) return false;
                if (programadosDesde !== '' && dia < programadosDesde) {
                    return false;
                }
                if (programadosHasta !== '' && dia > programadosHasta) {
                    return false;
                }
            }

            return (
                q === '' ||
                [
                    String(r.codrad),
                    r.documento,
                    r.paciente,
                    r.telefonos,
                    r.especialidad,
                    r.medico,
                    r.quirofano,
                    nombreAmbito(r.ambito),
                ]
                    .join(' ')
                    .toLowerCase()
                    .includes(q)
            );
        });
    };
    const programadosFiltrados = useMemo(
        () => filtrarProgramados(programadosRows),
        // eslint-disable-next-line react-hooks/exhaustive-deps
        [
            programadosRows,
            programadosFiltro,
            programadosDesde,
            programadosHasta,
            programadosQuirofano,
        ],
    );

    // Filas filtradas en el orden elegido en los encabezados. Sin orden se
    // respeta el del servidor (más reciente primero). Los vacíos van al final.
    const programadosOrdenados = useMemo(
        () =>
            ordenarFilas(
                programadosFiltrados,
                programadosOrden,
                valorOrdenProgramado,
            ),
        [programadosFiltrados, programadosOrden],
    );

    const ordenarProgramados = (col: ColProgramados) =>
        setProgramadosOrden((o) => siguienteOrden(o, col));

    // Opciones del filtro por quirófano: los que aparecen en la grilla (también
    // los que hoy estén inactivos, que ya no salen en el formulario).
    const quirofanosProgramados = useMemo(() => {
        const vistos = new Map<number, string>();
        programadosRows.forEach((r) => {
            if (r.quirofanoId !== null) vistos.set(r.quirofanoId, r.quirofano);
        });
        return [...vistos.entries()]
            .map(([id, nombre]) => ({ id, nombre }))
            .sort((a, b) => a.nombre.localeCompare(b.nombre));
    }, [programadosRows]);

    // Descarga en Excel lo que muestra la grilla (ya filtrado). La librería se
    // carga solo al pulsar, para no engordar la vista.
    const exportarProgramadosExcel = async () => {
        if (programadosFiltrados.length === 0) return;

        // Si la grilla llegó recortada, se piden todas: el Excel no lleva
        // límite. Se les aplican los mismos filtros y el mismo orden.
        let rows = programadosOrdenados;
        if (programadosTruncado) {
            setProgramadosExportando(true);
            try {
                const tipo =
                    programadosTipo === 'cirugia'
                        ? ''
                        : `&tipo=${programadosTipo}`;
                const d = await traerParaExportar(
                    `/tools/radicar-solicitud/programados?exportar=1${tipo}`,
                );
                if (!d) return;
                rows = ordenarFilas(
                    filtrarProgramados(d.rows as ProgramadoRow[]),
                    programadosOrden,
                    valorOrdenProgramado,
                );
            } finally {
                setProgramadosExportando(false);
            }
        }
        if (rows.length === 0) return;

        const XLSX = await import('xlsx');

        const filas = rows.map((r) => ({
            'N° Caso': r.codrad,
            Ámbito: nombreAmbito(r.ambito),
            Paciente: r.paciente,
            Identificación: r.documento,
            Teléfono: r.telefonos,
            Especialidad: r.especialidad,
            Médico: r.medico,
            'Especialista Médico': r.especialista,
            'Fecha y Hora Programación': r.fechaProgramacion ?? '',
            Quirófano: r.quirofano,
            Paquete: r.paqueteUrl ? 'Sí' : 'No',
            'Firma Anestesia': textoFirmaExcel(r.firmas?.anestesia),
            'Firma Prof': textoFirmaExcel(r.firmas?.profesional),
            'Firma Paciente': textoFirmaExcel(r.firmas?.paciente),
            'Cotizaciones (PDF)': r.cotizaciones.length,
            'Cotizaciones (terceros)': r.cotizaciones
                .map((c) => c.tercero)
                .join(' / '),
            'Observaciones Prg': r.observaciones,
            // Observaciones de la radicación, no las de la programación.
            'OB TFX': r.observacionTfx ?? '',
            'Observaciones CCX': r.observacionCcxCaso ?? '',
        }));

        const hoja = XLSX.utils.json_to_sheet(filas);
        hoja['!cols'] = anchosExcel(filas, 45);

        const libro = XLSX.utils.book_new();
        XLSX.utils.book_append_sheet(libro, hoja, 'Programados');

        const hoy = new Date().toISOString().slice(0, 10);
        XLSX.writeFile(libro, `radicaciones-programadas-${hoy}.xlsx`);
    };

    // ----- Rad sin Paquetes (botón del Historial) -----

    const abrirSinPaquete = () => {
        setSinPaqueteOpen(true);
        setSinPaqueteRows([]);
        setSinPaqueteError(null);
        setSinPaqueteFiltro('');
        setSinPaqueteDesde('');
        setSinPaqueteHasta('');
        setSinPaqueteOrden(null);
        setSinPaqueteOk(null);
        setSinPaqueteLoading(true);
        fetch('/tools/radicar-solicitud/sin-paquete', {
            headers: { Accept: 'application/json' },
        })
            .then(async (r) => {
                if (!r.ok) {
                    setSinPaqueteError(await mensajeDeError(r));
                    return null;
                }
                return r.json();
            })
            .then((d) => {
                if (d === null) return;
                if (Array.isArray(d.rows)) {
                    setSinPaqueteRows(
                        (d.rows as SinPaqueteRow[]).map((r) => ({
                            ...r,
                            paqueteUrl: null,
                        })),
                    );
                } else {
                    setSinPaqueteError(
                        'No fue posible cargar las radicaciones sin paquete.',
                    );
                }
            })
            .catch(() =>
                setSinPaqueteError(
                    'Ocurrió un error al cargar las radicaciones sin paquete.',
                ),
            )
            .finally(() => setSinPaqueteLoading(false));
    };

    // Filtro de texto y período por la fecha de radicación.
    const sinPaqueteFiltrados = useMemo(() => {
        const q = sinPaqueteFiltro.trim().toLowerCase();
        if (q === '' && sinPaqueteDesde === '' && sinPaqueteHasta === '') {
            return sinPaqueteRows;
        }
        return sinPaqueteRows.filter((r) => {
            const dia = r.fechaRadicacion?.slice(0, 10);
            if (sinPaqueteDesde !== '' && (!dia || dia < sinPaqueteDesde)) {
                return false;
            }
            if (sinPaqueteHasta !== '' && (!dia || dia > sinPaqueteHasta)) {
                return false;
            }
            return (
                q === '' ||
                [
                    String(r.codrad),
                    r.paciente,
                    r.documento,
                    r.eps,
                    r.telefonos,
                    r.especialidad,
                    r.radicadoPor,
                ].some((v) => v.toLowerCase().includes(q))
            );
        });
    }, [sinPaqueteRows, sinPaqueteFiltro, sinPaqueteDesde, sinPaqueteHasta]);

    const sinPaqueteOrdenados = useMemo(
        () =>
            ordenarFilas(
                sinPaqueteFiltrados,
                sinPaqueteOrden,
                valorOrdenSinPaquete,
            ),
        [sinPaqueteFiltrados, sinPaqueteOrden],
    );

    const hayFiltroSinPaquete =
        sinPaqueteFiltro.trim() !== '' ||
        sinPaqueteDesde !== '' ||
        sinPaqueteHasta !== '';

    // Sube el PDF del paquete de una fila por el mismo endpoint de "Subir
    // paquete". La fila se queda en la grilla, ya con su PDF, hasta que se
    // vuelva a abrir el modal.
    const subirPaqueteSinPaquete = async (
        row: SinPaqueteRow,
        archivo: File,
    ) => {
        setSinPaqueteError(null);
        setSinPaqueteOk(null);

        if (
            archivo.type !== 'application/pdf' &&
            !archivo.name.toLowerCase().endsWith('.pdf')
        ) {
            setSinPaqueteError('El paquete debe ser un archivo PDF.');
            return;
        }
        if (archivo.size > paqueteMaxMb * 1024 * 1024) {
            const pesa = (archivo.size / (1024 * 1024)).toFixed(1);
            setSinPaqueteError(
                `El PDF pesa ${pesa} MB y el máximo permitido es ${paqueteMaxMb} MB.`,
            );
            return;
        }

        setSinPaqueteSubiendo(row.codrad);
        try {
            const fd = new FormData();
            fd.append('paquete', archivo);
            const r = await fetch(
                `/tools/radicar-solicitud/${row.codrad}/paquete`,
                {
                    method: 'POST',
                    headers: {
                        Accept: 'application/json',
                        'X-XSRF-TOKEN': getXsrfToken(),
                    },
                    body: fd,
                },
            );
            if (r.status === 422) {
                const d = await r.json();
                const primero = Object.values(
                    (d.errors ?? {}) as Record<string, string[]>,
                )[0]?.[0];
                setSinPaqueteError(primero ?? 'Revisa el PDF del paquete.');
                return;
            }
            if (!r.ok) {
                setSinPaqueteError(await mensajeDeError(r));
                return;
            }
            const d = await r.json();
            if (d && d.ok) {
                setSinPaqueteRows((rows) =>
                    rows.map((x) =>
                        x.codrad === row.codrad
                            ? { ...x, paqueteUrl: d.caso?.paqueteUrl ?? null }
                            : x,
                    ),
                );
                // Si el caso está abierto en el Historial, que se vea el PDF.
                if (caso?.codrad === row.codrad) setCaso(d.caso);
                router.reload({ only: ['casosLista'] });
                setSinPaqueteOk(`Paquete del caso #${row.codrad} guardado.`);
            }
        } catch {
            setSinPaqueteError('No fue posible subir el paquete.');
        } finally {
            setSinPaqueteSubiendo(null);
        }
    };

    // Descarga en Excel lo que muestra la grilla (ya filtrado y ordenado).
    const exportarSinPaqueteExcel = async () => {
        if (sinPaqueteOrdenados.length === 0) return;

        const XLSX = await import('xlsx');

        const filas = sinPaqueteOrdenados.map((r) =>
            Object.fromEntries(
                COLS_SIN_PAQUETE.map(([col, titulo]) => [
                    titulo,
                    col === 'paquete'
                        ? r.paqueteUrl
                            ? 'Sí'
                            : 'No'
                        : (r[col] ?? ''),
                ]),
            ),
        );

        const hoja = XLSX.utils.json_to_sheet(filas);
        hoja['!cols'] = anchosExcel(filas, 45);

        const libro = XLSX.utils.book_new();
        XLSX.utils.book_append_sheet(libro, hoja, 'Sin paquete');

        const hoy = new Date().toISOString().slice(0, 10);
        XLSX.writeFile(libro, `radicaciones-sin-paquete-${hoy}.xlsx`);
    };

    // ----- Modificar radicado (botón del Historial) -----

    const abrirModificarRadicado = () => {
        if (!caso) return;
        setModif({
            // Vacío en las radicaciones anteriores al campo: hay que escogerlo.
            codservicio: caso.codservicio ?? '',
            Codesp: caso.Codesp ?? '',
            eps: caso.eps ?? '',
            convenio: caso.codConvenio ?? '',
            codMed: caso.codMed ?? '',
            estRad: caso.estRad ?? '',
            copago: caso.copago ?? false,
            valor_copago:
                caso.valorCopago != null ? String(caso.valorCopago) : '',
            // Solo se manda si el usuario sube uno nuevo; de lo contrario el
            // caso conserva el PDF que ya tenía.
            paquete: null,
            fecAutorizacion: caso.fechaAutorizacion ?? '',
            fechavenautorizacion: caso.vencimientoAut ?? '',
            // OB TFX es acumulable: lo registrado se muestra aparte y aquí
            // solo se escribe lo nuevo.
            ObservacionTFX: '',
            procedimientos: caso.procedimientos.map((p) => ({
                cusv_id: String(p.cusv_id),
                N_Autorizacion: p.N_Autorizacion ?? '',
            })),
        });
        // Los CUPS actuales del caso se registran en el catálogo local para
        // que el modal muestre sus códigos y descripciones.
        setCupsCatalogo((prev) => {
            const copia = { ...prev };
            for (const p of caso.procedimientos) {
                if (!copia[String(p.cusv_id)]) {
                    copia[String(p.cusv_id)] = {
                        id: p.cusv_id,
                        CodCupsHuv: p.codigo,
                        Nombre: p.descripcion,
                        descrip_Normativa: null,
                        tipofactor: null,
                    };
                }
            }
            return copia;
        });
        setModifError(null);
        setModifConvenios(caso.conveniosDisponibles ?? []);
        setModifOpen(true);
    };

    const setModifField = (campo: string, valor: string) =>
        setModif((prev) => ({ ...prev, [campo]: valor }));

    // Otra EPS para el paciente: se traen sus convenios y, si el escogido no
    // es de ella, se limpia para que se elija uno de la nueva.
    const cambiarEpsModif = (eps: string) => {
        if (!caso) return;
        setModif((prev) => ({ ...prev, eps }));
        setModifConveniosLoading(true);
        fetch(
            `/tools/radicar-solicitud/${caso.codrad}/convenios?eps=${encodeURIComponent(eps)}`,
            { headers: { Accept: 'application/json' } },
        )
            .then(async (r) => {
                if (!r.ok) {
                    setModifError(await mensajeDeError(r));
                    return null;
                }
                return r.json();
            })
            .then((d) => {
                if (!d || !Array.isArray(d.convenios)) return;
                const deLaEps: string[] = Array.isArray(d.deLaEps)
                    ? d.deLaEps
                    : [];
                setModifConvenios(d.convenios as ConvenioOpt[]);
                setModif((prev) => ({
                    ...prev,
                    convenio: deLaEps.includes(prev.convenio)
                        ? prev.convenio
                        : deLaEps.length === 1
                          ? deLaEps[0]
                          : '',
                }));
            })
            .catch(() =>
                setModifError('No fue posible cargar los convenios de la EPS.'),
            )
            .finally(() => setModifConveniosLoading(false));
    };

    const setModifProc = (i: number, campo: keyof ProcRow, valor: string) =>
        setModif((prev) => ({
            ...prev,
            procedimientos: prev.procedimientos.map((p, idx) =>
                idx === i ? { ...p, [campo]: valor } : p,
            ),
        }));

    const addModifProc = () =>
        setModif((prev) => ({
            ...prev,
            procedimientos: [
                ...prev.procedimientos,
                { cusv_id: '', N_Autorizacion: '' },
            ],
        }));

    const removeModifProc = (i: number) =>
        setModif((prev) => ({
            ...prev,
            procedimientos: prev.procedimientos.filter((_, idx) => idx !== i),
        }));

    const guardarRadicado = () => {
        if (!caso) return;
        setModifSaving(true);
        setModifError(null);

        // Va como multipart porque puede llevar el PDF del paquete. PHP no
        // interpreta el cuerpo de un PUT multipart, así que se envía por POST
        // con _method=PUT y Laravel lo enruta al método de actualización.
        const fd = new FormData();
        fd.append('_method', 'PUT');
        fd.append('codservicio', modif.codservicio);
        fd.append('Codesp', modif.Codesp);
        fd.append('eps', modif.eps);
        fd.append('convenio', modif.convenio);
        fd.append('codMed', modif.codMed);
        fd.append('estRad', modif.estRad);
        fd.append('copago', modif.copago ? '1' : '0');
        if (modif.copago) {
            fd.append('valor_copago', modif.valor_copago);
        }
        fd.append('fecAutorizacion', modif.fecAutorizacion);
        fd.append('fechavenautorizacion', modif.fechavenautorizacion);
        fd.append('ObservacionTFX', modif.ObservacionTFX);
        if (modif.paquete) {
            fd.append('paquete', modif.paquete);
        }
        // Se descartan renglones de CUPS sin código seleccionado.
        modif.procedimientos
            .filter((p) => p.cusv_id !== '')
            .forEach((p, i) => {
                fd.append(`procedimientos[${i}][cusv_id]`, p.cusv_id);
                fd.append(
                    `procedimientos[${i}][N_Autorizacion]`,
                    p.N_Autorizacion,
                );
            });

        fetch(`/tools/radicar-solicitud/${caso.codrad}`, {
            method: 'POST',
            headers: {
                Accept: 'application/json',
                'X-XSRF-TOKEN': getXsrfToken(),
            },
            body: fd,
        })
            .then(async (r) => {
                if (r.status === 422) {
                    const d = await r.json();
                    const primero = Object.values(
                        (d.errors ?? {}) as Record<string, string[]>,
                    )[0]?.[0];
                    setModifError(primero ?? 'Revisa los datos del radicado.');
                    return null;
                }
                if (!r.ok) {
                    setModifError(await mensajeDeError(r));
                    return null;
                }
                return r.json();
            })
            .then((d) => {
                if (d && d.ok) {
                    setCaso(d.caso);
                    setModifOpen(false);
                    setHistOk(
                        `Radicado #${d.caso.codrad} modificado correctamente.`,
                    );
                }
            })
            .catch(() => setModifError('No fue posible modificar el radicado.'))
            .finally(() => setModifSaving(false));
    };

    // ----- Cotizaciones de conceptos no convenidos -----

    const nuevaCotizacion = (): CotizacionItem => ({
        id: null,
        tercero: '',
        estado: '',
        fecha_cotizacion: today,
        valor: '',
        observacion: '',
        adjunto_url: null,
        file: null,
    });

    // Al cargar un caso, se cargan sus cotizaciones guardadas (o una fila
    // vacía para empezar a cotizar).
    useEffect(() => {
        setCotOk(false);
        setCotError(null);
        if (!caso) {
            setCotRows([]);
            return;
        }
        const guardadas = (caso.cotizaciones ?? []).map((c) => ({
            ...c,
            id: c.id as number | null,
            file: null,
        }));
        setCotRows(guardadas.length ? guardadas : [nuevaCotizacion()]);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [caso?.codrad]);

    const setCotField = (
        i: number,
        campo: keyof CotizacionItem,
        valor: string | File | null,
    ) =>
        setCotRows((prev) =>
            prev.map((r, idx) => (idx === i ? { ...r, [campo]: valor } : r)),
        );

    const addCotRow = () => setCotRows((prev) => [...prev, nuevaCotizacion()]);

    const removeCotRow = (i: number) =>
        setCotRows((prev) => prev.filter((_, idx) => idx !== i));

    const totalCotizado = cotRows.reduce(
        (sum, r) => sum + (Number(r.valor) || 0),
        0,
    );

    const fmtCOP = (n: number) =>
        n.toLocaleString('es-CO', {
            style: 'currency',
            currency: 'COP',
            minimumFractionDigits: 0,
            maximumFractionDigits: 2,
        });

    const guardarCotizaciones = () => {
        if (!caso) return;
        // Se descartan filas totalmente vacías.
        const filas = cotRows.filter(
            (r) =>
                r.id !== null ||
                r.tercero.trim() !== '' ||
                r.valor.trim() !== '' ||
                r.observacion.trim() !== '' ||
                r.file !== null,
        );
        if (filas.length === 0) {
            setCotError('Agregue al menos un concepto para cotizar.');
            return;
        }
        const incompleta = filas.find(
            (r) => r.tercero.trim() === '' || r.valor.trim() === '',
        );
        if (incompleta) {
            setCotError(
                'Cada concepto debe tener tercero/proveedor y valor de cotización.',
            );
            return;
        }

        const fd = new FormData();
        filas.forEach((r, i) => {
            if (r.id !== null) {
                fd.append(`cotizaciones[${i}][id]`, String(r.id));
            }
            fd.append(`cotizaciones[${i}][tercero]`, r.tercero.trim());
            fd.append(`cotizaciones[${i}][estado]`, r.estado);
            fd.append(
                `cotizaciones[${i}][fecha_cotizacion]`,
                r.fecha_cotizacion || today,
            );
            fd.append(`cotizaciones[${i}][valor]`, r.valor);
            fd.append(`cotizaciones[${i}][observacion]`, r.observacion);
            if (r.file) {
                fd.append(`cotizaciones[${i}][adjunto]`, r.file);
            }
        });

        setCotSaving(true);
        setCotOk(false);
        setCotError(null);
        fetch(`/tools/radicar-solicitud/${caso.codrad}/cotizaciones`, {
            method: 'POST',
            headers: {
                Accept: 'application/json',
                'X-XSRF-TOKEN': getXsrfToken(),
            },
            body: fd,
        })
            .then(async (r) => {
                if (r.status === 422) {
                    const d = await r.json();
                    const primero = Object.values(
                        (d.errors ?? {}) as Record<string, string[]>,
                    )[0]?.[0];
                    setCotError(
                        primero ?? 'Revisa los datos de la cotización.',
                    );
                    return null;
                }
                if (!r.ok) {
                    setCotError(await mensajeDeError(r));
                    return null;
                }
                return r.json();
            })
            .then((d) => {
                if (d && d.ok) {
                    setCotRows(
                        (d.cotizaciones as CotizacionServidor[]).map((c) => ({
                            ...c,
                            id: c.id as number | null,
                            file: null,
                        })),
                    );
                    setCaso((prev) =>
                        prev ? { ...prev, cotizaciones: d.cotizaciones } : prev,
                    );
                    setCotOk(true);
                } else if (d !== null) {
                    setCotError('No fue posible guardar las cotizaciones.');
                }
            })
            .catch(() =>
                setCotError('No fue posible guardar las cotizaciones.'),
            )
            .finally(() => setCotSaving(false));
    };

    /**
     * Envía un seguimiento al caso. La usan los dos formularios del Historial
     * —el completo y el básico—: ambos escriben en el mismo endpoint, así que
     * solo cambian los campos que mandan y dónde se muestra el resultado.
     */
    const enviarSeguimiento = (
        payload: Record<string, unknown>,
        alGuardar: (casoActualizado: CasoDetalle) => void,
        setOcupado: (v: boolean) => void,
        setOk: (v: boolean) => void,
        setError: (v: string | null) => void,
    ) => {
        if (!caso) return;
        setOcupado(true);
        setOk(false);
        setError(null);
        fetch(`/tools/radicar-solicitud/${caso.codrad}/seguimiento`, {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                Accept: 'application/json',
                'X-XSRF-TOKEN': getXsrfToken(),
            },
            body: JSON.stringify(payload),
        })
            .then(async (r) => {
                if (r.status === 422) {
                    const d = await r.json();
                    const primero = Object.values(
                        (d.errors ?? {}) as Record<string, string[]>,
                    )[0]?.[0];
                    setError(primero ?? 'Revisa los datos de la modificación.');
                    setAlertaProgramacion(
                        d.errors?.programacion_existente?.[0] ?? null,
                    );
                    return null;
                }
                if (!r.ok) {
                    setError(await mensajeDeError(r));
                    return null;
                }
                return r.json();
            })
            .then((d) => {
                if (d && d.ok) {
                    setCaso(d.caso);
                    alGuardar(d.caso);
                    setOk(true);
                }
            })
            .catch(() => setError('No fue posible aplicar la modificación.'))
            .finally(() => setOcupado(false));
    };

    // Al abrir otro caso no se arrastra el aviso del paquete del anterior.
    useEffect(() => {
        setPaqueteOk(null);
        setPaqueteError(null);
    }, [caso?.codrad]);

    /**
     * Botón "Subir paquete" / "Anexar al paquete" del caso abierto: actúa
     * apenas se escogen los PDF, sin exigir el resto del formulario.
     *
     * Admite varios PDF. Si el caso ya tiene paquete, se le anexan al final en
     * el orden escogido; si no, se unen en uno solo. La unión se hace aquí con
     * pdf-lib —que abre los PDF escaneados modernos (1.5+, comprimidos) que la
     * librería del servidor no lee— y se sube el resultado como el paquete
     * nuevo. El servidor rechaza la unión si otro usuario cambió el paquete
     * mientras tanto, para no borrar lo que ese otro anexó.
     */
    const subirPaquete = async (input: HTMLInputElement) => {
        if (!caso) return;
        const archivos = Array.from(input.files ?? []);
        input.value = '';
        if (archivos.length === 0) return;
        setPaqueteOk(null);
        setPaqueteError(null);

        const noPdf = archivos.find(
            (a) => a.type !== 'application/pdf' && !/\.pdf$/i.test(a.name),
        );
        if (noPdf) {
            setPaqueteError(`"${noPdf.name}" no es un archivo PDF.`);
            return;
        }

        const anexar = Boolean(caso.paquete && caso.paqueteUrl);
        try {
            let archivo: File;
            let paginas = 0;
            if (!anexar && archivos.length === 1) {
                // Primer paquete de un solo PDF: se sube tal cual.
                archivo = archivos[0];
            } else {
                setPaqueteEtapa('Uniendo PDF…');
                const { PDFDocument } = await import('pdf-lib');
                const unido = await PDFDocument.create();
                const copiar = async (bytes: ArrayBuffer, nombre: string) => {
                    let doc;
                    try {
                        doc = await PDFDocument.load(bytes, {
                            ignoreEncryption: true,
                        });
                    } catch {
                        throw new ErrorPdfPaquete(
                            `No se pudo leer "${nombre}": el PDF está dañado o no es válido.`,
                        );
                    }
                    if (doc.isEncrypted) {
                        throw new ErrorPdfPaquete(
                            `"${nombre}" está protegido con contraseña. Quítele la protección antes de anexarlo.`,
                        );
                    }
                    const copiadas = await unido.copyPages(
                        doc,
                        doc.getPageIndices(),
                    );
                    copiadas.forEach((p) => unido.addPage(p));
                    return copiadas.length;
                };

                if (anexar) {
                    const r = await fetch(caso.paqueteUrl as string);
                    if (!r.ok) {
                        setPaqueteError(
                            `No se pudo leer el paquete actual para anexarle documentos: ${await mensajeDeError(r)}`,
                        );
                        return;
                    }
                    await copiar(
                        await r.arrayBuffer(),
                        `el paquete actual (${caso.paquete})`,
                    );
                }
                for (const a of archivos) {
                    paginas += await copiar(await a.arrayBuffer(), a.name);
                }
                // El cast es solo de tipos (TS 5.7+ no acepta el Uint8Array
                // de pdf-lib como BlobPart); evita copiar bytes de más.
                const bytes = (await unido.save()) as BlobPart;
                archivo = new File([bytes], 'paquete.pdf', {
                    type: 'application/pdf',
                });
            }

            if (archivo.size > paqueteMaxMb * 1024 * 1024) {
                const pesa = (archivo.size / (1024 * 1024)).toFixed(1);
                setPaqueteError(
                    `El paquete${anexar ? ' con los anexos' : ''} pesaría ${pesa} MB y el máximo permitido es ${paqueteMaxMb} MB.`,
                );
                return;
            }

            const fd = new FormData();
            fd.append('paquete', archivo);
            if (anexar) {
                fd.append('modo', 'anexar');
                fd.append('paquete_base', caso.paquete as string);
                archivos.forEach((a) => fd.append('anexos[]', a.name));
                fd.append('paginas_anexadas', String(paginas));
            }

            setPaqueteEtapa('Subiendo…');
            const r = await fetch(
                `/tools/radicar-solicitud/${caso.codrad}/paquete`,
                {
                    method: 'POST',
                    headers: {
                        Accept: 'application/json',
                        'X-XSRF-TOKEN': getXsrfToken(),
                    },
                    body: fd,
                },
            );
            if (r.status === 422) {
                const d = await r.json();
                const primero = Object.values(
                    (d.errors ?? {}) as Record<string, string[]>,
                )[0]?.[0];
                setPaqueteError(primero ?? 'Revisa el PDF del paquete.');
                return;
            }
            if (!r.ok) {
                setPaqueteError(await mensajeDeError(r));
                return;
            }
            const d = await r.json();
            if (d && d.ok) {
                setCaso(d.caso);
                // La columna Paquete de la grilla debe reflejar lo que se subió.
                router.reload({ only: ['casosLista'] });
                const docs =
                    archivos.length === 1
                        ? '1 documento'
                        : `${archivos.length} documentos`;
                setPaqueteOk(
                    anexar
                        ? `Se anexaron ${docs} (${paginas} ${paginas === 1 ? 'página' : 'páginas'}) al paquete.`
                        : 'Paquete guardado.',
                );
            }
        } catch (e) {
            setPaqueteError(
                e instanceof ErrorPdfPaquete
                    ? e.message
                    : 'No fue posible subir el paquete.',
            );
        } finally {
            setPaqueteEtapa(null);
        }
    };

    const aplicarModificacion = (e: FormEvent) => {
        e.preventDefault();
        enviarSeguimiento(
            seg,
            (actualizado) => {
                // MAOS refleja lo que ya tiene el caso; el resto del
                // formulario arranca en blanco para diligenciar el cambio.
                setSeg({ ...EMPTY_SEG, maos: actualizado.maos ?? false });
                setSubQuery('');
            },
            setAplicando,
            setSegOk,
            setSegError,
        );
    };

    /**
     * Formulario básico: manda solo sus tres campos. Los que no viaja no se
     * tocan en el caso, así que no puede borrar lo que registró el completo.
     */
    const aplicarModificacionBasica = (e: FormEvent) => {
        e.preventDefault();
        enviarSeguimiento(
            segBasico,
            () => setSegBasico({ ...EMPTY_SEG_BASICO }),
            setAplicandoBasico,
            setSegBasicoOk,
            setSegBasicoError,
        );
    };

    const aplicarModificacionHemo = (e: FormEvent) => {
        e.preventDefault();
        enviarSeguimiento(
            segHemo,
            () => setSegHemo({ ...EMPTY_SEG_HEMO }),
            setAplicandoHemo,
            setSegHemoOk,
            setSegHemoError,
        );
    };

    const aplicarModificacionCvascular = (e: FormEvent) => {
        e.preventDefault();
        enviarSeguimiento(
            segCvascular,
            () => setSegCvascular({ ...EMPTY_SEG_CVASCULAR }),
            setAplicandoCvascular,
            setSegCvascularOk,
            setSegCvascularError,
        );
    };

    const aplicarModificacionEndo = (e: FormEvent) => {
        e.preventDefault();
        enviarSeguimiento(
            segEndo,
            () => setSegEndo({ ...EMPTY_SEG_ENDO }),
            setAplicandoEndo,
            setSegEndoOk,
            setSegEndoError,
        );
    };

    /** Formulario Espe_Programa: manda solo el texto nuevo de Observaciones CCX. */
    const aplicarModificacionEspePrograma = (e: FormEvent) => {
        e.preventDefault();
        if (segEspePrograma.ObservacionCCX.trim() === '') {
            setSegEspeProgramaOk(false);
            setSegEspeProgramaError(
                'Escribe la observación CCX que deseas anexar.',
            );
            return;
        }
        enviarSeguimiento(
            { ObservacionCCX: segEspePrograma.ObservacionCCX },
            () => setSegEspePrograma({ ObservacionCCX: '' }),
            setAplicandoEspePrograma,
            setSegEspeProgramaOk,
            setSegEspeProgramaError,
        );
    };

    /**
     * Botón "Borrar caso" del Historial. No elimina la radicación: la
     * desactiva con el motivo que escribió el usuario. La fila y todo lo que
     * cuelga de ella (CUPS, seguimientos, bitácora, cotizaciones, el PDF del
     * paquete) quedan intactos, pero el sistema deja de contar con ella y solo
     * se ve desde el modal "Radicaciones desactivadas".
     */
    const borrarCaso = () => {
        if (!caso) return;
        const motivo = borrarMotivo.trim();
        if (motivo === '') {
            setBorrarError(
                'Escribe el motivo por el cual se desactiva la radicación.',
            );
            return;
        }
        setBorrando(true);
        setBorrarError(null);
        fetch(`/tools/radicar-solicitud/${caso.codrad}`, {
            method: 'DELETE',
            headers: {
                Accept: 'application/json',
                'Content-Type': 'application/json',
                'X-XSRF-TOKEN': getXsrfToken(),
            },
            body: JSON.stringify({ motivo }),
        })
            .then(async (r) => {
                // Una desactivación que falla en silencio deja el diálogo
                // abierto sin decir nada: el usuario no sabe si quedó o no.
                if (!r.ok) {
                    setBorrarError(await mensajeDeError(r));
                    return null;
                }

                return r.json();
            })
            .then((d) => {
                if (d && d.ok) {
                    const num = caso.codrad;
                    setCaso(null);
                    setHistQuery('');
                    setHistDesactivado(null);
                    setBorrarOpen(false);
                    setBorrarMotivo('');
                    setHistOk(
                        `El caso #${num} quedó desactivado. Se puede consultar en "Ver desactivadas".`,
                    );
                    // La grilla del Historial ya no debe contar con él.
                    router.reload({ only: ['casosLista'] });
                    // El modal, si se abre después, trae la baja nueva.
                    setDesactRows([]);
                }
            })
            .catch(() =>
                // Sin esto, una caída de red dejaba el diálogo abierto sin
                // mensaje: el spinner paraba y el usuario no sabía si la
                // radicación quedó desactivada o no.
                setBorrarError('Ocurrió un error al desactivar la radicación.'),
            )
            .finally(() => setBorrando(false));
    };

    /**
     * Modal "Ver desactivadas": trae todas las radicaciones dadas de baja de
     * la sede, de la más reciente a la más antigua.
     */
    const abrirDesactivadas = () => {
        setDesactOpen(true);
        setDesactRows([]);
        setDesactError(null);
        setDesactOk(null);
        setDesactFiltro('');
        setDesactDesde('');
        setDesactHasta('');
        setDesactOrden(null);
        setDesactLoading(true);
        fetch('/tools/radicar-solicitud/desactivadas', {
            headers: { Accept: 'application/json' },
        })
            .then(async (r) => {
                if (!r.ok) {
                    setDesactError(await mensajeDeError(r));
                    return null;
                }
                return r.json();
            })
            .then((d) => {
                if (d === null) return;
                if (Array.isArray(d.rows)) {
                    setDesactRows(d.rows as DesactivadaRow[]);
                } else {
                    setDesactError(
                        'No fue posible cargar las radicaciones desactivadas.',
                    );
                }
            })
            .catch(() =>
                setDesactError(
                    'Ocurrió un error al cargar las radicaciones desactivadas.',
                ),
            )
            .finally(() => setDesactLoading(false));
    };

    /**
     * Botón "Activar" de una fila del modal: devuelve la radicación al
     * sistema. Como nada se había borrado, queda igual que antes de la baja y
     * vuelve a verse en el Historial, los informes y las consultas.
     */
    const activarCaso = () => {
        if (!activarFila) return;
        const fila = activarFila;
        const motivo = activarMotivo.trim();
        setActivando(true);
        setActivarError(null);
        fetch(`/tools/radicar-solicitud/desactivadas/${fila.codrad}/activar`, {
            method: 'POST',
            headers: {
                Accept: 'application/json',
                'Content-Type': 'application/json',
                'X-XSRF-TOKEN': getXsrfToken(),
            },
            body: JSON.stringify(motivo === '' ? {} : { motivo }),
        })
            .then(async (r) => {
                if (!r.ok) {
                    setActivarError(await mensajeDeError(r));
                    return null;
                }
                return r.json();
            })
            .then((d) => {
                if (d && d.ok) {
                    // Ya no está desactivada: sale de la grilla del modal.
                    setDesactRows((rows) =>
                        rows.filter((r) => r.codrad !== fila.codrad),
                    );
                    setActivarFila(null);
                    setActivarMotivo('');
                    setDesactOk(
                        `El caso #${fila.radicado} quedó activo otra vez y el sistema vuelve a contar con él.`,
                    );
                    // La grilla del Historial lo recupera.
                    router.reload({ only: ['casosLista'] });
                    // Si era el que se estaba consultando, el aviso ya no
                    // vale; y el mensaje verde de "quedó desactivado" que
                    // pudiera quedar del botón Borrar caso, tampoco.
                    setHistDesactivado((aviso) =>
                        aviso?.codrad === fila.codrad ? null : aviso,
                    );
                    setHistOk(null);
                }
            })
            .catch(() =>
                setActivarError('Ocurrió un error al activar la radicación.'),
            )
            .finally(() => setActivando(false));
    };

    /**
     * Modal "Seguimiento Radicados": trae los tramos de estado de las
     * radicaciones. El período filtra por la fecha en que se radicó el caso
     * —no por la del cambio— para que cada radicación llegue con su cadena
     * completa y los tiempos salgan bien.
     */
    const abrirSeguimientoRadicados = (desde = '', hasta = '') => {
        setTiemposOpen(true);
        setTiemposRows([]);
        setTiemposError(null);
        setTiemposTruncado(false);
        setTiemposFiltro('');
        setTiemposSoloEnCurso(false);
        setTiemposOrden(null);
        setTiemposDesde(desde);
        setTiemposHasta(hasta);
        cargarSeguimientoRadicados(desde, hasta);
    };

    const cargarSeguimientoRadicados = (desde: string, hasta: string) => {
        const params = new URLSearchParams();
        if (desde !== '') params.set('desde', desde);
        if (hasta !== '') params.set('hasta', hasta);
        const query = params.toString();

        setTiemposLoading(true);
        setTiemposError(null);
        // Si la reconsulta falla, el aviso de recorte del período anterior ya
        // no vale: se limpia antes de pedir, no al recibir.
        setTiemposTruncado(false);
        fetch(
            `/tools/radicar-solicitud/seguimiento-radicados${query ? `?${query}` : ''}`,
            { headers: { Accept: 'application/json' } },
        )
            .then(async (r) => {
                if (!r.ok) {
                    setTiemposError(await mensajeDeError(r));
                    return null;
                }
                return r.json();
            })
            .then((d) => {
                if (d === null) return;
                if (Array.isArray(d.rows)) {
                    setTiemposRows(d.rows as SeguimientoRow[]);
                    setTiemposTruncado(d.truncado === true);
                } else {
                    setTiemposError(
                        'No fue posible cargar el seguimiento de los radicados.',
                    );
                }
            })
            .catch(() =>
                setTiemposError(
                    'Ocurrió un error al cargar el seguimiento de los radicados.',
                ),
            )
            .finally(() => setTiemposLoading(false));
    };

    // Filtro de texto y "solo en curso". El período no se filtra aquí: lo
    // aplica el servidor, porque recorta las radicaciones completas.
    const tiemposFiltradas = useMemo(() => {
        const q = tiemposFiltro.trim().toLowerCase();
        if (q === '' && !tiemposSoloEnCurso) return tiemposRows;

        return tiemposRows.filter((r) => {
            if (tiemposSoloEnCurso && !r.enCurso) return false;
            return (
                q === '' ||
                [
                    r.radicado,
                    r.paciente,
                    r.documento,
                    r.especialidad,
                    r.servicio,
                    r.estadoAnterior,
                    r.estadoNuevo,
                    // Con "entregado" o "recibido" en el filtro quedan solo los
                    // hitos: es la forma rápida de auditar entregas y recibidas.
                    r.hito,
                    r.usuario,
                    // String() por lo mismo que en textoOrden: filtrar no debe
                    // poder dejar la vista en blanco.
                ].some((v) =>
                    String(v ?? '')
                        .toLowerCase()
                        .includes(q),
                )
            );
        });
    }, [tiemposRows, tiemposFiltro, tiemposSoloEnCurso]);

    const tiemposOrdenados = useMemo(
        () =>
            ordenarFilas(tiemposFiltradas, tiemposOrden, valorOrdenSeguimiento),
        [tiemposFiltradas, tiemposOrden],
    );

    const hayFiltroTiempos = tiemposFiltro.trim() !== '' || tiemposSoloEnCurso;

    // Radicaciones distintas en lo que muestra la grilla: el conteo de filas
    // son tramos, no casos, y la diferencia importa al leer la auditoría.
    const tiemposCasos = useMemo(
        () => new Set(tiemposFiltradas.map((r) => r.codrad)).size,
        [tiemposFiltradas],
    );

    // Descarga en Excel lo que muestra la grilla (ya filtrado y ordenado).
    const exportarSeguimientoExcel = async () => {
        if (tiemposOrdenados.length === 0) return;

        const XLSX = await import('xlsx');

        const filas = tiemposOrdenados.map((r) => ({
            ...Object.fromEntries(
                COLS_SEGUIMIENTO.map(([col, titulo]) => [titulo, r[col] ?? '']),
            ),
            // Los minutos crudos van aparte: en Excel se suman y se filtran,
            // cosa que '3 d 4 h' no permite.
            'Minutos en el Estado': r.duracionMinutos ?? '',
            'Sigue en el Estado': r.enCurso ? 'Sí' : 'No',
            // Observaciones de la radicación: en la grilla no caben, pero en el
            // Excel sí, y es donde se auditan junto a los tiempos.
            'OB TFX': r.observacionTfx ?? '',
            'Observaciones CCX': r.observacionCcxCaso ?? '',
        }));

        const hoja = XLSX.utils.json_to_sheet(filas);
        hoja['!cols'] = anchosExcel(filas, 45);

        const libro = XLSX.utils.book_new();
        XLSX.utils.book_append_sheet(libro, hoja, 'Seguimiento');

        const hoy = new Date().toISOString().slice(0, 10);
        XLSX.writeFile(libro, `seguimiento-radicados-${hoy}.xlsx`);
    };

    // Filtro de texto y período por la fecha de la desactivación.
    const desactFiltradas = useMemo(() => {
        const q = desactFiltro.trim().toLowerCase();
        if (q === '' && desactDesde === '' && desactHasta === '') {
            return desactRows;
        }
        return desactRows.filter((r) => {
            const dia = r.desactivadoEn?.slice(0, 10);
            if (desactDesde !== '' && (!dia || dia < desactDesde)) return false;
            if (desactHasta !== '' && (!dia || dia > desactHasta)) return false;
            return (
                q === '' ||
                [
                    r.radicado,
                    r.ambito,
                    r.paciente,
                    r.documento,
                    r.eps,
                    r.telefonos,
                    r.especialidad,
                    r.servicio,
                    r.estado,
                    r.desactivadoPor,
                    r.motivo,
                ].some((v) =>
                    String(v ?? '')
                        .toLowerCase()
                        .includes(q),
                )
            );
        });
    }, [desactRows, desactFiltro, desactDesde, desactHasta]);

    const desactOrdenadas = useMemo(
        () => ordenarFilas(desactFiltradas, desactOrden, valorOrdenDesactivada),
        [desactFiltradas, desactOrden],
    );

    const hayFiltroDesactivadas =
        desactFiltro.trim() !== '' || desactDesde !== '' || desactHasta !== '';

    // Descarga en Excel lo que muestra la grilla (ya filtrado y ordenado).
    const exportarDesactivadasExcel = async () => {
        if (desactOrdenadas.length === 0) return;

        const XLSX = await import('xlsx');

        const filas = desactOrdenadas.map((r) =>
            Object.fromEntries(
                COLS_DESACTIVADAS.map(([col, titulo]) => [
                    titulo,
                    r[col] ?? '',
                ]),
            ),
        );

        const hoja = XLSX.utils.json_to_sheet(filas);
        hoja['!cols'] = anchosExcel(filas, 60);

        const libro = XLSX.utils.book_new();
        XLSX.utils.book_append_sheet(libro, hoja, 'Desactivadas');

        const hoy = new Date().toISOString().slice(0, 10);
        XLSX.writeFile(libro, `radicaciones-desactivadas-${hoy}.xlsx`);
    };

    const setInfField = (campo: string, valor: string) =>
        setInf((prev) => ({ ...prev, [campo]: valor }));

    // CONSULTAS reutiliza la grilla y los filtros de INFORMES, pero pide al
    // servidor una sola fila por radicación (su último movimiento) y suma el
    // filtro por EPS. CONSULTA GENERAL es una copia de CONSULTAS con los
    // filtros de tipo de programado y de vencimiento de la autorización.
    const esConsultaGeneral = tab === 'consulta-general';
    const esConsulta = tab === 'consultas' || esConsultaGeneral;
    // Qué grilla se está viendo: al cambiar, se descarta el resultado.
    const modoInforme = esConsultaGeneral
        ? 'general'
        : esConsulta
          ? 'consulta'
          : 'informe';

    // Opciones del filtro EPS: nombres únicos del catálogo, en orden.
    const epsOpciones = useMemo(
        () =>
            [...new Set(epsList.map((e) => e.Nombre).filter(Boolean))].sort(
                (a, b) => a.localeCompare(b, 'es'),
            ),
        [epsList],
    );

    // Al pasar entre INFORMES, CONSULTAS y CONSULTA GENERAL se descarta el
    // resultado: son grillas distintas y una no debe verse con los datos de
    // la otra.
    useEffect(() => {
        setInfRows(null);
        setInfTruncado(false);
        setInfError(null);
        setInfPagina(1);
        setInfOrden(null);
        setFlotante(null);
    }, [modoInforme]);

    // Tramo del informe que se está viendo. El total y la última página salen
    // de las filas ya cargadas, así que cambiar de página no pide nada al
    // servidor.
    const infTotal = infRows?.length ?? 0;
    const infUltimaPagina = Math.max(1, Math.ceil(infTotal / infPorPagina));
    // Acotada por si el número de filas por página sube y deja la actual
    // fuera de rango.
    const infPaginaActual = Math.min(infPagina, infUltimaPagina);
    const infDesde = (infPaginaActual - 1) * infPorPagina;
    const infRowsOrdenadas = useMemo(
        () => ordenarFilas(infRows ?? [], infOrden, valorOrdenInforme),
        [infRows, infOrden],
    );
    const infRowsPagina = useMemo(
        () => infRowsOrdenadas.slice(infDesde, infDesde + infPorPagina),
        [infRowsOrdenadas, infDesde, infPorPagina],
    );

    // Al cambiar el orden se vuelve a la primera página.
    const ordenarInforme = (col: ColInforme) => {
        setInfOrden((o) => siguienteOrden(o, col));
        setInfPagina(1);
    };

    // ¿El informe se generó con período de programados (o, en CONSULTA
    // GENERAL, con tipo de programado)?
    const hayPeriodoProg = Boolean(
        infPeriodoProg.inicial || infPeriodoProg.final || infPeriodoProg.tipo,
    );

    // ¿Una Fecha y Hora de Programación ("Y-m-d H:i") cae en ese período? Se
    // compara solo el día, con ambos extremos incluidos, igual que el servidor.
    // Con tipo de programado, además debe ser de ese tipo.
    const enPeriodoProg = (fecha: string, tipo?: string) => {
        const dia = fecha.slice(0, 10);

        return (
            (!infPeriodoProg.inicial || dia >= infPeriodoProg.inicial) &&
            (!infPeriodoProg.final || dia <= infPeriodoProg.final) &&
            (!infPeriodoProg.tipo || tipo === infPeriodoProg.tipo)
        );
    };

    // Subespecialidades del filtro, dependientes de la especialidad elegida.
    const subOptionsInforme = useMemo(
        () =>
            inf.especialidad
                ? subespecialidadesFiltro.filter((s) =>
                      subDeEspecialidad(s, inf.especialidad),
                  )
                : subespecialidadesFiltro,
        [subespecialidadesFiltro, inf.especialidad],
    );

    const generarInforme = (e: FormEvent) => {
        e.preventDefault();
        setInfError(null);

        // Un período invertido no da error en el servidor: solo devuelve un
        // informe vacío, que se leería como "no hubo movimientos" o "no hubo
        // programados".
        if (
            inf.fechaInicial &&
            inf.fechaFinal &&
            inf.fechaInicial > inf.fechaFinal
        ) {
            setInfError(
                'La fecha inicial no puede ser posterior a la fecha final.',
            );
            return;
        }

        if (
            inf.programadoInicial &&
            inf.programadoFinal &&
            inf.programadoInicial > inf.programadoFinal
        ) {
            setInfError(
                'La fecha inicial programados no puede ser posterior a la fecha final programados.',
            );
            return;
        }

        if (
            esConsultaGeneral &&
            inf.vencimientoInicial &&
            inf.vencimientoFinal &&
            inf.vencimientoInicial > inf.vencimientoFinal
        ) {
            setInfError(
                'La fecha inicial de vencimiento de la autorización no puede ser posterior a la fecha final.',
            );
            return;
        }

        setInfLoading(true);
        // Las filas se reemplazan: un panel abierto quedaría apuntando a una
        // celda que ya no existe, y la página actual podría no existir en el
        // resultado nuevo.
        setFlotante(null);
        setInfPagina(1);
        const params = new URLSearchParams();
        Object.entries(inf).forEach(([k, v]) => {
            // El filtro EPS es propio de CONSULTAS (y CONSULTA GENERAL); el
            // tipo de programado y el vencimiento, de CONSULTA GENERAL.
            if (k === 'eps' && !esConsulta) return;
            if (FILTROS_CONSULTA_GENERAL.includes(k) && !esConsultaGeneral) {
                return;
            }
            if (v) params.set(k, v);
        });
        const endpoint = esConsultaGeneral
            ? 'consulta-general'
            : esConsulta
              ? 'consulta'
              : 'informe';
        const url = `/tools/radicar-solicitud/${endpoint}?${params.toString()}`;
        fetch(url, {
            headers: { Accept: 'application/json' },
        })
            // Sin sesión no se vacía la grilla: un informe en blanco se lee
            // como "no hay movimientos en ese rango".
            .then(async (r) => {
                if (sesionCaducada(r)) return null;

                if (!r.ok) {
                    setInfError(await mensajeDeError(r));
                    return null;
                }

                return r.json();
            })
            .then((d) => {
                if (!d) return;

                setInfRows(d.rows ?? []);
                setInfTruncado(Boolean(d.truncado));
                setInfUrl(url);
                setInfPeriodoProg({
                    inicial: params.get('programadoInicial') ?? '',
                    final: params.get('programadoFinal') ?? '',
                    tipo: params.get('tipoProgramado') ?? '',
                });
            })
            .catch(() => setInfRows([]))
            .finally(() => setInfLoading(false));
    };

    /**
     * Descarga en Excel el informe completo: mismas columnas y mismo orden que
     * la grilla, y TODAS las filas del resultado, no solo la página que se
     * está viendo. Exportar una página suelta no serviría para nada.
     *
     * La librería se carga solo al pulsar el botón para no engordar la vista.
     */
    const exportarInformeExcel = async () => {
        if (!infRows || infRows.length === 0) return;

        // En el mismo orden que la grilla. Si el resultado llegó recortado
        // por volumen, se pide completo: el Excel no lleva límite.
        let rows = infRowsOrdenadas;
        if (infTruncado && infUrl) {
            setInfExportando(true);
            try {
                const d = await traerParaExportar(`${infUrl}&exportar=1`);
                if (!d) return;
                rows = ordenarFilas(
                    d.rows as InformeRow[],
                    infOrden,
                    valorOrdenInforme,
                );
            } finally {
                setInfExportando(false);
            }
        }
        if (rows.length === 0) return;

        const XLSX = await import('xlsx');

        const filas = rows.map((r) => ({
            'N° Caso': r.codrad,
            Ámbito: nombreAmbito(r.ambito),
            'Fecha Recibido': r.fechaRecibido ?? '',
            // En CONSULTA GENERAL cada fecha lleva su tipo de programado.
            'Fecha y Hora de Programación': r.programaciones
                ? r.programaciones
                      .map(
                          (p) =>
                              `${p.fecha} (${nombreCortoTipoProgramado(p.tipo)})`,
                      )
                      .join(' / ')
                : r.fechasProgramacion.join(' / '),
            Documento: r.documento,
            Paciente: r.paciente,
            Teléfonos: r.telefonos,
            Tipo: r.tipo,
            Campo: r.campo,
            Anterior: r.anterior,
            Nuevo: r.nuevo,
            Estado: r.estado,
            'Aseguradora (EPS)': r.eps,
            Convenio: r.convenio,
            Copago: r.copago ? 'Sí' : 'No',
            // Se exporta el número para poder sumarlo o filtrarlo en Excel.
            'Valor Copago':
                r.copago && r.valorCopago ? Number(r.valorCopago) : '',
            MAOS: r.maos ? 'Sí' : 'No',
            Paquete: r.paqueteUrl ? 'Sí' : 'No',
            // En Excel el enlace no sirve de nada: se exporta cuántas
            // cotizaciones tienen PDF y de qué terceros son.
            'Cotizaciones (PDF)': r.cotizaciones.length,
            'Cotizaciones (terceros)': r.cotizaciones
                .map((c) => c.tercero)
                .join(' / '),
            Médico: r.medico,
            Especialidad: r.especialidad,
            Motivo: r.motivo,
            Subespecialidad: r.subespecialidad,
            CUPS: r.cups.join(', '),
            Autorizaciones: r.autorizacionesCups.join(', '),
            'Entrega al Serv': r.entregaProg ?? '',
            'Fec. Recibido Serv': r.fechaRecibidoDev ?? '',
            'Fecha Autorización': r.fechaAutorizacion ?? '',
            'Venc. Aut.': r.vencimientoAut ?? '',
            'Venc. Anestesia': r.vencAnestesia ?? '',
            Observación: r.observacion ?? '',
            'OB TFX': r.observacionTfx ?? '',
            'Observaciones CCX': r.observacionCcxCaso ?? '',
            'Estado QX': r.estadoQx,
            Usuario: r.usuario,
            Modificado: r.modificadoEn ?? '',
        }));

        const hoja = XLSX.utils.json_to_sheet(filas);
        // Ancho de columna aproximado al contenido más largo de cada una.
        hoja['!cols'] = anchosExcel(filas, 45);

        const libro = XLSX.utils.book_new();
        XLSX.utils.book_append_sheet(
            libro,
            hoja,
            esConsultaGeneral
                ? 'Consulta General'
                : esConsulta
                  ? 'Consulta'
                  : 'Informe',
        );

        const hoy = new Date().toISOString().slice(0, 10);
        const prefijo = esConsultaGeneral
            ? 'consulta-general'
            : esConsulta
              ? 'consulta'
              : 'informe';
        XLSX.writeFile(libro, `${prefijo}-radicaciones-${hoy}.xlsx`);
    };

    /**
     * Abre o cierra el panel flotante de una celda. El rectángulo se mide
     * ANTES de tocar el estado: dentro del actualizador, currentTarget del
     * evento ya no está disponible.
     */
    const alternarFlotante = (
        key: string,
        titulo: string,
        texto: string,
        origen: HTMLElement,
    ) => {
        const r = origen.getBoundingClientRect();
        const ANCHO = 320;

        setFlotante((prev) =>
            prev?.key === key
                ? null
                : {
                      key,
                      titulo,
                      texto,
                      top: r.bottom + 6,
                      // Sin el tope, una celda del extremo derecho abriría el
                      // panel fuera de la pantalla.
                      left: Math.max(
                          8,
                          Math.min(r.left, window.innerWidth - ANCHO - 8),
                      ),
                  },
        );
    };

    /**
     * Celda de la grilla de Informes cuyo texto no cabe en una línea: se
     * recorta y el contenido completo se lee en el panel flotante. Se comparte
     * entre las columnas largas (CUPS, autorizaciones, observaciones) para no
     * repetir el mismo botón media docena de veces.
     */
    const celdaLarga = (
        key: string,
        titulo: string,
        texto: string,
        className = 'max-w-xs px-3 py-2 text-muted-foreground',
    ) => (
        <td className={className}>
            {texto ? (
                <button
                    type="button"
                    onClick={(e) =>
                        alternarFlotante(key, titulo, texto, e.currentTarget)
                    }
                    onPointerDown={(e) => e.stopPropagation()}
                    title={`Clic para ver ${titulo.toLowerCase()} completo`}
                    className="flex w-full items-start gap-1 text-left hover:text-foreground"
                >
                    <span className="line-clamp-1">{texto}</span>
                    <ChevronDown
                        className={`mt-0.5 size-3.5 shrink-0 transition-transform ${flotante?.key === key ? 'rotate-180' : ''}`}
                    />
                </button>
            ) : (
                '—'
            )}
        </td>
    );

    // El panel va en posición fija, así que al desplazar o redimensionar
    // quedaría separado de su celda: se cierra. Escape también lo cierra.
    useEffect(() => {
        if (!flotante) return;

        const cerrar = () => setFlotante(null);
        const porTecla = (e: KeyboardEvent) => {
            if (e.key === 'Escape') cerrar();
        };

        window.addEventListener('scroll', cerrar, true);
        window.addEventListener('resize', cerrar);
        window.addEventListener('keydown', porTecla);
        // Cierre al pulsar fuera. Se hace desde document en vez de con una
        // capa que tape la pantalla: con esa capa, saltar de una celda a otra
        // costaba dos clics —uno para cerrar y otro para abrir—. Los botones y
        // el propio panel frenan este evento, así que un solo clic basta.
        document.addEventListener('pointerdown', cerrar);

        return () => {
            window.removeEventListener('scroll', cerrar, true);
            window.removeEventListener('resize', cerrar);
            window.removeEventListener('keydown', porTecla);
            document.removeEventListener('pointerdown', cerrar);
        };
    }, [flotante]);

    // Pestañas visibles según el Gestor de Permisos: cada pestaña se rige por
    // el permiso "ver" de su sub-vista (radicar-solicitud-*). Sin
    // configuración guardada, se permite (igual que el backend). El Super
    // Admin ve todas las pestañas, grillas y botones sin excepción.
    const permisosUsuario = auth?.permisos ?? {};
    // Radicado Hospitalario se asigna expresamente en el Gestor de Permisos:
    // sin asignar no aparece. Las demás pestañas, sin configurar, se permiten.
    const tabPermitida = (key: Pestana) =>
        esSuperAdmin ||
        // Radicado Hospitalario, Consultas y Consulta General se asignan
        // expresamente.
        (key === 'hospitalario' ||
        key === 'consultas' ||
        key === 'consulta-general'
            ? permisosUsuario[`radicar-solicitud-${key}`]?.ver === true
            : permisosUsuario[`radicar-solicitud-${key}`]?.ver !== false);

    // Botón "Modificar radicado": si su sub-vista está configurada en el
    // Gestor de Permisos, esa configuración manda por sí sola; sin
    // configurar, se exige el permiso de editar de Radicar Solicitud.
    const modificarCfg = permisosUsuario['radicar-solicitud-modificar'];
    const puedeModificarRadicado =
        esSuperAdmin ||
        (modificarCfg ? modificarCfg.ver : accionesRadicar.editar);

    // Botón "Rad sin Paquetes": hay que asignarlo expresamente al rol.
    const puedeVerSinPaquete =
        esSuperAdmin ||
        permisosUsuario['radicar-solicitud-sin-paquete']?.ver === true;

    // Botón "Borrar caso" (que desactiva la radicación, no la borra): hay que
    // asignarlo expresamente al rol. Antes era exclusivo del Super Admin.
    const puedeBorrarCaso =
        esSuperAdmin ||
        permisosUsuario['radicar-solicitud-borrar-caso']?.ver === true;

    // Botón "Seguimiento Radicados": el mismo permiso manda en las seis
    // pestañas donde aparece. Hay que asignarlo expresamente al rol.
    const puedeVerSeguimientoRadicados =
        esSuperAdmin ||
        permisosUsuario['radicar-solicitud-seguimiento-radicados']?.ver ===
            true;

    /**
     * El botón "Seguimiento Radicados" es el mismo en las seis pestañas donde
     * aparece (Nueva Radicación, Radicado Hospitalario, Historial, Informes,
     * Consultas y Consulta General), así que se arma una sola vez: cada sitio
     * solo le pasa las clases que necesita para acomodarse a su barra.
     * Devuelve null cuando el rol no tiene el botón asignado.
     */
    const botonSeguimientoRadicados = (className = '') =>
        puedeVerSeguimientoRadicados ? (
            <Button
                type="button"
                variant="outline"
                onClick={() => abrirSeguimientoRadicados()}
                title="Auditoría del tiempo que pasa cada radicación en cada estado"
                className={`gap-2 text-[#2d3e83] dark:text-white ${className}`}
            >
                <History className="size-4" />
                Seguimiento Radicados
            </Button>
        ) : null;

    // Botón "Ver desactivadas" y el botón Activar de cada fila de su modal.
    // Son las dos acciones de una misma sub-vista, que hay que asignar
    // expresamente: "ver" abre el modal y "editar" reactiva. Como en el resto
    // de la matriz, "ver" es la llave de la otra.
    const desactivadasCfg = permisosUsuario['radicar-solicitud-desactivadas'];
    const puedeVerDesactivadas = esSuperAdmin || desactivadasCfg?.ver === true;
    const puedeActivarDesactivadas =
        esSuperAdmin ||
        (desactivadasCfg?.ver === true && desactivadasCfg?.editar === true);

    // Columnas de la grilla del modal de desactivadas, contando la de Acciones
    // cuando el rol puede reactivar. La usan las filas de "cargando" y "sin
    // resultados". Va aquí y no junto al resto de la grilla porque depende del
    // permiso, que se resuelve más abajo.
    const COLS_DESACTIVADAS_TOTAL =
        COLS_DESACTIVADAS.length + (puedeActivarDesactivadas ? 1 : 0);

    // Formulario "Aplicar Modificaciones al Caso" (Historial): se rige por su
    // propia sub-vista del Gestor de Permisos (visible salvo que se apague).
    const puedeAplicarModificaciones =
        esSuperAdmin ||
        permisosUsuario['radicar-solicitud-seguimiento']?.ver !== false;

    // Formulario básico (Historial): a diferencia del resto de sub-vistas, hay
    // que asignarlo expresamente al rol. Es un formulario nuevo y añadido
    // encima del completo: si se permitiera por omisión, todos los roles
    // pasarían a ver dos formularios sin que nadie lo hubiera pedido.
    const puedeAplicarModificacionesBasico =
        esSuperAdmin ||
        permisosUsuario['radicar-solicitud-seguimiento-basico']?.ver === true;

    // Formulario Hemo (Historial): copia del básico, con la misma regla de
    // asignación expresa.
    const puedeAplicarModificacionesHemo =
        esSuperAdmin ||
        permisosUsuario['radicar-solicitud-seguimiento-hemo']?.ver === true;

    // Formulario Cvascular (Historial): copia del Hemo, misma regla.
    const puedeAplicarModificacionesCvascular =
        esSuperAdmin ||
        permisosUsuario['radicar-solicitud-seguimiento-cvascular']?.ver ===
            true;

    // Formulario Endo (Historial): copia del Hemo, misma regla.
    const puedeAplicarModificacionesEndo =
        esSuperAdmin ||
        permisosUsuario['radicar-solicitud-seguimiento-endo']?.ver === true;

    // Formulario Espe_Programa (Historial): solo Observaciones CCX. Misma
    // regla de asignación expresa.
    const puedeAplicarModificacionesEspePrograma =
        esSuperAdmin ||
        permisosUsuario['radicar-solicitud-seguimiento-espe-programa']?.ver ===
            true;

    // Botones de cada fila del modal "Ver programados". Se rigen por la
    // sub-vista "Grilla ver programados" del Gestor de Permisos: "ver" habilita
    // el botón Ver radicado y es la llave de los otros dos, tal como en el
    // resto de la matriz de permisos. Sin asignarla al rol, solo el Super Admin
    // ve los botones: son acciones sobre lo ya programado y no se reparten
    // solas.
    const programadosCfg = permisosUsuario['radicar-solicitud-programados'];
    const puedeVerRadicadoProgramado =
        esSuperAdmin || programadosCfg?.ver === true;
    // Editar y borrar también los habilita el botón "Ver programados" de la
    // grilla abierta (cirugía, Hemo, Cvascular o Endo) si tiene esa acción
    // asignada.
    const botonProgramadosCfg =
        permisosUsuario[
            programadosTipo === 'cirugia'
                ? 'radicar-solicitud-ver-programados'
                : `radicar-solicitud-ver-programados-${programadosTipo}`
        ];
    const puedeEditarProgramacion =
        esSuperAdmin ||
        (programadosCfg?.ver === true && programadosCfg?.editar === true) ||
        (botonProgramadosCfg?.ver === true &&
            botonProgramadosCfg?.editar === true);
    const puedeBorrarProgramacion =
        esSuperAdmin ||
        (programadosCfg?.ver === true && programadosCfg?.borrar === true) ||
        (botonProgramadosCfg?.ver === true &&
            botonProgramadosCfg?.borrar === true);
    // Botones "Ver programados" sueltos (barra de pestañas): dan cada grilla a
    // quien no tiene el formulario que la lleva. Hay que asignarlos en el
    // Gestor de Permisos.
    // Columnas Firma Anestesia, Firma Prof y Firma Paciente: cada una tiene su
    // sub-vista en el Gestor de Permisos y hay que asignarla expresamente. Sin
    // asignar, la columna ni se muestra: cambia un documento clínico y no se
    // reparte sola.
    //
    // Y una por grilla: las de Hemo, Cvascular y Endoscopia llevan la grilla
    // pegada a la llave, porque quien atiende cada servicio no es el mismo y
    // el consentimiento que se firma tampoco.
    const firmasVisibles = FIRMAS.filter(
        (f) =>
            esSuperAdmin ||
            permisosUsuario[
                programadosTipo === 'cirugia'
                    ? f.permiso
                    : `${f.permiso}-${programadosTipo}`
            ]?.ver === true,
    );

    const puedeBotonProgramados =
        esSuperAdmin ||
        permisosUsuario['radicar-solicitud-ver-programados']?.ver === true;
    const puedeBotonProgramadosHemo =
        esSuperAdmin ||
        permisosUsuario['radicar-solicitud-ver-programados-hemo']?.ver === true;
    const puedeBotonProgramadosCvascular =
        esSuperAdmin ||
        permisosUsuario['radicar-solicitud-ver-programados-cvascular']?.ver ===
            true;
    const puedeBotonProgramadosEndo =
        esSuperAdmin ||
        permisosUsuario['radicar-solicitud-ver-programados-endo']?.ver === true;
    const hayBotonesProgramados =
        puedeBotonProgramados ||
        puedeBotonProgramadosHemo ||
        puedeBotonProgramadosCvascular ||
        puedeBotonProgramadosEndo;
    // Botón "Subir paquete" del formulario Aplicar Modificaciones: hay que
    // asignarlo en el Gestor de Permisos ("Asignar subir paquete").
    const puedeSubirPaquete =
        esSuperAdmin ||
        permisosUsuario['radicar-solicitud-subir-paquete']?.ver === true;

    // Texto y ayuda del botón del paquete: si el caso ya tiene uno, el botón
    // anexa documentos al final; si no, sube el primero (uno o varios PDF).
    const textoBotonPaquete = () =>
        paqueteEtapa ??
        (caso?.paqueteUrl ? 'Anexar al paquete' : 'Subir paquete');
    const ayudaBotonPaquete = () =>
        caso?.paqueteUrl
            ? `Anexar uno o varios PDF al final del paquete actual (el paquete completo, máx. ${paqueteMaxMb} MB)`
            : `Subir el PDF del paquete; si escoge varios, se unen en uno (máx. ${paqueteMaxMb} MB)`;

    /**
     * Versión compacta del botón "Subir paquete", junto al "Ver PDF" del
     * detalle del caso. Es para los roles que no tienen ninguno de los dos
     * formularios Aplicar Modificaciones (completo ni Hemo).
     */
    const botonPaqueteCompacto = () =>
        caso && (
            <>
                <input
                    type="file"
                    accept="application/pdf"
                    multiple
                    className="hidden"
                    onChange={(e) => subirPaquete(e.target)}
                />
                <button
                    type="button"
                    disabled={subiendoPaquete}
                    onClick={(e) =>
                        (
                            e.currentTarget
                                .previousElementSibling as HTMLInputElement | null
                        )?.click()
                    }
                    title={ayudaBotonPaquete()}
                    className="inline-flex items-center gap-1.5 rounded-md bg-[#2d3e83]/10 px-2.5 py-1 text-xs font-medium text-[#2d3e83] transition-colors hover:bg-[#2d3e83]/20 disabled:opacity-60 dark:bg-white/10 dark:text-white"
                >
                    {subiendoPaquete ? (
                        <LoaderCircle className="size-3.5 animate-spin" />
                    ) : caso.paqueteUrl ? (
                        <FilePlus2 className="size-3.5" />
                    ) : (
                        <Upload className="size-3.5" />
                    )}
                    {textoBotonPaquete()}
                </button>
                {paqueteError && (
                    <span className="w-full text-xs font-normal text-red-600 dark:text-red-400">
                        {paqueteError}
                    </span>
                )}
                {paqueteOk && !paqueteError && (
                    <span className="w-full text-xs font-normal text-green-700 dark:text-green-400">
                        {paqueteOk}
                    </span>
                )}
            </>
        );

    /**
     * Campo "Subir paquete": lo comparten el formulario Aplicar Modificaciones
     * y el Hemo. Cada uno lleva su propio input oculto; el botón abre el que
     * tiene al lado, así no chocan cuando el rol ve los dos formularios.
     */
    const campoPaquete = () =>
        caso && (
            <Field label={`Paquete (PDF, máx. ${paqueteMaxMb} MB)`}>
                <input
                    type="file"
                    accept="application/pdf"
                    multiple
                    className="hidden"
                    onChange={(e) => subirPaquete(e.target)}
                />
                <Button
                    type="button"
                    variant="outline"
                    disabled={subiendoPaquete}
                    onClick={(e) =>
                        (
                            e.currentTarget
                                .previousElementSibling as HTMLInputElement | null
                        )?.click()
                    }
                    title={ayudaBotonPaquete()}
                    className="w-full justify-start gap-2 text-[#2d3e83] dark:text-white"
                >
                    {subiendoPaquete ? (
                        <LoaderCircle className="size-4 animate-spin" />
                    ) : caso.paqueteUrl ? (
                        <FilePlus2 className="size-4" />
                    ) : (
                        <Upload className="size-4" />
                    )}
                    {textoBotonPaquete()}
                </Button>
                <span className="text-xs text-muted-foreground">
                    {paqueteError ? (
                        <span className="text-red-600 dark:text-red-400">
                            {paqueteError}
                        </span>
                    ) : caso.paqueteUrl ? (
                        <>
                            {paqueteOk ? `${paqueteOk} ` : 'Actual: '}
                            <a
                                href={caso.paqueteUrl}
                                target="_blank"
                                rel="noreferrer"
                                className="underline"
                            >
                                {caso.paquete}
                            </a>
                        </>
                    ) : (
                        'Sin archivo adjunto.'
                    )}
                </span>
            </Field>
        );
    const hayAccionesProgramados =
        puedeVerRadicadoProgramado ||
        puedeEditarProgramacion ||
        puedeBorrarProgramacion;
    // Cuántas columnas tiene la grilla "Ver programados" en este momento: las
    // doce fijas, las de firma que el rol tenga asignadas y la de acciones.
    const columnasProgramados =
        12 + firmasVisibles.length + (hayAccionesProgramados ? 1 : 0);

    // INFORMES, CONSULTAS y CONSULTA GENERAL comparten la misma pantalla.
    const verInformesConsultas =
        (tab === 'informes' ||
            tab === 'consultas' ||
            tab === 'consulta-general') &&
        tabPermitida(tab);

    const tabs = [
        { key: 'nueva' as const, label: 'NUEVA RADICACIÓN', icon: FilePlus2 },
        {
            key: 'hospitalario' as const,
            label: 'RADICADO HOSPITALARIO',
            icon: Hospital,
        },
        {
            key: 'historial' as const,
            label: 'HISTORIAL / BÚSQUEDA',
            icon: Search,
        },
        { key: 'informes' as const, label: 'INFORMES', icon: BarChart3 },
        { key: 'consultas' as const, label: 'CONSULTAS', icon: ListChecks },
        {
            key: 'consulta-general' as const,
            label: 'CONSULTA GENERAL',
            icon: ListFilter,
        },
    ].filter((t) => tabPermitida(t.key));

    // Si la pestaña activa no está permitida, se pasa a la primera visible.
    useEffect(() => {
        if (!tabPermitida(tab) && tabs.length > 0) {
            setTab(tabs[0].key);
        }
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, []);

    return (
        // El menú arranca contraído para dar ancho a las grillas; el usuario
        // puede expandirlo y se le recuerda.
        <AppLayout breadcrumbs={breadcrumbs} contraerMenu="radicar-solicitud">
            <Head title="Radicar Solicitud" />

            <div className="flex h-full flex-1 flex-col gap-4 p-4 md:p-6">
                <div className="overflow-hidden rounded-2xl border bg-card shadow-sm">
                    {/* Pestañas */}
                    <div className="flex flex-wrap gap-1 border-b px-3 pt-2">
                        {tabs.map((t) => {
                            const active = tab === t.key;
                            return (
                                <button
                                    key={t.key}
                                    type="button"
                                    onClick={() => setTab(t.key)}
                                    className={`flex items-center gap-2 rounded-t-lg px-4 py-3 text-sm font-semibold transition-colors ${
                                        active
                                            ? 'border-b-2 border-[#2d3e83] text-[#2d3e83] dark:border-white dark:text-white'
                                            : 'text-muted-foreground hover:text-foreground'
                                    }`}
                                >
                                    <t.icon className="size-4" />
                                    {t.label}
                                </button>
                            );
                        })}
                        {hayBotonesProgramados && (
                            <div className="my-auto ml-auto flex flex-wrap gap-2 py-1">
                                {puedeBotonProgramados && (
                                    <Button
                                        type="button"
                                        variant="outline"
                                        size="sm"
                                        onClick={() => abrirProgramados()}
                                        title="Ver las radicaciones programadas para cirugía"
                                        className="gap-2 text-[#2d3e83] dark:text-white"
                                    >
                                        <CalendarClock className="size-4" />
                                        Ver programados
                                    </Button>
                                )}
                                {puedeBotonProgramadosHemo && (
                                    <Button
                                        type="button"
                                        variant="outline"
                                        size="sm"
                                        onClick={() => abrirProgramados('hemo')}
                                        title="Ver las radicaciones programadas por Hemodinamia"
                                        className="gap-2 text-[#2d3e83] dark:text-white"
                                    >
                                        <CalendarClock className="size-4" />
                                        Ver programados Hemo
                                    </Button>
                                )}
                                {puedeBotonProgramadosCvascular && (
                                    <Button
                                        type="button"
                                        variant="outline"
                                        size="sm"
                                        onClick={() =>
                                            abrirProgramados('cvascular')
                                        }
                                        title="Ver las radicaciones programadas para Cirugía Cardio Vascular"
                                        className="gap-2 text-[#2d3e83] dark:text-white"
                                    >
                                        <CalendarClock className="size-4" />
                                        Ver prog Cvascular
                                    </Button>
                                )}
                                {puedeBotonProgramadosEndo && (
                                    <Button
                                        type="button"
                                        variant="outline"
                                        size="sm"
                                        onClick={() => abrirProgramados('endo')}
                                        title="Ver las radicaciones programadas por Endoscopia"
                                        className="gap-2 text-[#2d3e83] dark:text-white"
                                    >
                                        <CalendarClock className="size-4" />
                                        Ver Prog Endoscopia
                                    </Button>
                                )}
                            </div>
                        )}
                        {/* Todo lo de esta vista es de la sede activa: lo
                            radicado queda en ella y las grillas solo la
                            muestran a ella. */}
                        {auth.sede && (
                            <span
                                title="Lo que se radique quedará en esta sede y solo se muestran sus radicaciones. Para trabajar en la otra, ingresa por su opción en el inicio."
                                className={`my-auto inline-flex ${hayBotonesProgramados ? '' : 'ml-auto'} items-center gap-1.5 rounded-full bg-[#2d3e83]/10 px-3 py-1 text-xs font-semibold text-[#2d3e83] dark:bg-white/10 dark:text-white`}
                            >
                                <MapPin className="size-3.5" />
                                {auth.sede.nombre}
                            </span>
                        )}
                    </div>

                    {tabs.length === 0 && (
                        <p className="p-8 text-center text-sm text-muted-foreground">
                            Tu rol no tiene pestañas habilitadas en esta opción.
                            Contacta al administrador.
                        </p>
                    )}
                    {/* Nueva Radicación y su réplica Radicado Hospitalario:
                        el mismo formulario; solo cambia el permiso. */}
                    {(tab === 'nueva' || tab === 'hospitalario') &&
                        tabPermitida(tab) && (
                            <div className="p-4 md:p-6">
                                {/* Encabezado de la sección */}
                                <div className="mb-4 flex flex-col gap-3 border-b pb-4 sm:flex-row sm:items-center sm:justify-between">
                                    <div className="flex items-center gap-3">
                                        <div
                                            className="flex size-10 items-center justify-center rounded-xl text-white"
                                            style={{ backgroundColor: BRAND }}
                                        >
                                            <FilePlus2 className="size-5" />
                                        </div>
                                        <h1 className="flex flex-wrap items-center gap-2 text-lg font-bold tracking-tight text-foreground">
                                            <span>
                                                Radicación de Casos{' '}
                                                <span className="text-muted-foreground">
                                                    (Multi-CUPS /
                                                    Multi-Autorización)
                                                </span>
                                            </span>
                                            {/* Ámbito con el que quedará la
                                                radicación: lo define la
                                                pestaña desde la que se radica. */}
                                            <span title="Ámbito con el que quedará registrada la radicación">
                                                <AmbitoBadge
                                                    ambito={
                                                        tab === 'hospitalario'
                                                            ? 'hospitalario'
                                                            : 'ambulatorio'
                                                    }
                                                />
                                            </span>
                                        </h1>
                                    </div>
                                    <div className="flex items-center gap-2">
                                        <span className="text-sm font-medium text-[#2d3e83] dark:text-white">
                                            Caso N°
                                        </span>
                                        <Input
                                            readOnly
                                            value={casoCreado ?? ''}
                                            className="w-28 border-[#2d3e83]/40 text-center font-mono font-semibold"
                                            placeholder="—"
                                        />
                                    </div>
                                </div>

                                {/* Banner de éxito */}
                                {casoCreado && (
                                    <div className="mb-4 flex flex-col items-center justify-center gap-1 rounded-xl border border-green-200 bg-green-50 py-4 text-center dark:border-green-900 dark:bg-green-950">
                                        <div className="flex items-center gap-2 font-semibold text-green-700 dark:text-green-300">
                                            <CheckCircle2 className="size-5" />
                                            Caso Radicado Correctamente
                                        </div>
                                        <div className="text-2xl font-bold text-green-700 dark:text-green-300">
                                            #{casoCreado}
                                        </div>
                                    </div>
                                )}

                                {flash?.error && (
                                    <div className="mb-4 flex items-center gap-2 rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800 dark:border-red-900 dark:bg-red-950 dark:text-red-200">
                                        <X className="size-5 shrink-0" />
                                        {flash.error}
                                    </div>
                                )}

                                <form onSubmit={submit} className="grid gap-5">
                                    {/* Fila 1 */}
                                    <div className="grid gap-4 md:grid-cols-2 lg:grid-cols-4">
                                        <Field label="Tipo Documento">
                                            <Input
                                                value={
                                                    paciente?.tipo_Docu ?? ''
                                                }
                                                readOnly
                                                placeholder="—"
                                                className="bg-muted/40"
                                            />
                                        </Field>

                                        <Field
                                            label="Identificación (Cédula) *"
                                            action={
                                                <button
                                                    type="button"
                                                    onClick={openCrearUsuario}
                                                    title="Crear un paciente nuevo, o editar el existente si la cédula ya está registrada"
                                                    className="inline-flex size-5 items-center justify-center rounded-md bg-[#2d3e83]/10 text-[#2d3e83] transition-colors hover:bg-[#2d3e83]/20 dark:bg-white/10 dark:text-white"
                                                >
                                                    <UserPlus className="size-3.5" />
                                                </button>
                                            }
                                        >
                                            <div className="relative">
                                                <Input
                                                    value={form.data.Ndocumento}
                                                    onChange={(e) =>
                                                        form.setData(
                                                            'Ndocumento',
                                                            e.target.value,
                                                        )
                                                    }
                                                    maxLength={20}
                                                    placeholder="N° de documento"
                                                    className="pr-9"
                                                />
                                                <Search className="pointer-events-none absolute top-1/2 right-3 size-4 -translate-y-1/2 text-muted-foreground" />
                                            </div>
                                            {form.errors.Ndocumento && (
                                                <span className="text-xs text-red-600">
                                                    {form.errors.Ndocumento}
                                                </span>
                                            )}
                                        </Field>

                                        <Field label="Nombre del Paciente">
                                            <Input
                                                value={paciente?.nombre ?? ''}
                                                readOnly
                                                placeholder="Se completa al buscar…"
                                                className="bg-muted/40"
                                            />
                                        </Field>

                                        <Field label="Fecha Recibido (Manual)">
                                            <Input
                                                type="date"
                                                value={today}
                                                readOnly
                                                className="bg-muted/40"
                                            />
                                        </Field>
                                    </div>

                                    {/* Fila 2 — Paciente */}
                                    <div className="grid gap-4 md:grid-cols-2 lg:grid-cols-4">
                                        <Field
                                            label="Especialidad *"
                                            action={
                                                <button
                                                    type="button"
                                                    onClick={
                                                        openCrearEspecialidad
                                                    }
                                                    title="Crear una especialidad nueva si no aparece en la lista"
                                                    className="inline-flex size-5 items-center justify-center rounded-md bg-[#2d3e83]/10 text-[#2d3e83] transition-colors hover:bg-[#2d3e83]/20 dark:bg-white/10 dark:text-white"
                                                >
                                                    <Plus className="size-3.5" />
                                                </button>
                                            }
                                        >
                                            <div
                                                className="relative"
                                                ref={espRef}
                                            >
                                                <Input
                                                    value={espQuery}
                                                    onChange={(e) => {
                                                        const val =
                                                            e.target.value;
                                                        setEspQuery(val);
                                                        setEspOpen(true);
                                                        if (form.data.Codesp) {
                                                            form.setData(
                                                                'Codesp',
                                                                '',
                                                            );
                                                            form.setData(
                                                                'codsubesp',
                                                                '',
                                                            );
                                                        }
                                                        // Si el texto coincide exactamente con un
                                                        // código, seleccionarla automáticamente.
                                                        const exact =
                                                            especialidadesList.find(
                                                                (sp) =>
                                                                    sp.espcodser &&
                                                                    String(
                                                                        sp.espcodser,
                                                                    ).toLowerCase() ===
                                                                        val
                                                                            .trim()
                                                                            .toLowerCase(),
                                                            );
                                                        if (exact)
                                                            selectEspecialidad(
                                                                exact,
                                                            );
                                                    }}
                                                    onFocus={() =>
                                                        setEspOpen(true)
                                                    }
                                                    onKeyDown={(e) => {
                                                        if (
                                                            e.key === 'Escape'
                                                        ) {
                                                            setEspOpen(false);
                                                        } else if (
                                                            e.key === 'Enter'
                                                        ) {
                                                            e.preventDefault();
                                                            if (
                                                                espFiltered.length >
                                                                0
                                                            )
                                                                selectEspecialidad(
                                                                    espFiltered[0],
                                                                );
                                                        }
                                                    }}
                                                    placeholder="Digite el código o nombre…"
                                                    className="pr-9"
                                                    autoComplete="off"
                                                />
                                                <ChevronDown className="pointer-events-none absolute top-1/2 right-3 size-4 -translate-y-1/2 text-muted-foreground" />
                                                {espOpen && (
                                                    <ul className="absolute z-50 mt-1 max-h-60 w-full overflow-auto rounded-md border bg-popover py-1 text-popover-foreground shadow-md">
                                                        {espFiltered.length ===
                                                            0 && (
                                                            <li className="px-3 py-2 text-sm text-muted-foreground">
                                                                Sin
                                                                coincidencias
                                                            </li>
                                                        )}
                                                        {espFiltered.map(
                                                            (e) => (
                                                                <li key={e.id}>
                                                                    <button
                                                                        type="button"
                                                                        onClick={() =>
                                                                            selectEspecialidad(
                                                                                e,
                                                                            )
                                                                        }
                                                                        className="flex w-full items-start gap-2 px-3 py-2 text-left text-sm hover:bg-accent hover:text-accent-foreground"
                                                                    >
                                                                        <span className="rounded bg-muted px-1.5 py-0.5 font-mono text-xs font-semibold text-foreground">
                                                                            {
                                                                                e.espcodser
                                                                            }
                                                                        </span>
                                                                        <span>
                                                                            {
                                                                                e.Nombre
                                                                            }
                                                                        </span>
                                                                    </button>
                                                                </li>
                                                            ),
                                                        )}
                                                    </ul>
                                                )}
                                            </div>
                                            {form.errors.Codesp && (
                                                <span className="text-xs text-red-600">
                                                    {form.errors.Codesp}
                                                </span>
                                            )}
                                        </Field>
                                        <Field
                                            label="Médico *"
                                            action={
                                                <button
                                                    type="button"
                                                    onClick={openCrearMedico}
                                                    title="Crear un médico nuevo si no aparece en la lista"
                                                    className="inline-flex size-5 items-center justify-center rounded-md bg-[#2d3e83]/10 text-[#2d3e83] transition-colors hover:bg-[#2d3e83]/20 dark:bg-white/10 dark:text-white"
                                                >
                                                    <UserPlus className="size-3.5" />
                                                </button>
                                            }
                                        >
                                            <Select
                                                value={form.data.codMed}
                                                onValueChange={(v) =>
                                                    form.setData('codMed', v)
                                                }
                                            >
                                                <SelectTrigger>
                                                    <SelectValue placeholder="Seleccione…" />
                                                </SelectTrigger>
                                                <SelectContent>
                                                    {medicosList.length ===
                                                        0 && (
                                                        <div className="px-2 py-1.5 text-xs text-muted-foreground">
                                                            No hay médicos
                                                            registrados.
                                                        </div>
                                                    )}
                                                    {medicosList.map((m) => (
                                                        <SelectItem
                                                            key={m.id}
                                                            value={String(m.id)}
                                                        >
                                                            {[
                                                                m.name,
                                                                m.Apellido1,
                                                                m.apellido2,
                                                            ]
                                                                .filter(Boolean)
                                                                .join(' ')}
                                                        </SelectItem>
                                                    ))}
                                                </SelectContent>
                                            </Select>
                                            {form.errors.codMed && (
                                                <span className="text-xs text-red-600">
                                                    {form.errors.codMed}
                                                </span>
                                            )}
                                        </Field>
                                        <Field label="Teléfonos">
                                            <Input
                                                value={
                                                    paciente?.telefonos ?? ''
                                                }
                                                readOnly
                                                placeholder="—"
                                                className="bg-muted/40"
                                            />
                                        </Field>
                                        {/* Servicio que tramita la radicación.
                                        Solo los activos de la sede por la
                                        que se ingresó (Gestión Servicios). */}
                                        <Field label="Servicio Asignado *">
                                            {tab === 'hospitalario' ? (
                                                // Radicado Hospitalario: el
                                                // servicio es siempre
                                                // CONTRATACION y no se edita.
                                                <Input
                                                    value="CONTRATACION"
                                                    readOnly
                                                    className="bg-muted/40"
                                                />
                                            ) : (
                                                <Select
                                                    value={
                                                        form.data.codservicio
                                                    }
                                                    onValueChange={(v) =>
                                                        form.setData(
                                                            'codservicio',
                                                            v,
                                                        )
                                                    }
                                                >
                                                    <SelectTrigger>
                                                        <SelectValue placeholder="Seleccione…" />
                                                    </SelectTrigger>
                                                    <SelectContent>
                                                        {servicios.length ===
                                                            0 && (
                                                            <div className="px-2 py-1.5 text-xs text-muted-foreground">
                                                                No hay servicios
                                                                activos en esta
                                                                sede. Créelos en
                                                                Gestión
                                                                Servicios.
                                                            </div>
                                                        )}
                                                        {servicios.map((s) => (
                                                            <SelectItem
                                                                key={s.codigo}
                                                                value={String(
                                                                    s.codigo,
                                                                )}
                                                            >
                                                                {s.nombre}
                                                            </SelectItem>
                                                        ))}
                                                    </SelectContent>
                                                </Select>
                                            )}
                                            {tab !== 'hospitalario' &&
                                                form.errors.codservicio && (
                                                    <span className="text-xs text-red-600">
                                                        {
                                                            form.errors
                                                                .codservicio
                                                        }
                                                    </span>
                                                )}
                                        </Field>
                                    </div>

                                    {/* Fila 3 */}
                                    <div className="grid gap-4 md:grid-cols-2 lg:grid-cols-4">
                                        <Field label="ERP / EPS Aseguradora">
                                            <Input
                                                value={paciente?.eps ?? ''}
                                                readOnly
                                                placeholder="—"
                                                className="bg-muted/40"
                                            />
                                        </Field>
                                        {/* En Radicado Hospitalario el convenio
                                            no es obligatorio. */}
                                        <Field
                                            label={
                                                tab === 'hospitalario'
                                                    ? 'Convenio'
                                                    : 'Convenio *'
                                            }
                                        >
                                            <Select
                                                value={form.data.convenio}
                                                onValueChange={(v) =>
                                                    form.setData('convenio', v)
                                                }
                                                disabled={
                                                    convenios.length === 0
                                                }
                                            >
                                                <SelectTrigger>
                                                    <SelectValue
                                                        placeholder={
                                                            paciente
                                                                ? convenios.length ===
                                                                  0
                                                                    ? 'La EPS no tiene convenios'
                                                                    : 'Seleccione…'
                                                                : '—'
                                                        }
                                                    />
                                                </SelectTrigger>
                                                <SelectContent>
                                                    {convenios.map((c) => (
                                                        <SelectItem
                                                            key={c.id}
                                                            value={
                                                                c.nit_Convenio
                                                            }
                                                        >
                                                            {[
                                                                c.nombre,
                                                                c.regimen,
                                                                c.tarifa
                                                                    ? `Tarifa ${c.tarifa}`
                                                                    : '',
                                                            ]
                                                                .filter(Boolean)
                                                                .join(' · ')}
                                                        </SelectItem>
                                                    ))}
                                                </SelectContent>
                                            </Select>
                                            {form.errors.convenio && (
                                                <span className="text-xs text-red-600">
                                                    {form.errors.convenio}
                                                </span>
                                            )}
                                        </Field>
                                        <Field label="Estado Actual *">
                                            <Select
                                                value={form.data.estRad}
                                                onValueChange={(v) =>
                                                    form.setData('estRad', v)
                                                }
                                            >
                                                <SelectTrigger>
                                                    <SelectValue placeholder="Seleccione…" />
                                                </SelectTrigger>
                                                <SelectContent>
                                                    {estados.map((s) => (
                                                        <SelectItem
                                                            key={s.id}
                                                            value={String(s.id)}
                                                        >
                                                            {s.Nombre}
                                                        </SelectItem>
                                                    ))}
                                                </SelectContent>
                                            </Select>
                                            {form.errors.estRad && (
                                                <span className="text-xs text-red-600">
                                                    {form.errors.estRad}
                                                </span>
                                            )}
                                        </Field>
                                        {/* La fecha la pone el servidor sola, el
                                            día en que la radicación pasa a un
                                            estado que lleve la palabra
                                            "Entregado". Aquí solo se muestra
                                            lo que va a quedar guardado: no hay
                                            nada que diligenciar ni se puede
                                            cambiar. */}
                                        <Field label="Entrega al Servicio">
                                            {/* readOnly basta para que no se
                                                pueda escribir; se deja
                                                enfocable y seleccionable para
                                                poder copiar la fecha. */}
                                            <Input
                                                type="date"
                                                value={entregaAlServicio}
                                                readOnly
                                                aria-readonly="true"
                                                className="bg-muted/40"
                                            />
                                            <span className="text-[11px] text-muted-foreground">
                                                {entregaAlServicio
                                                    ? 'Se diligencia sola porque el estado escogido lleva la palabra «Entregado».'
                                                    : 'Se diligencia sola el día en que el estado pase a uno que lleve la palabra «Entregado».'}
                                            </span>
                                        </Field>
                                        {/*
                                        Estado QX no se diligencia en
                                        esta vista: lo registra otro rol desde
                                        el seguimiento del caso.
                                    */}
                                    </div>

                                    {/* Fila 4 */}
                                    <div className="grid gap-4 md:grid-cols-2 lg:grid-cols-4">
                                        {/*
                                        Fecha Recibido no se
                                        diligencia en esta vista: la registra
                                        otro rol desde el seguimiento del caso.
                                    */}
                                        {/* Fecha Autorización, Fecha
                                        Vencimiento Autorización y Copago no se
                                        diligencian en Radicado Hospitalario. */}
                                        {tab !== 'hospitalario' && (
                                            <>
                                                <Field label="Fecha Autorización *">
                                                    <Input
                                                        type="date"
                                                        value={
                                                            form.data
                                                                .fecAutorizacion
                                                        }
                                                        onChange={(e) =>
                                                            form.setData(
                                                                'fecAutorizacion',
                                                                e.target.value,
                                                            )
                                                        }
                                                    />
                                                    {form.errors
                                                        .fecAutorizacion && (
                                                        <span className="text-xs text-red-600">
                                                            {
                                                                form.errors
                                                                    .fecAutorizacion
                                                            }
                                                        </span>
                                                    )}
                                                </Field>
                                                <Field label="Fecha Vencimiento Autorización *">
                                                    <Input
                                                        type="date"
                                                        value={
                                                            form.data
                                                                .fechavenautorizacion
                                                        }
                                                        onChange={(e) =>
                                                            form.setData(
                                                                'fechavenautorizacion',
                                                                e.target.value,
                                                            )
                                                        }
                                                    />
                                                    {form.errors
                                                        .fechavenautorizacion && (
                                                        <span className="text-xs text-red-600">
                                                            {
                                                                form.errors
                                                                    .fechavenautorizacion
                                                            }
                                                        </span>
                                                    )}
                                                </Field>

                                                <Field label="Copago">
                                                    <div className="flex items-center gap-3">
                                                        <label className="flex h-9 cursor-pointer items-center gap-2 text-sm">
                                                            <Checkbox
                                                                checked={
                                                                    form.data
                                                                        .copago
                                                                }
                                                                onCheckedChange={(
                                                                    v,
                                                                ) => {
                                                                    const marcado =
                                                                        v ===
                                                                        true;
                                                                    form.setData(
                                                                        'copago',
                                                                        marcado,
                                                                    );
                                                                    // Al desmarcar no queda
                                                                    // un valor colgado.
                                                                    if (
                                                                        !marcado
                                                                    ) {
                                                                        form.setData(
                                                                            'valor_copago',
                                                                            '',
                                                                        );
                                                                    }
                                                                }}
                                                            />
                                                            <span className="text-foreground">
                                                                Aplica
                                                            </span>
                                                        </label>
                                                        {form.data.copago && (
                                                            <Input
                                                                type="number"
                                                                min="0"
                                                                step="0.01"
                                                                value={
                                                                    form.data
                                                                        .valor_copago
                                                                }
                                                                onChange={(e) =>
                                                                    form.setData(
                                                                        'valor_copago',
                                                                        e.target
                                                                            .value,
                                                                    )
                                                                }
                                                                placeholder="Valor"
                                                                className="flex-1"
                                                            />
                                                        )}
                                                    </div>
                                                    {form.errors
                                                        .valor_copago && (
                                                        <span className="text-xs text-red-600">
                                                            {
                                                                form.errors
                                                                    .valor_copago
                                                            }
                                                        </span>
                                                    )}
                                                </Field>
                                            </>
                                        )}

                                        <Field
                                            label={`Paquete (PDF, máx. ${paqueteMaxMb} MB)`}
                                        >
                                            <Input
                                                type="file"
                                                accept="application/pdf"
                                                onChange={(e) => {
                                                    const archivo =
                                                        paqueteValido(
                                                            e.target,
                                                            (m) =>
                                                                form.setError(
                                                                    'paquete',
                                                                    m,
                                                                ),
                                                        );
                                                    if (archivo !== undefined) {
                                                        form.clearErrors(
                                                            'paquete',
                                                        );
                                                    }
                                                    form.setData(
                                                        'paquete',
                                                        archivo ?? null,
                                                    );
                                                }}
                                                className="cursor-pointer file:mr-2 file:cursor-pointer file:rounded file:border-0 file:bg-muted file:px-2 file:py-0.5 file:text-xs"
                                            />
                                            {form.data.paquete && (
                                                <span className="truncate text-xs text-muted-foreground">
                                                    {form.data.paquete.name}
                                                </span>
                                            )}
                                            {form.errors.paquete && (
                                                <span className="text-xs text-red-600">
                                                    {form.errors.paquete}
                                                </span>
                                            )}
                                        </Field>
                                    </div>

                                    {/* Bloque de procedimientos / autorizaciones */}
                                    <div className="rounded-xl border bg-muted/30 p-4">
                                        <div className="mb-1 text-xs font-bold tracking-wide text-[#2d3e83] uppercase dark:text-white">
                                            Bloque de procedimientos y
                                            autorizaciones EPS
                                        </div>
                                        <div className="mb-3 text-xs text-muted-foreground">
                                            Digite el código o el nombre del
                                            procedimiento para buscarlo en la
                                            tabla de CUPS.
                                            {paciente?.eps
                                                ? ` EPS del paciente: ${paciente.eps}.`
                                                : ''}
                                            {tab === 'hospitalario'
                                                ? ' En Radicado Hospitalario este bloque es opcional: puede dejarlo vacío o diligenciar solo algunas filas.'
                                                : ''}
                                        </div>
                                        <div className="grid gap-3">
                                            {form.data.procedimientos.map(
                                                (proc, i) => {
                                                    const errores =
                                                        form.errors as Record<
                                                            string,
                                                            string
                                                        >;
                                                    const cupsError =
                                                        errores[
                                                            `procedimientos.${i}.cusv_id`
                                                        ];
                                                    const autorizacionError =
                                                        errores[
                                                            `procedimientos.${i}.N_Autorizacion`
                                                        ];
                                                    return (
                                                        <div key={i}>
                                                            <div className="flex flex-col gap-2 lg:flex-row lg:items-center">
                                                                <CupsCombobox
                                                                    selectedLabel={
                                                                        cupsDe(
                                                                            proc.cusv_id,
                                                                        )
                                                                            ?.CodCupsHuv ??
                                                                        (proc.cusv_id
                                                                            ? cupsNombre(
                                                                                  proc.cusv_id,
                                                                              )
                                                                            : '')
                                                                    }
                                                                    onSelect={(
                                                                        c,
                                                                    ) => {
                                                                        setCupsCatalogo(
                                                                            (
                                                                                prev,
                                                                            ) => ({
                                                                                ...prev,
                                                                                [String(
                                                                                    c.id,
                                                                                )]:
                                                                                    c,
                                                                            }),
                                                                        );
                                                                        setProc(
                                                                            i,
                                                                            'cusv_id',
                                                                            String(
                                                                                c.id,
                                                                            ),
                                                                        );
                                                                    }}
                                                                />
                                                                <Input
                                                                    value={cupsNombre(
                                                                        proc.cusv_id,
                                                                    )}
                                                                    readOnly
                                                                    placeholder="Descripción del procedimiento"
                                                                    className="flex-1 bg-muted/40"
                                                                />
                                                                <Input
                                                                    value={
                                                                        cupsDe(
                                                                            proc.cusv_id,
                                                                        )
                                                                            ?.descrip_Normativa ??
                                                                        ''
                                                                    }
                                                                    readOnly
                                                                    placeholder="Descripción normativa"
                                                                    className="flex-1 bg-muted/40"
                                                                />
                                                                <Input
                                                                    value={
                                                                        proc.N_Autorizacion
                                                                    }
                                                                    onChange={(
                                                                        e,
                                                                    ) =>
                                                                        setProc(
                                                                            i,
                                                                            'N_Autorizacion',
                                                                            e
                                                                                .target
                                                                                .value,
                                                                        )
                                                                    }
                                                                    maxLength={
                                                                        20
                                                                    }
                                                                    placeholder={
                                                                        tab ===
                                                                        'hospitalario'
                                                                            ? 'N° Autorización EPS'
                                                                            : 'N° Autorización EPS *'
                                                                    }
                                                                    className="lg:w-48"
                                                                />
                                                                <Button
                                                                    type="button"
                                                                    variant="destructive"
                                                                    size="icon"
                                                                    className="shrink-0"
                                                                    title="Quitar"
                                                                    disabled={
                                                                        form
                                                                            .data
                                                                            .procedimientos
                                                                            .length ===
                                                                        1
                                                                    }
                                                                    onClick={() =>
                                                                        removeProc(
                                                                            i,
                                                                        )
                                                                    }
                                                                >
                                                                    <X className="size-4" />
                                                                </Button>
                                                            </div>
                                                            {cupsInfo(
                                                                proc.cusv_id,
                                                            ) && (
                                                                <span className="mt-1 block text-xs text-muted-foreground">
                                                                    {cupsInfo(
                                                                        proc.cusv_id,
                                                                    )}
                                                                </span>
                                                            )}
                                                            {cupsError && (
                                                                <span className="mt-1 block text-xs text-red-600">
                                                                    {cupsError}
                                                                </span>
                                                            )}
                                                            {autorizacionError && (
                                                                <span className="mt-1 block text-xs text-red-600">
                                                                    {
                                                                        autorizacionError
                                                                    }
                                                                </span>
                                                            )}
                                                        </div>
                                                    );
                                                },
                                            )}
                                        </div>
                                        <Button
                                            type="button"
                                            onClick={addProc}
                                            className="mt-3 gap-2"
                                            style={{ backgroundColor: BRAND }}
                                        >
                                            <Plus className="size-4" />
                                            Agregar otro CUPS / Autorización
                                        </Button>
                                        {form.errors.procedimientos && (
                                            <p className="mt-2 text-xs text-red-600">
                                                {form.errors.procedimientos}
                                            </p>
                                        )}
                                    </div>

                                    {/* Observaciones */}
                                    <div className="grid gap-4">
                                        {/* En Radicado Hospitalario OB TFX no
                                            es obligatorio. */}
                                        <Field
                                            label={
                                                tab === 'hospitalario'
                                                    ? 'OB TFX'
                                                    : 'OB TFX *'
                                            }
                                        >
                                            <Input
                                                value={form.data.ObservacionTFX}
                                                onChange={(e) =>
                                                    form.setData(
                                                        'ObservacionTFX',
                                                        e.target.value,
                                                    )
                                                }
                                                className="sm:max-w-sm"
                                            />
                                            {form.errors.ObservacionTFX && (
                                                <span className="text-xs text-red-600">
                                                    {form.errors.ObservacionTFX}
                                                </span>
                                            )}
                                        </Field>
                                        <Field label="Observación CCX *">
                                            <Textarea
                                                value={form.data.ObservacionCCX}
                                                onChange={(e) =>
                                                    form.setData(
                                                        'ObservacionCCX',
                                                        e.target.value,
                                                    )
                                                }
                                                rows={3}
                                                placeholder="Información adicional"
                                            />
                                            {/* Primera entrada del campo. Queda
                                            firmada con quien radica y, de ahí
                                            en adelante, solo se le puede
                                            anexar texto desde el Historial. */}
                                            <span className="text-[11px] text-muted-foreground">
                                                Queda firmado con su nombre.
                                                Después de radicar solo se le
                                                puede anexar texto: nadie podrá
                                                modificarlo ni borrarlo.
                                            </span>
                                            {form.errors.ObservacionCCX && (
                                                <span className="text-xs text-red-600">
                                                    {form.errors.ObservacionCCX}
                                                </span>
                                            )}
                                        </Field>
                                    </div>

                                    {/* Botón guardar (requiere permiso de
                                        crear) y, al lado, Seguimiento
                                        Radicados: en Nueva Radicación y
                                        Radicado Hospitalario van al pie del
                                        formulario. Guardar sigue ocupando todo
                                        el ancho que le quede. */}
                                    <div className="flex flex-col gap-2 sm:flex-row">
                                        <div className="flex-1">
                                            {accionesRadicar.crear ? (
                                                <Button
                                                    type="submit"
                                                    disabled={form.processing}
                                                    className="h-12 w-full gap-2 text-base font-semibold text-white hover:opacity-95"
                                                    style={{
                                                        backgroundColor:
                                                            '#0f766e',
                                                    }}
                                                >
                                                    {form.processing ? (
                                                        <LoaderCircle className="size-5 animate-spin" />
                                                    ) : (
                                                        <Save className="size-5" />
                                                    )}
                                                    Guardar y Registrar Caso
                                                </Button>
                                            ) : (
                                                <p className="rounded-lg border bg-muted/40 px-4 py-3 text-center text-sm text-muted-foreground">
                                                    Tu rol no tiene permiso para
                                                    registrar casos.
                                                </p>
                                            )}
                                        </div>
                                        {botonSeguimientoRadicados(
                                            'h-12 sm:w-auto',
                                        )}
                                    </div>
                                </form>
                            </div>
                        )}

                    {tab === 'historial' && tabPermitida('historial') && (
                        <div className="p-4 md:p-6">
                            <div className="mb-4 flex items-center gap-3 border-b pb-4">
                                <div
                                    className="flex size-10 items-center justify-center rounded-xl text-white"
                                    style={{ backgroundColor: BRAND }}
                                >
                                    <Search className="size-5" />
                                </div>
                                <h1 className="text-lg font-bold tracking-tight text-foreground">
                                    Consulta e Historial de Casos
                                </h1>
                            </div>

                            {/* Grilla de radicaciones (administrable por rol
                                en el Gestor de Permisos) */}
                            {muestraGrillaCasos && (
                                <div className="mb-5 rounded-xl border bg-card shadow-sm">
                                    <div className="flex flex-col gap-2 border-b p-3 sm:flex-row sm:items-center sm:justify-between">
                                        <span className="flex items-center gap-2 text-xs font-bold tracking-wide text-[#2d3e83] uppercase dark:text-white">
                                            Radicaciones realizadas — clic en
                                            una fila para cargarla
                                            {gridCargando && (
                                                <LoaderCircle className="size-3.5 animate-spin" />
                                            )}
                                        </span>
                                        <div className="relative w-full sm:max-w-xs">
                                            <Search className="absolute top-1/2 left-3 size-4 -translate-y-1/2 text-muted-foreground" />
                                            <Input
                                                value={gridFilter}
                                                onChange={(e) =>
                                                    setGridFilter(
                                                        e.target.value,
                                                    )
                                                }
                                                placeholder="Filtrar por caso, paciente, cédula, CUPS, servicio…"
                                                className="h-8 pl-9 text-sm"
                                            />
                                        </div>
                                    </div>
                                    {/* Filtros de la grilla: fechas de
                                        creación y servicio asignado. Se
                                        consultan al servidor, así que alcanzan
                                        también radicaciones antiguas. */}
                                    <div className="flex flex-col gap-3 border-b bg-muted/20 p-3 lg:flex-row lg:items-end">
                                        <div className="grid flex-1 gap-3 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-6">
                                            <div className="grid gap-1">
                                                <Label className="text-[11px] font-semibold tracking-wide text-muted-foreground uppercase">
                                                    Fecha creación inicial
                                                </Label>
                                                <Input
                                                    type="date"
                                                    value={gridDesde}
                                                    max={gridHasta || undefined}
                                                    onChange={(e) =>
                                                        setGridDesde(
                                                            e.target.value,
                                                        )
                                                    }
                                                    className="h-8 text-sm"
                                                />
                                            </div>
                                            <div className="grid gap-1">
                                                <Label className="text-[11px] font-semibold tracking-wide text-muted-foreground uppercase">
                                                    Fecha creación final
                                                </Label>
                                                <Input
                                                    type="date"
                                                    value={gridHasta}
                                                    min={gridDesde || undefined}
                                                    onChange={(e) =>
                                                        setGridHasta(
                                                            e.target.value,
                                                        )
                                                    }
                                                    className="h-8 text-sm"
                                                />
                                            </div>
                                            <div className="grid gap-1">
                                                <Label className="text-[11px] font-semibold tracking-wide text-muted-foreground uppercase">
                                                    Servicio asignado
                                                </Label>
                                                <Select
                                                    value={gridServicio}
                                                    onValueChange={
                                                        setGridServicio
                                                    }
                                                >
                                                    <SelectTrigger className="h-8 text-sm">
                                                        <SelectValue />
                                                    </SelectTrigger>
                                                    <SelectContent>
                                                        <SelectItem value="todos">
                                                            Todos los servicios
                                                        </SelectItem>
                                                        <SelectItem value="sin">
                                                            Sin servicio
                                                            asignado
                                                        </SelectItem>
                                                        {serviciosFiltro.map(
                                                            (s) => (
                                                                <SelectItem
                                                                    key={
                                                                        s.codigo
                                                                    }
                                                                    value={String(
                                                                        s.codigo,
                                                                    )}
                                                                >
                                                                    {s.nombre}
                                                                    {!s.estado &&
                                                                        ' (inactivo)'}
                                                                </SelectItem>
                                                            ),
                                                        )}
                                                    </SelectContent>
                                                </Select>
                                            </div>
                                            <div className="grid gap-1">
                                                <Label className="text-[11px] font-semibold tracking-wide text-muted-foreground uppercase">
                                                    Ámbito
                                                </Label>
                                                <Select
                                                    value={gridAmbito}
                                                    onValueChange={
                                                        setGridAmbito
                                                    }
                                                >
                                                    <SelectTrigger className="h-8 text-sm">
                                                        <SelectValue />
                                                    </SelectTrigger>
                                                    <SelectContent>
                                                        <SelectItem value="todos">
                                                            Todos los ámbitos
                                                        </SelectItem>
                                                        {AMBITOS.map((a) => (
                                                            <SelectItem
                                                                key={a.clave}
                                                                value={a.clave}
                                                            >
                                                                {a.nombre}
                                                            </SelectItem>
                                                        ))}
                                                    </SelectContent>
                                                </Select>
                                            </div>
                                            <div className="grid gap-1">
                                                <Label className="text-[11px] font-semibold tracking-wide text-muted-foreground uppercase">
                                                    Especialidad
                                                </Label>
                                                <Select
                                                    value={gridEspecialidad}
                                                    onValueChange={
                                                        setGridEspecialidad
                                                    }
                                                >
                                                    <SelectTrigger className="h-8 text-sm">
                                                        <SelectValue />
                                                    </SelectTrigger>
                                                    <SelectContent>
                                                        <SelectItem value="todas">
                                                            Todas las
                                                            especialidades
                                                        </SelectItem>
                                                        {especialidadesList
                                                            .filter(
                                                                (e) =>
                                                                    e.espcodser,
                                                            )
                                                            .map((e) => (
                                                                <SelectItem
                                                                    key={e.id}
                                                                    value={String(
                                                                        e.espcodser,
                                                                    )}
                                                                >
                                                                    {e.Nombre}
                                                                </SelectItem>
                                                            ))}
                                                    </SelectContent>
                                                </Select>
                                            </div>
                                            <div className="grid gap-1">
                                                <Label className="text-[11px] font-semibold tracking-wide text-muted-foreground uppercase">
                                                    Médico
                                                </Label>
                                                <Select
                                                    value={gridMedico}
                                                    onValueChange={
                                                        setGridMedico
                                                    }
                                                >
                                                    <SelectTrigger className="h-8 text-sm">
                                                        <SelectValue />
                                                    </SelectTrigger>
                                                    <SelectContent>
                                                        <SelectItem value="todos">
                                                            Todos los médicos
                                                        </SelectItem>
                                                        {medicosList.map(
                                                            (m) => (
                                                                <SelectItem
                                                                    key={m.id}
                                                                    value={String(
                                                                        m.id,
                                                                    )}
                                                                >
                                                                    {[
                                                                        m.name,
                                                                        m.Apellido1,
                                                                        m.apellido2,
                                                                    ]
                                                                        .filter(
                                                                            Boolean,
                                                                        )
                                                                        .join(
                                                                            ' ',
                                                                        )}
                                                                </SelectItem>
                                                            ),
                                                        )}
                                                    </SelectContent>
                                                </Select>
                                            </div>
                                        </div>
                                        <div className="flex gap-2">
                                            {gridHayFiltros && (
                                                <Button
                                                    type="button"
                                                    variant="outline"
                                                    size="sm"
                                                    onClick={
                                                        limpiarFiltrosGrilla
                                                    }
                                                    className="h-8 gap-1.5"
                                                >
                                                    <X className="size-4" />
                                                    Limpiar
                                                </Button>
                                            )}
                                            <Button
                                                type="button"
                                                size="sm"
                                                onClick={exportarGrillaExcel}
                                                disabled={
                                                    casosFiltrados.length ===
                                                        0 || exportandoGrilla
                                                }
                                                title="Descargar en Excel todas las radicaciones con los filtros aplicados, sin límite de registros"
                                                className="h-8 gap-1.5 bg-green-700 text-white hover:bg-green-800"
                                            >
                                                {exportandoGrilla ? (
                                                    <LoaderCircle className="size-4 animate-spin" />
                                                ) : (
                                                    <FileSpreadsheet className="size-4" />
                                                )}
                                                Exportar Excel
                                            </Button>
                                        </div>
                                    </div>
                                    {gridFechasInvertidas && (
                                        <p className="border-b bg-amber-50 px-3 py-1.5 text-xs text-amber-800 dark:bg-amber-950 dark:text-amber-200">
                                            La fecha inicial es posterior a la
                                            final: corrija el rango para
                                            filtrar.
                                        </p>
                                    )}
                                    <div className="flex items-center justify-between border-b px-3 py-1.5 text-xs text-muted-foreground">
                                        <span>
                                            {casosFiltrados.length}{' '}
                                            {casosFiltrados.length === 1
                                                ? 'radicación'
                                                : 'radicaciones'}
                                            {gridHayFiltros
                                                ? ' con los filtros aplicados'
                                                : ' más recientes'}
                                        </span>
                                        {casosListaTruncada && (
                                            <span className="text-amber-700 dark:text-amber-400">
                                                Se muestran las primeras{' '}
                                                {casosListaTope}: acote el rango
                                                de fechas para ver el resto.
                                                Exportar Excel descarga todas.
                                            </span>
                                        )}
                                    </div>
                                    <div className="max-h-64 overflow-auto">
                                        <table className="w-full text-left text-sm">
                                            <thead className="sticky top-0 bg-muted/80 text-xs text-muted-foreground uppercase backdrop-blur">
                                                <tr>
                                                    {COLS_HISTORIAL.map(
                                                        ([col, titulo]) => (
                                                            <ThOrdenable
                                                                key={col}
                                                                col={col}
                                                                orden={
                                                                    gridOrden
                                                                }
                                                                onOrdenar={
                                                                    ordenarGrilla
                                                                }
                                                                className="px-3 py-2 font-medium"
                                                            >
                                                                {titulo}
                                                            </ThOrdenable>
                                                        ),
                                                    )}
                                                </tr>
                                            </thead>
                                            <tbody className="divide-y">
                                                {casosOrdenados.map((c) => (
                                                    <tr
                                                        key={c.codrad}
                                                        onClick={() => {
                                                            setHistQuery(
                                                                String(
                                                                    c.codrad,
                                                                ),
                                                            );
                                                            consultarCaso(
                                                                String(
                                                                    c.codrad,
                                                                ),
                                                            );
                                                        }}
                                                        className={`cursor-pointer transition-colors hover:bg-[#2d3e83]/5 dark:hover:bg-white/5 ${
                                                            caso?.codrad ===
                                                            c.codrad
                                                                ? 'bg-[#2d3e83]/10 dark:bg-white/10'
                                                                : ''
                                                        } ${claseFilaAmbito(c.ambito, c.urgente)}`}
                                                        title={
                                                            c.urgente
                                                                ? 'Hospitalaria en Solicitud Cotización: trámite inmediato'
                                                                : c.ambito ===
                                                                    'hospitalario'
                                                                  ? 'Radicación de ámbito hospitalario: extrema prioridad'
                                                                  : undefined
                                                        }
                                                    >
                                                        <td className="px-3 py-2 font-bold text-[#2d3e83] dark:text-white">
                                                            <div className="flex flex-col items-start gap-1">
                                                                #{c.codrad}
                                                                {c.ambito ===
                                                                    'hospitalario' && (
                                                                    <AmbitoBadge
                                                                        ambito={
                                                                            c.ambito
                                                                        }
                                                                    />
                                                                )}
                                                            </div>
                                                        </td>
                                                        <td className="px-3 py-2 whitespace-nowrap text-muted-foreground">
                                                            {c.fecha ?? '—'}
                                                        </td>
                                                        <td className="px-3 py-2 font-medium text-foreground">
                                                            {c.paciente}
                                                        </td>
                                                        <td className="px-3 py-2 text-muted-foreground">
                                                            {c.documento ?? '—'}
                                                        </td>
                                                        <td className="px-3 py-2 text-muted-foreground">
                                                            {c.eps}
                                                        </td>
                                                        <td className="min-w-56 px-3 py-2 text-xs text-foreground">
                                                            {c.procedimientos
                                                                .length ===
                                                            0 ? (
                                                                <span className="text-muted-foreground">
                                                                    —
                                                                </span>
                                                            ) : (
                                                                <ul className="space-y-0.5">
                                                                    {c.procedimientos.map(
                                                                        (
                                                                            p,
                                                                            i,
                                                                        ) => (
                                                                            <li
                                                                                key={
                                                                                    i
                                                                                }
                                                                            >
                                                                                <span className="font-mono font-semibold">
                                                                                    {
                                                                                        p.codigo
                                                                                    }
                                                                                </span>{' '}
                                                                                |{' '}
                                                                                {p.descripcion ||
                                                                                    '—'}
                                                                            </li>
                                                                        ),
                                                                    )}
                                                                </ul>
                                                            )}
                                                        </td>
                                                        <td className="px-3 py-2 text-muted-foreground">
                                                            {c.convenio}
                                                        </td>
                                                        <td className="px-3 py-2">
                                                            {c.servicio ===
                                                            '—' ? (
                                                                <span className="text-muted-foreground">
                                                                    —
                                                                </span>
                                                            ) : (
                                                                <span className="inline-flex items-center rounded-full bg-[#2d3e83]/10 px-2 py-0.5 text-xs font-medium text-[#2d3e83] dark:bg-white/10 dark:text-white">
                                                                    {c.servicio}
                                                                </span>
                                                            )}
                                                        </td>
                                                        <td className="px-3 py-2">
                                                            <span className="inline-flex items-center rounded-full bg-green-100 px-2 py-0.5 text-xs font-medium text-green-700 dark:bg-green-950 dark:text-green-300">
                                                                {c.estado}
                                                            </span>
                                                        </td>
                                                        <td className="px-3 py-2">
                                                            {c.paqueteUrl ? (
                                                                <a
                                                                    href={
                                                                        c.paqueteUrl
                                                                    }
                                                                    target="_blank"
                                                                    rel="noreferrer"
                                                                    // Igual que en Cotización: sin esto el
                                                                    // clic también cargaría el caso.
                                                                    onClick={(
                                                                        e,
                                                                    ) =>
                                                                        e.stopPropagation()
                                                                    }
                                                                    title={`Abrir el paquete del caso #${c.codrad} en una pestaña nueva`}
                                                                    className="inline-flex items-center gap-1 rounded-md bg-[#2d3e83]/10 px-2 py-0.5 text-xs font-medium text-[#2d3e83] transition-colors hover:bg-[#2d3e83]/20 dark:bg-white/10 dark:text-white"
                                                                >
                                                                    <Eye className="size-3" />
                                                                    PDF
                                                                </a>
                                                            ) : (
                                                                <span className="text-muted-foreground">
                                                                    —
                                                                </span>
                                                            )}
                                                        </td>
                                                        <td className="px-3 py-2">
                                                            {c.cotizaciones
                                                                .length ===
                                                            0 ? (
                                                                <span className="text-muted-foreground">
                                                                    —
                                                                </span>
                                                            ) : (
                                                                <div className="flex flex-wrap gap-1">
                                                                    {c.cotizaciones.map(
                                                                        (
                                                                            cot,
                                                                        ) => (
                                                                            <a
                                                                                key={
                                                                                    cot.id
                                                                                }
                                                                                href={
                                                                                    cot.url
                                                                                }
                                                                                target="_blank"
                                                                                rel="noreferrer"
                                                                                // Sin esto el clic
                                                                                // también cargaría
                                                                                // el caso, porque
                                                                                // la fila entera
                                                                                // es un botón.
                                                                                onClick={(
                                                                                    e,
                                                                                ) =>
                                                                                    e.stopPropagation()
                                                                                }
                                                                                title={`Abrir la cotización de ${cot.tercero} en una pestaña nueva`}
                                                                                className="inline-flex items-center gap-1 rounded-md bg-[#2d3e83]/10 px-2 py-0.5 text-xs font-medium text-[#2d3e83] transition-colors hover:bg-[#2d3e83]/20 dark:bg-white/10 dark:text-white"
                                                                            >
                                                                                <Eye className="size-3" />
                                                                                PDF
                                                                            </a>
                                                                        ),
                                                                    )}
                                                                </div>
                                                            )}
                                                        </td>
                                                    </tr>
                                                ))}
                                                {casosFiltrados.length ===
                                                    0 && (
                                                    <tr>
                                                        <td
                                                            colSpan={
                                                                COLS_HISTORIAL.length
                                                            }
                                                            className="px-3 py-8 text-center text-muted-foreground"
                                                        >
                                                            {gridHayFiltros ||
                                                            gridFilter.trim()
                                                                ? 'Ninguna radicación coincide con los filtros.'
                                                                : 'No hay radicaciones registradas.'}
                                                        </td>
                                                    </tr>
                                                )}
                                            </tbody>
                                        </table>
                                    </div>
                                </div>
                            )}

                            {/* Segmento 1: búsqueda */}
                            <div className="mb-5 rounded-xl border bg-muted/30 p-4">
                                <span className="text-[11px] font-semibold tracking-wide text-muted-foreground uppercase">
                                    Buscar por N° consecutivo o cédula del
                                    paciente
                                </span>
                                <div className="mt-1.5 flex flex-col gap-2 sm:flex-row">
                                    <Input
                                        value={histQuery}
                                        onChange={(e) =>
                                            setHistQuery(e.target.value)
                                        }
                                        onKeyDown={(e) =>
                                            e.key === 'Enter' && consultarCaso()
                                        }
                                        placeholder="Ej: 1 o 1116234…"
                                        className="sm:max-w-sm"
                                    />
                                    <Button
                                        type="button"
                                        onClick={() => consultarCaso()}
                                        disabled={histLoading}
                                        className="gap-2"
                                        style={{ backgroundColor: BRAND }}
                                    >
                                        {histLoading ? (
                                            <LoaderCircle className="size-4 animate-spin" />
                                        ) : (
                                            <Search className="size-4" />
                                        )}
                                        Consultar
                                    </Button>
                                    {puedeModificarRadicado && (
                                        <Button
                                            type="button"
                                            variant="outline"
                                            onClick={abrirModificarRadicado}
                                            disabled={!caso}
                                            title={
                                                caso
                                                    ? 'Modificar los datos del radicado'
                                                    : 'Consulta un caso para poder modificarlo'
                                            }
                                            className="gap-2 text-[#2d3e83] disabled:opacity-40 dark:text-white"
                                        >
                                            <Pencil className="size-4" />
                                            Modificar radicado
                                        </Button>
                                    )}
                                    {puedeBorrarCaso && (
                                        <Button
                                            type="button"
                                            variant="ghost"
                                            onClick={() => {
                                                setBorrarError(null);
                                                setBorrarMotivo('');
                                                setBorrarOpen(true);
                                            }}
                                            disabled={!caso}
                                            title={
                                                caso
                                                    ? 'Desactivar el caso consultado indicando el motivo'
                                                    : 'Consulta un caso para poder desactivarlo'
                                            }
                                            className="gap-2 text-red-600 hover:bg-red-50 hover:text-red-700 disabled:opacity-40 dark:hover:bg-red-950"
                                        >
                                            <Trash2 className="size-4" />
                                            Borrar caso
                                        </Button>
                                    )}
                                    {puedeVerDesactivadas && (
                                        <Button
                                            type="button"
                                            variant="outline"
                                            onClick={abrirDesactivadas}
                                            title="Consultar las radicaciones desactivadas con su fecha, hora y motivo"
                                            className="gap-2 text-[#2d3e83] dark:text-white"
                                        >
                                            <Archive className="size-4" />
                                            Ver desactivadas
                                        </Button>
                                    )}
                                    {puedeVerSinPaquete && (
                                        <Button
                                            type="button"
                                            variant="outline"
                                            onClick={abrirSinPaquete}
                                            title="Radicaciones ambulatorias que no tienen paquete adjunto"
                                            className="gap-2 text-[#2d3e83] dark:text-white"
                                        >
                                            <PackageX className="size-4" />
                                            Rad sin Paquetes
                                        </Button>
                                    )}
                                    {/* Historial: va al lado de Rad sin Paquetes. */}
                                    {botonSeguimientoRadicados()}
                                </div>

                                {histError && (
                                    <p className="mt-2 text-sm text-red-600">
                                        {histError}
                                    </p>
                                )}
                                {histDesactivado && (
                                    <div className="mt-2 rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-sm text-amber-800 dark:border-amber-900 dark:bg-amber-950 dark:text-amber-200">
                                        <p className="flex items-center gap-1.5 font-medium">
                                            <Archive className="size-4 shrink-0" />
                                            El caso #{histDesactivado.codrad}{' '}
                                            está desactivado, por eso el sistema
                                            ya no cuenta con él.
                                        </p>
                                        <p className="mt-1">
                                            Desactivado el{' '}
                                            {histDesactivado.desactivadoEn ??
                                                '—'}{' '}
                                            por {histDesactivado.desactivadoPor}
                                            . Motivo:{' '}
                                            <span className="font-medium">
                                                {histDesactivado.motivo}
                                            </span>
                                        </p>
                                    </div>
                                )}
                                {histOk && (
                                    <p className="mt-2 text-sm font-medium text-green-700 dark:text-green-400">
                                        {histOk}
                                    </p>
                                )}
                            </div>

                            {caso && (
                                <div className="grid gap-5">
                                    {/* Segmento 2: datos del caso (solo lectura) */}
                                    <div className="rounded-xl border bg-card p-4 shadow-sm">
                                        <div className="grid gap-4 md:grid-cols-2 lg:grid-cols-4">
                                            <Dato
                                                label="N° Consecutivo"
                                                value={
                                                    <span className="inline-flex items-center gap-2 font-bold text-[#2d3e83] dark:text-white">
                                                        #{caso.codrad}
                                                        <AmbitoBadge
                                                            ambito={caso.ambito}
                                                        />
                                                    </span>
                                                }
                                            />
                                            <Dato
                                                label="Paciente"
                                                value={caso.paciente}
                                            />
                                            <Dato
                                                label="Identificación"
                                                value={`${caso.tipo_Docu} - ${caso.Ndocumento}`}
                                            />
                                            <Dato
                                                label="Teléfonos"
                                                value={caso.telefonos}
                                            />
                                            <Dato
                                                label="Servicio asignado"
                                                value={caso.servicio}
                                            />
                                            <Dato
                                                label="Especialidad"
                                                value={caso.especialidad}
                                            />
                                            <Dato
                                                label="Subespecialidad"
                                                value={caso.subespecialidad}
                                            />
                                            <Dato
                                                label="Médico"
                                                value={caso.medico}
                                            />
                                            <Dato
                                                label="Fecha Recibido"
                                                value={caso.fechaRecibido}
                                            />
                                            {/* La fecha que sella sola la
                                                radicación cuando su Estado
                                                Actual pasa a uno con la
                                                palabra "Recibido". Se dice con
                                                todas sus letras si el servicio
                                                ya recibió o no: un guion
                                                suelto no distingue "sin
                                                recibir" de "sin dato". */}
                                            <Dato
                                                label="Fecha Recibido Serv"
                                                value={
                                                    caso.fecreci ? (
                                                        <span className="font-semibold text-green-600 dark:text-green-400">
                                                            {caso.fecreci}
                                                        </span>
                                                    ) : (
                                                        <span className="text-amber-600 dark:text-amber-400">
                                                            Sin recibir por el
                                                            servicio
                                                        </span>
                                                    )
                                                }
                                            />
                                            <Dato
                                                label="Aseguradora (ERP)"
                                                value={
                                                    <span className="font-semibold text-[#2d3e83] dark:text-white">
                                                        {caso.eps || '—'}
                                                    </span>
                                                }
                                            />
                                            <Dato
                                                label="Convenio"
                                                value={caso.convenio || '—'}
                                            />
                                            <Dato
                                                label="Estado Actual"
                                                value={
                                                    <span className="font-semibold text-green-600 dark:text-green-400">
                                                        {caso.estadoActual}
                                                    </span>
                                                }
                                            />
                                            <Dato
                                                label="Entrega al Serv"
                                                value={caso.entregaProg}
                                            />
                                            <Dato
                                                label="Fecha Autorización"
                                                value={caso.fechaAutorizacion}
                                            />
                                            <Dato
                                                label="Vencimiento Aut."
                                                value={caso.vencimientoAut}
                                            />
                                            {/* Lo diligencia el servicio desde
                                                Aplicar Modificaciones; aquí
                                                solo se consulta. */}
                                            <Dato
                                                label="Vencimiento Anestesia"
                                                value={caso.vencAnestesia}
                                            />
                                            <Dato
                                                label="Copago"
                                                value={
                                                    caso.copago ? (
                                                        <span className="font-semibold text-foreground">
                                                            Sí —{' '}
                                                            {formatoMoneda(
                                                                caso.valorCopago,
                                                            )}
                                                        </span>
                                                    ) : (
                                                        'No'
                                                    )
                                                }
                                            />
                                            <Dato
                                                label="MAOS"
                                                value={
                                                    caso.maos ? (
                                                        <span className="font-semibold text-foreground">
                                                            Sí
                                                        </span>
                                                    ) : (
                                                        'No'
                                                    )
                                                }
                                            />
                                            <Dato
                                                label="Paquete"
                                                value={
                                                    <span className="inline-flex flex-wrap items-center gap-2">
                                                        {caso.paqueteUrl ? (
                                                            // Se abre en una
                                                            // pestaña aparte: el
                                                            // visor del navegador
                                                            // da toda la pantalla
                                                            // y permite
                                                            // seleccionar y
                                                            // copiar el texto.
                                                            <a
                                                                href={
                                                                    caso.paqueteUrl
                                                                }
                                                                target="_blank"
                                                                rel="noreferrer"
                                                                title={`Abrir ${caso.paquete} en una pestaña nueva`}
                                                                className="inline-flex items-center gap-1.5 rounded-md bg-[#2d3e83]/10 px-2.5 py-1 text-xs font-medium text-[#2d3e83] transition-colors hover:bg-[#2d3e83]/20 dark:bg-white/10 dark:text-white"
                                                            >
                                                                <Eye className="size-3.5" />
                                                                Ver PDF
                                                            </a>
                                                        ) : (
                                                            '—'
                                                        )}
                                                        {/* Sin ninguno de los dos
                                                        formularios (completo o
                                                        Hemo), el botón Subir
                                                        paquete va aquí, junto
                                                        al PDF. */}
                                                        {puedeSubirPaquete &&
                                                            !puedeAplicarModificaciones &&
                                                            !puedeAplicarModificacionesHemo &&
                                                            !puedeAplicarModificacionesCvascular &&
                                                            !puedeAplicarModificacionesEndo &&
                                                            botonPaqueteCompacto()}
                                                    </span>
                                                }
                                            />
                                        </div>
                                    </div>

                                    {/* Segmento 3: CUPS y autorizaciones */}
                                    <div className="rounded-xl border bg-muted/30 p-4">
                                        <div className="mb-2 text-xs font-bold tracking-wide text-[#2d3e83] uppercase dark:text-white">
                                            Códigos CUPS & procedimientos
                                            registrados en este caso
                                        </div>
                                        {caso.procedimientos.length === 0 ? (
                                            <p className="text-sm text-muted-foreground">
                                                Sin procedimientos registrados.
                                            </p>
                                        ) : (
                                            <ul className="space-y-1 font-mono text-xs text-foreground">
                                                {caso.procedimientos.map(
                                                    (p, i) => (
                                                        <li key={i}>
                                                            {p.cusv_id} &rarr;{' '}
                                                            {p.codigo} |{' '}
                                                            {p.descripcion ||
                                                                '—'}{' '}
                                                            {!p.encontrada && (
                                                                <span className="text-red-600">
                                                                    (No
                                                                    encontrada)
                                                                </span>
                                                            )}
                                                        </li>
                                                    ),
                                                )}
                                            </ul>
                                        )}
                                        <div className="mt-3">
                                            <div className="text-[11px] font-semibold tracking-wide text-muted-foreground uppercase">
                                                Números de autorización EPS
                                            </div>
                                            <div className="font-semibold text-red-700 dark:text-red-400">
                                                {caso.autorizaciones.length
                                                    ? caso.autorizaciones.join(
                                                          ' / ',
                                                      )
                                                    : 'N/A'}
                                            </div>
                                        </div>
                                    </div>

                                    {/* Segmento 4: OB TFX */}
                                    <Dato
                                        label="OB TFX"
                                        value={caso.ObservacionTFX || 'N/A'}
                                    />

                                    {/* Segmento 4.5: cotizaciones de conceptos
                                        no convenidos (sub-vista administrable
                                        en el Gestor de Permisos) */}
                                    {puedeGestionarCotizaciones && (
                                        <div className="rounded-xl border bg-card p-4 shadow-sm">
                                            <div className="mb-3 flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-between">
                                                <div className="text-xs font-bold tracking-wide text-[#2d3e83] uppercase dark:text-white">
                                                    Cotizaciones de conceptos no
                                                    convenidos
                                                </div>
                                                <Button
                                                    type="button"
                                                    variant="outline"
                                                    size="sm"
                                                    className="gap-1"
                                                    onClick={addCotRow}
                                                >
                                                    <Plus className="size-4" />
                                                    Agregar concepto
                                                </Button>
                                            </div>

                                            {cotOk && (
                                                <div className="mb-3 flex items-center gap-2 rounded-lg border border-green-200 bg-green-50 px-3 py-2 text-sm text-green-800 dark:border-green-900 dark:bg-green-950 dark:text-green-200">
                                                    <CheckCircle2 className="size-4" />
                                                    Cotizaciones guardadas
                                                    correctamente.
                                                </div>
                                            )}
                                            {cotError && (
                                                <div className="mb-3 flex items-center gap-2 rounded-lg border border-red-200 bg-red-50 px-3 py-2 text-sm text-red-800 dark:border-red-900 dark:bg-red-950 dark:text-red-200">
                                                    <X className="size-4" />
                                                    {cotError}
                                                </div>
                                            )}

                                            {cotRows.length === 0 && (
                                                <p className="py-4 text-center text-sm text-muted-foreground">
                                                    Sin conceptos. Usa «Agregar
                                                    concepto» para iniciar la
                                                    cotización.
                                                </p>
                                            )}

                                            <div className="grid gap-3">
                                                {/* Encabezados (pantallas amplias) */}
                                                {cotRows.length > 0 && (
                                                    <div className="hidden gap-2 text-[11px] font-semibold tracking-wide text-muted-foreground uppercase lg:grid lg:grid-cols-[1.4fr_1fr_0.9fr_1fr_1.1fr_1.4fr_2rem]">
                                                        <span>
                                                            Terceros o Proveedor
                                                            *
                                                        </span>
                                                        <span>Estado</span>
                                                        <span>
                                                            Fecha Cotización
                                                        </span>
                                                        <span>
                                                            Valor Cotización *
                                                        </span>
                                                        <span>
                                                            Adjuntar Cotización
                                                            (PDF)
                                                        </span>
                                                        <span>Observación</span>
                                                        <span />
                                                    </div>
                                                )}
                                                {cotRows.map((r, i) => (
                                                    <div
                                                        key={r.id ?? `n-${i}`}
                                                        className="grid gap-2 rounded-lg border bg-muted/20 p-2 lg:grid-cols-[1.4fr_1fr_0.9fr_1fr_1.1fr_1.4fr_2rem] lg:items-center lg:border-0 lg:bg-transparent lg:p-0"
                                                    >
                                                        <Input
                                                            value={r.tercero}
                                                            onChange={(e) =>
                                                                setCotField(
                                                                    i,
                                                                    'tercero',
                                                                    e.target
                                                                        .value,
                                                                )
                                                            }
                                                            maxLength={200}
                                                            placeholder="Tercero o proveedor *"
                                                        />
                                                        <Select
                                                            value={r.estado}
                                                            onValueChange={(
                                                                v,
                                                            ) =>
                                                                setCotField(
                                                                    i,
                                                                    'estado',
                                                                    v,
                                                                )
                                                            }
                                                        >
                                                            <SelectTrigger>
                                                                <SelectValue placeholder="Estado" />
                                                            </SelectTrigger>
                                                            <SelectContent>
                                                                {estados.map(
                                                                    (s) => (
                                                                        <SelectItem
                                                                            key={
                                                                                s.id
                                                                            }
                                                                            value={String(
                                                                                s.id,
                                                                            )}
                                                                        >
                                                                            {
                                                                                s.Nombre
                                                                            }
                                                                        </SelectItem>
                                                                    ),
                                                                )}
                                                            </SelectContent>
                                                        </Select>
                                                        <Input
                                                            type="date"
                                                            value={
                                                                r.fecha_cotizacion
                                                            }
                                                            onChange={(e) =>
                                                                setCotField(
                                                                    i,
                                                                    'fecha_cotizacion',
                                                                    e.target
                                                                        .value,
                                                                )
                                                            }
                                                        />
                                                        <Input
                                                            type="number"
                                                            min="0"
                                                            step="0.01"
                                                            value={r.valor}
                                                            onChange={(e) =>
                                                                setCotField(
                                                                    i,
                                                                    'valor',
                                                                    e.target
                                                                        .value,
                                                                )
                                                            }
                                                            placeholder="Valor *"
                                                        />
                                                        <div className="flex min-w-0 items-center gap-1">
                                                            <input
                                                                type="file"
                                                                accept="application/pdf"
                                                                onChange={(e) =>
                                                                    setCotField(
                                                                        i,
                                                                        'file',
                                                                        e.target
                                                                            .files?.[0] ??
                                                                            null,
                                                                    )
                                                                }
                                                                className="w-full min-w-0 cursor-pointer text-xs text-muted-foreground file:mr-1 file:cursor-pointer file:rounded-md file:border-0 file:bg-[#2d3e83]/10 file:px-2 file:py-1.5 file:text-xs file:font-medium file:text-[#2d3e83] dark:file:bg-white/10 dark:file:text-white"
                                                            />
                                                            {r.adjunto_url &&
                                                                !r.file && (
                                                                    <a
                                                                        href={
                                                                            r.adjunto_url
                                                                        }
                                                                        target="_blank"
                                                                        rel="noreferrer"
                                                                        title="Ver PDF adjunto"
                                                                        className="shrink-0 text-[#2d3e83] hover:opacity-70 dark:text-white"
                                                                    >
                                                                        <FileText className="size-4" />
                                                                    </a>
                                                                )}
                                                        </div>
                                                        <Input
                                                            value={
                                                                r.observacion
                                                            }
                                                            onChange={(e) =>
                                                                setCotField(
                                                                    i,
                                                                    'observacion',
                                                                    e.target
                                                                        .value,
                                                                )
                                                            }
                                                            maxLength={1200}
                                                            placeholder="Observación del concepto"
                                                        />
                                                        <Button
                                                            type="button"
                                                            variant="ghost"
                                                            size="icon"
                                                            className="size-8 justify-self-end text-muted-foreground hover:text-red-600"
                                                            title="Quitar concepto"
                                                            onClick={() =>
                                                                removeCotRow(i)
                                                            }
                                                        >
                                                            <Trash2 className="size-4" />
                                                        </Button>
                                                    </div>
                                                ))}
                                            </div>

                                            {/* Total y guardado */}
                                            <div className="mt-4 flex flex-col gap-3 border-t pt-3 sm:flex-row sm:items-center sm:justify-between">
                                                <div className="text-sm">
                                                    <span className="text-muted-foreground">
                                                        Total cotizado:{' '}
                                                    </span>
                                                    <span className="text-lg font-bold text-[#2d3e83] dark:text-white">
                                                        {fmtCOP(totalCotizado)}
                                                    </span>
                                                    <span className="ml-2 text-xs text-muted-foreground">
                                                        (
                                                        {
                                                            cotRows.filter(
                                                                (r) =>
                                                                    r.tercero.trim() !==
                                                                    '',
                                                            ).length
                                                        }{' '}
                                                        concepto(s))
                                                    </span>
                                                </div>
                                                <Button
                                                    type="button"
                                                    onClick={
                                                        guardarCotizaciones
                                                    }
                                                    disabled={cotSaving}
                                                    className="gap-2"
                                                    style={{
                                                        backgroundColor: BRAND,
                                                    }}
                                                >
                                                    {cotSaving ? (
                                                        <LoaderCircle className="size-4 animate-spin" />
                                                    ) : (
                                                        <Save className="size-4" />
                                                    )}
                                                    Guardar Cotizaciones
                                                </Button>
                                            </div>
                                        </div>
                                    )}

                                    {/* Segmento 5: modificaciones (trazabilidad);
                                        administrable por sub-vista en el
                                        Gestor de Permisos */}
                                    {puedeAplicarModificaciones && (
                                        <form
                                            onSubmit={aplicarModificacion}
                                            className="rounded-xl border bg-card p-4 shadow-sm"
                                        >
                                            {segOk && (
                                                <div className="mb-3 flex items-center gap-2 rounded-lg border border-green-200 bg-green-50 px-3 py-2 text-sm text-green-800 dark:border-green-900 dark:bg-green-950 dark:text-green-200">
                                                    <CheckCircle2 className="size-4" />
                                                    Modificación registrada en
                                                    la trazabilidad del caso.
                                                </div>
                                            )}
                                            {segError && (
                                                <div className="mb-3 rounded-lg border border-red-200 bg-red-50 px-3 py-2 text-sm text-red-700 dark:border-red-900 dark:bg-red-950 dark:text-red-300">
                                                    {segError}
                                                </div>
                                            )}
                                            <div className="grid gap-4 md:grid-cols-2 lg:grid-cols-4">
                                                <Field label="Subespecialidad">
                                                    <div
                                                        className="relative"
                                                        ref={subRef}
                                                    >
                                                        <Input
                                                            value={subQuery}
                                                            onChange={(e) => {
                                                                setSubQuery(
                                                                    e.target
                                                                        .value,
                                                                );
                                                                setSubOpen(
                                                                    true,
                                                                );
                                                                if (
                                                                    seg.codsubesp
                                                                )
                                                                    setSegField(
                                                                        'codsubesp',
                                                                        '',
                                                                    );
                                                            }}
                                                            onFocus={() =>
                                                                setSubOpen(true)
                                                            }
                                                            onKeyDown={(e) => {
                                                                if (
                                                                    e.key ===
                                                                    'Escape'
                                                                ) {
                                                                    setSubOpen(
                                                                        false,
                                                                    );
                                                                } else if (
                                                                    e.key ===
                                                                    'Enter'
                                                                ) {
                                                                    e.preventDefault();
                                                                    if (
                                                                        subFiltered.length >
                                                                        0
                                                                    )
                                                                        selectSubSeg(
                                                                            subFiltered[0],
                                                                        );
                                                                }
                                                            }}
                                                            placeholder="Digite el nombre…"
                                                            className="pr-9"
                                                            autoComplete="off"
                                                        />
                                                        <ChevronDown className="pointer-events-none absolute top-1/2 right-3 size-4 -translate-y-1/2 text-muted-foreground" />
                                                        {subOpen && (
                                                            <ul className="absolute z-50 mt-1 max-h-60 w-full overflow-auto rounded-md border bg-popover py-1 text-popover-foreground shadow-md">
                                                                {subFiltered.length ===
                                                                    0 && (
                                                                    <li className="px-3 py-2 text-sm text-muted-foreground">
                                                                        Sin
                                                                        coincidencias
                                                                    </li>
                                                                )}
                                                                {subFiltered.map(
                                                                    (s) => (
                                                                        <li
                                                                            key={
                                                                                s.id
                                                                            }
                                                                        >
                                                                            <button
                                                                                type="button"
                                                                                onClick={() =>
                                                                                    selectSubSeg(
                                                                                        s,
                                                                                    )
                                                                                }
                                                                                className="flex w-full items-start gap-2 px-3 py-2 text-left text-sm hover:bg-accent hover:text-accent-foreground"
                                                                            >
                                                                                <span className="rounded bg-muted px-1.5 py-0.5 font-mono text-xs font-semibold text-foreground">
                                                                                    {
                                                                                        s.cod_SubEspecialidad
                                                                                    }
                                                                                </span>
                                                                                <span>
                                                                                    {
                                                                                        s.Nombre
                                                                                    }
                                                                                </span>
                                                                            </button>
                                                                        </li>
                                                                    ),
                                                                )}
                                                            </ul>
                                                        )}
                                                    </div>
                                                </Field>
                                                {/* Estado Actual: los mismos
                                                    estados de Nueva
                                                    Radicación, ya filtrados
                                                    por los que tiene
                                                    asignados el rol. */}
                                                <Field label="Estado Actual">
                                                    <Select
                                                        value={seg.estRad}
                                                        onValueChange={(v) =>
                                                            setSegField(
                                                                'estRad',
                                                                v,
                                                            )
                                                        }
                                                    >
                                                        <SelectTrigger>
                                                            <SelectValue placeholder="Seleccione…" />
                                                        </SelectTrigger>
                                                        <SelectContent>
                                                            {estados.length ===
                                                                0 && (
                                                                <div className="px-2 py-1.5 text-xs text-muted-foreground">
                                                                    Tu rol no
                                                                    tiene
                                                                    estados
                                                                    asignados.
                                                                </div>
                                                            )}
                                                            {estados.map(
                                                                (s) => (
                                                                    <SelectItem
                                                                        key={
                                                                            s.id
                                                                        }
                                                                        value={String(
                                                                            s.id,
                                                                        )}
                                                                    >
                                                                        {
                                                                            s.Nombre
                                                                        }
                                                                    </SelectItem>
                                                                ),
                                                            )}
                                                        </SelectContent>
                                                    </Select>
                                                </Field>
                                                {/* Fecha Recibido Serv: el día
                                                    en que el servicio recibió
                                                    la radicación. Se rotula
                                                    distinto para no
                                                    confundirla con la Fecha
                                                    Recibido de Nueva
                                                    Radicación, que es la fecha
                                                    de radicación. */}
                                                <Field label="Fecha Recibido Serv">
                                                    {/* La pone el servidor
                                                        sola, el día en que la
                                                        radicación pasa a un
                                                        estado que lleve la
                                                        palabra "Recibido". No
                                                        hay nada que
                                                        diligenciar: readOnly
                                                        basta para que no se
                                                        pueda escribir y deja
                                                        la fecha enfocable
                                                        para poder copiarla. */}
                                                    <Input
                                                        type="date"
                                                        value={fechaRecibidoServ(
                                                            seg.estRad,
                                                        )}
                                                        readOnly
                                                        aria-readonly="true"
                                                        className="bg-muted/40"
                                                    />
                                                    <span className="text-[11px] text-muted-foreground">
                                                        {sellaRecibidoServ(
                                                            seg.estRad,
                                                        )
                                                            ? 'Queda con la fecha de hoy porque el estado escogido lleva la palabra «Recibido».'
                                                            : 'Se diligencia sola el día en que el estado pase a uno que lleve la palabra «Recibido».'}
                                                    </span>
                                                </Field>
                                                {/* Motivo no se diligencia en
                                                    este formulario. */}
                                                <Field label="MAOS">
                                                    <label className="flex h-9 cursor-pointer items-center gap-2 text-sm">
                                                        <Checkbox
                                                            checked={seg.maos}
                                                            onCheckedChange={(
                                                                v,
                                                            ) =>
                                                                setSeg(
                                                                    (prev) => ({
                                                                        ...prev,
                                                                        maos:
                                                                            v ===
                                                                            true,
                                                                    }),
                                                                )
                                                            }
                                                        />
                                                        <span className="text-foreground">
                                                            Aplica
                                                        </span>
                                                    </label>
                                                </Field>
                                                <Field label="Vencimiento Anestesia">
                                                    <Input
                                                        type="date"
                                                        value={
                                                            seg.venc_anestesia
                                                        }
                                                        onChange={(e) =>
                                                            setSegField(
                                                                'venc_anestesia',
                                                                e.target.value,
                                                            )
                                                        }
                                                    />
                                                </Field>
                                                <Field label="Estado QX">
                                                    <Select
                                                        value={
                                                            seg.codestsecundario
                                                        }
                                                        onValueChange={
                                                            setEstadoQx
                                                        }
                                                    >
                                                        <SelectTrigger>
                                                            <SelectValue placeholder="Seleccione…" />
                                                        </SelectTrigger>
                                                        <SelectContent>
                                                            {estadosSecundarios.length ===
                                                                0 && (
                                                                <div className="px-2 py-1.5 text-xs text-muted-foreground">
                                                                    No hay
                                                                    estados QX
                                                                    creados.
                                                                </div>
                                                            )}
                                                            {estadosSecundarios.map(
                                                                (s) => (
                                                                    <SelectItem
                                                                        key={
                                                                            s.id
                                                                        }
                                                                        value={String(
                                                                            s.id,
                                                                        )}
                                                                    >
                                                                        {
                                                                            s.Nombre
                                                                        }
                                                                    </SelectItem>
                                                                ),
                                                            )}
                                                        </SelectContent>
                                                    </Select>
                                                </Field>
                                                {/* Programación de cirugía: se
                                                    activa solo cuando el Estado
                                                    QX es "Programados". Estos
                                                    tres campos se guardan en su
                                                    propia tabla para llevar el
                                                    control de las cirugías
                                                    programadas. */}
                                                {segEsProgramado && (
                                                    <>
                                                        <Field label="Fecha y Hora de Programación">
                                                            <FechaHora24
                                                                value={
                                                                    seg.fecha_programacion
                                                                }
                                                                onChange={(v) =>
                                                                    setSegField(
                                                                        'fecha_programacion',
                                                                        v,
                                                                    )
                                                                }
                                                            />
                                                        </Field>
                                                        <Field
                                                            label="Especialista Médico"
                                                            action={
                                                                <button
                                                                    type="button"
                                                                    onClick={() =>
                                                                        openCrearEspecialista()
                                                                    }
                                                                    title="Crear un médico nuevo si no aparece en la lista"
                                                                    className="inline-flex size-5 items-center justify-center rounded-md bg-[#2d3e83]/10 text-[#2d3e83] transition-colors hover:bg-[#2d3e83]/20 dark:bg-white/10 dark:text-white"
                                                                >
                                                                    <UserPlus className="size-3.5" />
                                                                </button>
                                                            }
                                                        >
                                                            <Select
                                                                value={
                                                                    seg.especialista_medico_id
                                                                }
                                                                onValueChange={(
                                                                    v,
                                                                ) =>
                                                                    setSegField(
                                                                        'especialista_medico_id',
                                                                        v,
                                                                    )
                                                                }
                                                            >
                                                                <SelectTrigger>
                                                                    <SelectValue placeholder="Seleccione…" />
                                                                </SelectTrigger>
                                                                <SelectContent>
                                                                    {medicosList.length ===
                                                                        0 && (
                                                                        <div className="px-2 py-1.5 text-xs text-muted-foreground">
                                                                            No
                                                                            hay
                                                                            médicos
                                                                            registrados.
                                                                        </div>
                                                                    )}
                                                                    {medicosList.map(
                                                                        (m) => (
                                                                            <SelectItem
                                                                                key={
                                                                                    m.id
                                                                                }
                                                                                value={String(
                                                                                    m.id,
                                                                                )}
                                                                            >
                                                                                {[
                                                                                    m.name,
                                                                                    m.Apellido1,
                                                                                    m.apellido2,
                                                                                ]
                                                                                    .filter(
                                                                                        Boolean,
                                                                                    )
                                                                                    .join(
                                                                                        ' ',
                                                                                    )}
                                                                            </SelectItem>
                                                                        ),
                                                                    )}
                                                                </SelectContent>
                                                            </Select>
                                                        </Field>
                                                        {/* Quirófano donde se
                                                            atenderá: catálogo
                                                            de Gestión
                                                            Quirófanos QX. */}
                                                        <Field label="Quirófano">
                                                            <Select
                                                                value={
                                                                    seg.quirofano_id
                                                                }
                                                                onValueChange={(
                                                                    v,
                                                                ) =>
                                                                    setSegField(
                                                                        'quirofano_id',
                                                                        v,
                                                                    )
                                                                }
                                                            >
                                                                <SelectTrigger>
                                                                    <SelectValue placeholder="Seleccione…" />
                                                                </SelectTrigger>
                                                                <SelectContent>
                                                                    {quirofanos.length ===
                                                                        0 && (
                                                                        <div className="px-2 py-1.5 text-xs text-muted-foreground">
                                                                            No
                                                                            hay
                                                                            quirófanos
                                                                            activos.
                                                                        </div>
                                                                    )}
                                                                    {quirofanos.map(
                                                                        (q) => (
                                                                            <SelectItem
                                                                                key={
                                                                                    q.id
                                                                                }
                                                                                value={String(
                                                                                    q.id,
                                                                                )}
                                                                            >
                                                                                {
                                                                                    q.nombre
                                                                                }
                                                                            </SelectItem>
                                                                        ),
                                                                    )}
                                                                </SelectContent>
                                                            </Select>
                                                        </Field>
                                                        <ObservacionesCcx
                                                            label="Observaciones Prg"
                                                            className="md:col-span-2 lg:col-span-3"
                                                            registrado={
                                                                caso.obsPrg
                                                                    ?.cirugia
                                                            }
                                                            value={
                                                                seg.observaciones_prg
                                                            }
                                                            onChange={(v) =>
                                                                setSegField(
                                                                    'observaciones_prg',
                                                                    v,
                                                                )
                                                            }
                                                        />
                                                    </>
                                                )}
                                                {/* Paquete: va de último, tras
                                                    Estado QX y, si aparecen, los
                                                    campos de programación. Se
                                                    sube aparte, sin aplicar el
                                                    resto del formulario. */}
                                                {puedeSubirPaquete &&
                                                    campoPaquete()}
                                                <ObservacionesCcx
                                                    className="lg:col-span-3"
                                                    registrado={
                                                        caso.ObservacionCCX
                                                    }
                                                    value={seg.ObservacionCCX}
                                                    onChange={(v) =>
                                                        setSegField(
                                                            'ObservacionCCX',
                                                            v,
                                                        )
                                                    }
                                                />
                                            </div>
                                            <div className="mt-4 flex flex-col gap-2 sm:flex-row">
                                                <Button
                                                    type="submit"
                                                    disabled={aplicando}
                                                    className="h-11 flex-1 gap-2 font-semibold text-gray-900 hover:opacity-90"
                                                    style={{
                                                        backgroundColor:
                                                            '#eab308',
                                                    }}
                                                >
                                                    {aplicando ? (
                                                        <LoaderCircle className="size-5 animate-spin" />
                                                    ) : (
                                                        <Save className="size-5" />
                                                    )}
                                                    Aplicar Modificaciones al
                                                    Caso
                                                </Button>
                                                <Button
                                                    type="button"
                                                    variant="outline"
                                                    onClick={() =>
                                                        abrirProgramados()
                                                    }
                                                    title="Ver las radicaciones programadas para cirugía"
                                                    className="h-11 gap-2 text-[#2d3e83] dark:text-white"
                                                >
                                                    <CalendarClock className="size-5" />
                                                    Ver programados
                                                </Button>
                                            </div>
                                        </form>
                                    )}

                                    {/* Segmento 5b: formulario básico. Solo lo
                                        que registra el servicio al recibir la
                                        radicación. Se administra por su propia
                                        sub-vista del Gestor de Permisos y
                                        convive con el completo cuando el rol
                                        tiene las dos asignadas. El de Hemo es
                                        una copia con su propia sub-vista. */}
                                    {[
                                        {
                                            key: 'basico',
                                            visible:
                                                puedeAplicarModificacionesBasico,
                                            titulo: 'Formulario básico — recepción del servicio',
                                            valores: segBasico,
                                            setCampo: (
                                                campo: string,
                                                valor: string,
                                            ) =>
                                                setSegBasico((prev) => ({
                                                    ...prev,
                                                    [campo]: valor,
                                                })),
                                            estadoQx: null,
                                            sufijo: '',
                                            tipoProgramados:
                                                'cirugia' as TipoProgramados,
                                            tituloProgramados: '',
                                            destinoEspecialista:
                                                'especialista' as const,
                                            onSubmit: aplicarModificacionBasica,
                                            ocupado: aplicandoBasico,
                                            ok: segBasicoOk,
                                            error: segBasicoError,
                                        },
                                        {
                                            key: 'hemo',
                                            visible:
                                                puedeAplicarModificacionesHemo,
                                            titulo: 'Formulario Hemo — recepción del servicio',
                                            valores: segHemo,
                                            setCampo: setSegHemoField,
                                            estadoQx: {
                                                valores: segHemo,
                                                onChange: setEstadoQxHemo,
                                                esProgramado:
                                                    segHemoEsProgramado,
                                            },
                                            sufijo: 'Hemo',
                                            tipoProgramados:
                                                'hemo' as TipoProgramados,
                                            tituloProgramados:
                                                'Ver las radicaciones programadas por Hemodinamia',
                                            destinoEspecialista:
                                                'especialistaHemo' as const,
                                            onSubmit: aplicarModificacionHemo,
                                            ocupado: aplicandoHemo,
                                            ok: segHemoOk,
                                            error: segHemoError,
                                        },
                                        {
                                            key: 'cvascular',
                                            visible:
                                                puedeAplicarModificacionesCvascular,
                                            titulo: 'Formulario Cvascular — recepción del servicio',
                                            valores: segCvascular,
                                            setCampo: setSegCvascularField,
                                            estadoQx: {
                                                valores: segCvascular,
                                                onChange: setEstadoQxCvascular,
                                                esProgramado:
                                                    segCvascularEsProgramado,
                                            },
                                            sufijo: 'Cvascular',
                                            tipoProgramados:
                                                'cvascular' as TipoProgramados,
                                            tituloProgramados:
                                                'Ver las radicaciones programadas para Cirugía Cardio Vascular',
                                            destinoEspecialista:
                                                'especialistaCvascular' as const,
                                            onSubmit:
                                                aplicarModificacionCvascular,
                                            ocupado: aplicandoCvascular,
                                            ok: segCvascularOk,
                                            error: segCvascularError,
                                        },
                                        {
                                            key: 'endo',
                                            visible:
                                                puedeAplicarModificacionesEndo,
                                            titulo: 'Formulario Endo — recepción del servicio',
                                            valores: segEndo,
                                            setCampo: setSegEndoField,
                                            estadoQx: {
                                                valores: segEndo,
                                                onChange: setEstadoQxEndo,
                                                esProgramado:
                                                    segEndoEsProgramado,
                                            },
                                            sufijo: 'Endo',
                                            tipoProgramados:
                                                'endo' as TipoProgramados,
                                            tituloProgramados:
                                                'Ver las radicaciones programadas por Endoscopia',
                                            destinoEspecialista:
                                                'especialistaEndo' as const,
                                            onSubmit: aplicarModificacionEndo,
                                            ocupado: aplicandoEndo,
                                            ok: segEndoOk,
                                            error: segEndoError,
                                        },
                                        {
                                            // Solo Observaciones CCX: ver el
                                            // acumulado y anexarle texto.
                                            key: 'espePrograma',
                                            visible:
                                                puedeAplicarModificacionesEspePrograma,
                                            soloObservaciones: true,
                                            titulo: 'Formulario Espe_Programa — observaciones CCX',
                                            valores: {
                                                estRad: '',
                                                ObservacionCCX:
                                                    segEspePrograma.ObservacionCCX,
                                            },
                                            setCampo: (
                                                campo: string,
                                                valor: string,
                                            ) =>
                                                setSegEspePrograma((prev) => ({
                                                    ...prev,
                                                    [campo]: valor,
                                                })),
                                            estadoQx: null,
                                            sufijo: '',
                                            tipoProgramados:
                                                'cirugia' as TipoProgramados,
                                            tituloProgramados: '',
                                            destinoEspecialista:
                                                'especialista' as const,
                                            onSubmit:
                                                aplicarModificacionEspePrograma,
                                            ocupado: aplicandoEspePrograma,
                                            ok: segEspeProgramaOk,
                                            error: segEspeProgramaError,
                                        },
                                    ]
                                        .filter((f) => f.visible)
                                        .map((f) => (
                                            <form
                                                key={f.key}
                                                onSubmit={f.onSubmit}
                                                className="rounded-xl border bg-card p-4 shadow-sm"
                                            >
                                                <div className="mb-3 text-xs font-bold tracking-wide text-[#2d3e83] uppercase dark:text-white">
                                                    {f.titulo}
                                                </div>
                                                {f.ok && (
                                                    <div className="mb-3 flex items-center gap-2 rounded-lg border border-green-200 bg-green-50 px-3 py-2 text-sm text-green-800 dark:border-green-900 dark:bg-green-950 dark:text-green-200">
                                                        <CheckCircle2 className="size-4" />
                                                        Modificación registrada
                                                        en la trazabilidad del
                                                        caso.
                                                    </div>
                                                )}
                                                {f.error && (
                                                    <div className="mb-3 rounded-lg border border-red-200 bg-red-50 px-3 py-2 text-sm text-red-700 dark:border-red-900 dark:bg-red-950 dark:text-red-300">
                                                        {f.error}
                                                    </div>
                                                )}
                                                <div className="grid gap-4 md:grid-cols-2 lg:grid-cols-3">
                                                    {!f.soloObservaciones && (
                                                        <>
                                                            <Field label="Estado Actual">
                                                                <Select
                                                                    value={
                                                                        f
                                                                            .valores
                                                                            .estRad
                                                                    }
                                                                    onValueChange={(
                                                                        v,
                                                                    ) =>
                                                                        f.setCampo(
                                                                            'estRad',
                                                                            v,
                                                                        )
                                                                    }
                                                                >
                                                                    <SelectTrigger>
                                                                        <SelectValue placeholder="Seleccione…" />
                                                                    </SelectTrigger>
                                                                    <SelectContent>
                                                                        {estados.length ===
                                                                            0 && (
                                                                            <div className="px-2 py-1.5 text-xs text-muted-foreground">
                                                                                Tu
                                                                                rol
                                                                                no
                                                                                tiene
                                                                                estados
                                                                                asignados.
                                                                            </div>
                                                                        )}
                                                                        {estados.map(
                                                                            (
                                                                                s,
                                                                            ) => (
                                                                                <SelectItem
                                                                                    key={
                                                                                        s.id
                                                                                    }
                                                                                    value={String(
                                                                                        s.id,
                                                                                    )}
                                                                                >
                                                                                    {
                                                                                        s.Nombre
                                                                                    }
                                                                                </SelectItem>
                                                                            ),
                                                                        )}
                                                                    </SelectContent>
                                                                </Select>
                                                            </Field>
                                                            {/* Igual que en el
                                                                formulario
                                                                completo: la
                                                                sella el cambio
                                                                de estado, no
                                                                el usuario. */}
                                                            <Field label="Fecha Recibido Serv">
                                                                <Input
                                                                    type="date"
                                                                    value={fechaRecibidoServ(
                                                                        f
                                                                            .valores
                                                                            .estRad,
                                                                    )}
                                                                    readOnly
                                                                    aria-readonly="true"
                                                                    className="bg-muted/40"
                                                                />
                                                                <span className="text-[11px] text-muted-foreground">
                                                                    {sellaRecibidoServ(
                                                                        f
                                                                            .valores
                                                                            .estRad,
                                                                    )
                                                                        ? 'Queda con la fecha de hoy porque el estado escogido lleva la palabra «Recibido».'
                                                                        : 'Se diligencia sola el día en que el estado pase a uno que lleve la palabra «Recibido».'}
                                                                </span>
                                                            </Field>
                                                        </>
                                                    )}
                                                    {f.estadoQx && (
                                                        <Field label="Estado QX">
                                                            <Select
                                                                value={
                                                                    f.estadoQx
                                                                        .valores
                                                                        .codestsecundario
                                                                }
                                                                onValueChange={
                                                                    f.estadoQx
                                                                        .onChange
                                                                }
                                                            >
                                                                <SelectTrigger>
                                                                    <SelectValue placeholder="Seleccione…" />
                                                                </SelectTrigger>
                                                                <SelectContent>
                                                                    {estadosSecundarios.length ===
                                                                        0 && (
                                                                        <div className="px-2 py-1.5 text-xs text-muted-foreground">
                                                                            No
                                                                            hay
                                                                            estados
                                                                            QX
                                                                            creados.
                                                                        </div>
                                                                    )}
                                                                    {estadosSecundarios.map(
                                                                        (s) => (
                                                                            <SelectItem
                                                                                key={
                                                                                    s.id
                                                                                }
                                                                                value={String(
                                                                                    s.id,
                                                                                )}
                                                                            >
                                                                                {
                                                                                    s.Nombre
                                                                                }
                                                                            </SelectItem>
                                                                        ),
                                                                    )}
                                                                </SelectContent>
                                                            </Select>
                                                        </Field>
                                                    )}
                                                    {/* Programación de cirugía:
                                                        igual que en el completo,
                                                        solo con Estado QX
                                                        "Programados". */}
                                                    {f.estadoQx
                                                        ?.esProgramado && (
                                                        <>
                                                            <Field
                                                                label={`Fecha y Hora de Programación ${f.sufijo}`}
                                                            >
                                                                <FechaHora24
                                                                    value={
                                                                        f
                                                                            .estadoQx
                                                                            .valores
                                                                            .fecha_programacion
                                                                    }
                                                                    onChange={(
                                                                        v,
                                                                    ) =>
                                                                        f.setCampo(
                                                                            'fecha_programacion',
                                                                            v,
                                                                        )
                                                                    }
                                                                />
                                                            </Field>
                                                            <Field
                                                                label="Especialista Médico"
                                                                action={
                                                                    <button
                                                                        type="button"
                                                                        onClick={() =>
                                                                            openCrearEspecialista(
                                                                                f.destinoEspecialista,
                                                                            )
                                                                        }
                                                                        title="Crear un médico nuevo si no aparece en la lista"
                                                                        className="inline-flex size-5 items-center justify-center rounded-md bg-[#2d3e83]/10 text-[#2d3e83] transition-colors hover:bg-[#2d3e83]/20 dark:bg-white/10 dark:text-white"
                                                                    >
                                                                        <UserPlus className="size-3.5" />
                                                                    </button>
                                                                }
                                                            >
                                                                <Select
                                                                    value={
                                                                        f
                                                                            .estadoQx
                                                                            .valores
                                                                            .especialista_medico_id
                                                                    }
                                                                    onValueChange={(
                                                                        v,
                                                                    ) =>
                                                                        f.setCampo(
                                                                            'especialista_medico_id',
                                                                            v,
                                                                        )
                                                                    }
                                                                >
                                                                    <SelectTrigger>
                                                                        <SelectValue placeholder="Seleccione…" />
                                                                    </SelectTrigger>
                                                                    <SelectContent>
                                                                        {medicosList.length ===
                                                                            0 && (
                                                                            <div className="px-2 py-1.5 text-xs text-muted-foreground">
                                                                                No
                                                                                hay
                                                                                médicos
                                                                                registrados.
                                                                            </div>
                                                                        )}
                                                                        {medicosList.map(
                                                                            (
                                                                                m,
                                                                            ) => (
                                                                                <SelectItem
                                                                                    key={
                                                                                        m.id
                                                                                    }
                                                                                    value={String(
                                                                                        m.id,
                                                                                    )}
                                                                                >
                                                                                    {[
                                                                                        m.name,
                                                                                        m.Apellido1,
                                                                                        m.apellido2,
                                                                                    ]
                                                                                        .filter(
                                                                                            Boolean,
                                                                                        )
                                                                                        .join(
                                                                                            ' ',
                                                                                        )}
                                                                                </SelectItem>
                                                                            ),
                                                                        )}
                                                                    </SelectContent>
                                                                </Select>
                                                            </Field>
                                                            <ObservacionesCcx
                                                                label={`Observaciones ${f.sufijo}`}
                                                                className="md:col-span-2 lg:col-span-3"
                                                                registrado={
                                                                    caso
                                                                        .obsPrg?.[
                                                                        f
                                                                            .tipoProgramados
                                                                    ]
                                                                }
                                                                value={
                                                                    f.estadoQx
                                                                        .valores
                                                                        .observaciones_prg
                                                                }
                                                                onChange={(v) =>
                                                                    f.setCampo(
                                                                        'observaciones_prg',
                                                                        v,
                                                                    )
                                                                }
                                                            />
                                                        </>
                                                    )}
                                                    {/* Solo formulario Hemo:
                                                        con Estado QX "Revisión
                                                        Clínica Hemodinamia" se
                                                        anexan observaciones
                                                        acumulables, firmadas
                                                        con autor y fecha. */}
                                                    {f.key === 'hemo' &&
                                                        segHemoEsRevision && (
                                                            <ObservacionesCcx
                                                                label="Observaciones Revisión Clínica Hemodinamia"
                                                                className="md:col-span-2 lg:col-span-3"
                                                                registrado={
                                                                    caso.obsRevisionHemo
                                                                }
                                                                value={
                                                                    segHemo.obs_revision_hemo
                                                                }
                                                                onChange={(v) =>
                                                                    setSegHemoField(
                                                                        'obs_revision_hemo',
                                                                        v,
                                                                    )
                                                                }
                                                            />
                                                        )}
                                                    {/* Paquete en los
                                                        formularios Hemo,
                                                        Cvascular y Endo: de
                                                        último,
                                                        tras Estado QX y la
                                                        programación. */}
                                                    {f.estadoQx !== null &&
                                                        puedeSubirPaquete &&
                                                        campoPaquete()}
                                                    <ObservacionesCcx
                                                        className="md:col-span-2 lg:col-span-3"
                                                        registrado={
                                                            caso.ObservacionCCX
                                                        }
                                                        value={
                                                            f.valores
                                                                .ObservacionCCX
                                                        }
                                                        onChange={(v) =>
                                                            f.setCampo(
                                                                'ObservacionCCX',
                                                                v,
                                                            )
                                                        }
                                                    />
                                                </div>
                                                <div className="mt-4 flex flex-col gap-2 sm:flex-row">
                                                    <Button
                                                        type="submit"
                                                        disabled={f.ocupado}
                                                        className="h-11 flex-1 gap-2 font-semibold text-gray-900 hover:opacity-90"
                                                        style={{
                                                            backgroundColor:
                                                                '#eab308',
                                                        }}
                                                    >
                                                        {f.ocupado ? (
                                                            <LoaderCircle className="size-5 animate-spin" />
                                                        ) : (
                                                            <Save className="size-5" />
                                                        )}
                                                        Aplicar Modificaciones
                                                        al Caso
                                                    </Button>
                                                    {f.estadoQx && (
                                                        <Button
                                                            type="button"
                                                            variant="outline"
                                                            onClick={() =>
                                                                abrirProgramados(
                                                                    f.tipoProgramados,
                                                                )
                                                            }
                                                            title={
                                                                f.tituloProgramados
                                                            }
                                                            className="h-11 gap-2 text-[#2d3e83] dark:text-white"
                                                        >
                                                            <CalendarClock className="size-5" />
                                                            {f.key ===
                                                            'cvascular'
                                                                ? 'Ver prog Cvascular'
                                                                : f.key ===
                                                                    'endo'
                                                                  ? 'Ver Prog Endoscopia'
                                                                  : 'Ver programados'}
                                                        </Button>
                                                    )}
                                                </div>
                                            </form>
                                        ))}
                                </div>
                            )}
                        </div>
                    )}

                    {/* INFORMES y CONSULTAS comparten esta pantalla: CONSULTAS
                        trae una sola fila por radicación (su último
                        movimiento) y agrega el filtro por EPS. */}
                    {verInformesConsultas && (
                        <div className="p-4 md:p-6">
                            <div className="mb-4 flex items-center gap-3 border-b pb-4">
                                <div
                                    className="flex size-10 items-center justify-center rounded-xl text-white"
                                    style={{ backgroundColor: BRAND }}
                                >
                                    {esConsultaGeneral ? (
                                        <ListFilter className="size-5" />
                                    ) : esConsulta ? (
                                        <ListChecks className="size-5" />
                                    ) : (
                                        <BarChart3 className="size-5" />
                                    )}
                                </div>
                                <h1 className="text-lg font-bold tracking-tight text-foreground">
                                    {esConsultaGeneral
                                        ? 'Consulta General de Radicaciones'
                                        : esConsulta
                                          ? 'Consulta de Radicaciones'
                                          : 'Generación de Informes'}
                                </h1>
                            </div>

                            {/* Esta grilla es la vista de auditoría: a
                                diferencia del Historial, no se recorta por los
                                estados asignados al rol y sus PDF los abre
                                cualquier usuario. Se dice en pantalla para que
                                nadie la confunda con las demás. */}
                            <p className="mb-4 rounded-lg border bg-muted/40 px-3 py-2 text-xs text-muted-foreground">
                                {esConsultaGeneral
                                    ? 'Igual que CONSULTAS (un registro por radicación: su última modificación), con dos filtros más: el tipo de programado según el Estado QX —que se combina con Fecha Inicial y Final Programados— y el período de la Fecha Vencimiento Autorización. Exportar a Excel descarga el resultado filtrado.'
                                    : esConsulta
                                      ? 'Esta grilla muestra todas las radicaciones con un solo registro por cada una: su última modificación, sin importar el usuario ni el área que la hizo. Los PDF del paquete y de los conceptos cotizados se pueden abrir desde aquí.'
                                      : 'Esta grilla muestra todas las radicaciones y todos los cambios registrados, sin importar el estado de la radicación ni los estados asignados a tu rol. Los PDF del paquete y de los conceptos cotizados se pueden abrir desde aquí.'}
                            </p>

                            {/* Filtros */}
                            <form
                                onSubmit={generarInforme}
                                className="rounded-xl border bg-muted/30 p-4"
                            >
                                <div className="grid gap-4 md:grid-cols-2 lg:grid-cols-4">
                                    <Field label="Fecha Inicial">
                                        <Input
                                            type="date"
                                            value={inf.fechaInicial}
                                            max={inf.fechaFinal || undefined}
                                            onChange={(e) =>
                                                setInfField(
                                                    'fechaInicial',
                                                    e.target.value,
                                                )
                                            }
                                        />
                                    </Field>
                                    <Field label="Fecha Final">
                                        <Input
                                            type="date"
                                            value={inf.fechaFinal}
                                            min={inf.fechaInicial || undefined}
                                            onChange={(e) =>
                                                setInfField(
                                                    'fechaFinal',
                                                    e.target.value,
                                                )
                                            }
                                        />
                                    </Field>
                                    <Field label="Consecutivo">
                                        <Input
                                            value={inf.consecutivo}
                                            onChange={(e) =>
                                                setInfField(
                                                    'consecutivo',
                                                    e.target.value,
                                                )
                                            }
                                            placeholder="N° de caso"
                                        />
                                    </Field>
                                    <Field label="N° de Documento">
                                        <Input
                                            value={inf.documento}
                                            onChange={(e) =>
                                                setInfField(
                                                    'documento',
                                                    e.target.value,
                                                )
                                            }
                                            placeholder="Cédula del paciente"
                                            autoComplete="off"
                                        />
                                    </Field>
                                    <Field label="Médico">
                                        <MedicoCombobox
                                            medicos={medicosList}
                                            texto={inf.medico}
                                            medicoId={inf.medicoId}
                                            onChange={(medico, medicoId) =>
                                                setInf((p) => ({
                                                    ...p,
                                                    medico,
                                                    medicoId,
                                                }))
                                            }
                                        />
                                    </Field>
                                    <Field label="Especialidad">
                                        <Select
                                            value={inf.especialidad || 'todas'}
                                            onValueChange={(v) =>
                                                setInf((p) => {
                                                    const especialidad =
                                                        v === 'todas' ? '' : v;
                                                    // La subespecialidad ya
                                                    // elegida se conserva si
                                                    // tiene casos de la nueva
                                                    // especialidad; si no, no
                                                    // estaría en la lista.
                                                    const sub =
                                                        subespecialidadesFiltro.find(
                                                            (s) =>
                                                                String(
                                                                    s.cod_SubEspecialidad,
                                                                ) ===
                                                                p.subespecialidad,
                                                        );
                                                    const conservar =
                                                        !especialidad ||
                                                        (sub !== undefined &&
                                                            subDeEspecialidad(
                                                                sub,
                                                                especialidad,
                                                            ));

                                                    return {
                                                        ...p,
                                                        especialidad,
                                                        subespecialidad:
                                                            conservar
                                                                ? p.subespecialidad
                                                                : '',
                                                    };
                                                })
                                            }
                                        >
                                            <SelectTrigger>
                                                <SelectValue placeholder="Todas" />
                                            </SelectTrigger>
                                            <SelectContent>
                                                <SelectItem value="todas">
                                                    Todas
                                                </SelectItem>
                                                {especialidadesFiltro.map(
                                                    (e) => (
                                                        <SelectItem
                                                            key={e.espcodser}
                                                            value={String(
                                                                e.espcodser,
                                                            )}
                                                        >
                                                            {e.Nombre}
                                                        </SelectItem>
                                                    ),
                                                )}
                                            </SelectContent>
                                        </Select>
                                    </Field>
                                    <Field label="Subespecialidad">
                                        <Select
                                            value={
                                                inf.subespecialidad || 'todas'
                                            }
                                            onValueChange={(v) =>
                                                setInfField(
                                                    'subespecialidad',
                                                    v === 'todas' ? '' : v,
                                                )
                                            }
                                        >
                                            <SelectTrigger>
                                                <SelectValue placeholder="Todas" />
                                            </SelectTrigger>
                                            <SelectContent>
                                                <SelectItem value="todas">
                                                    Todas
                                                </SelectItem>
                                                {subOptionsInforme.map((s) => (
                                                    <SelectItem
                                                        key={
                                                            s.cod_SubEspecialidad
                                                        }
                                                        value={String(
                                                            s.cod_SubEspecialidad,
                                                        )}
                                                    >
                                                        {s.Nombre}
                                                    </SelectItem>
                                                ))}
                                            </SelectContent>
                                        </Select>
                                    </Field>
                                    <Field label="Estado">
                                        <Select
                                            value={inf.estado || 'todos'}
                                            onValueChange={(v) =>
                                                setInfField(
                                                    'estado',
                                                    v === 'todos' ? '' : v,
                                                )
                                            }
                                        >
                                            <SelectTrigger>
                                                <SelectValue placeholder="Todos" />
                                            </SelectTrigger>
                                            <SelectContent>
                                                <SelectItem value="todos">
                                                    Todos
                                                </SelectItem>
                                                {estadosFiltro.map((s) => (
                                                    <SelectItem
                                                        key={s.id}
                                                        value={String(s.id)}
                                                    >
                                                        {s.Nombre}
                                                    </SelectItem>
                                                ))}
                                            </SelectContent>
                                        </Select>
                                    </Field>
                                    <Field label="Ámbito">
                                        <Select
                                            value={inf.ambito || 'todos'}
                                            onValueChange={(v) =>
                                                setInfField(
                                                    'ambito',
                                                    v === 'todos' ? '' : v,
                                                )
                                            }
                                        >
                                            <SelectTrigger>
                                                <SelectValue placeholder="Todos" />
                                            </SelectTrigger>
                                            <SelectContent>
                                                <SelectItem value="todos">
                                                    Todos
                                                </SelectItem>
                                                {AMBITOS.map((a) => (
                                                    <SelectItem
                                                        key={a.clave}
                                                        value={a.clave}
                                                    >
                                                        {a.nombre}
                                                    </SelectItem>
                                                ))}
                                            </SelectContent>
                                        </Select>
                                    </Field>
                                    {/* Período de la cirugía programada: deja
                                        solo las radicaciones con alguna Fecha y
                                        Hora Prog. dentro de él. */}
                                    <Field label="Fecha Inicial Programados">
                                        <Input
                                            type="date"
                                            value={inf.programadoInicial}
                                            max={
                                                inf.programadoFinal || undefined
                                            }
                                            onChange={(e) =>
                                                setInfField(
                                                    'programadoInicial',
                                                    e.target.value,
                                                )
                                            }
                                            title="Filtra por la Fecha y Hora de Programación de la cirugía"
                                        />
                                    </Field>
                                    <Field label="Fecha Final Programados">
                                        <Input
                                            type="date"
                                            value={inf.programadoFinal}
                                            min={
                                                inf.programadoInicial ||
                                                undefined
                                            }
                                            onChange={(e) =>
                                                setInfField(
                                                    'programadoFinal',
                                                    e.target.value,
                                                )
                                            }
                                            title="Filtra por la Fecha y Hora de Programación de la cirugía"
                                        />
                                    </Field>
                                    {/* CONSULTA GENERAL: con qué Estado QX se
                                        programó. Acota Fecha Inicial y Final
                                        Programados a ese tipo; sin fechas,
                                        trae los casos con alguna programación
                                        de ese tipo. */}
                                    {esConsultaGeneral && (
                                        <Field label="Tipo de Programado (Estado QX)">
                                            <Select
                                                value={
                                                    inf.tipoProgramado ||
                                                    'todos'
                                                }
                                                onValueChange={(v) =>
                                                    setInfField(
                                                        'tipoProgramado',
                                                        v === 'todos' ? '' : v,
                                                    )
                                                }
                                            >
                                                <SelectTrigger title="Se combina con Fecha Inicial y Final Programados">
                                                    <SelectValue placeholder="Todos" />
                                                </SelectTrigger>
                                                <SelectContent>
                                                    <SelectItem value="todos">
                                                        Todos
                                                    </SelectItem>
                                                    {TIPOS_PROGRAMADO.map(
                                                        (t) => (
                                                            <SelectItem
                                                                key={t.clave}
                                                                value={t.clave}
                                                            >
                                                                {t.nombre}
                                                            </SelectItem>
                                                        ),
                                                    )}
                                                </SelectContent>
                                            </Select>
                                        </Field>
                                    )}
                                    {esConsulta && (
                                        <Field label="EPS">
                                            <EpsCombobox
                                                opciones={epsOpciones}
                                                value={inf.eps}
                                                onChange={(v) =>
                                                    setInfField('eps', v)
                                                }
                                            />
                                        </Field>
                                    )}
                                    {/* CONSULTA GENERAL: Fecha Vencimiento
                                        Autorización de Nueva Radicación. */}
                                    {esConsultaGeneral && (
                                        <>
                                            <Field label="Fecha Inicial Venc. Autorización">
                                                <Input
                                                    type="date"
                                                    value={
                                                        inf.vencimientoInicial
                                                    }
                                                    max={
                                                        inf.vencimientoFinal ||
                                                        undefined
                                                    }
                                                    onChange={(e) =>
                                                        setInfField(
                                                            'vencimientoInicial',
                                                            e.target.value,
                                                        )
                                                    }
                                                    title="Filtra por la Fecha Vencimiento Autorización de la radicación"
                                                />
                                            </Field>
                                            <Field label="Fecha Final Venc. Autorización">
                                                <Input
                                                    type="date"
                                                    value={inf.vencimientoFinal}
                                                    min={
                                                        inf.vencimientoInicial ||
                                                        undefined
                                                    }
                                                    onChange={(e) =>
                                                        setInfField(
                                                            'vencimientoFinal',
                                                            e.target.value,
                                                        )
                                                    }
                                                    title="Filtra por la Fecha Vencimiento Autorización de la radicación"
                                                />
                                            </Field>
                                        </>
                                    )}
                                </div>
                                {infError && (
                                    <p className="mt-4 rounded-lg border border-red-200 bg-red-50 px-3 py-2 text-sm text-red-700 dark:border-red-900 dark:bg-red-950 dark:text-red-300">
                                        {infError}
                                    </p>
                                )}
                                <Button
                                    type="submit"
                                    disabled={infLoading}
                                    className="mt-4 gap-2"
                                    style={{ backgroundColor: BRAND }}
                                >
                                    {infLoading ? (
                                        <LoaderCircle className="size-4 animate-spin" />
                                    ) : esConsulta ? (
                                        <ListChecks className="size-4" />
                                    ) : (
                                        <BarChart3 className="size-4" />
                                    )}
                                    {esConsulta
                                        ? 'Generar Consulta'
                                        : 'Generar Informe'}
                                </Button>
                                <Button
                                    type="button"
                                    variant="outline"
                                    onClick={exportarInformeExcel}
                                    disabled={
                                        !infRows ||
                                        infRows.length === 0 ||
                                        infExportando
                                    }
                                    title={
                                        infRows && infRows.length > 0
                                            ? 'Descargar en Excel lo que muestra la grilla'
                                            : 'Genera primero el informe'
                                    }
                                    className="mt-4 ml-2 gap-2 text-[#2d3e83] disabled:opacity-40 dark:text-white"
                                >
                                    {infExportando ? (
                                        <LoaderCircle className="size-4 animate-spin" />
                                    ) : (
                                        <FileSpreadsheet className="size-4" />
                                    )}
                                    Exportar a Excel
                                </Button>
                                {/* Informes, Consultas y Consulta General
                                    comparten esta barra: va al lado de
                                    Exportar a Excel. */}
                                {botonSeguimientoRadicados('mt-4 ml-2')}
                            </form>

                            {infTruncado && (
                                <p className="mt-4 rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-900 dark:border-amber-900 dark:bg-amber-950 dark:text-amber-200">
                                    {esConsulta
                                        ? 'La consulta se recortó por volumen: se muestran las radicaciones más recientes.'
                                        : 'El informe se recortó por volumen: se muestran los movimientos más recientes.'}{' '}
                                    Acota el rango de fechas o usa los filtros
                                    para ver el resto. Exportar a Excel descarga
                                    el resultado completo.
                                </p>
                            )}

                            {/* Resultados */}
                            <div className="mt-5 overflow-x-auto rounded-xl border bg-card shadow-sm">
                                {infRows === null ? (
                                    <p className="p-8 text-center text-sm text-muted-foreground">
                                        {esConsulta
                                            ? 'Aplica los filtros y genera la consulta para ver la última modificación de cada radicación.'
                                            : 'Aplica los filtros y genera el informe para ver la trazabilidad de modificaciones por caso.'}
                                    </p>
                                ) : infRows.length === 0 ? (
                                    <p className="p-8 text-center text-sm text-muted-foreground">
                                        {esConsulta
                                            ? 'No se encontraron radicaciones con los filtros indicados.'
                                            : 'No se encontraron modificaciones con los filtros indicados.'}
                                    </p>
                                ) : (
                                    <table className="w-full text-left text-sm">
                                        <thead className="bg-muted/50 text-xs text-muted-foreground uppercase">
                                            <tr>
                                                {COLS_INFORME.map(
                                                    ([col, titulo]) => (
                                                        <ThOrdenable
                                                            key={col}
                                                            col={col}
                                                            orden={infOrden}
                                                            onOrdenar={
                                                                ordenarInforme
                                                            }
                                                            className="px-3 py-2 font-medium whitespace-nowrap"
                                                        >
                                                            {titulo}
                                                        </ThOrdenable>
                                                    ),
                                                )}
                                            </tr>
                                        </thead>
                                        <tbody className="divide-y">
                                            {infRowsPagina.map((r) => (
                                                <tr
                                                    key={r.id}
                                                    className={`hover:bg-muted/40 ${claseFilaAmbito(r.ambito)}`}
                                                >
                                                    <td className="px-3 py-2 font-semibold text-[#2d3e83] dark:text-white">
                                                        <div className="flex flex-col items-start gap-1">
                                                            #{r.codrad}
                                                            {r.ambito ===
                                                                'hospitalario' && (
                                                                <AmbitoBadge
                                                                    ambito={
                                                                        r.ambito
                                                                    }
                                                                />
                                                            )}
                                                        </div>
                                                    </td>
                                                    <td className="px-3 py-2 text-muted-foreground">
                                                        {r.fechaRecibido || '—'}
                                                    </td>
                                                    {/* Una línea por cada vez
                                                        que se programó; la
                                                        primera es la más
                                                        reciente. Con período de
                                                        programados se resaltan
                                                        las que caen en él (las
                                                        que hicieron entrar el
                                                        caso) y las demás, como
                                                        una reprogramación
                                                        posterior, se atenúan
                                                        sin ocultarse. */}
                                                    <td className="px-3 py-2 whitespace-nowrap text-muted-foreground">
                                                        {/* En CONSULTA GENERAL
                                                            cada fecha lleva su
                                                            tipo de programado y
                                                            el resaltado exige
                                                            también el tipo
                                                            filtrado. */}
                                                        {r.fechasProgramacion
                                                            .length === 0
                                                            ? '—'
                                                            : (
                                                                  r.programaciones ??
                                                                  r.fechasProgramacion.map(
                                                                      (
                                                                          fecha,
                                                                      ) => ({
                                                                          fecha,
                                                                          tipo: undefined,
                                                                      }),
                                                                  )
                                                              ).map((p) => {
                                                                  const resaltar =
                                                                      hayPeriodoProg &&
                                                                      enPeriodoProg(
                                                                          p.fecha,
                                                                          p.tipo,
                                                                      );
                                                                  const atenuar =
                                                                      hayPeriodoProg &&
                                                                      !resaltar;

                                                                  return (
                                                                      <div
                                                                          key={`${p.fecha}|${p.tipo ?? ''}`}
                                                                          title={
                                                                              resaltar
                                                                                  ? 'Dentro del período programados filtrado'
                                                                                  : atenuar
                                                                                    ? 'Fuera del período programados filtrado'
                                                                                    : undefined
                                                                          }
                                                                          className={
                                                                              resaltar
                                                                                  ? 'font-semibold text-[#2d3e83] dark:text-white'
                                                                                  : atenuar
                                                                                    ? 'opacity-50'
                                                                                    : undefined
                                                                          }
                                                                      >
                                                                          {
                                                                              p.fecha
                                                                          }
                                                                          {p.tipo && (
                                                                              <span className="ml-1.5 rounded bg-[#2d3e83]/10 px-1.5 py-0.5 text-[10px] font-medium text-[#2d3e83] dark:bg-white/10 dark:text-white">
                                                                                  {nombreCortoTipoProgramado(
                                                                                      p.tipo,
                                                                                  )}
                                                                              </span>
                                                                          )}
                                                                      </div>
                                                                  );
                                                              })}
                                                    </td>
                                                    <td className="px-3 py-2 text-muted-foreground">
                                                        {r.documento}
                                                    </td>
                                                    <td className="px-3 py-2 font-medium text-foreground">
                                                        {r.paciente}
                                                    </td>
                                                    <td className="px-3 py-2 whitespace-nowrap text-muted-foreground">
                                                        {r.telefonos || '—'}
                                                    </td>
                                                    <td className="px-3 py-2">
                                                        <span
                                                            className={`rounded-md px-2 py-0.5 text-[11px] font-medium ${
                                                                r.tipo ===
                                                                'Cambio'
                                                                    ? 'bg-amber-100 text-amber-800 dark:bg-amber-950 dark:text-amber-200'
                                                                    : r.tipo ===
                                                                        'Seguimiento'
                                                                      ? 'bg-blue-100 text-blue-800 dark:bg-blue-950 dark:text-blue-200'
                                                                      : 'bg-muted text-muted-foreground'
                                                            }`}
                                                        >
                                                            {r.tipo}
                                                        </span>
                                                    </td>
                                                    <td className="px-3 py-2 font-medium">
                                                        {r.campo}
                                                    </td>
                                                    <td className="max-w-xs px-3 py-2">
                                                        {r.anterior === '—' &&
                                                        r.nuevo === '—' ? (
                                                            <span className="text-muted-foreground">
                                                                —
                                                            </span>
                                                        ) : (
                                                            <button
                                                                type="button"
                                                                onClick={(e) =>
                                                                    alternarFlotante(
                                                                        `${r.id}:cambio`,
                                                                        r.campo,
                                                                        `Anterior:\n${r.anterior}\n\nNuevo:\n${r.nuevo}`,
                                                                        e.currentTarget,
                                                                    )
                                                                }
                                                                onPointerDown={(
                                                                    e,
                                                                ) =>
                                                                    e.stopPropagation()
                                                                }
                                                                title="Clic para ver el cambio completo"
                                                                className="flex w-full items-start gap-1 text-left"
                                                            >
                                                                <span className="flex min-w-0 items-center gap-1">
                                                                    <span className="line-clamp-1 text-muted-foreground line-through">
                                                                        {
                                                                            r.anterior
                                                                        }
                                                                    </span>
                                                                    <span className="shrink-0 text-muted-foreground">
                                                                        →
                                                                    </span>
                                                                    <span className="line-clamp-1 font-medium text-foreground">
                                                                        {
                                                                            r.nuevo
                                                                        }
                                                                    </span>
                                                                </span>
                                                                <ChevronDown
                                                                    className={`mt-0.5 size-3.5 shrink-0 text-muted-foreground transition-transform ${flotante?.key === `${r.id}:cambio` ? 'rotate-180' : ''}`}
                                                                />
                                                            </button>
                                                        )}
                                                    </td>
                                                    <td className="px-3 py-2">
                                                        {r.estado}
                                                    </td>
                                                    <td className="px-3 py-2 font-medium text-[#2d3e83] dark:text-white">
                                                        {r.eps || '—'}
                                                    </td>
                                                    <td className="px-3 py-2">
                                                        {r.convenio || '—'}
                                                    </td>
                                                    <td className="px-3 py-2 whitespace-nowrap">
                                                        {r.copago ? (
                                                            <span className="font-medium text-foreground">
                                                                Sí ·{' '}
                                                                {formatoMoneda(
                                                                    r.valorCopago,
                                                                )}
                                                            </span>
                                                        ) : (
                                                            <span className="text-muted-foreground">
                                                                No
                                                            </span>
                                                        )}
                                                    </td>
                                                    <td className="px-3 py-2">
                                                        {r.maos ? (
                                                            <span className="font-medium text-foreground">
                                                                Sí
                                                            </span>
                                                        ) : (
                                                            <span className="text-muted-foreground">
                                                                No
                                                            </span>
                                                        )}
                                                    </td>
                                                    <td className="px-3 py-2">
                                                        {r.paqueteUrl ? (
                                                            <a
                                                                href={
                                                                    r.paqueteUrl
                                                                }
                                                                target="_blank"
                                                                rel="noreferrer"
                                                                className="font-medium text-[#2d3e83] underline dark:text-white"
                                                            >
                                                                Ver PDF
                                                            </a>
                                                        ) : (
                                                            <span className="text-muted-foreground">
                                                                —
                                                            </span>
                                                        )}
                                                    </td>
                                                    <td className="px-3 py-2">
                                                        {r.cotizaciones
                                                            .length === 0 ? (
                                                            <span className="text-muted-foreground">
                                                                —
                                                            </span>
                                                        ) : (
                                                            <div className="flex flex-wrap gap-1">
                                                                {r.cotizaciones.map(
                                                                    (cot) => (
                                                                        <a
                                                                            key={
                                                                                cot.id
                                                                            }
                                                                            href={
                                                                                cot.url
                                                                            }
                                                                            target="_blank"
                                                                            rel="noreferrer"
                                                                            title={`Abrir la cotización de ${cot.tercero} en una pestaña nueva`}
                                                                            className="inline-flex items-center gap-1 rounded-md bg-[#2d3e83]/10 px-2 py-0.5 text-xs font-medium text-[#2d3e83] transition-colors hover:bg-[#2d3e83]/20 dark:bg-white/10 dark:text-white"
                                                                        >
                                                                            <Eye className="size-3" />
                                                                            PDF
                                                                        </a>
                                                                    ),
                                                                )}
                                                            </div>
                                                        )}
                                                    </td>
                                                    <td className="px-3 py-2">
                                                        {r.medico}
                                                    </td>
                                                    <td className="px-3 py-2">
                                                        {r.especialidad}
                                                    </td>
                                                    <td className="px-3 py-2">
                                                        {r.motivo}
                                                    </td>
                                                    <td className="px-3 py-2">
                                                        {r.subespecialidad}
                                                    </td>
                                                    {celdaLarga(
                                                        `${r.id}:cups`,
                                                        'CUPS',
                                                        r.cups.join(', '),
                                                        'max-w-xs px-3 py-2 font-mono text-xs text-muted-foreground',
                                                    )}
                                                    {celdaLarga(
                                                        `${r.id}:aut`,
                                                        'Autorizaciones',
                                                        r.autorizacionesCups.join(
                                                            ', ',
                                                        ),
                                                        'max-w-xs px-3 py-2 font-mono text-xs text-muted-foreground',
                                                    )}
                                                    <td className="px-3 py-2 text-muted-foreground">
                                                        {r.entregaProg || '—'}
                                                    </td>
                                                    <td className="px-3 py-2 text-muted-foreground">
                                                        {r.fechaRecibidoDev ||
                                                            '—'}
                                                    </td>
                                                    <td className="px-3 py-2 text-muted-foreground">
                                                        {r.fechaAutorizacion ||
                                                            '—'}
                                                    </td>
                                                    <td className="px-3 py-2 text-muted-foreground">
                                                        {r.vencimientoAut ||
                                                            '—'}
                                                    </td>
                                                    <td className="px-3 py-2 text-muted-foreground">
                                                        {r.vencAnestesia || '—'}
                                                    </td>
                                                    <td className="max-w-xs px-3 py-2 text-muted-foreground">
                                                        {r.observacion ? (
                                                            <button
                                                                type="button"
                                                                onClick={(e) =>
                                                                    alternarFlotante(
                                                                        `${r.id}:obs`,
                                                                        'Observación',
                                                                        r.observacion ??
                                                                            '',
                                                                        e.currentTarget,
                                                                    )
                                                                }
                                                                onPointerDown={(
                                                                    e,
                                                                ) =>
                                                                    e.stopPropagation()
                                                                }
                                                                title="Clic para ver la observación completa"
                                                                className="flex w-full items-start gap-1 text-left hover:text-foreground"
                                                            >
                                                                <span className="line-clamp-1">
                                                                    {
                                                                        r.observacion
                                                                    }
                                                                </span>
                                                                <ChevronDown
                                                                    className={`mt-0.5 size-3.5 shrink-0 transition-transform ${flotante?.key === `${r.id}:obs` ? 'rotate-180' : ''}`}
                                                                />
                                                            </button>
                                                        ) : (
                                                            '—'
                                                        )}
                                                    </td>
                                                    {celdaLarga(
                                                        `${r.id}:tfx`,
                                                        'OB TFX',
                                                        r.observacionTfx ?? '',
                                                    )}
                                                    {celdaLarga(
                                                        `${r.id}:ccx`,
                                                        'Observaciones CCX',
                                                        r.observacionCcxCaso ??
                                                            '',
                                                    )}
                                                    <td className="px-3 py-2">
                                                        {r.estadoQx}
                                                    </td>
                                                    <td className="px-3 py-2">
                                                        {r.usuario}
                                                    </td>
                                                    <td className="px-3 py-2 text-muted-foreground">
                                                        {r.modificadoEn || '—'}
                                                    </td>
                                                </tr>
                                            ))}
                                        </tbody>
                                    </table>
                                )}
                            </div>

                            {/* Paginación. Solo cuando hay filas: con el
                                informe sin generar no hay nada que paginar. */}
                            {infRows !== null && infTotal > 0 && (
                                <div className="mt-3 flex flex-col gap-2 text-sm sm:flex-row sm:items-center sm:justify-between">
                                    <span className="text-muted-foreground">
                                        Mostrando {infDesde + 1}–
                                        {Math.min(
                                            infDesde + infPorPagina,
                                            infTotal,
                                        )}{' '}
                                        de {infTotal}
                                    </span>
                                    <div className="flex items-center gap-2">
                                        <Select
                                            value={String(infPorPagina)}
                                            onValueChange={(v) => {
                                                setInfPorPagina(Number(v));
                                                setInfPagina(1);
                                                setFlotante(null);
                                            }}
                                        >
                                            <SelectTrigger className="w-32">
                                                <SelectValue />
                                            </SelectTrigger>
                                            <SelectContent>
                                                {[12, 24, 48].map((n) => (
                                                    <SelectItem
                                                        key={n}
                                                        value={String(n)}
                                                    >
                                                        {n} / página
                                                    </SelectItem>
                                                ))}
                                            </SelectContent>
                                        </Select>
                                        <Button
                                            type="button"
                                            variant="outline"
                                            size="sm"
                                            disabled={infPaginaActual <= 1}
                                            onClick={() => {
                                                setInfPagina(
                                                    infPaginaActual - 1,
                                                );
                                                setFlotante(null);
                                            }}
                                        >
                                            <ChevronLeft className="size-4" />
                                        </Button>
                                        <span className="text-muted-foreground">
                                            {infPaginaActual} /{' '}
                                            {infUltimaPagina}
                                        </span>
                                        <Button
                                            type="button"
                                            variant="outline"
                                            size="sm"
                                            disabled={
                                                infPaginaActual >=
                                                infUltimaPagina
                                            }
                                            onClick={() => {
                                                setInfPagina(
                                                    infPaginaActual + 1,
                                                );
                                                setFlotante(null);
                                            }}
                                        >
                                            <ChevronRight className="size-4" />
                                        </Button>
                                    </div>
                                </div>
                            )}
                        </div>
                    )}
                </div>
            </div>

            {/* Panel flotante de Cambio y Observación (grilla de Informes).
                Va fuera del contenedor de la tabla a propósito: ese tiene
                overflow y recortaría el panel. Por eso se posiciona con
                coordenadas fijas de pantalla. */}
            {flotante && (
                <div
                    // Se frena aquí para que seleccionar el texto del panel no
                    // lo cierre: el cierre por "clic fuera" vive en document.
                    onPointerDown={(e) => e.stopPropagation()}
                    style={{
                        top: flotante.top,
                        left: flotante.left,
                        width: 320,
                    }}
                    className="fixed z-50 max-h-64 overflow-auto rounded-lg border bg-card p-3 shadow-xl"
                >
                    <div className="mb-1 text-[11px] font-semibold tracking-wide text-muted-foreground uppercase">
                        {flotante.titulo}
                    </div>
                    <p className="text-sm whitespace-pre-wrap text-foreground">
                        {flotante.texto}
                    </p>
                </div>
            )}

            {/* Modal: Crear usuario (paciente) sin salir de la radicación */}
            {/* Crear especialidad desde el botón + del campo Especialidad */}
            <Dialog open={espCrearOpen} onOpenChange={setEspCrearOpen}>
                <DialogContent className="sm:max-w-md">
                    <DialogHeader>
                        <DialogTitle>Crear especialidad</DialogTitle>
                        <DialogDescription>
                            Registra una especialidad que no exista todavía. Al
                            crearla quedará seleccionada en la radicación.
                        </DialogDescription>
                    </DialogHeader>

                    <form
                        onSubmit={submitNuevaEspecialidad}
                        className="grid gap-4"
                    >
                        <div className="grid gap-4 sm:grid-cols-2">
                            <div className="grid gap-2">
                                <Label>Código Servinte *</Label>
                                <Input
                                    value={nuevaEsp.espcodser}
                                    onChange={(e) =>
                                        setNuevaEsp((p) => ({
                                            ...p,
                                            espcodser: e.target.value,
                                        }))
                                    }
                                    maxLength={10}
                                    placeholder="Ej. 137"
                                    autoFocus
                                />
                                {espErrors.espcodser && (
                                    <span className="text-xs text-red-600">
                                        {espErrors.espcodser}
                                    </span>
                                )}
                            </div>
                            <div className="grid gap-2">
                                <Label>Código MinSalud</Label>
                                <Input
                                    value={nuevaEsp.codminsal}
                                    onChange={(e) =>
                                        setNuevaEsp((p) => ({
                                            ...p,
                                            codminsal: e.target.value,
                                        }))
                                    }
                                    maxLength={10}
                                    placeholder="Ej. Q01"
                                />
                                {espErrors.codminsal && (
                                    <span className="text-xs text-red-600">
                                        {espErrors.codminsal}
                                    </span>
                                )}
                            </div>
                        </div>

                        <div className="grid gap-2">
                            <Label>Nombre *</Label>
                            <Input
                                value={nuevaEsp.Nombre}
                                onChange={(e) =>
                                    setNuevaEsp((p) => ({
                                        ...p,
                                        Nombre: e.target.value,
                                    }))
                                }
                                maxLength={120}
                            />
                            {espErrors.Nombre && (
                                <span className="text-xs text-red-600">
                                    {espErrors.Nombre}
                                </span>
                            )}
                        </div>

                        <div className="grid gap-2">
                            <Label>Observación</Label>
                            <Textarea
                                value={nuevaEsp.Observacion}
                                onChange={(e) =>
                                    setNuevaEsp((p) => ({
                                        ...p,
                                        Observacion: e.target.value,
                                    }))
                                }
                                rows={2}
                                maxLength={300}
                            />
                            {espErrors.Observacion && (
                                <span className="text-xs text-red-600">
                                    {espErrors.Observacion}
                                </span>
                            )}
                        </div>

                        <DialogFooter>
                            <Button
                                type="button"
                                variant="outline"
                                onClick={() => setEspCrearOpen(false)}
                            >
                                Cancelar
                            </Button>
                            <Button
                                type="submit"
                                disabled={espCreando}
                                className="gap-2"
                                style={{ backgroundColor: BRAND }}
                            >
                                {espCreando && (
                                    <LoaderCircle className="size-4 animate-spin" />
                                )}
                                Crear especialidad
                            </Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>

            <Dialog open={crearOpen} onOpenChange={setCrearOpen}>
                <DialogContent className="sm:max-w-lg">
                    <DialogHeader>
                        <DialogTitle>
                            {editandoId
                                ? 'Editar usuario'
                                : modoUsuario === 'medico'
                                  ? 'Crear médico'
                                  : 'Crear usuario'}
                        </DialogTitle>
                        <DialogDescription>
                            {editandoId
                                ? 'Actualiza la información del usuario existente. Al guardar se recargará como paciente en la radicación.'
                                : modoUsuario === 'medico'
                                  ? 'Completa la información para registrar un médico nuevo. Al crearlo quedará seleccionado en el campo Médico de la radicación.'
                                  : 'Completa la información para registrar un nuevo usuario. Al crearlo se cargará como paciente en la radicación.'}
                        </DialogDescription>
                    </DialogHeader>

                    <form
                        onSubmit={submitNuevoUsuario}
                        className="grid max-h-[70vh] gap-4 overflow-y-auto px-1"
                    >
                        <div className="grid gap-2">
                            <Label>Rol *</Label>
                            <Select
                                value={nuevoUsuario.rol}
                                onValueChange={(v) => {
                                    setU('rol', v);
                                    // La especialidad no se pide en ningún rol.
                                    setU('codesp', '');
                                    // Lo escrito en un campo que el rol nuevo
                                    // no pide se descarta: no debe guardarse
                                    // un dato que el usuario dejó de ver.
                                    const c = camposParaRol(v);
                                    if (!c.correo) setU('email', '');
                                    if (!c.telefono1) setU('Telefono1', '');
                                    if (!c.telefono2) setU('telefono2', '');
                                    if (!c.direccion) setU('Direccion', '');
                                    if (!c.eps) setU('Eps', '');
                                    if (!c.contrasena) {
                                        setU('password', '');
                                        setU('password_confirmation', '');
                                    }
                                }}
                            >
                                <SelectTrigger>
                                    <SelectValue placeholder="Seleccione" />
                                </SelectTrigger>
                                <SelectContent>
                                    {rolesModalUsuario.map((r) => (
                                        <SelectItem key={r.id} value={r.Nombre}>
                                            {r.Nombre}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                            {userErrors.rol && (
                                <span className="text-xs text-red-600">
                                    {userErrors.rol}
                                </span>
                            )}
                        </div>

                        <div className="grid gap-4 sm:grid-cols-2">
                            <div className="grid gap-2">
                                <Label>Nombres *</Label>
                                <Input
                                    value={nuevoUsuario.name}
                                    onChange={(e) =>
                                        setU('name', e.target.value)
                                    }
                                    autoFocus
                                />
                                {userErrors.name && (
                                    <span className="text-xs text-red-600">
                                        {userErrors.name}
                                    </span>
                                )}
                            </div>
                            <div className="grid gap-2">
                                <Label>Primer apellido</Label>
                                <Input
                                    value={nuevoUsuario.Apellido1}
                                    onChange={(e) =>
                                        setU('Apellido1', e.target.value)
                                    }
                                />
                            </div>
                            <div className="grid gap-2">
                                <Label>Segundo apellido</Label>
                                <Input
                                    value={nuevoUsuario.apellido2}
                                    onChange={(e) =>
                                        setU('apellido2', e.target.value)
                                    }
                                />
                            </div>
                            <div className="grid gap-2">
                                <Label>Tipo de documento</Label>
                                <Select
                                    value={nuevoUsuario.tipo_Docu}
                                    onValueChange={(v) => setU('tipo_Docu', v)}
                                >
                                    <SelectTrigger>
                                        <SelectValue placeholder="Seleccione" />
                                    </SelectTrigger>
                                    <SelectContent>
                                        {tiposDocumento.map((t) => (
                                            <SelectItem
                                                key={t.id}
                                                value={t.Nombre}
                                            >
                                                {t.Nombre}
                                            </SelectItem>
                                        ))}
                                    </SelectContent>
                                </Select>
                            </div>
                            <div className="grid gap-2">
                                <Label>Número de documento</Label>
                                <Input
                                    value={nuevoUsuario.Numero_D}
                                    onChange={(e) =>
                                        setU('Numero_D', e.target.value)
                                    }
                                    maxLength={20}
                                />
                                {userErrors.Numero_D && (
                                    <span className="text-xs text-red-600">
                                        {userErrors.Numero_D}
                                    </span>
                                )}
                            </div>
                            {camposUsuario.correo && (
                                <div className="grid gap-2">
                                    <Label>Correo electrónico *</Label>
                                    <Input
                                        type="email"
                                        value={nuevoUsuario.email}
                                        onChange={(e) =>
                                            setU('email', e.target.value)
                                        }
                                    />
                                    {userErrors.email && (
                                        <span className="text-xs text-red-600">
                                            {userErrors.email}
                                        </span>
                                    )}
                                </div>
                            )}
                            {camposUsuario.telefono1 && (
                                <div className="grid gap-2">
                                    <Label>Teléfono 1</Label>
                                    <Input
                                        value={nuevoUsuario.Telefono1}
                                        onChange={(e) =>
                                            setU('Telefono1', e.target.value)
                                        }
                                    />
                                </div>
                            )}
                            {camposUsuario.telefono2 && (
                                <div className="grid gap-2">
                                    <Label>Teléfono 2</Label>
                                    <Input
                                        value={nuevoUsuario.telefono2}
                                        onChange={(e) =>
                                            setU('telefono2', e.target.value)
                                        }
                                    />
                                </div>
                            )}
                        </div>

                        {camposUsuario.direccion && (
                            <div className="grid gap-2">
                                <Label>Dirección</Label>
                                <Input
                                    value={nuevoUsuario.Direccion}
                                    onChange={(e) =>
                                        setU('Direccion', e.target.value)
                                    }
                                />
                            </div>
                        )}
                        {camposUsuario.eps && (
                            <>
                                <div className="grid gap-2">
                                    <Label>EPS</Label>
                                    <Select
                                        value={nuevoUsuario.Eps}
                                        onValueChange={(v) => setU('Eps', v)}
                                    >
                                        <SelectTrigger>
                                            <SelectValue placeholder="Seleccione la EPS" />
                                        </SelectTrigger>
                                        <SelectContent>
                                            {epsList.map((e) => (
                                                <SelectItem
                                                    key={e.id}
                                                    value={e.Nombre}
                                                >
                                                    {e.Nombre}
                                                </SelectItem>
                                            ))}
                                        </SelectContent>
                                    </Select>
                                    {userErrors.Eps && (
                                        <span className="text-xs text-red-600">
                                            {userErrors.Eps}
                                        </span>
                                    )}
                                </div>
                            </>
                        )}

                        {pideContrasenaUsuario && (
                            <div className="grid gap-4 sm:grid-cols-2">
                                <div className="grid gap-2">
                                    <Label>
                                        {editandoId
                                            ? 'Contraseña (dejar en blanco para no cambiarla)'
                                            : 'Contraseña *'}
                                    </Label>
                                    <Input
                                        type="password"
                                        value={nuevoUsuario.password}
                                        onChange={(e) =>
                                            setU('password', e.target.value)
                                        }
                                    />
                                    {userErrors.password && (
                                        <span className="text-xs text-red-600">
                                            {userErrors.password}
                                        </span>
                                    )}
                                </div>
                                <div className="grid gap-2">
                                    <Label>Confirmar contraseña</Label>
                                    <Input
                                        type="password"
                                        value={
                                            nuevoUsuario.password_confirmation
                                        }
                                        onChange={(e) =>
                                            setU(
                                                'password_confirmation',
                                                e.target.value,
                                            )
                                        }
                                    />
                                </div>
                            </div>
                        )}

                        {(edicionUsuarioBloqueada || userErrors.general) && (
                            <p className="rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-sm text-amber-900 dark:border-amber-900 dark:bg-amber-950 dark:text-amber-200">
                                {userErrors.general ??
                                    'Tu rol no tiene permitido cambiar la cuenta de este usuario (Gestor de Permisos): solo puedes editar pacientes.'}
                            </p>
                        )}

                        <DialogFooter>
                            <Button
                                type="button"
                                variant="outline"
                                onClick={() => setCrearOpen(false)}
                            >
                                Cancelar
                            </Button>
                            <Button
                                type="submit"
                                disabled={creando || edicionUsuarioBloqueada}
                                className="gap-2 text-white"
                                style={{ backgroundColor: BRAND }}
                            >
                                {creando && (
                                    <LoaderCircle className="size-4 animate-spin" />
                                )}
                                {editandoId
                                    ? 'Actualizar usuario'
                                    : 'Crear usuario'}
                            </Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>

            {/* Desactivación de caso (solo Super Admin). No borra nada: deja
                la radicación fuera del sistema con el motivo de la baja. */}
            <Dialog open={borrarOpen} onOpenChange={setBorrarOpen}>
                <DialogContent className="sm:max-w-md">
                    <DialogHeader>
                        <DialogTitle>Desactivar caso</DialogTitle>
                        <DialogDescription>
                            El caso{' '}
                            <span className="font-semibold text-foreground">
                                #{caso?.codrad}
                            </span>{' '}
                            no se elimina: queda desactivado y el sistema deja
                            de contar con él (no aparece en el Historial, los
                            informes ni las consultas). Sus procedimientos,
                            seguimientos y trazabilidad se conservan, y la baja
                            se puede consultar desde el botón "Ver
                            desactivadas".
                        </DialogDescription>
                    </DialogHeader>

                    <Field label="Motivo de la desactivación *">
                        <Textarea
                            value={borrarMotivo}
                            onChange={(e) => setBorrarMotivo(e.target.value)}
                            maxLength={motivoMaxLargo}
                            rows={3}
                            placeholder="Explica por qué se desactiva esta radicación…"
                            autoFocus
                        />
                        <span className="text-[11px] text-muted-foreground">
                            Queda guardado con la fecha y la hora de la baja y
                            con tu nombre.
                        </span>
                    </Field>

                    {borrarError && (
                        <p className="text-sm text-red-600">{borrarError}</p>
                    )}

                    <DialogFooter>
                        <Button
                            type="button"
                            variant="outline"
                            onClick={() => setBorrarOpen(false)}
                        >
                            Cancelar
                        </Button>
                        <Button
                            type="button"
                            variant="destructive"
                            onClick={borrarCaso}
                            disabled={
                                borrando || borrarMotivo.trim().length < 5
                            }
                            title={
                                borrarMotivo.trim().length < 5
                                    ? 'Escribe el motivo para poder desactivar'
                                    : 'Desactivar la radicación'
                            }
                            className="gap-2"
                        >
                            {borrando && (
                                <LoaderCircle className="size-4 animate-spin" />
                            )}
                            Desactivar
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            {/* Modal "Ver desactivadas": las radicaciones dadas de baja, con la
                fecha y hora de la desactivación, quién la hizo y el motivo. */}
            <Dialog open={desactOpen} onOpenChange={setDesactOpen}>
                <DialogContent className="max-h-[90vh] overflow-hidden sm:max-w-6xl">
                    <DialogHeader>
                        <DialogTitle className="flex items-center gap-2">
                            <Archive className="size-5 text-[#2d3e83] dark:text-white" />
                            Radicaciones desactivadas
                        </DialogTitle>
                        <DialogDescription>
                            Radicaciones que se desactivaron con el botón
                            "Borrar caso", de la más reciente a la más antigua.
                            El sistema ya no cuenta con ellas, pero sus datos se
                            conservan y aquí se ve cuándo se desactivó cada una,
                            quién lo hizo y por qué.
                        </DialogDescription>
                    </DialogHeader>

                    <div className="flex flex-col gap-2 lg:flex-row lg:items-end">
                        <div className="relative flex-1">
                            <Search className="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-muted-foreground" />
                            <Input
                                value={desactFiltro}
                                onChange={(e) =>
                                    setDesactFiltro(e.target.value)
                                }
                                placeholder="Filtrar por N° caso, documento, paciente, EPS, especialidad, servicio, estado, usuario o motivo…"
                                className="pl-9"
                            />
                        </div>
                        <Field label="Desactivadas desde" className="lg:w-44">
                            <Input
                                type="date"
                                value={desactDesde}
                                max={desactHasta || undefined}
                                onChange={(e) => setDesactDesde(e.target.value)}
                            />
                        </Field>
                        <Field label="Desactivadas hasta" className="lg:w-44">
                            <Input
                                type="date"
                                value={desactHasta}
                                min={desactDesde || undefined}
                                onChange={(e) => setDesactHasta(e.target.value)}
                            />
                        </Field>
                        <Button
                            type="button"
                            variant="outline"
                            onClick={exportarDesactivadasExcel}
                            disabled={desactOrdenadas.length === 0}
                            title="Descargar en Excel lo que muestra la grilla"
                            className="gap-2 text-green-700 disabled:opacity-40 dark:text-green-400"
                        >
                            <FileSpreadsheet className="size-4" />
                            Exportar a Excel
                        </Button>
                    </div>

                    {desactError && (
                        <div className="rounded-lg border border-red-200 bg-red-50 px-3 py-2 text-sm text-red-700 dark:border-red-900 dark:bg-red-950 dark:text-red-300">
                            {desactError}
                        </div>
                    )}

                    {desactOk && (
                        <div className="rounded-lg border border-green-200 bg-green-50 px-3 py-2 text-sm text-green-700 dark:border-green-900 dark:bg-green-950 dark:text-green-300">
                            {desactOk}
                        </div>
                    )}

                    <div className="max-h-[60vh] overflow-auto rounded-lg border">
                        <table className="w-full min-w-[1400px] text-sm">
                            <thead className="sticky top-0 z-10 bg-muted/80 backdrop-blur">
                                <tr className="text-left text-[11px] font-semibold tracking-wide text-muted-foreground uppercase">
                                    {COLS_DESACTIVADAS.map(([col, titulo]) => (
                                        <ThOrdenable
                                            key={col}
                                            col={col}
                                            orden={desactOrden}
                                            onOrdenar={(c) =>
                                                setDesactOrden((o) =>
                                                    siguienteOrden(o, c),
                                                )
                                            }
                                        >
                                            {titulo}
                                        </ThOrdenable>
                                    ))}
                                    {/* Fuera de COLS_DESACTIVADAS: no es un
                                        dato que se ordene ni que se exporte. */}
                                    {puedeActivarDesactivadas && (
                                        <th className="px-3 py-2">Acciones</th>
                                    )}
                                </tr>
                            </thead>
                            <tbody className="divide-y">
                                {desactLoading && (
                                    <tr>
                                        <td
                                            colSpan={COLS_DESACTIVADAS_TOTAL}
                                            className="px-3 py-8 text-center text-muted-foreground"
                                        >
                                            <LoaderCircle className="mx-auto size-5 animate-spin" />
                                        </td>
                                    </tr>
                                )}
                                {!desactLoading &&
                                    desactOrdenadas.length === 0 && (
                                        <tr>
                                            <td
                                                colSpan={
                                                    COLS_DESACTIVADAS_TOTAL
                                                }
                                                className="px-3 py-8 text-center text-muted-foreground"
                                            >
                                                {desactRows.length === 0
                                                    ? 'No hay radicaciones desactivadas.'
                                                    : 'Ningún registro coincide con el filtro.'}
                                            </td>
                                        </tr>
                                    )}
                                {!desactLoading &&
                                    desactOrdenadas.map((r) => (
                                        <tr
                                            key={r.codrad}
                                            className="hover:bg-muted/40"
                                        >
                                            <td className="px-3 py-2 font-semibold whitespace-nowrap text-[#2d3e83] dark:text-white">
                                                #{r.radicado}
                                            </td>
                                            <td className="px-3 py-2 whitespace-nowrap">
                                                {r.ambito}
                                            </td>
                                            <td className="px-3 py-2">
                                                {r.paciente}
                                            </td>
                                            <td className="px-3 py-2 whitespace-nowrap">
                                                {r.tipoDocumento}
                                            </td>
                                            <td className="px-3 py-2 whitespace-nowrap">
                                                {r.documento}
                                            </td>
                                            <td className="px-3 py-2">
                                                {r.eps}
                                            </td>
                                            <td className="px-3 py-2 whitespace-nowrap">
                                                {r.telefonos}
                                            </td>
                                            <td className="px-3 py-2">
                                                {r.especialidad}
                                            </td>
                                            <td className="px-3 py-2">
                                                {r.servicio}
                                            </td>
                                            <td className="px-3 py-2 whitespace-nowrap">
                                                {r.estado}
                                            </td>
                                            <td className="px-3 py-2 whitespace-nowrap">
                                                {r.fechaRadicacion ?? '—'}
                                            </td>
                                            <td className="px-3 py-2 font-medium whitespace-nowrap">
                                                {r.desactivadoEn ?? '—'}
                                            </td>
                                            <td className="px-3 py-2">
                                                {r.desactivadoPor}
                                            </td>
                                            <td className="max-w-[22rem] px-3 py-2 break-words whitespace-pre-wrap">
                                                {r.motivo}
                                            </td>
                                            {puedeActivarDesactivadas && (
                                                <td className="px-3 py-2 whitespace-nowrap">
                                                    <Button
                                                        type="button"
                                                        variant="outline"
                                                        size="sm"
                                                        onClick={() => {
                                                            setActivarFila(r);
                                                            setActivarMotivo(
                                                                '',
                                                            );
                                                            setActivarError(
                                                                null,
                                                            );
                                                        }}
                                                        disabled={
                                                            activando ||
                                                            activarFila !== null
                                                        }
                                                        title="Devolver esta radicación al sistema"
                                                        className="gap-1 text-green-700 disabled:opacity-40 dark:text-green-400"
                                                    >
                                                        <ArchiveRestore className="size-3.5" />
                                                        Activar
                                                    </Button>
                                                </td>
                                            )}
                                        </tr>
                                    ))}
                            </tbody>
                        </table>
                    </div>

                    <DialogFooter>
                        <span className="mr-auto self-center text-xs text-muted-foreground">
                            {desactFiltradas.length}
                            {hayFiltroDesactivadas
                                ? ` de ${desactRows.length}`
                                : ''}{' '}
                            radicaci
                            {desactFiltradas.length === 1 ? 'ón' : 'ones'}{' '}
                            desactivada
                            {desactFiltradas.length === 1 ? '' : 's'}
                        </span>
                        <Button
                            type="button"
                            variant="outline"
                            onClick={() => setDesactOpen(false)}
                        >
                            Cerrar
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            {/* Confirmación del botón Activar de una fila del modal anterior.
                Se pide confirmación porque la radicación vuelve a contar en
                todo el sistema, no solo en el Historial. */}
            <Dialog
                open={activarFila !== null}
                onOpenChange={(abierto) => {
                    if (!abierto) {
                        setActivarFila(null);
                        setActivarMotivo('');
                        setActivarError(null);
                    }
                }}
            >
                <DialogContent className="sm:max-w-md">
                    <DialogHeader>
                        <DialogTitle className="flex items-center gap-2">
                            <ArchiveRestore className="size-5 text-green-700 dark:text-green-400" />
                            Activar nuevamente el caso
                        </DialogTitle>
                        <DialogDescription>
                            El caso{' '}
                            <span className="font-semibold text-foreground">
                                #{activarFila?.radicado}
                            </span>{' '}
                            vuelve al sistema tal como estaba antes de la baja:
                            se verá otra vez en el Historial, los informes, las
                            consultas y Ver programados. Se desactivó el{' '}
                            {activarFila?.desactivadoEn ?? '—'} por{' '}
                            {activarFila?.desactivadoPor} con el motivo "
                            {activarFila?.motivo}".
                        </DialogDescription>
                    </DialogHeader>

                    <Field label="Motivo de la activación (opcional)">
                        <Textarea
                            value={activarMotivo}
                            onChange={(e) => setActivarMotivo(e.target.value)}
                            maxLength={motivoMaxLargo}
                            rows={3}
                            placeholder="Si quieres, explica por qué se reactiva…"
                        />
                        <span className="text-[11px] text-muted-foreground">
                            La activación queda en la bitácora del caso con tu
                            nombre y la fecha, escribas motivo o no.
                        </span>
                    </Field>

                    {activarError && (
                        <p className="text-sm text-red-600">{activarError}</p>
                    )}

                    <DialogFooter>
                        <Button
                            type="button"
                            variant="outline"
                            onClick={() => {
                                setActivarFila(null);
                                setActivarMotivo('');
                                setActivarError(null);
                            }}
                        >
                            Cancelar
                        </Button>
                        <Button
                            type="button"
                            onClick={activarCaso}
                            disabled={activando}
                            className="gap-2 text-white"
                            style={{ backgroundColor: BRAND }}
                        >
                            {activando && (
                                <LoaderCircle className="size-4 animate-spin" />
                            )}
                            Activar
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            {/* Modal "Seguimiento Radicados": auditoría del tiempo que pasa
                cada radicación en cada estado, cambio por cambio. */}
            <Dialog open={tiemposOpen} onOpenChange={setTiemposOpen}>
                <DialogContent className="max-h-[90vh] overflow-hidden sm:max-w-7xl">
                    <DialogHeader>
                        <DialogTitle className="flex items-center gap-2">
                            <History className="size-5 text-[#2d3e83] dark:text-white" />
                            Seguimiento Radicados
                        </DialogTitle>
                        <DialogDescription>
                            Cada cambio de Estado Actual, uno a uno: de qué
                            estado venía la radicación, a cuál pasó, cuándo,
                            quién lo hizo y cuánto tiempo estuvo en el estado
                            anterior. El primer tramo se cuenta desde que se
                            radicó el caso. La columna{' '}
                            <span className="font-medium">
                                Entrega / Recibido
                            </span>{' '}
                            marca los dos cambios que sellan fecha en la
                            radicación —el estado que lleva la palabra
                            «Entregado» y el que lleva la palabra «Recibido»—,
                            para auditar entregas y recibidas con su fecha, su
                            hora y quién las hizo. Las filas marcadas{' '}
                            <span className="font-medium">en curso</span> son el
                            tiempo que la radicación lleva esperando en el
                            estado en que está ahora. El conteo se detiene
                            cuando el estado empieza por «Operado» o lleva la
                            palabra «fallecido»: ahí termina el proceso y la
                            radicación deja de auditarse. Los cambios hechos por
                            un Super Admin no se listan: son movimientos
                            administrativos, no la gestión de un área.
                        </DialogDescription>
                    </DialogHeader>

                    <div className="flex flex-col gap-2 lg:flex-row lg:items-end">
                        <div className="relative flex-1">
                            <Search className="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-muted-foreground" />
                            <Input
                                value={tiemposFiltro}
                                onChange={(e) =>
                                    setTiemposFiltro(e.target.value)
                                }
                                placeholder="Filtrar por N° caso, documento, paciente, especialidad, servicio, estado, hito (entregado / recibido) o usuario…"
                                className="pl-9"
                            />
                        </div>
                        <Field label="Radicados desde" className="lg:w-44">
                            <Input
                                type="date"
                                value={tiemposDesde}
                                max={tiemposHasta || undefined}
                                onChange={(e) =>
                                    setTiemposDesde(e.target.value)
                                }
                            />
                        </Field>
                        <Field label="Radicados hasta" className="lg:w-44">
                            <Input
                                type="date"
                                value={tiemposHasta}
                                min={tiemposDesde || undefined}
                                onChange={(e) =>
                                    setTiemposHasta(e.target.value)
                                }
                            />
                        </Field>
                        {/* El período lo aplica el servidor, porque recorta
                            radicaciones completas y no filas: por eso no se
                            recarga en cada tecla. */}
                        <Button
                            type="button"
                            onClick={() =>
                                cargarSeguimientoRadicados(
                                    tiemposDesde,
                                    tiemposHasta,
                                )
                            }
                            disabled={tiemposLoading}
                            title="Volver a consultar con el período indicado"
                            className="gap-2 text-white"
                            style={{ backgroundColor: BRAND }}
                        >
                            {tiemposLoading ? (
                                <LoaderCircle className="size-4 animate-spin" />
                            ) : (
                                <Search className="size-4" />
                            )}
                            Consultar
                        </Button>
                        <Button
                            type="button"
                            variant="outline"
                            onClick={exportarSeguimientoExcel}
                            // Durante una reconsulta la grilla todavía muestra
                            // el período anterior: exportar ahí descargaría un
                            // Excel que no corresponde a lo que se pidió.
                            disabled={
                                tiemposLoading || tiemposOrdenados.length === 0
                            }
                            title="Descargar en Excel lo que muestra la grilla"
                            className="gap-2 text-green-700 disabled:opacity-40 dark:text-green-400"
                        >
                            <FileSpreadsheet className="size-4" />
                            Exportar a Excel
                        </Button>
                    </div>

                    <label className="flex w-fit cursor-pointer items-center gap-2 text-sm">
                        <Checkbox
                            checked={tiemposSoloEnCurso}
                            onCheckedChange={(v) =>
                                setTiemposSoloEnCurso(v === true)
                            }
                        />
                        Ver solo lo que sigue esperando (tramos en curso)
                    </label>

                    {tiemposError && (
                        <div className="rounded-lg border border-red-200 bg-red-50 px-3 py-2 text-sm text-red-700 dark:border-red-900 dark:bg-red-950 dark:text-red-300">
                            {tiemposError}
                        </div>
                    )}

                    {tiemposTruncado && (
                        <div className="rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-900 dark:border-amber-900 dark:bg-amber-950 dark:text-amber-200">
                            Se recortó por volumen: se muestran las radicaciones
                            más recientes. Acota el período para ver el resto.
                        </div>
                    )}

                    <div className="max-h-[55vh] overflow-auto rounded-lg border">
                        <table className="w-full min-w-[1700px] text-sm">
                            <thead className="sticky top-0 z-10 bg-muted/80 backdrop-blur">
                                <tr className="text-left text-[11px] font-semibold tracking-wide text-muted-foreground uppercase">
                                    {COLS_SEGUIMIENTO.map(([col, titulo]) => (
                                        <ThOrdenable
                                            key={col}
                                            col={col}
                                            orden={tiemposOrden}
                                            onOrdenar={(c) =>
                                                setTiemposOrden((o) =>
                                                    siguienteOrden(o, c),
                                                )
                                            }
                                        >
                                            {titulo}
                                        </ThOrdenable>
                                    ))}
                                </tr>
                            </thead>
                            <tbody className="divide-y">
                                {tiemposLoading && (
                                    <tr>
                                        <td
                                            colSpan={COLS_SEGUIMIENTO.length}
                                            className="px-3 py-8 text-center text-muted-foreground"
                                        >
                                            <LoaderCircle className="mx-auto size-5 animate-spin" />
                                        </td>
                                    </tr>
                                )}
                                {!tiemposLoading &&
                                    tiemposOrdenados.length === 0 && (
                                        <tr>
                                            <td
                                                colSpan={
                                                    COLS_SEGUIMIENTO.length
                                                }
                                                className="px-3 py-8 text-center text-muted-foreground"
                                            >
                                                {tiemposRows.length === 0
                                                    ? 'No hay radicaciones que auditar en ese período.'
                                                    : 'Ningún registro coincide con el filtro.'}
                                            </td>
                                        </tr>
                                    )}
                                {!tiemposLoading &&
                                    tiemposOrdenados.map((r, i) => (
                                        <tr
                                            key={`${r.codrad}-${r.inicio ?? 'x'}-${r.fechaCambio ?? 'abierto'}-${i}`}
                                            className={
                                                r.enCurso
                                                    ? 'bg-amber-50/60 hover:bg-amber-100/60 dark:bg-amber-950/30 dark:hover:bg-amber-950/50'
                                                    : 'hover:bg-muted/40'
                                            }
                                        >
                                            <td className="px-3 py-2 font-semibold whitespace-nowrap text-[#2d3e83] dark:text-white">
                                                #{r.radicado}
                                            </td>
                                            <td className="px-3 py-2">
                                                {r.paciente}
                                            </td>
                                            <td className="px-3 py-2 whitespace-nowrap">
                                                {r.documento}
                                            </td>
                                            <td className="px-3 py-2">
                                                {r.especialidad}
                                            </td>
                                            <td className="px-3 py-2">
                                                {r.servicio}
                                            </td>
                                            <td className="px-3 py-2">
                                                {r.estadoAnterior}
                                                {r.enCurso && (
                                                    <span className="ml-2 rounded-full border border-amber-300 px-2 py-0.5 text-[10px] font-semibold tracking-wide text-amber-800 uppercase dark:border-amber-800 dark:text-amber-200">
                                                        en curso
                                                    </span>
                                                )}
                                            </td>
                                            <td className="px-3 py-2">
                                                {r.estadoNuevo}
                                            </td>
                                            {/* Entrega / Recibido: se resalta
                                                porque es el hito que se
                                                audita. La fecha y la hora
                                                exactas del hito son las de la
                                                columna siguiente. */}
                                            <td className="px-3 py-2 whitespace-nowrap">
                                                {r.hito && r.hito !== '—' ? (
                                                    <span className="rounded-full border border-emerald-300 px-2 py-0.5 text-[10px] font-semibold tracking-wide text-emerald-800 uppercase dark:border-emerald-800 dark:text-emerald-200">
                                                        {r.hito}
                                                    </span>
                                                ) : (
                                                    <span className="text-muted-foreground">
                                                        —
                                                    </span>
                                                )}
                                            </td>
                                            <td className="px-3 py-2 whitespace-nowrap">
                                                {r.inicio ?? '—'}
                                            </td>
                                            <td className="px-3 py-2 whitespace-nowrap">
                                                {r.fechaCambio ?? '—'}
                                            </td>
                                            <td className="px-3 py-2">
                                                {r.usuario}
                                            </td>
                                            <td
                                                className={`px-3 py-2 whitespace-nowrap ${r.enCurso ? 'font-semibold text-amber-900 dark:text-amber-200' : 'font-medium'}`}
                                            >
                                                {r.duracion}
                                            </td>
                                        </tr>
                                    ))}
                            </tbody>
                        </table>
                    </div>

                    <DialogFooter>
                        <span className="mr-auto self-center text-xs text-muted-foreground">
                            {tiemposFiltradas.length}
                            {hayFiltroTiempos
                                ? ` de ${tiemposRows.length}`
                                : ''}{' '}
                            tramo
                            {tiemposFiltradas.length === 1 ? '' : 's'} en{' '}
                            {tiemposCasos} radicaci
                            {tiemposCasos === 1 ? 'ón' : 'ones'}
                        </span>
                        <Button
                            type="button"
                            variant="outline"
                            onClick={() => setTiemposOpen(false)}
                        >
                            Cerrar
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            {/* Modal "Ver Programados": grilla de radicaciones programadas para
                cirugía (Estado QX = Programados). */}
            {/* Rad sin Paquetes: radicaciones ambulatorias sin PDF adjunto. */}
            <Dialog open={sinPaqueteOpen} onOpenChange={setSinPaqueteOpen}>
                <DialogContent className="max-h-[90vh] overflow-hidden sm:max-w-6xl">
                    <DialogHeader>
                        <DialogTitle className="flex items-center gap-2">
                            <PackageX className="size-5 text-[#2d3e83] dark:text-white" />
                            Radicaciones sin paquete
                        </DialogTitle>
                        <DialogDescription>
                            Radicaciones de ámbito Ambulatorio que no tienen el
                            PDF del paquete adjunto, de la más reciente a la más
                            antigua. Desde la columna Paquete se puede subir el
                            PDF de cada una.
                        </DialogDescription>
                    </DialogHeader>

                    <div className="flex flex-col gap-2 lg:flex-row lg:items-end">
                        <div className="relative flex-1">
                            <Search className="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-muted-foreground" />
                            <Input
                                value={sinPaqueteFiltro}
                                onChange={(e) =>
                                    setSinPaqueteFiltro(e.target.value)
                                }
                                placeholder="Filtrar por N° caso, documento, paciente, EPS, especialidad o usuario…"
                                className="pl-9"
                            />
                        </div>
                        <Field
                            label="Fecha Inicial Radicación"
                            className="lg:w-48"
                        >
                            <Input
                                type="date"
                                value={sinPaqueteDesde}
                                max={sinPaqueteHasta || undefined}
                                onChange={(e) =>
                                    setSinPaqueteDesde(e.target.value)
                                }
                            />
                        </Field>
                        <Field
                            label="Fecha Final Radicación"
                            className="lg:w-48"
                        >
                            <Input
                                type="date"
                                value={sinPaqueteHasta}
                                min={sinPaqueteDesde || undefined}
                                onChange={(e) =>
                                    setSinPaqueteHasta(e.target.value)
                                }
                            />
                        </Field>
                        <Button
                            type="button"
                            variant="outline"
                            onClick={exportarSinPaqueteExcel}
                            disabled={sinPaqueteOrdenados.length === 0}
                            title="Descargar en Excel lo que muestra la grilla"
                            className="gap-2 text-green-700 disabled:opacity-40 dark:text-green-400"
                        >
                            <FileSpreadsheet className="size-4" />
                            Exportar a Excel
                        </Button>
                    </div>

                    {sinPaqueteError && (
                        <div className="rounded-lg border border-red-200 bg-red-50 px-3 py-2 text-sm text-red-700 dark:border-red-900 dark:bg-red-950 dark:text-red-300">
                            {sinPaqueteError}
                        </div>
                    )}

                    {sinPaqueteOk && (
                        <div className="rounded-lg border border-green-200 bg-green-50 px-3 py-2 text-sm text-green-700 dark:border-green-900 dark:bg-green-950 dark:text-green-300">
                            {sinPaqueteOk}
                        </div>
                    )}

                    <div className="max-h-[60vh] overflow-auto rounded-lg border">
                        <table className="w-full min-w-[1000px] text-sm">
                            <thead className="sticky top-0 z-10 bg-muted/80 backdrop-blur">
                                <tr className="text-left text-[11px] font-semibold tracking-wide text-muted-foreground uppercase">
                                    {COLS_SIN_PAQUETE.map(([col, titulo]) => (
                                        <ThOrdenable
                                            key={col}
                                            col={col}
                                            orden={sinPaqueteOrden}
                                            onOrdenar={(c) =>
                                                setSinPaqueteOrden((o) =>
                                                    siguienteOrden(o, c),
                                                )
                                            }
                                        >
                                            {titulo}
                                        </ThOrdenable>
                                    ))}
                                </tr>
                            </thead>
                            <tbody className="divide-y">
                                {sinPaqueteLoading && (
                                    <tr>
                                        <td
                                            colSpan={COLS_SIN_PAQUETE.length}
                                            className="px-3 py-8 text-center text-muted-foreground"
                                        >
                                            <LoaderCircle className="mx-auto size-5 animate-spin" />
                                        </td>
                                    </tr>
                                )}
                                {!sinPaqueteLoading &&
                                    sinPaqueteOrdenados.length === 0 && (
                                        <tr>
                                            <td
                                                colSpan={
                                                    COLS_SIN_PAQUETE.length
                                                }
                                                className="px-3 py-8 text-center text-muted-foreground"
                                            >
                                                {sinPaqueteRows.length === 0
                                                    ? 'No hay radicaciones ambulatorias sin paquete.'
                                                    : 'Ningún registro coincide con el filtro.'}
                                            </td>
                                        </tr>
                                    )}
                                {!sinPaqueteLoading &&
                                    sinPaqueteOrdenados.map((r) => (
                                        <tr
                                            key={r.codrad}
                                            className="hover:bg-muted/40"
                                        >
                                            <td className="px-3 py-2 font-semibold whitespace-nowrap text-[#2d3e83] dark:text-white">
                                                #{r.codrad}
                                            </td>
                                            <td className="px-3 py-2">
                                                {r.paciente}
                                            </td>
                                            <td className="px-3 py-2 whitespace-nowrap">
                                                {r.tipoDocumento}
                                            </td>
                                            <td className="px-3 py-2 whitespace-nowrap">
                                                {r.documento}
                                            </td>
                                            <td className="px-3 py-2">
                                                {r.eps}
                                            </td>
                                            <td className="px-3 py-2 whitespace-nowrap">
                                                {r.telefonos}
                                            </td>
                                            <td className="px-3 py-2">
                                                {r.especialidad}
                                            </td>
                                            <td className="px-3 py-2 whitespace-nowrap">
                                                {r.fechaRadicacion ?? '—'}
                                            </td>
                                            <td className="px-3 py-2">
                                                {r.radicadoPor}
                                            </td>
                                            <td className="px-3 py-2 whitespace-nowrap">
                                                {r.paqueteUrl ? (
                                                    <a
                                                        href={r.paqueteUrl}
                                                        target="_blank"
                                                        rel="noopener noreferrer"
                                                        title="Ver el PDF del paquete"
                                                        className="inline-flex items-center gap-1 font-medium text-green-700 hover:underline dark:text-green-400"
                                                    >
                                                        <CheckCircle2 className="size-4" />
                                                        Ver PDF
                                                    </a>
                                                ) : sinPaqueteSubiendo ===
                                                  r.codrad ? (
                                                    <span className="inline-flex items-center gap-1 text-muted-foreground">
                                                        <LoaderCircle className="size-4 animate-spin" />
                                                        Subiendo…
                                                    </span>
                                                ) : (
                                                    <label
                                                        title="Subir el PDF del paquete"
                                                        className={`inline-flex items-center gap-1 rounded-md border px-2 py-1 text-xs font-medium text-[#2d3e83] transition-colors dark:text-white ${sinPaqueteSubiendo !== null ? 'pointer-events-none opacity-40' : 'cursor-pointer hover:bg-muted'}`}
                                                    >
                                                        <Upload className="size-3.5" />
                                                        Subir PDF
                                                        <input
                                                            type="file"
                                                            accept="application/pdf,.pdf"
                                                            className="sr-only"
                                                            disabled={
                                                                sinPaqueteSubiendo !==
                                                                null
                                                            }
                                                            onChange={(e) => {
                                                                const f =
                                                                    e.target
                                                                        .files?.[0];
                                                                e.target.value =
                                                                    '';
                                                                if (f)
                                                                    subirPaqueteSinPaquete(
                                                                        r,
                                                                        f,
                                                                    );
                                                            }}
                                                        />
                                                    </label>
                                                )}
                                            </td>
                                        </tr>
                                    ))}
                            </tbody>
                        </table>
                    </div>

                    <DialogFooter>
                        <span className="mr-auto self-center text-xs text-muted-foreground">
                            {sinPaqueteFiltrados.length}
                            {hayFiltroSinPaquete
                                ? ` de ${sinPaqueteRows.length}`
                                : ''}{' '}
                            radicaci
                            {sinPaqueteFiltrados.length === 1 ? 'ón' : 'ones'}
                        </span>
                        <Button
                            type="button"
                            variant="outline"
                            onClick={() => setSinPaqueteOpen(false)}
                        >
                            Cerrar
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            <Dialog open={programadosOpen} onOpenChange={setProgramadosOpen}>
                <DialogContent className="max-h-[90vh] overflow-hidden sm:max-w-6xl">
                    <DialogHeader>
                        <DialogTitle className="flex items-center gap-2">
                            <CalendarClock className="size-5 text-[#2d3e83] dark:text-white" />
                            {programadosTipo === 'hemo'
                                ? 'Radicaciones programadas por Hemodinamia'
                                : programadosTipo === 'cvascular'
                                  ? 'Radicaciones programadas para Cirugía Cardio Vascular'
                                  : programadosTipo === 'endo'
                                    ? 'Radicaciones programadas por Endoscopia'
                                    : 'Radicaciones programadas para cirugía'}
                        </DialogTitle>
                        <DialogDescription>
                            {programadosTipo === 'hemo'
                                ? 'Casos programados con Estado QX en “Programado x Hemodinamia”.'
                                : programadosTipo === 'cvascular'
                                  ? 'Casos programados con Estado QX en “Programado Cirugia Cardio Vascular”.'
                                  : programadosTipo === 'endo'
                                    ? 'Casos programados con Estado QX en “Programado x Endoscopia”.'
                                    : 'Casos con Estado QX en “Programados”.'}{' '}
                            Se ordenan por fecha y hora de programación, de la
                            más reciente a la más antigua.
                        </DialogDescription>
                    </DialogHeader>

                    {/* Alineados por abajo: las fechas llevan etiqueta y el
                        buscador no, que se explica con su texto de ayuda. */}
                    <div className="flex flex-col gap-2 lg:flex-row lg:items-end">
                        <div className="relative flex-1">
                            <Search className="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-muted-foreground" />
                            <Input
                                value={programadosFiltro}
                                onChange={(e) =>
                                    setProgramadosFiltro(e.target.value)
                                }
                                placeholder="Filtrar por N° caso, documento, paciente, teléfono, especialidad o médico…"
                                className="pl-9"
                            />
                        </div>
                        <Field
                            label="Fecha Inicial Programados"
                            className="lg:w-48"
                        >
                            <Input
                                type="date"
                                value={programadosDesde}
                                max={programadosHasta || undefined}
                                onChange={(e) =>
                                    setProgramadosDesde(e.target.value)
                                }
                                title="Filtra por la Fecha y Hora de Programación de la cirugía"
                            />
                        </Field>
                        <Field
                            label="Fecha Final Programados"
                            className="lg:w-48"
                        >
                            <Input
                                type="date"
                                value={programadosHasta}
                                min={programadosDesde || undefined}
                                onChange={(e) =>
                                    setProgramadosHasta(e.target.value)
                                }
                                title="Filtra por la Fecha y Hora de Programación de la cirugía"
                            />
                        </Field>
                        <Field label="Quirófano" className="lg:w-48">
                            <Select
                                value={programadosQuirofano || 'todos'}
                                onValueChange={(v) =>
                                    setProgramadosQuirofano(
                                        v === 'todos' ? '' : v,
                                    )
                                }
                            >
                                <SelectTrigger title="Filtra por el quirófano de la programación">
                                    <SelectValue placeholder="Todos" />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem value="todos">Todos</SelectItem>
                                    <SelectItem value="sin">
                                        Sin quirófano
                                    </SelectItem>
                                    {quirofanosProgramados.map((q) => (
                                        <SelectItem
                                            key={q.id}
                                            value={String(q.id)}
                                        >
                                            {q.nombre}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                        </Field>
                        <Button
                            type="button"
                            variant="outline"
                            onClick={exportarProgramadosExcel}
                            disabled={
                                programadosFiltrados.length === 0 ||
                                programadosExportando
                            }
                            title="Descargar en Excel lo que muestra la grilla"
                            className="gap-2 text-green-700 disabled:opacity-40 dark:text-green-400"
                        >
                            {programadosExportando ? (
                                <LoaderCircle className="size-4 animate-spin" />
                            ) : (
                                <FileSpreadsheet className="size-4" />
                            )}
                            Exportar a Excel
                        </Button>
                    </div>

                    {programadosError && (
                        <div className="rounded-lg border border-red-200 bg-red-50 px-3 py-2 text-sm text-red-700 dark:border-red-900 dark:bg-red-950 dark:text-red-300">
                            {programadosError}
                        </div>
                    )}

                    {programadosOk && (
                        <div className="rounded-lg border border-green-200 bg-green-50 px-3 py-2 text-sm text-green-700 dark:border-green-900 dark:bg-green-950 dark:text-green-300">
                            {programadosOk}
                        </div>
                    )}

                    <div className="max-h-[65vh] overflow-auto rounded-lg border">
                        <table className="w-full min-w-[1000px] text-sm">
                            <thead className="sticky top-0 z-10 bg-muted/80 backdrop-blur">
                                <tr className="text-left text-[11px] font-semibold tracking-wide text-muted-foreground uppercase">
                                    {(
                                        [
                                            ['codrad', 'N° Caso'],
                                            ['paciente', 'Paciente'],
                                            ['documento', 'Identificación'],
                                            ['telefonos', 'Teléfono'],
                                            ['especialidad', 'Especialidad'],
                                            ['medico', 'Médico'],
                                            [
                                                'especialista',
                                                'Especialista Médico',
                                            ],
                                            [
                                                'fechaProgramacion',
                                                'Fecha y Hora Prog.',
                                            ],
                                            ['quirofano', 'Quirófano'],
                                            ['paquete', 'Paquete'],
                                            // Las firmas van pegadas al
                                            // paquete: es el PDF donde quedan.
                                            // Solo salen las que el rol tenga
                                            // asignadas en el Gestor.
                                            ...firmasVisibles.map(
                                                (f) =>
                                                    [f.col, f.columna] as [
                                                        ColProgramados,
                                                        string,
                                                    ],
                                            ),
                                            ['cotizacion', 'Cotización'],
                                            [
                                                'observaciones',
                                                'Observaciones Prg',
                                            ],
                                        ] as [ColProgramados, string][]
                                    ).map(([col, titulo]) => (
                                        <ThOrdenable
                                            key={col}
                                            col={col}
                                            orden={programadosOrden}
                                            onOrdenar={ordenarProgramados}
                                        >
                                            {titulo}
                                        </ThOrdenable>
                                    ))}
                                    {hayAccionesProgramados && (
                                        <th className="px-3 py-2 text-center">
                                            Acciones
                                        </th>
                                    )}
                                </tr>
                            </thead>
                            <tbody className="divide-y">
                                {programadosLoading && (
                                    <tr>
                                        <td
                                            colSpan={columnasProgramados}
                                            className="px-3 py-8 text-center text-muted-foreground"
                                        >
                                            <LoaderCircle className="mx-auto size-5 animate-spin" />
                                        </td>
                                    </tr>
                                )}
                                {!programadosLoading &&
                                    programadosFiltrados.length === 0 && (
                                        <tr>
                                            <td
                                                colSpan={columnasProgramados}
                                                className="px-3 py-8 text-center text-muted-foreground"
                                            >
                                                {programadosRows.length === 0
                                                    ? 'No hay radicaciones programadas.'
                                                    : periodoProgramadosInvertido
                                                      ? 'La fecha inicial programados es posterior a la fecha final programados.'
                                                      : 'Ningún registro coincide con el filtro.'}
                                            </td>
                                        </tr>
                                    )}
                                {!programadosLoading &&
                                    programadosOrdenados.map((r) => (
                                        <tr
                                            key={r.id}
                                            className={`align-top hover:bg-muted/40 ${claseFilaAmbito(r.ambito)}`}
                                        >
                                            <td className="px-3 py-2 font-semibold text-foreground">
                                                <div className="flex flex-col items-start gap-1">
                                                    #{r.codrad}
                                                    {r.ambito ===
                                                        'hospitalario' && (
                                                        <AmbitoBadge
                                                            ambito={r.ambito}
                                                        />
                                                    )}
                                                </div>
                                            </td>
                                            <td className="px-3 py-2">
                                                {r.paciente}
                                            </td>
                                            <td className="px-3 py-2">
                                                {r.documento}
                                            </td>
                                            <td className="px-3 py-2 whitespace-nowrap">
                                                {r.telefonos}
                                            </td>
                                            <td className="px-3 py-2">
                                                {r.especialidad}
                                            </td>
                                            <td className="px-3 py-2">
                                                {r.medico}
                                            </td>
                                            <td className="px-3 py-2">
                                                {r.especialista}
                                            </td>
                                            <td className="px-3 py-2 whitespace-nowrap">
                                                {r.fechaProgramacion ?? '—'}
                                            </td>
                                            <td className="px-3 py-2">
                                                {r.quirofano}
                                            </td>
                                            <td className="px-3 py-2">
                                                {r.paqueteUrl ? (
                                                    <a
                                                        href={r.paqueteUrl}
                                                        target="_blank"
                                                        rel="noreferrer"
                                                        className="inline-flex items-center gap-1 text-[#2d3e83] hover:underline dark:text-white"
                                                    >
                                                        <FileText className="size-4" />
                                                        Ver PDF
                                                    </a>
                                                ) : (
                                                    '—'
                                                )}
                                            </td>
                                            {firmasVisibles.map(
                                                ({ tipo, quien }) => (
                                                    <td
                                                        key={tipo}
                                                        className="px-3 py-2"
                                                    >
                                                        <CeldaFirma
                                                            firma={
                                                                r.firmas?.[tipo]
                                                            }
                                                            hayPaquete={
                                                                r.paqueteUrl !==
                                                                null
                                                            }
                                                            quien={quien}
                                                            onFirmar={() =>
                                                                abrirFirma(
                                                                    r,
                                                                    tipo,
                                                                )
                                                            }
                                                        />
                                                    </td>
                                                ),
                                            )}
                                            <td className="px-3 py-2">
                                                {r.cotizaciones.length === 0
                                                    ? '—'
                                                    : r.cotizaciones.map(
                                                          (c) => (
                                                              <a
                                                                  key={c.id}
                                                                  href={c.url}
                                                                  target="_blank"
                                                                  rel="noreferrer"
                                                                  title={
                                                                      c.tercero
                                                                  }
                                                                  className="mb-1 flex items-center gap-1 text-[#2d3e83] hover:underline dark:text-white"
                                                              >
                                                                  <FileText className="size-4 shrink-0" />
                                                                  <span className="truncate">
                                                                      {c.tercero ||
                                                                          'Ver PDF'}
                                                                  </span>
                                                              </a>
                                                          ),
                                                      )}
                                            </td>
                                            <td className="px-3 py-2 text-muted-foreground">
                                                {r.observaciones ? (
                                                    <button
                                                        type="button"
                                                        onClick={() =>
                                                            alternarProgObs(
                                                                r.id,
                                                            )
                                                        }
                                                        aria-expanded={progObsAbiertas.has(
                                                            r.id,
                                                        )}
                                                        title={
                                                            progObsAbiertas.has(
                                                                r.id,
                                                            )
                                                                ? 'Clic para recoger las observaciones'
                                                                : 'Clic para ver las observaciones completas'
                                                        }
                                                        className="flex w-48 items-start gap-1 text-left hover:text-foreground"
                                                    >
                                                        <span
                                                            className={
                                                                progObsAbiertas.has(
                                                                    r.id,
                                                                )
                                                                    ? 'min-w-0 break-words whitespace-pre-wrap text-foreground'
                                                                    : 'line-clamp-1 min-w-0 break-words'
                                                            }
                                                        >
                                                            {r.observaciones}
                                                        </span>
                                                        <ChevronDown
                                                            className={`mt-0.5 size-3.5 shrink-0 transition-transform ${progObsAbiertas.has(r.id) ? 'rotate-180' : ''}`}
                                                        />
                                                    </button>
                                                ) : (
                                                    '—'
                                                )}
                                            </td>
                                            {hayAccionesProgramados && (
                                                <td className="px-3 py-2">
                                                    <div className="flex items-center justify-center gap-1">
                                                        {puedeVerRadicadoProgramado && (
                                                            <button
                                                                type="button"
                                                                onClick={() =>
                                                                    verRadicadoProgramado(
                                                                        r,
                                                                    )
                                                                }
                                                                title={`Ver el radicado #${r.codrad} en el Historial`}
                                                                className="inline-flex size-8 items-center justify-center rounded-md text-[#2d3e83] transition-colors hover:bg-[#2d3e83]/10 dark:text-white dark:hover:bg-white/10"
                                                            >
                                                                <Eye className="size-4" />
                                                                <span className="sr-only">
                                                                    Ver radicado
                                                                </span>
                                                            </button>
                                                        )}
                                                        {puedeEditarProgramacion && (
                                                            <button
                                                                type="button"
                                                                onClick={() =>
                                                                    abrirEditarProgramacion(
                                                                        r,
                                                                    )
                                                                }
                                                                title="Editar la programación de esta cirugía"
                                                                className="inline-flex size-8 items-center justify-center rounded-md text-amber-600 transition-colors hover:bg-amber-50 dark:text-amber-400 dark:hover:bg-amber-950"
                                                            >
                                                                <Pencil className="size-4" />
                                                                <span className="sr-only">
                                                                    Editar
                                                                    programación
                                                                </span>
                                                            </button>
                                                        )}
                                                        {puedeBorrarProgramacion && (
                                                            <button
                                                                type="button"
                                                                onClick={() => {
                                                                    setProgBorrarError(
                                                                        null,
                                                                    );
                                                                    setProgBorrarRow(
                                                                        r,
                                                                    );
                                                                }}
                                                                title="Eliminar esta programación"
                                                                className="inline-flex size-8 items-center justify-center rounded-md text-red-600 transition-colors hover:bg-red-50 dark:hover:bg-red-950"
                                                            >
                                                                <Trash2 className="size-4" />
                                                                <span className="sr-only">
                                                                    Borrar
                                                                    programación
                                                                </span>
                                                            </button>
                                                        )}
                                                    </div>
                                                </td>
                                            )}
                                        </tr>
                                    ))}
                            </tbody>
                        </table>
                    </div>

                    <DialogFooter>
                        <span className="mr-auto self-center text-xs text-muted-foreground">
                            {programadosFiltrados.length}
                            {hayFiltroProgramados
                                ? ` de ${programadosRows.length}`
                                : ''}{' '}
                            programación
                            {programadosFiltrados.length === 1 ? '' : 'es'}
                        </span>
                        <Button
                            type="button"
                            variant="outline"
                            onClick={() => setProgramadosOpen(false)}
                        >
                            Cerrar
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            {/* Firma del consentimiento informado (columnas Firma Anestesia y
                Firma Prof). Se muestra el QR; quien firma lo escanea con su
                celular, firma allí y esta pantalla se entera sola. */}
            <Dialog
                open={firmaRow !== null}
                onOpenChange={(abierto) => {
                    if (!abierto) setFirmaRow(null);
                }}
            >
                <DialogContent
                    className={
                        // Señalar sobre la página necesita ver el documento;
                        // el QR solo, no.
                        firmaPidePagina
                            ? 'max-h-[92vh] overflow-y-auto sm:max-w-3xl'
                            : 'sm:max-w-md'
                    }
                >
                    <DialogHeader>
                        <DialogTitle className="flex items-center gap-2">
                            <QrCode className="size-5 text-[#2d3e83] dark:text-white" />
                            {FIRMAS.find((f) => f.tipo === firmaTipo)?.columna}{' '}
                            — Caso #{firmaRow?.codrad}
                        </DialogTitle>
                        <DialogDescription>
                            {firmaRow?.paciente}
                            {firmaRow?.documento
                                ? ` — ${firmaRow.documento}`
                                : ''}
                        </DialogDescription>
                    </DialogHeader>

                    {firmaCargando && (
                        <div className="flex items-center justify-center py-10">
                            <LoaderCircle className="size-6 animate-spin text-muted-foreground" />
                        </div>
                    )}

                    {firmaEstampando && (
                        <div className="flex flex-col items-center gap-2 py-8 text-sm text-muted-foreground">
                            <LoaderCircle className="size-6 animate-spin" />
                            <span>{firmaEstampando}</span>
                            <span className="text-xs">
                                No cierre esta ventana hasta que termine.
                            </span>
                        </div>
                    )}

                    {!firmaCargando && !firmaEstampando && firmaError && (
                        <p className="rounded-lg border border-red-200 bg-red-50 px-3 py-2 text-sm text-red-700 dark:border-red-900 dark:bg-red-950 dark:text-red-300">
                            {firmaError}
                        </p>
                    )}

                    {/* El paquete vino escaneado: son imágenes, sin texto
                        donde encontrar el bloque de firma, así que se señala
                        sobre la hoja. Así llega la mayoría de los paquetes,
                        de modo que esto va como la indicación que es y no
                        como un error. */}
                    {!firmaCargando && !firmaEstampando && firmaPidePagina && (
                        <div className="space-y-3">
                            <p className="rounded-lg border border-[#2d3e83]/30 bg-[#2d3e83]/5 px-3 py-2 text-sm dark:border-white/20 dark:bg-white/5">
                                {firmaAviso ??
                                    'Busque en el paquete la hoja del consentimiento y señale sobre ella dónde van el nombre, el documento y la firma.'}
                            </p>

                            {firmaRow && firmaRow.paqueteUrl && (
                                <div className="space-y-2">
                                    <Suspense
                                        fallback={
                                            <div className="flex justify-center py-8">
                                                <LoaderCircle className="size-6 animate-spin text-muted-foreground" />
                                            </div>
                                        }
                                    >
                                        <UbicadorFirmaPdf
                                            // Dónde abrir el visor: la
                                            // página que señaló la última
                                            // vez quien hizo esto, o la
                                            // aproximada del formato. Es
                                            // solo el punto de partida; el
                                            // usuario navega a su gusto.
                                            paginaInicial={firmaPaginaSugerida}
                                            url={firmaRow.paqueteUrl}
                                            onListo={(ubicacion) =>
                                                pedirTurnoFirma(
                                                    firmaRow,
                                                    firmaTipo,
                                                    { ubicacion },
                                                )
                                            }
                                        />
                                    </Suspense>

                                    <details className="text-xs text-muted-foreground">
                                        <summary className="cursor-pointer">
                                            ¿Prefiere solo indicar la página?
                                        </summary>
                                        <div className="mt-2 space-y-2">
                                            <p>
                                                La firma irá en un recuadro al
                                                pie de la página que indique,
                                                con sus propios rótulos, en
                                                lugar de ir en los espacios del
                                                formato.
                                            </p>
                                            <div className="flex items-end gap-2">
                                                <Field
                                                    label={`Página${
                                                        firmaPaginasPaquete > 0
                                                            ? ` (1 a ${firmaPaginasPaquete})`
                                                            : ''
                                                    }`}
                                                    className="w-32"
                                                >
                                                    <Input
                                                        type="number"
                                                        min={1}
                                                        max={
                                                            firmaPaginasPaquete ||
                                                            undefined
                                                        }
                                                        value={firmaPagina}
                                                        onChange={(e) =>
                                                            setFirmaPagina(
                                                                e.target.value,
                                                            )
                                                        }
                                                        placeholder="N°"
                                                    />
                                                </Field>
                                                <Button
                                                    type="button"
                                                    variant="outline"
                                                    onClick={() =>
                                                        pedirTurnoFirma(
                                                            firmaRow,
                                                            firmaTipo,
                                                            {
                                                                pagina_manual:
                                                                    Number(
                                                                        firmaPagina,
                                                                    ),
                                                            },
                                                        )
                                                    }
                                                    disabled={
                                                        Number(firmaPagina) <
                                                            1 ||
                                                        (firmaPaginasPaquete >
                                                            0 &&
                                                            Number(
                                                                firmaPagina,
                                                            ) >
                                                                firmaPaginasPaquete)
                                                    }
                                                    className="gap-2"
                                                >
                                                    <QrCode className="size-4" />
                                                    Generar QR
                                                </Button>
                                            </div>
                                        </div>
                                    </details>
                                </div>
                            )}
                        </div>
                    )}

                    {!firmaCargando &&
                        !firmaEstampando &&
                        !firmaError &&
                        firmaHecha && (
                            <div className="space-y-2 rounded-lg border border-green-200 bg-green-50 px-3 py-3 text-sm text-green-800 dark:border-green-900 dark:bg-green-950 dark:text-green-300">
                                <p className="flex items-center gap-2 font-semibold">
                                    <CheckCircle2 className="size-5" />
                                    El consentimiento quedó firmado.
                                </p>
                                <p>
                                    {firmaHecha.nombre}
                                    {firmaHecha.documento
                                        ? ` — C.C. ${firmaHecha.documento}`
                                        : ''}
                                </p>
                                {firmaHecha.firmadoAt && (
                                    <p>El {firmaHecha.firmadoAt}</p>
                                )}
                                <p>
                                    La firma ya quedó dentro del PDF del
                                    paquete.
                                </p>
                                {/* El enlace es el que devolvió el servidor
                                    al recibir el paquete firmado: lleva la
                                    versión de ese archivo, de modo que abre
                                    el PDF de ahora y no la copia que el
                                    navegador tuviera guardada. */}
                                {(firmaPaqueteUrl ?? firmaRow?.paqueteUrl) && (
                                    <a
                                        href={
                                            (firmaPaqueteUrl ??
                                                firmaRow?.paqueteUrl) as string
                                        }
                                        target="_blank"
                                        rel="noreferrer"
                                        className="inline-flex items-center gap-1 font-medium underline underline-offset-2"
                                    >
                                        <FileText className="size-4" />
                                        Ver el PDF firmado
                                    </a>
                                )}
                            </div>
                        )}

                    {!firmaCargando &&
                        !firmaEstampando &&
                        !firmaError &&
                        !firmaHecha &&
                        firmaQr && (
                            <div className="space-y-3">
                                <p className="text-sm text-muted-foreground">
                                    Muéstrele este código al{' '}
                                    {
                                        FIRMAS.find((f) => f.tipo === firmaTipo)
                                            ?.quien
                                    }
                                    . Al escanearlo con la cámara del celular
                                    podrá escribir su nombre, su documento y
                                    firmar con el dedo. Si está a su lado, «Ir»
                                    abre esa misma página en esta pantalla.
                                </p>

                                <div className="flex justify-center">
                                    <img
                                        src={firmaQr}
                                        alt="Código QR para firmar el consentimiento"
                                        className="size-56 rounded-lg border bg-white p-2"
                                    />
                                </div>

                                <div className="space-y-1">
                                    <div className="flex items-center gap-2">
                                        <Input
                                            ref={campoEnlaceFirma}
                                            readOnly
                                            value={firmaUrl ?? ''}
                                            onFocus={(e) =>
                                                e.currentTarget.select()
                                            }
                                            className="text-xs"
                                            title="Enlace que abre el QR, por si prefiere enviarlo"
                                        />
                                        <Button
                                            type="button"
                                            variant="outline"
                                            onClick={copiarEnlaceFirma}
                                            title="Copiar el enlace para enviarlo por WhatsApp o correo"
                                        >
                                            {firmaCopia === 'copiado'
                                                ? 'Copiado'
                                                : 'Copiar'}
                                        </Button>
                                        {/* La tercera manera de llegar al
                                            formulario, para cuando quien firma
                                            está al lado: ni escanear ni
                                            mandarle el enlace, se abre aquí
                                            mismo y firma con el ratón. Va en
                                            pestaña aparte a propósito: este
                                            modal se queda esperando la firma
                                            y la estampa en cuanto llega. */}
                                        <Button
                                            asChild
                                            variant="outline"
                                            title="Abrir aquí mismo la página donde se firma, en otra pestaña"
                                        >
                                            <a
                                                href={firmaUrl ?? '#'}
                                                target="_blank"
                                                rel="noreferrer"
                                            >
                                                <ExternalLink className="size-4" />
                                                Ir
                                            </a>
                                        </Button>
                                    </div>

                                    {firmaCopia === 'manual' && (
                                        <p className="text-xs text-amber-700 dark:text-amber-500">
                                            El navegador no dejó copiarlo solo.
                                            El enlace quedó seleccionado aquí
                                            arriba: cópielo con Ctrl+C.
                                        </p>
                                    )}
                                </div>

                                <p className="flex items-center gap-2 text-xs text-muted-foreground">
                                    <LoaderCircle className="size-3.5 animate-spin" />
                                    Esperando la firma…
                                    {firmaExpira
                                        ? ` El enlace vence el ${firmaExpira}.`
                                        : ''}
                                </p>

                                {/* Lo señalado se guarda y se reutiliza; si
                                    quedó en el renglón equivocado, aquí se
                                    corrige sin borrar la programación. */}
                                {firmaRow?.paqueteUrl && (
                                    <button
                                        type="button"
                                        onClick={reubicarFirma}
                                        className="text-xs text-[#2d3e83] underline underline-offset-2 hover:no-underline dark:text-white"
                                    >
                                        ¿La firma quedó en el lugar equivocado?
                                        Señalar de nuevo dónde va
                                    </button>
                                )}
                            </div>
                        )}

                    <DialogFooter className="gap-2 sm:justify-between">
                        {!firmaCargando &&
                            !firmaEstampando &&
                            !firmaHecha &&
                            firmaRow && (
                                <Button
                                    type="button"
                                    variant="outline"
                                    onClick={() =>
                                        // Sin indicar dónde: el servidor reutiliza
                                        // la ubicación que ya se guardó para este
                                        // caso, señalada o encontrada en el texto.
                                        pedirTurnoFirma(firmaRow, firmaTipo, {})
                                    }
                                    title="Generar un código nuevo y anular el anterior"
                                    className="gap-2"
                                >
                                    <RefreshCw className="size-4" />
                                    Generar otro código
                                </Button>
                            )}
                        <Button
                            type="button"
                            variant="outline"
                            onClick={() => setFirmaRow(null)}
                        >
                            Cerrar
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            {/* Editar una programación desde la grilla "Ver programados". Solo
                los tres campos de la cirugía programada: el caso se modifica
                desde el Historial, no desde aquí. */}
            <Dialog open={progEditOpen} onOpenChange={setProgEditOpen}>
                <DialogContent className="sm:max-w-lg">
                    <DialogHeader>
                        <DialogTitle className="flex items-center gap-2">
                            <Pencil className="size-5 text-[#2d3e83] dark:text-white" />
                            Editar programación — Caso #{progEditRow?.codrad}
                        </DialogTitle>
                        <DialogDescription>
                            {progEditRow?.paciente}
                            {progEditRow?.documento
                                ? ` — ${progEditRow.documento}`
                                : ''}
                        </DialogDescription>
                    </DialogHeader>

                    <div className="grid gap-4">
                        <Field label="Fecha y Hora de Programación">
                            <Input
                                type="datetime-local"
                                value={progEdit.fecha_programacion}
                                onChange={(e) =>
                                    setProgEdit((prev) => ({
                                        ...prev,
                                        fecha_programacion: e.target.value,
                                    }))
                                }
                            />
                        </Field>
                        <Field label="Especialista Médico">
                            <Select
                                value={progEdit.especialista_medico_id}
                                onValueChange={(v) =>
                                    setProgEdit((prev) => ({
                                        ...prev,
                                        especialista_medico_id: v,
                                    }))
                                }
                            >
                                <SelectTrigger>
                                    <SelectValue placeholder="Seleccione…" />
                                </SelectTrigger>
                                <SelectContent>
                                    {medicosList.length === 0 && (
                                        <div className="px-2 py-1.5 text-xs text-muted-foreground">
                                            No hay médicos registrados.
                                        </div>
                                    )}
                                    {medicosList.map((m) => (
                                        <SelectItem
                                            key={m.id}
                                            value={String(m.id)}
                                        >
                                            {[m.name, m.Apellido1, m.apellido2]
                                                .filter(Boolean)
                                                .join(' ')}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                        </Field>
                        <Field label="Quirófano">
                            <Select
                                value={progEdit.quirofano_id}
                                onValueChange={(v) =>
                                    setProgEdit((prev) => ({
                                        ...prev,
                                        quirofano_id: v,
                                    }))
                                }
                            >
                                <SelectTrigger>
                                    <SelectValue placeholder="Seleccione…" />
                                </SelectTrigger>
                                <SelectContent>
                                    {/* Si el quirófano actual ya está
                                        inactivo, se conserva como opción
                                        para no perderlo al guardar. */}
                                    {progEditRow?.quirofanoId &&
                                        !quirofanos.some(
                                            (q) =>
                                                q.id ===
                                                progEditRow.quirofanoId,
                                        ) && (
                                            <SelectItem
                                                value={String(
                                                    progEditRow.quirofanoId,
                                                )}
                                            >
                                                {progEditRow.quirofano}
                                            </SelectItem>
                                        )}
                                    {quirofanos.map((q) => (
                                        <SelectItem
                                            key={q.id}
                                            value={String(q.id)}
                                        >
                                            {q.nombre}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                        </Field>
                        <ObservacionesCcx
                            label="Observaciones Prg"
                            registrado={progEditRow?.observaciones}
                            value={progEdit.observaciones_prg}
                            onChange={(v) =>
                                setProgEdit((prev) => ({
                                    ...prev,
                                    observaciones_prg: v,
                                }))
                            }
                        />
                    </div>

                    {progEditError && (
                        <p className="text-sm text-red-600">{progEditError}</p>
                    )}

                    <DialogFooter>
                        <Button
                            type="button"
                            variant="outline"
                            onClick={() => setProgEditOpen(false)}
                        >
                            Cancelar
                        </Button>
                        <Button
                            type="button"
                            onClick={guardarProgramacion}
                            disabled={progEditSaving}
                            className="gap-2"
                        >
                            {progEditSaving ? (
                                <LoaderCircle className="size-4 animate-spin" />
                            ) : (
                                <Save className="size-4" />
                            )}
                            Guardar cambios
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            {/* Alerta al repetir una programación, desde cualquier formulario. */}
            <Dialog
                open={alertaProgramacion !== null}
                onOpenChange={(open) => {
                    if (!open) setAlertaProgramacion(null);
                }}
            >
                <DialogContent className="sm:max-w-md">
                    <DialogHeader>
                        <DialogTitle className="flex items-center gap-2 text-red-600">
                            <AlertTriangle className="size-5" />
                            Radicación existente o programada
                        </DialogTitle>
                        <DialogDescription>
                            {alertaProgramacion}
                        </DialogDescription>
                    </DialogHeader>
                    <DialogFooter>
                        <Button
                            type="button"
                            onClick={() => setAlertaProgramacion(null)}
                        >
                            Entendido
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            {/* Borrar una programación desde la grilla "Ver programados". */}
            <Dialog
                open={progBorrarRow !== null}
                onOpenChange={(open) => {
                    if (!open) setProgBorrarRow(null);
                }}
            >
                <DialogContent className="sm:max-w-md">
                    <DialogHeader>
                        <DialogTitle>Eliminar programación</DialogTitle>
                        <DialogDescription>
                            Esta acción no se puede deshacer. Se eliminará la
                            programación de cirugía del caso{' '}
                            <span className="font-semibold text-foreground">
                                #{progBorrarRow?.codrad}
                            </span>
                            {progBorrarRow?.fechaProgramacion
                                ? ` (${progBorrarRow.fechaProgramacion})`
                                : ''}
                            . El caso y su Estado QX no se modifican. ¿Deseas
                            continuar?
                        </DialogDescription>
                    </DialogHeader>

                    {progBorrarError && (
                        <p className="text-sm text-red-600">
                            {progBorrarError}
                        </p>
                    )}

                    <DialogFooter>
                        <Button
                            type="button"
                            variant="outline"
                            onClick={() => setProgBorrarRow(null)}
                        >
                            Cancelar
                        </Button>
                        <Button
                            type="button"
                            variant="destructive"
                            onClick={borrarProgramacion}
                            disabled={progBorrando}
                            className="gap-2"
                        >
                            {progBorrando && (
                                <LoaderCircle className="size-4 animate-spin" />
                            )}
                            Eliminar
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            {/* Diálogo Modificar Radicado */}
            <Dialog open={modifOpen} onOpenChange={setModifOpen}>
                <DialogContent className="max-h-[90vh] overflow-y-auto sm:max-w-2xl">
                    <DialogHeader>
                        <DialogTitle>
                            Modificar Radicado — Caso #{caso?.codrad}
                        </DialogTitle>
                        <DialogDescription>
                            Corrige los datos principales del radicado. Los
                            cambios se guardan directamente sobre el caso.
                        </DialogDescription>
                    </DialogHeader>

                    {modifError && (
                        <div className="flex items-center gap-2 rounded-lg border border-red-200 bg-red-50 px-3 py-2 text-sm text-red-800 dark:border-red-900 dark:bg-red-950 dark:text-red-200">
                            <X className="size-4" />
                            {modifError}
                        </div>
                    )}

                    <div className="grid gap-4 sm:grid-cols-2">
                        {/* Servicio asignado: los activos de la sede del
                            caso. Si el caso tiene uno ya desactivado, se
                            ofrece también para poder conservarlo. */}
                        <div className="grid gap-2 sm:col-span-2">
                            <Label>Servicio Asignado *</Label>
                            <Select
                                value={modif.codservicio}
                                onValueChange={(v) =>
                                    setModifField('codservicio', v)
                                }
                            >
                                <SelectTrigger>
                                    <SelectValue placeholder="Seleccione…" />
                                </SelectTrigger>
                                <SelectContent>
                                    {servicios.length === 0 &&
                                        !caso?.servicioInactivo && (
                                            <div className="px-2 py-1.5 text-xs text-muted-foreground">
                                                No hay servicios activos en esta
                                                sede. Créelos en Gestión
                                                Servicios.
                                            </div>
                                        )}
                                    {caso?.servicioInactivo &&
                                        caso.codservicio && (
                                            <SelectItem
                                                value={caso.codservicio}
                                            >
                                                {caso.servicio} (inactivo)
                                            </SelectItem>
                                        )}
                                    {servicios.map((s) => (
                                        <SelectItem
                                            key={s.codigo}
                                            value={String(s.codigo)}
                                        >
                                            {s.nombre}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                            {caso && !caso.codservicio && (
                                <p className="text-xs text-amber-600 dark:text-amber-400">
                                    Esta radicación no tiene servicio asignado:
                                    escójalo para poder guardar.
                                </p>
                            )}
                        </div>
                        {/* Especialidad: cualquiera de las registradas. Se
                            guarda el código espcodser que usa el caso. */}
                        <div className="grid gap-2 sm:col-span-2">
                            <Label>Especialidad *</Label>
                            <Select
                                value={modif.Codesp}
                                onValueChange={(v) =>
                                    setModifField('Codesp', v)
                                }
                            >
                                <SelectTrigger>
                                    <SelectValue placeholder="Seleccione…" />
                                </SelectTrigger>
                                <SelectContent>
                                    {especialidadesList.filter(
                                        (e) => e.espcodser,
                                    ).length === 0 && (
                                        <div className="px-2 py-1.5 text-xs text-muted-foreground">
                                            No hay especialidades registradas.
                                        </div>
                                    )}
                                    {especialidadesList
                                        .filter((e) => e.espcodser)
                                        .map((e) => (
                                            <SelectItem
                                                key={e.id}
                                                value={String(e.espcodser)}
                                            >
                                                {e.espcodser} — {e.Nombre}
                                            </SelectItem>
                                        ))}
                                </SelectContent>
                            </Select>
                            {caso && !caso.Codesp && (
                                <p className="text-xs text-amber-600 dark:text-amber-400">
                                    Esta radicación no tiene especialidad:
                                    escójala para poder guardar.
                                </p>
                            )}
                        </div>
                        {/* EPS del paciente: si se cambió de EPS, se corrige
                            aquí y se guarda en el paciente. Al cambiarla se
                            cargan los convenios de la nueva EPS. */}
                        <div className="grid gap-2 sm:col-span-2">
                            <Label>EPS</Label>
                            <Select
                                value={modif.eps || undefined}
                                onValueChange={cambiarEpsModif}
                            >
                                <SelectTrigger>
                                    <SelectValue placeholder="Seleccione…" />
                                </SelectTrigger>
                                <SelectContent>
                                    {(modif.eps &&
                                    !epsOpciones.includes(modif.eps)
                                        ? [modif.eps, ...epsOpciones]
                                        : epsOpciones
                                    ).map((nombre) => (
                                        <SelectItem key={nombre} value={nombre}>
                                            {nombre}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                            {caso && modif.eps !== (caso.eps ?? '') && (
                                <p className="text-xs text-amber-600 dark:text-amber-400">
                                    La EPS del paciente cambiará de{' '}
                                    {caso.eps || '—'} a {modif.eps} al guardar.
                                    Revise el convenio.
                                </p>
                            )}
                        </div>
                        {/* Convenio: los activos de la EPS del paciente. Si
                            el caso tiene uno que ya no está entre ellos, se
                            ofrece también para poder conservarlo. */}
                        <div className="grid gap-4 sm:col-span-2 sm:grid-cols-[1fr_12rem]">
                            <div className="grid min-w-0 gap-2">
                                {/* Opcional en una radicación hospitalaria. */}
                                <Label>
                                    {caso?.ambito === 'hospitalario'
                                        ? 'Convenio'
                                        : 'Convenio *'}
                                </Label>
                                <Select
                                    value={modif.convenio}
                                    onValueChange={(v) =>
                                        setModifField('convenio', v)
                                    }
                                    disabled={
                                        modifConveniosLoading ||
                                        modifConvenios.length === 0
                                    }
                                >
                                    <SelectTrigger>
                                        <SelectValue
                                            placeholder={
                                                modifConveniosLoading
                                                    ? 'Cargando convenios…'
                                                    : modifConvenios.length ===
                                                        0
                                                      ? 'La EPS no tiene convenios'
                                                      : 'Seleccione…'
                                            }
                                        />
                                    </SelectTrigger>
                                    <SelectContent>
                                        {modifConvenios.map((c) => (
                                            <SelectItem
                                                key={c.id}
                                                value={c.nit_Convenio}
                                            >
                                                {[
                                                    c.nombre,
                                                    c.regimen,
                                                    c.tarifa
                                                        ? `Tarifa ${c.tarifa}`
                                                        : '',
                                                ]
                                                    .filter(Boolean)
                                                    .join(' · ')}
                                            </SelectItem>
                                        ))}
                                    </SelectContent>
                                </Select>
                            </div>
                            {/* NIT del convenio escogido: solo informativo. */}
                            <div className="grid gap-2">
                                <Label>NIT Convenio</Label>
                                <Input
                                    value={modif.convenio || '—'}
                                    readOnly
                                    tabIndex={-1}
                                    className="bg-muted/40"
                                />
                            </div>
                        </div>
                        <div className="grid gap-2">
                            <Label>Médico *</Label>
                            <Select
                                value={modif.codMed}
                                onValueChange={(v) =>
                                    setModifField('codMed', v)
                                }
                            >
                                <SelectTrigger>
                                    <SelectValue placeholder="Seleccione…" />
                                </SelectTrigger>
                                <SelectContent>
                                    {medicosList.map((m) => (
                                        <SelectItem
                                            key={m.id}
                                            value={String(m.id)}
                                        >
                                            {[m.name, m.Apellido1, m.apellido2]
                                                .filter(Boolean)
                                                .join(' ')}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                        </div>
                        <div className="grid gap-2">
                            <Label>Estado Actual *</Label>
                            <Select
                                value={modif.estRad}
                                onValueChange={(v) =>
                                    setModifField('estRad', v)
                                }
                            >
                                <SelectTrigger>
                                    <SelectValue placeholder="Seleccione…" />
                                </SelectTrigger>
                                <SelectContent>
                                    {estados.map((s) => (
                                        <SelectItem
                                            key={s.id}
                                            value={String(s.id)}
                                        >
                                            {s.Nombre}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                        </div>
                        {/* Entrega al Servicio y Fecha Recibido Serv no se
                            muestran aquí: son fechas de trazabilidad (cuándo
                            se entregó la radicación y cuándo la recibió el
                            servicio) y no se pueden corregir desde ningún
                            lado. Las sella sola la radicación cuando su Estado
                            Actual pasa a uno que lleve la palabra "Entregado"
                            o la palabra "Recibido". */}
                        <div className="grid gap-2">
                            <Label>Fecha Autorización *</Label>
                            <Input
                                type="date"
                                value={modif.fecAutorizacion}
                                onChange={(e) =>
                                    setModifField(
                                        'fecAutorizacion',
                                        e.target.value,
                                    )
                                }
                            />
                        </div>
                        <div className="grid gap-2">
                            <Label>Fecha Vencimiento Autorización *</Label>
                            <Input
                                type="date"
                                value={modif.fechavenautorizacion}
                                onChange={(e) =>
                                    setModifField(
                                        'fechavenautorizacion',
                                        e.target.value,
                                    )
                                }
                            />
                        </div>
                        <div className="grid gap-2 sm:col-span-2">
                            <Label>Copago</Label>
                            <div className="flex items-center gap-3">
                                <label className="flex h-9 cursor-pointer items-center gap-2 text-sm">
                                    <Checkbox
                                        checked={modif.copago}
                                        onCheckedChange={(v) => {
                                            const marcado = v === true;
                                            setModif((prev) => ({
                                                ...prev,
                                                copago: marcado,
                                                valor_copago: marcado
                                                    ? prev.valor_copago
                                                    : '',
                                            }));
                                        }}
                                    />
                                    <span className="text-foreground">
                                        Aplica
                                    </span>
                                </label>
                                {modif.copago && (
                                    <Input
                                        type="number"
                                        min="0"
                                        step="0.01"
                                        value={modif.valor_copago}
                                        onChange={(e) =>
                                            setModifField(
                                                'valor_copago',
                                                e.target.value,
                                            )
                                        }
                                        placeholder="Valor"
                                        className="flex-1"
                                    />
                                )}
                            </div>
                        </div>
                        <div className="grid gap-2 sm:col-span-2">
                            <Label>Paquete (PDF, máx. {paqueteMaxMb} MB)</Label>
                            <Input
                                type="file"
                                accept="application/pdf"
                                onChange={(e) => {
                                    const archivo = paqueteValido(
                                        e.target,
                                        setModifError,
                                    );
                                    if (archivo !== undefined) {
                                        setModifError(null);
                                    }
                                    setModif((prev) => ({
                                        ...prev,
                                        paquete: archivo ?? null,
                                    }));
                                }}
                                className="cursor-pointer file:mr-2 file:cursor-pointer file:rounded file:border-0 file:bg-muted file:px-2 file:py-0.5 file:text-xs"
                            />
                            <span className="text-xs text-muted-foreground">
                                {modif.paquete ? (
                                    <>
                                        Se reemplazará por: {modif.paquete.name}
                                    </>
                                ) : caso?.paqueteUrl ? (
                                    <>
                                        Actual:{' '}
                                        <a
                                            href={caso.paqueteUrl}
                                            target="_blank"
                                            rel="noreferrer"
                                            className="underline"
                                        >
                                            {caso.paquete}
                                        </a>
                                        . Sube uno nuevo solo si quieres
                                        reemplazarlo.
                                    </>
                                ) : (
                                    'Sin archivo adjunto.'
                                )}
                            </span>
                        </div>
                        <ObservacionesCcx
                            label="OB TFX"
                            className="sm:col-span-2"
                            registrado={caso?.ObservacionTFX}
                            value={modif.ObservacionTFX}
                            onChange={(v) => setModifField('ObservacionTFX', v)}
                        />
                    </div>

                    {/* Códigos CUPS del radicado */}
                    <div className="grid gap-2 rounded-lg border bg-muted/20 p-3">
                        <Label>Códigos CUPS y autorizaciones *</Label>
                        {modif.procedimientos.map((p, i) => (
                            <div
                                key={i}
                                className="flex flex-col gap-2 sm:flex-row sm:items-center"
                            >
                                <CupsCombobox
                                    selectedLabel={
                                        cupsDe(p.cusv_id)?.CodCupsHuv ??
                                        (p.cusv_id ? cupsNombre(p.cusv_id) : '')
                                    }
                                    onSelect={(c) => {
                                        setCupsCatalogo((prev) => ({
                                            ...prev,
                                            [String(c.id)]: c,
                                        }));
                                        setModifProc(
                                            i,
                                            'cusv_id',
                                            String(c.id),
                                        );
                                    }}
                                />
                                <Input
                                    value={cupsNombre(p.cusv_id)}
                                    readOnly
                                    placeholder="Descripción del procedimiento"
                                    className="flex-1 bg-muted/40"
                                />
                                <Input
                                    value={p.N_Autorizacion}
                                    onChange={(e) =>
                                        setModifProc(
                                            i,
                                            'N_Autorizacion',
                                            e.target.value,
                                        )
                                    }
                                    maxLength={20}
                                    placeholder="N° Autorización EPS"
                                    className="sm:w-44"
                                />
                                <Button
                                    type="button"
                                    variant="destructive"
                                    size="icon"
                                    className="shrink-0"
                                    title="Quitar"
                                    disabled={modif.procedimientos.length === 1}
                                    onClick={() => removeModifProc(i)}
                                >
                                    <X className="size-4" />
                                </Button>
                            </div>
                        ))}
                        <Button
                            type="button"
                            variant="outline"
                            size="sm"
                            className="w-fit gap-1"
                            onClick={addModifProc}
                        >
                            <Plus className="size-4" />
                            Agregar otro CUPS
                        </Button>
                    </div>

                    <DialogFooter>
                        <Button
                            type="button"
                            variant="outline"
                            onClick={() => setModifOpen(false)}
                        >
                            Cancelar
                        </Button>
                        <Button
                            type="button"
                            onClick={guardarRadicado}
                            disabled={modifSaving}
                            className="gap-2"
                            style={{ backgroundColor: BRAND }}
                        >
                            {modifSaving ? (
                                <LoaderCircle className="size-4 animate-spin" />
                            ) : (
                                <Save className="size-4" />
                            )}
                            Guardar cambios
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            {/* Sesión caducada. Se puede cerrar a propósito: si había texto
                escrito sin guardar, esta es la única oportunidad de copiarlo
                antes de volver a entrar. */}
            <Dialog open={sesionExpirada} onOpenChange={setSesionExpirada}>
                <DialogContent className="sm:max-w-md">
                    <DialogHeader>
                        <DialogTitle className="flex items-center gap-2">
                            <Lock className="size-5 text-amber-600 dark:text-amber-400" />
                            Tu sesión expiró
                        </DialogTitle>
                        <DialogDescription>
                            El servidor dejó de reconocer esta sesión, así que
                            las consultas y los guardados ya no llegan. Nada de
                            lo que veas en pantalla se está guardando. Vuelve a
                            iniciar sesión para seguir trabajando; si tenías
                            algo escrito sin guardar, cierra este aviso y
                            cópialo antes de salir.
                        </DialogDescription>
                    </DialogHeader>
                    <DialogFooter>
                        <Button
                            type="button"
                            variant="outline"
                            onClick={() => setSesionExpirada(false)}
                        >
                            Cerrar
                        </Button>
                        <Button
                            type="button"
                            // Recarga completa a propósito: hay que traer una
                            // sesión y un token nuevos, y la página que quedó
                            // en pantalla ya no sirve.
                            onClick={() => {
                                window.location.href = '/login';
                            }}
                            className="gap-2"
                            style={{ backgroundColor: BRAND }}
                        >
                            <Lock className="size-4" />
                            Iniciar sesión
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </AppLayout>
    );
}
