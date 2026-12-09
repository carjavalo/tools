<?php

namespace App\Http\Controllers;

use App\Models\FirmaConsentimiento;
use App\Models\ProgramacionCaso;
use App\Models\RadicarCaso;
use App\Models\TrazabilidadCaso;
use App\Models\User;
use App\Services\UbicadorConsentimiento;
use App\Support\Almacenamiento;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

/**
 * Firma del consentimiento informado desde las grillas "Ver programados".
 *
 * El flujo es el de las columnas Firma Anestesia y Firma Prof: quien atiende la
 * grilla abre un turno de firma (botón "Firmar"), la aplicación muestra un QR,
 * el anestesiólogo o el profesional lo escanea con su celular —o abre el mismo
 * enlace en el computador—, escribe su nombre y documento, dibuja la firma con
 * el dedo o el mouse y la guarda. En ese momento la firma se estampa en la
 * página del paquete PDF que lleva su bloque de consentimiento, de modo que el
 * documento quede firmado sin imprimirlo.
 *
 * El enlace del QR no pide sesión —quien firma no es usuario de la
 * aplicación—, así que su única llave es el token: 64 caracteres al azar, de un
 * solo uso y con vigencia de horas.
 */
class FirmaConsentimientoController extends Controller
{
    /** Tope del PNG de la firma que manda el navegador (bytes del dataURL). */
    private const MAX_FIRMA = 3_000_000;

    public function __construct(private readonly UbicadorConsentimiento $ubicador) {}

    /**
     * Abre (o renueva) el turno de firma de una programación y devuelve el
     * enlace que se vuelve QR.
     *
     * Se vuelve a llamar cuando el usuario quiere repetir la firma: el turno
     * pendiente anterior se da por reemplazado y nace uno nuevo. La firma ya
     * puesta no se toca hasta que la nueva se guarde.
     */
    public function abrir(Request $request, ProgramacionCaso $programacion, string $tipo): JsonResponse
    {
        $tipo = $this->validarTipo($tipo);

        $datos = $request->validate([
            // Página que indica el usuario cuando el consentimiento vino
            // escaneado y no hay texto que buscar. La firma va entonces en un
            // recuadro al pie de esa página.
            'pagina_manual' => ['nullable', 'integer', 'min:1', 'max:2000'],
            // Dónde señaló el usuario, sobre la imagen de la página, que van el
            // nombre, el documento y la firma. Es lo que se usa con los
            // consentimientos escaneados: ahí no hay texto que buscar, pero sí
            // se ve el bloque en pantalla. Las coordenadas vienen en puntos
            // del PDF, con el origen abajo a la izquierda.
            'ubicacion' => ['nullable', 'array'],
            'ubicacion.pagina' => ['required_with:ubicacion', 'integer', 'min:1', 'max:2000'],
            'ubicacion.nombre' => ['required_with:ubicacion', 'array', 'size:2'],
            'ubicacion.documento' => ['required_with:ubicacion', 'array', 'size:2'],
            'ubicacion.firma' => ['required_with:ubicacion', 'array', 'size:2'],
            'ubicacion.nombre.*' => ['numeric', 'min:0', 'max:20000'],
            'ubicacion.documento.*' => ['numeric', 'min:0', 'max:20000'],
            'ubicacion.firma.*' => ['numeric', 'min:0', 'max:20000'],
        ], [], [
            'pagina_manual' => 'página del consentimiento',
            'ubicacion' => 'ubicación de la firma',
        ]);

        $caso = $this->caso($programacion->codrad);

        if (! $caso->paquete || ! Almacenamiento::existe($caso->paquete)) {
            return response()->json([
                'message' => 'La radicación no tiene paquete PDF cargado: no hay consentimiento que firmar.',
            ], 422);
        }

        $paginaManual = $datos['pagina_manual'] ?? null;
        $guardadas = $this->ubicacionesGuardadas($caso->codrad) ?? [];

        // Si alguien ya señaló a mano dónde va esta firma, esa ubicación manda
        // y no hay por qué volver a leer el paquete: un escaneado puede pesar
        // decenas de megas y leerlo solo para descartarlo es tiempo perdido
        // frente al usuario, que está esperando el QR.
        $yaSeSabe = ! isset($datos['ubicacion'])
            && $paginaManual === null
            && ($guardadas[$tipo]['manual'] ?? false)
            && isset($guardadas[$tipo]['pagina']);

        $pdf = null;
        $ubicaciones = $guardadas;

        if (! $yaSeSabe) {
            $pdf = Almacenamiento::contenido($caso->paquete);
            if ($pdf === null) {
                return response()->json(['message' => 'No se pudo leer el paquete PDF de la radicación.'], 422);
            }

            // Dónde está cada bloque. Se leen los dos y se completan con lo que
            // se guardó de una firma anterior: después del primer estampado el
            // paquete queda reescrito y sus coordenadas ya no se pueden releer.
            $ubicaciones = $this->ubicador->combinarUbicaciones(
                $this->ubicador->ubicarTodo($pdf),
                $guardadas,
            );
        }

        // Lo que el usuario señaló sobre la imagen de la página manda sobre
        // todo: lo marcó mirando el documento.
        if (isset($datos['ubicacion'])) {
            $ubicaciones[$tipo] = [
                'pagina' => (int) $datos['ubicacion']['pagina'],
                'nombre' => array_map('floatval', $datos['ubicacion']['nombre']),
                'documento' => array_map('floatval', $datos['ubicacion']['documento']),
                'firma' => array_map('floatval', $datos['ubicacion']['firma']),
                // Son el sitio exacto donde escribir, no el de una etiqueta
                // impresa: no hay que correrse a la derecha ni buscar hasta
                // dónde llega el espacio libre.
                'manual' => true,
                'piso' => null,
            ];
            $paginaManual = null;
        }

        $sitio = $ubicaciones[$tipo] ?? null;

        if ($sitio === null && $paginaManual === null) {
            // Aquí siempre se leyó el paquete: sin ubicación conocida no se
            // toma el atajo de más arriba.
            $paginas = $pdf !== null ? $this->ubicador->paginas($pdf) : 0;

            // Esto NO es un error, y por eso se responde 200 y no 422: la
            // mayoría de los paquetes del hospital vienen escaneados —son
            // imágenes, sin una letra que buscar—, así que señalar el sitio
            // sobre la hoja es el camino normal y no el remedio de una falla.
            // Con 422 el navegador dejaba un error en consola y la pantalla
            // pintaba de rojo un paso corriente del trámite.
            return response()->json([
                'requiereUbicacion' => true,
                'message' => 'Este paquete vino escaneado: son imágenes, sin texto que buscar. '
                    .'Busque '.(FirmaConsentimiento::HOJAS[$tipo] ?? 'la hoja del consentimiento')
                    .' y señale sobre ella dónde van el nombre, el documento y la firma.',
                'paginasPaquete' => $paginas,
                'paginaSugerida' => $this->paginaSugerida($tipo, $paginas),
            ]);
        }

        $firma = DB::transaction(function () use ($caso, $programacion, $tipo, $sitio, $paginaManual, $ubicaciones, $request) {
            // Un turno abierto antes deja de servir: no puede haber dos QR
            // válidos para la misma firma.
            FirmaConsentimiento::where('codrad', $caso->codrad)
                ->where('tipo', $tipo)
                ->where('estado', FirmaConsentimiento::PENDIENTE)
                ->update(['estado' => FirmaConsentimiento::REEMPLAZADA]);

            return FirmaConsentimiento::create([
                'codrad' => $caso->codrad,
                'programacion_id' => $programacion->id,
                'tipo' => $tipo,
                'token' => FirmaConsentimiento::nuevoToken(),
                'expira_at' => now()->addHours(FirmaConsentimiento::HORAS_VIGENCIA),
                'estado' => FirmaConsentimiento::PENDIENTE,
                'pagina' => $paginaManual ?? ($sitio['pagina'] ?? null),
                'origen_pagina' => ($paginaManual !== null || ($sitio['manual'] ?? false)) ? 'manual' : 'texto',
                'pagina_manual' => $paginaManual,
                'ubicaciones' => $ubicaciones,
                'user_id' => $request->user()?->id,
            ]);
        });

        return response()->json($this->estadoDe($caso->codrad, $tipo, $firma));
    }

    /**
     * Estado de la firma de una programación. La grilla lo consulta cada pocos
     * segundos mientras el QR está en pantalla, para enterarse de que ya
     * firmaron sin tener que recargar.
     */
    public function estado(ProgramacionCaso $programacion, string $tipo): JsonResponse
    {
        $tipo = $this->validarTipo($tipo);

        return response()->json($this->estadoDe($programacion->codrad, $tipo));
    }

    /**
     * Página pública donde firma el profesional: la que abre el QR.
     *
     * No pasa por el middleware de sesión ni por el de permisos —quien firma
     * no tiene usuario—, así que todo lo que autoriza es el token.
     */
    public function formulario(string $token): InertiaResponse
    {
        $firma = FirmaConsentimiento::where('token', $token)->first();

        if (! $firma) {
            return Inertia::render('tools/firmar-consentimiento', [
                'estado' => 'invalido',
                'mensaje' => 'El enlace de firma no es válido. Pida uno nuevo desde la grilla de programados.',
            ]);
        }

        $caso = RadicarCaso::withoutGlobalScopes()->where('codrad', $firma->codrad)->first();
        $paciente = $caso?->Ndocumento
            ? User::where('Numero_D', $caso->Ndocumento)->first(['name', 'Apellido1', 'apellido2'])
            : null;

        return Inertia::render('tools/firmar-consentimiento', [
            'estado' => match (true) {
                $firma->estado === FirmaConsentimiento::FIRMADA => 'firmada',
                $firma->expirada() => 'vencido',
                $firma->estado !== FirmaConsentimiento::PENDIENTE => 'invalido',
                default => 'pendiente',
            },
            'mensaje' => null,
            'token' => $firma->token,
            'tipo' => $firma->tipo,
            'rotulo' => FirmaConsentimiento::ROTULOS[$firma->tipo] ?? 'Profesional',
            'codrad' => $firma->codrad,
            'paciente' => $paciente
                ? trim(implode(' ', array_filter([$paciente->name, $paciente->Apellido1, $paciente->apellido2])))
                : null,
            'documentoPaciente' => $caso?->Ndocumento,
            'nombre' => $firma->nombre,
            'documento' => $firma->documento,
            'firmadoAt' => optional($firma->firmado_at)->format('d/m/Y H:i'),
        ]);
    }

    /**
     * Guarda la firma que acaba de dibujar el profesional.
     *
     * Aquí NO se toca el PDF: solo se conservan el nombre, el documento y la
     * imagen del trazo, y el turno queda firmado pero sin estampar. El
     * documento lo rehace enseguida la pantalla que mostró el QR, que para eso
     * llama a estampado() y recibirEstampado().
     *
     * Se hace así porque la librería de PHP que reescribe PDF (FPDI, versión
     * libre) no abre los PDF 1.5+ con referencias comprimidas, que es como
     * viene buena parte de los escaneos del hospital; en el navegador, con
     * pdf-lib, sí se abren. De paso, el celular de quien firma no tiene que
     * descargar ni volver a subir un paquete de decenas de megas.
     */
    public function guardar(Request $request, string $token): JsonResponse
    {
        $datos = $request->validate([
            'nombre' => ['required', 'string', 'min:3', 'max:160'],
            'documento' => ['required', 'string', 'min:4', 'max:40', 'regex:/^[0-9A-Za-z.\-]+$/'],
            'firma' => ['required', 'string', 'max:'.self::MAX_FIRMA],
        ], [
            'nombre.required' => 'Escriba su nombre completo.',
            'nombre.min' => 'Escriba su nombre completo.',
            'documento.required' => 'Escriba su número de documento.',
            'documento.regex' => 'El documento solo admite números y letras.',
            'firma.required' => 'Dibuje su firma antes de guardar.',
            'firma.max' => 'La firma resultó demasiado grande. Bórrela y vuelva a dibujarla.',
        ], [
            'nombre' => 'nombre',
            'documento' => 'documento de identidad',
            'firma' => 'firma',
        ]);

        $firma = FirmaConsentimiento::where('token', $token)->first();

        if (! $firma || $firma->estado === FirmaConsentimiento::REEMPLAZADA) {
            return response()->json(['message' => 'El enlace de firma ya no es válido. Pida uno nuevo.'], 422);
        }

        if ($firma->estado === FirmaConsentimiento::FIRMADA) {
            return response()->json(['message' => 'Este consentimiento ya quedó firmado.'], 422);
        }

        if ($firma->expirada()) {
            return response()->json(['message' => 'El enlace de firma venció. Pida uno nuevo desde la grilla de programados.'], 422);
        }

        $png = $this->pngDeDataUrl($datos['firma']);
        if ($png === null) {
            return response()->json(['message' => 'No se recibió la firma. Bórrela y vuelva a dibujarla.'], 422);
        }

        $caso = RadicarCaso::withoutGlobalScopes()->where('codrad', $firma->codrad)->first();

        if (! $caso || ! $caso->paquete || ! Almacenamiento::existe($caso->paquete)) {
            return response()->json(['message' => 'La radicación ya no tiene paquete PDF: no hay dónde poner la firma.'], 422);
        }

        $imagen = Almacenamiento::subirContenido(
            $png,
            'firmas-consentimiento/'
                .Almacenamiento::nombreDocumento($caso->codrad, $caso->Ndocumento)
                .'_'.$firma->tipo.'.png',
        );

        DB::transaction(function () use ($firma, $datos, $imagen, $request) {
            // Las firmas anteriores del mismo tipo quedan atrás: la que vale es
            // la que acaba de ponerse. Se hace aquí y no al abrir el turno
            // porque hasta este momento la anterior seguía siendo la buena.
            FirmaConsentimiento::where('codrad', $firma->codrad)
                ->where('tipo', $firma->tipo)
                ->whereKeyNot($firma->getKey())
                ->whereIn('estado', [FirmaConsentimiento::PENDIENTE, FirmaConsentimiento::FIRMADA])
                ->update(['estado' => FirmaConsentimiento::REEMPLAZADA]);

            $firma->update([
                'estado' => FirmaConsentimiento::FIRMADA,
                'nombre' => mb_strtoupper(trim($datos['nombre'])),
                'documento' => trim($datos['documento']),
                'firma_imagen' => $imagen,
                'firmado_at' => now(),
                'firmado_ip' => $request->ip(),
                'firmado_agente' => mb_substr((string) $request->userAgent(), 0, 255),
            ]);
        });

        return response()->json([
            'ok' => true,
            'nombre' => $firma->nombre,
            'documento' => $firma->documento,
            'firmadoAt' => optional($firma->firmado_at)->format('d/m/Y H:i'),
        ]);
    }

    /**
     * Lo que el navegador necesita para rehacer el paquete: de qué PDF partir
     * y qué firmas ponerle.
     *
     * Se parte SIEMPRE del paquete original —el que se subió a la radicación,
     * sin ninguna firma encima— y se vuelven a poner todas las firmas
     * vigentes. Es lo que permite repetir una firma: tapar la anterior la
     * escondería, pero su texto seguiría dentro del PDF y cualquiera lo leería
     * al copiar el documento.
     */
    public function estampado(ProgramacionCaso $programacion): JsonResponse
    {
        $caso = $this->caso($programacion->codrad);

        if (! $caso->paquete || ! Almacenamiento::existe($caso->paquete)) {
            return response()->json(['message' => 'La radicación no tiene paquete PDF.'], 422);
        }

        $firmas = FirmaConsentimiento::where('codrad', $caso->codrad)
            ->where('estado', FirmaConsentimiento::FIRMADA)
            ->orderBy('id')
            ->get()
            // Del mismo tipo vale la última: las anteriores ya se reemplazaron.
            ->keyBy('tipo')
            ->values();

        $base = $this->paqueteOriginal($caso->codrad, (string) $caso->paquete);

        return response()->json([
            // El navegador lo descarga por una ruta con permisos, como el
            // enlace "Ver PDF" de la grilla: en S3 el bucket es privado.
            'base' => route('tools.radicar-solicitud.paquete-firma', [$programacion->id]),
            'paqueteActual' => basename((string) $caso->paquete),
            // El archivo del que parte 'base'. Vuelve al guardar un incremento:
            // esos bytes solo sirven pegados a este archivo exacto.
            'paqueteOriginal' => basename($base),
            'esOriginal' => $base !== $caso->paquete,
            'pendientes' => $firmas->whereNull('estampada_at')->count(),
            'firmas' => $firmas->map(fn (FirmaConsentimiento $f) => [
                'id' => $f->id,
                'tipo' => $f->tipo,
                'rotulo' => FirmaConsentimiento::ROTULOS[$f->tipo] ?? 'Profesional',
                'nombre' => $f->nombre,
                'documento' => $f->documento,
                'fecha' => optional($f->firmado_at)->format('d/m/Y H:i') ?? '',
                'imagen' => route('tools.radicar-solicitud.firma-imagen', [$programacion->id, $f->tipo]),
                'ubicacion' => $this->sitioDe($f, $f->ubicaciones ?? []),
            ])->values()->all(),
        ]);
    }

    /**
     * Entrega el paquete del que hay que partir para poner las firmas: el
     * original si todavía existe, y si no el vigente.
     *
     * Va por aquí y no por la URL del disco por lo mismo que verPaquete: el
     * archivo queda sujeto a los permisos de la vista, y en S3 el bucket es
     * privado.
     */
    public function paqueteBase(ProgramacionCaso $programacion)
    {
        $caso = $this->caso($programacion->codrad);

        abort_unless($caso->paquete, 404);

        $base = $this->paqueteOriginal($caso->codrad, (string) $caso->paquete);

        abort_unless(Almacenamiento::existe($base), 404);

        return Almacenamiento::respuesta($base, basename($base), 'application/pdf');
    }

    /**
     * Recibe el paquete que el navegador acaba de rehacer con las firmas y lo
     * deja como paquete de la radicación.
     *
     * Llega de una de dos formas:
     *  - 'incremento': solo la actualización incremental del PDF (unos KB),
     *    que se pega al final del paquete original. Es lo normal y lo rápido:
     *    el original no vuelve a viajar, ni del navegador ni hacia S3.
     *  - 'paquete': el PDF completo, cuando el navegador no pudo producir el
     *    incremento.
     *
     * Si mientras tanto otro usuario cambió el paquete se rechaza con 409, por
     * la misma razón que al anexar documentos: guardar esto borraría lo que el
     * otro subió.
     */
    public function recibirEstampado(Request $request, ProgramacionCaso $programacion): JsonResponse
    {
        $request->validate([
            'paquete' => ['required_without:incremento', 'file', 'mimes:pdf', 'max:'.(RadicarCasoController::PAQUETE_MAX_MB * 1024)],
            // Las firmas y los cambios de sus páginas: unos KB. El tope solo
            // está para que esta vía no sirva para subir cualquier cosa.
            'incremento' => ['required_without:paquete', 'file', 'max:5120'],
            'paquete_original' => ['required_with:incremento', 'string', 'max:255'],
            'base_bytes' => ['required_with:incremento', 'integer', 'min:1'],
            'paquete_base' => ['required', 'string', 'max:255'],
            // Como mucho una por tipo: el navegador rehace el paquete con
            // todas las firmas vigentes del caso, y de cada tipo solo vale
            // la última. Atado al número de tipos para que no se quede
            // corto al aparecer uno nuevo, como pasó al añadir la del
            // paciente: el tope era 2 y la tercera firma no entraba.
            'firmas' => ['required', 'array', 'min:1', 'max:'.count(FirmaConsentimiento::TIPOS)],
            'firmas.*' => ['integer'],
        ], [
            'paquete.required' => 'No llegó el PDF con las firmas.',
            'paquete.max' => 'El paquete con las firmas supera '.RadicarCasoController::PAQUETE_MAX_MB.' MB.',
        ]);

        $caso = $this->caso($programacion->codrad);

        if (basename((string) $caso->paquete) !== (string) $request->input('paquete_base')) {
            return response()->json([
                'message' => 'El paquete del caso cambió mientras se preparaban las firmas (otro usuario lo modificó). Vuelva a intentarlo.',
            ], 409);
        }

        $firmas = FirmaConsentimiento::where('codrad', $caso->codrad)
            ->whereIn('id', $request->input('firmas'))
            ->where('estado', FirmaConsentimiento::FIRMADA)
            ->get();

        if ($firmas->isEmpty()) {
            return response()->json(['message' => 'No hay firmas que aplicar a este paquete.'], 422);
        }

        $anterior = $caso->paquete;
        $nombreNuevo = 'paquetes/'.Almacenamiento::nombreDocumento($caso->codrad, $caso->Ndocumento).'.pdf';

        if ($request->hasFile('incremento')) {
            $original = $this->paqueteOriginal($caso->codrad, (string) $caso->paquete);
            $incremento = (string) file_get_contents($request->file('incremento')->getRealPath());

            // Los bytes del incremento apuntan a posiciones dentro del original:
            // pegados a cualquier otro archivo, o a uno de otro tamaño, el PDF
            // saldría roto. Por eso se exige que sea exactamente el mismo.
            if (basename($original) !== (string) $request->input('paquete_original')
                || Almacenamiento::disco()->size($original) !== (int) $request->input('base_bytes')) {
                return response()->json([
                    'message' => 'El paquete del caso cambió mientras se preparaban las firmas (otro usuario lo modificó). Vuelva a intentarlo.',
                ], 409);
            }

            // Una actualización incremental termina en su propio trailer.
            if (! str_contains(substr($incremento, -1024), '%%EOF') || ! str_contains($incremento, 'startxref')) {
                return response()->json(['message' => 'Lo que llegó no es una actualización de PDF válida.'], 422);
            }

            $destino = Almacenamiento::copiarConAgregado($original, $incremento, $nombreNuevo);
        } else {
            $destino = Almacenamiento::subirContenido(
                (string) file_get_contents($request->file('paquete')->getRealPath()),
                $nombreNuevo,
            );
        }

        try {
            DB::transaction(function () use ($caso, $firmas, $destino, $anterior) {
                // Se escribe por el constructor de consultas y no con update():
                // el paquete cambió por una firma, no por una modificación del
                // usuario, y no debe disparar la auditoría del caso.
                DB::table($caso->getTable())
                    ->where('codrad', $caso->codrad)
                    ->update(['paquete' => $destino]);

                foreach ($firmas as $firma) {
                    $yaEstaba = $firma->estampada_at !== null;

                    $firma->update([
                        'estampada_at' => now(),
                        'paquete_anterior' => $firma->paquete_anterior ?? $anterior,
                        'paquete_resultante' => $destino,
                    ]);

                    // La bitácora recoge cada firma una sola vez, cuando entra
                    // al documento; rehacer el paquete no es un hecho nuevo.
                    if ($yaEstaba) {
                        continue;
                    }

                    TrazabilidadCaso::create([
                        'codrad' => $caso->codrad,
                        'user_id' => $firma->user_id,
                        'evento' => 'firma',
                        'campo' => null,
                        'etiqueta' => FirmaConsentimiento::TIPOS[$firma->tipo] ?? 'Firma del consentimiento',
                        'anterior' => null,
                        'nuevo' => mb_substr(
                            $firma->nombre.' — C.C. '.$firma->documento
                                .($firma->pagina ? ' (página '.$firma->pagina.')' : ''),
                            0,
                            500,
                        ),
                    ]);
                }
            });
        } catch (\Throwable $e) {
            // El paquete nuevo queda huérfano: la radicación sigue apuntando al
            // anterior, que no se tocó.
            Almacenamiento::eliminar($destino);

            throw $e;
        }

        $this->limpiarPaqueteIntermedio($caso->codrad, $anterior, $destino);

        return response()->json([
            'ok' => true,
            // El enlace del paquete lleva pegada la versión del archivo, y el
            // que tenía la grilla quedó viejo en cuanto se subió este. Se
            // devuelve el nuevo para que quien acaba de firmar abra el PDF
            // firmado y no la copia anterior que el navegador guardó.
            'paqueteUrl' => RadicarCasoController::urlPaquete($destino, $caso->codrad),
        ]);
    }

    /**
     * Entrega el PNG de la firma vigente de un tipo, para que el navegador
     * pueda dibujarlo dentro del PDF.
     */
    public function imagen(ProgramacionCaso $programacion, string $tipo)
    {
        $tipo = $this->validarTipo($tipo);

        $firma = FirmaConsentimiento::where('codrad', $programacion->codrad)
            ->where('tipo', $tipo)
            ->where('estado', FirmaConsentimiento::FIRMADA)
            ->orderByDesc('id')
            ->first();

        abort_unless($firma && Almacenamiento::existe($firma->firma_imagen), 404);

        return Almacenamiento::respuesta($firma->firma_imagen, basename($firma->firma_imagen), 'image/png');
    }

    /**
     * El paquete tal como se subió a la radicación, antes de cualquier firma.
     *
     * Se llega a él siguiendo hacia atrás la cadena de firmas: cada una anotó
     * sobre qué paquete estampó y cuál produjo. La cadena se corta sola si
     * alguien reemplazó el paquete por fuera —el vigente ya no sería el
     * resultado de ninguna firma—, y entonces el original es ese.
     */
    private function paqueteOriginal(int $codrad, string $vigente): string
    {
        $cadena = FirmaConsentimiento::where('codrad', $codrad)
            ->whereNotNull('paquete_resultante')
            ->pluck('paquete_anterior', 'paquete_resultante');

        $actual = $vigente;

        // El tope corta un encadenamiento circular por datos corruptos: sin él
        // una fila que se apuntara a sí misma colgaría la petición.
        for ($paso = 0; $paso < 20; $paso++) {
            $anterior = $cadena[$actual] ?? null;
            if ($anterior === null || $anterior === '' || $anterior === $actual) {
                break;
            }
            $actual = $anterior;
        }

        return Almacenamiento::existe($actual) ? $actual : $vigente;
    }

    /**
     * Dónde estampar una firma: la página que fijó el usuario a mano manda
     * sobre todo lo demás —la puso justamente porque el documento no se podía
     * leer—; si no, el bloque que se ubicó en el paquete.
     *
     * @param  array<string, array<string, mixed>>  $ubicaciones
     * @return array<string, mixed>|null
     */
    private function sitioDe(FirmaConsentimiento $firma, array $ubicaciones): ?array
    {
        if ($firma->pagina_manual !== null) {
            return ['pagina' => $firma->pagina_manual];
        }

        $sitio = $ubicaciones[$firma->tipo] ?? null;
        if (is_array($sitio) && isset($sitio['pagina'])) {
            return $sitio;
        }

        return $firma->pagina !== null ? ['pagina' => $firma->pagina] : null;
    }

    /**
     * Por qué página abrir el visor cuando hay que señalar el sitio a mano.
     *
     * Se prefiere la página donde se señaló la última vez esta misma firma,
     * aunque haya sido en otro caso: los paquetes los arma la misma oficina
     * con el mismo orden de documentos, así que suele acertar. Si es la
     * primera vez, se parte de la página aproximada del formato.
     *
     * Es solo el punto de partida del visor —el usuario navega a su gusto—,
     * nunca la página donde se estampa: eso lo decide el clic sobre la hoja.
     */
    private function paginaSugerida(string $tipo, int $paginas): int
    {
        $previa = FirmaConsentimiento::where('tipo', $tipo)
            ->where('origen_pagina', 'manual')
            ->whereNotNull('pagina')
            ->orderByDesc('id')
            ->value('pagina');

        $sugerida = (int) ($previa ?? FirmaConsentimiento::PAGINA_APROXIMADA[$tipo] ?? 1);

        // Un paquete puede tener menos hojas que la página sugerida.
        return $paginas > 0 ? max(1, min($sugerida, $paginas)) : max(1, $sugerida);
    }

    /**
     * Las ubicaciones que se leyeron la última vez que el paquete se pudo
     * leer. Es lo que permite que la segunda firma caiga en su sitio.
     *
     * @return array<string, mixed>|null
     */
    private function ubicacionesGuardadas(int $codrad): ?array
    {
        return FirmaConsentimiento::where('codrad', $codrad)
            ->whereNotNull('ubicaciones')
            ->orderByDesc('id')
            ->value('ubicaciones');
    }

    /**
     * Estado de una firma tal como lo consume la grilla.
     *
     * @return array<string, mixed>
     */
    private function estadoDe(int $codrad, string $tipo, ?FirmaConsentimiento $turno = null): array
    {
        $firmada = FirmaConsentimiento::where('codrad', $codrad)
            ->where('tipo', $tipo)
            ->where('estado', FirmaConsentimiento::FIRMADA)
            ->orderByDesc('id')
            ->first();

        $turno ??= FirmaConsentimiento::where('codrad', $codrad)
            ->where('tipo', $tipo)
            ->where('estado', FirmaConsentimiento::PENDIENTE)
            ->orderByDesc('id')
            ->first();

        // Un turno abierto manda sobre la firma que ya hubiera: es lo que pasa
        // al volver a firmar, y el modal del QR se queda esperando la nueva en
        // lugar de darse por satisfecho con la anterior.
        return [
            'tipo' => $tipo,
            'estado' => match (true) {
                $turno?->abierta() === true => FirmaConsentimiento::PENDIENTE,
                $firmada !== null => FirmaConsentimiento::FIRMADA,
                default => null,
            },
            'nombre' => $firmada?->nombre,
            'documento' => $firmada?->documento,
            'firmadoAt' => optional($firmada?->firmado_at)->format('d/m/Y H:i'),
            // Si la firma ya entró al PDF. Entre firmar y entrar al documento
            // hay un paso: lo rehace el navegador de quien mostró el QR.
            'estampada' => $firmada !== null && $firmada->estampada_at !== null,
            'pagina' => $firmada?->pagina ?? $turno?->pagina,
            'url' => $turno?->abierta() ? route('tools.firma-consentimiento.formulario', $turno->token) : null,
            'expiraAt' => $turno?->abierta() ? optional($turno->expira_at)->format('d/m/Y H:i') : null,
        ];
    }

    /**
     * Borra el paquete que quedó atrás solo cuando lo había producido otra
     * firma de este mismo caso.
     *
     * El paquete original —el que se subió a la radicación— se conserva
     * siempre: es la versión sin firmar de lo que se firmó, y para un
     * consentimiento informado eso es la prueba de qué se le puso encima.
     */
    private function limpiarPaqueteIntermedio(int $codrad, ?string $anterior, string $destino): void
    {
        if ($anterior === null || $anterior === '' || $anterior === $destino) {
            return;
        }

        $loProdujoUnaFirma = FirmaConsentimiento::where('codrad', $codrad)
            ->where('paquete_resultante', $anterior)
            ->exists();

        if ($loProdujoUnaFirma) {
            Almacenamiento::eliminar($anterior);
        }
    }

    /** El caso de la programación, sin los alcances que esconden otras sedes. */
    private function caso(int $codrad): RadicarCaso
    {
        $caso = RadicarCaso::where('codrad', $codrad)->first();

        abort_if($caso === null, 404);

        return $caso;
    }

    /** @return 'anestesia'|'profesional'|'paciente' */
    private function validarTipo(string $tipo): string
    {
        abort_unless(array_key_exists($tipo, FirmaConsentimiento::TIPOS), 404);

        return $tipo;
    }

    /**
     * PNG en binario a partir del dataURL que manda el navegador. Devuelve
     * null si lo que llegó no es un PNG: el canvas de la firma solo produce
     * PNG, así que cualquier otra cosa es una petición fabricada a mano.
     */
    private function pngDeDataUrl(string $dataUrl): ?string
    {
        if (! preg_match('#^data:image/png;base64,([A-Za-z0-9+/=\s]+)$#', $dataUrl, $partes)) {
            return null;
        }

        $binario = base64_decode(preg_replace('/\s+/', '', $partes[1]), true);

        if ($binario === false || ! str_starts_with($binario, "\x89PNG\r\n\x1a\n")) {
            return null;
        }

        // Un trazo vacío no es una firma: el canvas en blanco pesa muy poco.
        return strlen($binario) > 300 ? $binario : null;
    }
}
