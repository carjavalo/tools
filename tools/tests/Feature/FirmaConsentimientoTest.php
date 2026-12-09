<?php

use App\Models\EstRadisecundario;
use App\Models\FirmaConsentimiento;
use App\Models\Permiso;
use App\Models\ProgramacionCaso;
use App\Models\RadicarCaso;
use App\Models\Role;
use App\Models\TrazabilidadCaso;
use App\Models\User;
use App\Support\Almacenamiento;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

// Columnas Firma Anestesia y Firma Prof de las grillas "Ver programados": el QR
// con el que el anestesiólogo y el profesional firman el consentimiento desde
// su celular, y el paquete PDF que queda con esas firmas dentro.
//
// El dibujo sobre el PDF se hace en el navegador (pdf-lib), porque la librería
// de PHP no abre los PDF 1.5+ comprimidos en que vienen buena parte de los
// escaneos del hospital. Lo que se prueba aquí es todo lo demás: encontrar en
// qué página va cada firma, los turnos y sus tokens, guardar lo que firmaron y
// recibir el PDF ya rehecho.

/**
 * Paquete de prueba con la forma del real: cuatro documentos, el
 * consentimiento del profesional en la página 2, el anestésico en la 3 y la
 * hoja donde autoriza el paciente en la 4. El orden importa poco —es justo lo
 * que se quiere probar: que la página se busque por el texto— pero sí que cada
 * bloque lleve arriba el de "quien solicita el consentimiento", que es el que
 * NO debe firmarse aquí.
 */
function paqueteConConsentimientos(): string
{
    $pdf = new TCPDF('P', 'pt', 'LETTER');
    $pdf->setPrintHeader(false);
    $pdf->setPrintFooter(false);
    $pdf->SetAutoPageBreak(false);

    $pagina = function (array $lineas) use ($pdf) {
        $pdf->AddPage();
        $pdf->SetFont('helvetica', '', 9);
        $y = 80;
        foreach ($lineas as $linea) {
            if ($linea !== '') {
                $pdf->Text(60, $y, $linea);
            }
            $y += 16;
        }
    };

    $pagina(['ORDEN MEDICA - otro documento del paquete']);

    $pagina([
        'he sido informado por el medico tratante sobre la naturaleza del procedimiento',
        'PERSONAL DE SALUD QUIEN SOLICITA EL CONSENTIMIENTO:',
        'Nombre : JAMES A ZAPATA C',
        'Documento de Identidad: 1144051653',
        'Firma del solicitante del consentimiento:',
        '',
        'PERSONAL DE SALUD QUIEN REALIZA EL PROCEDIMIENTO (EN CASO DE SER DIFERENTE AL',
        'QUE SOLICITA EL CONSENTIMIENTO):',
        'Nombre :',
        'Documento de Identidad:',
        'Profesion/Especialidad:',
        'Firma del profesional que realiza el procedimiento :',
        '',
        '',
        'Firmado electronicamente',
    ]);

    $pagina([
        'tratante o solicite orientacion en el Centro Integral de Atencion al Usuario (CIAU).',
        'ANESTESIOLOGO QUIEN SOLICITA EL CONSENTIMIENTO:',
        'Nombre : JUAN T SALAZAR A',
        'Documento de Identidad: 1113642429',
        'Firma del solicitante del consentimiento:',
        '',
        'ANESTESIOLOGO RESPONSABLE DEL PROCEDIMIENTO ANESTESICO (EN CASO DE SER',
        'DIFERENTE A QUIEN SOLICITA EL CONSENTIMIENTO):',
        'Nombre :',
        'Documento de Identidad:',
        'Firma del anestesiologo responsable del procedimiento anestesico:',
        '',
        '',
        'Debe imprimir este consentimiento informado para firmar manualmente este campo.',
    ]);

    // La hoja del paciente, tal como viene en el formato: el recuadro de la
    // firma va ENCIMA del renglón "Firma del paciente:" —los dos renglones en
    // blanco de abajo— y el documento se pide como "No. Identificacion".
    $pagina([
        'AUTORIZACION DEL PROCEDIMIENTO EN LA INSTITUCION :',
        'De manera libre y voluntaria, autorizo al Hospital Universitario del Valle para que',
        'realice el procedimiento anestesico propuesto.',
        'Si, si autorizo',
        '',
        'AUTORIZACION PARA OBTENER FOTOGRAFIAS, VIDEOS O REGISTROS GRAFICOS :',
        'Sabiendo que los registros en la historia clinica pueden incluir fotografias y/o videos que',
        'permiten observar la evolucion de la enfermedad y cambios con el tratamiento medico o',
        'quirurgico, autorizo al medico de la especialidad tratante o a otro profesional de la salud',
        'involucrado en mi tratamiento, a tomar fotografias y/o videos con fines clinicos.',
        'Esta autorizacion no incluye la toma de fotografias o videos de mis zonas intimas, las',
        'cuales solo podran ser tomadas con mi consentimiento expreso y por escrito .',
        '',
        '',
        'Firma del paciente:',
        '',
        'No. Identificacion:',
        'Huella indice derecho (si no puede firmar)',
        '',
        'PARA PACIENTES QUE NO ESTAN EN CAPACIDAD DE DAR SU CONSENTIMIENTO:',
        'Marque con una X el motivo por el que un acompanante mayor de edad debe autorizar:',
    ]);

    return (string) $pdf->Output('', 'S');
}

/** Paquete sin texto buscable: lo que deja un consentimiento escaneado. */
function paqueteEscaneado(int $paginas = 1): string
{
    $pdf = new TCPDF('P', 'pt', 'LETTER');
    $pdf->setPrintHeader(false);
    $pdf->setPrintFooter(false);
    for ($i = 0; $i < $paginas; $i++) {
        $pdf->AddPage();
        $pdf->Rect(60, 80, 400, 500, 'D');
    }

    return (string) $pdf->Output('', 'S');
}

/** PNG de un trazo, como el que manda el recuadro de firma del navegador. */
function dataUrlDeFirma(): string
{
    $im = imagecreatetruecolor(400, 140);
    imagesavealpha($im, true);
    imagefill($im, 0, 0, imagecolorallocatealpha($im, 0, 0, 0, 127));
    $tinta = imagecolorallocate($im, 16, 28, 90);
    imagesetthickness($im, 6);
    for ($x = 10; $x < 380; $x += 4) {
        imageline($im, $x, 90 - (int) (40 * sin($x / 40)), $x + 4, 90 - (int) (40 * sin(($x + 4) / 40)), $tinta);
    }
    ob_start();
    imagepng($im);

    return 'data:image/png;base64,'.base64_encode((string) ob_get_clean());
}

/**
 * Caso con paquete y su programación de cirugía.
 *
 * @return array{0: RadicarCaso, 1: ProgramacionCaso}
 */
function casoProgramadoConPaquete(?string $pdf = null): array
{
    User::factory()->create([
        'rol' => 'paciente',
        'Numero_D' => '1054546386',
        'name' => 'Lluly',
        'Apellido1' => 'Castaneda',
        'apellido2' => 'Suarez',
    ]);

    $caso = RadicarCaso::create([
        'Ndocumento' => '1054546386',
        'estRad' => '1',
        'ambito' => RadicarCaso::AMBULATORIO,
        'paquete' => 'paquetes/caso.pdf',
    ]);

    Storage::disk('public')->put('paquetes/caso.pdf', $pdf ?? paqueteConConsentimientos());

    $prog = ProgramacionCaso::create([
        'codrad' => $caso->codrad,
        'fecha_programacion' => now()->addDays(3),
    ]);

    return [$caso, $prog];
}

/**
 * Rol con las columnas Firma Anestesia y Firma Prof asignadas, como quedarían
 * en el Gestor. La de Firma Paciente NO: se asigna aparte.
 */
function rolQueFirma(string $nombre = 'Coordinacion Quirofano'): Role
{
    $rol = Role::create(['Nombre' => $nombre, 'Estado' => true]);
    Permiso::create(['role_id' => $rol->id, 'vista' => 'radicar-solicitud', 'ver' => true]);
    Permiso::create(['role_id' => $rol->id, 'vista' => 'radicar-solicitud-firma-anestesia', 'ver' => true]);
    Permiso::create(['role_id' => $rol->id, 'vista' => 'radicar-solicitud-firma-profesional', 'ver' => true]);

    return $rol;
}

/** Firma el turno del tipo pedido, como lo haría el celular del profesional. */
function firmarDesdeElCelular(
    ProgramacionCaso $prog,
    string $tipo,
    string $nombre,
    string $documento,
    ?User $admin = null,
): void {
    $url = test()->actingAs($admin ?? User::factory()->create())
        ->postJson("/tools/radicar-solicitud/firma/{$prog->id}/{$tipo}")
        ->assertOk()
        ->json('url');

    test()->post('/tools/firma-consentimiento/'.basename((string) $url), [
        'nombre' => $nombre,
        'documento' => $documento,
        'firma' => dataUrlDeFirma(),
    ])->assertOk();
}

beforeEach(function () {
    Storage::fake('public');
});

test('la grilla trae las tres columnas de firma, vacías mientras nadie firme', function () {
    $admin = User::factory()->create();
    [$caso] = casoProgramadoConPaquete();

    $rows = $this->actingAs($admin)
        ->getJson('/tools/radicar-solicitud/programados')
        ->assertOk()
        ->json('rows');

    $fila = collect($rows)->firstWhere('codrad', $caso->codrad);

    expect($fila['firmas'])->toHaveKeys(['anestesia', 'profesional', 'paciente'])
        ->and($fila['firmas']['anestesia']['estado'])->toBeNull()
        ->and($fila['firmas']['anestesia']['estampada'])->toBeFalse()
        ->and($fila['firmas']['paciente']['estado'])->toBeNull();
});

test('abrir el turno encuentra la página por el texto y entrega el enlace del QR', function () {
    $admin = User::factory()->create();
    [$caso, $prog] = casoProgramadoConPaquete();

    $datos = $this->actingAs($admin)
        ->postJson("/tools/radicar-solicitud/firma/{$prog->id}/anestesia")
        ->assertOk()
        ->json();

    $firma = FirmaConsentimiento::where('codrad', $caso->codrad)->sole();

    expect($datos['estado'])->toBe('pendiente')
        // El bloque del anestesiólogo está en la página 3 del paquete.
        ->and($firma->pagina)->toBe(3)
        ->and($firma->origen_pagina)->toBe('texto')
        ->and($datos['url'])->toContain("/tools/firma-consentimiento/{$firma->token}")
        // Las dos ubicaciones se guardan de una vez, aunque solo se firme una:
        // el paquete original es la única oportunidad de leerlas.
        ->and($firma->ubicaciones)->toHaveKeys(['anestesia', 'profesional', 'paciente'])
        ->and($firma->ubicaciones['profesional']['pagina'])->toBe(2);
});

test('firmar desde el celular guarda los datos y el trazo, sin tocar el PDF', function () {
    $admin = User::factory()->create();
    [$caso, $prog] = casoProgramadoConPaquete();
    $paqueteOriginal = $caso->paquete;

    firmarDesdeElCelular($prog, 'anestesia', 'Juan Takeshi Salazar Arango', '1113642429', $admin);

    $firma = FirmaConsentimiento::where('codrad', $caso->codrad)->sole();

    expect($firma->estado)->toBe('firmada')
        ->and($firma->nombre)->toBe('JUAN TAKESHI SALAZAR ARANGO')
        ->and($firma->documento)->toBe('1113642429')
        ->and(Almacenamiento::existe($firma->firma_imagen))->toBeTrue()
        // El PDF todavía no la tiene: lo rehace el navegador de quien mostró
        // el QR, que es el paso siguiente.
        ->and($firma->estampada_at)->toBeNull()
        ->and($caso->fresh()->paquete)->toBe($paqueteOriginal);

    // Y la grilla lo dice: firmada pero sin aplicar al documento.
    $fila = collect($this->actingAs($admin)->getJson('/tools/radicar-solicitud/programados')->json('rows'))
        ->firstWhere('codrad', $caso->codrad);

    expect($fila['firmas']['anestesia']['estado'])->toBe('firmada')
        ->and($fila['firmas']['anestesia']['estampada'])->toBeFalse();
});

test('el navegador recibe de qué paquete partir y qué firmas ponerle, cada una en su página', function () {
    $admin = User::factory()->create();
    [$caso, $prog] = casoProgramadoConPaquete();

    firmarDesdeElCelular($prog, 'anestesia', 'Juan Takeshi Salazar', '1113642429', $admin);
    firmarDesdeElCelular($prog, 'profesional', 'James Zapata Castano', '1144051653', $admin);

    $datos = $this->actingAs($admin)
        ->getJson("/tools/radicar-solicitud/firma/{$prog->id}")
        ->assertOk()
        ->json();

    expect($datos['paqueteActual'])->toBe(basename((string) $caso->paquete))
        ->and($datos['pendientes'])->toBe(2)
        ->and($datos['firmas'])->toHaveCount(2);

    $porTipo = collect($datos['firmas'])->keyBy('tipo');

    // Cada firma con su página y sus coordenadas: el anestésico en la 3, el
    // del profesional en la 2.
    expect($porTipo['anestesia']['ubicacion']['pagina'])->toBe(3)
        ->and($porTipo['anestesia']['nombre'])->toBe('JUAN TAKESHI SALAZAR')
        ->and($porTipo['anestesia']['ubicacion']['firma'])->toBeArray()
        ->and($porTipo['profesional']['ubicacion']['pagina'])->toBe(2)
        ->and($porTipo['profesional']['nombre'])->toBe('JAMES ZAPATA CASTANO');

    // Y el PDF del que partir se entrega por una ruta con permisos.
    $this->actingAs($admin)->get($datos['firmas'][0]['imagen'])->assertOk();
    $this->actingAs($admin)
        ->get("/tools/radicar-solicitud/paquete-firma/{$prog->id}")
        ->assertOk()
        ->assertHeader('content-type', 'application/pdf');
});

test('el paquete no se sirve desde la caché del navegador', function () {
    $admin = User::factory()->create();
    [$caso, $prog] = casoProgramadoConPaquete();

    // El enlace del paquete no cambia cuando el archivo sí —firmar lo
    // reescribe—, así que sin esta cabecera el navegador volvía a mostrar la
    // copia guardada y la firma recién puesta no aparecía en el PDF.
    $this->actingAs($admin)
        ->get("/tools/radicar-solicitud/{$caso->codrad}/paquete")
        ->assertOk()
        ->assertHeader('cache-control', 'max-age=0, no-store, private');

    $this->actingAs($admin)
        ->get("/tools/radicar-solicitud/paquete-firma/{$prog->id}")
        ->assertOk()
        ->assertHeader('cache-control', 'max-age=0, no-store, private');
});

test('al firmar, el enlace del paquete cambia y la grilla pasa a apuntar al PDF nuevo', function () {
    $admin = User::factory()->create();
    [$caso, $prog] = casoProgramadoConPaquete();

    $enlaceEnLaGrilla = fn () => collect(
        $this->actingAs($admin)
            ->getJson('/tools/radicar-solicitud/programados')
            ->json('rows')
    )->firstWhere('codrad', $caso->codrad)['paqueteUrl'];

    $antes = $enlaceEnLaGrilla();

    firmarDesdeElCelular($prog, 'paciente', 'Laura Sofia Martinez', '1007837058', $admin);
    $firma = FirmaConsentimiento::where('codrad', $caso->codrad)->sole();

    $devuelto = $this->actingAs($admin)
        ->post("/tools/radicar-solicitud/firma/{$prog->id}", [
            'paquete' => UploadedFile::fake()->createWithContent('firmado.pdf', paqueteConConsentimientos()),
            'paquete_base' => basename((string) $caso->paquete),
            'firmas' => [$firma->id],
        ])
        ->assertOk()
        ->json('paqueteUrl');

    // La dirección del paquete es siempre la misma y el archivo de detrás
    // cambia al firmar: el navegador no tenía cómo enterarse y seguía
    // enseñando la copia guardada, sin la firma. El enlace lleva ahora la
    // versión del archivo, así que cambia con él.
    expect($devuelto)->not->toBeNull()
        ->and($devuelto)->toContain("/{$caso->codrad}/paquete")
        ->and($devuelto)->not->toBe($antes)
        ->and($enlaceEnLaGrilla())->toBe($devuelto);

    $this->actingAs($admin)->get($devuelto)->assertOk();
});

test('el paquete que devuelve el navegador reemplaza al del caso y queda en la bitácora', function () {
    $admin = User::factory()->create();
    [$caso, $prog] = casoProgramadoConPaquete();
    $original = $caso->paquete;

    firmarDesdeElCelular($prog, 'anestesia', 'Juan Takeshi Salazar', '1113642429', $admin);
    $firma = FirmaConsentimiento::where('codrad', $caso->codrad)->sole();

    $this->actingAs($admin)
        ->post("/tools/radicar-solicitud/firma/{$prog->id}", [
            'paquete' => UploadedFile::fake()->createWithContent('firmado.pdf', paqueteConConsentimientos()),
            'paquete_base' => basename((string) $caso->paquete),
            'firmas' => [$firma->id],
        ])
        ->assertOk()
        ->assertJson(['ok' => true]);

    $caso->refresh();
    $firma->refresh();

    expect($caso->paquete)->not->toBe($original)
        ->and($firma->estampada_at)->not->toBeNull()
        ->and($firma->paquete_anterior)->toBe($original)
        ->and($firma->paquete_resultante)->toBe($caso->paquete)
        // El paquete original —la versión sin firmar de lo que se firmó— se
        // conserva: es la prueba de qué se le puso encima.
        ->and(Almacenamiento::existe($original))->toBeTrue();

    expect(TrazabilidadCaso::where('codrad', $caso->codrad)->where('evento', 'firma')->count())
        ->toBe(1);
});

test('las tres firmas entran al paquete de una sola vez', function () {
    $admin = User::factory()->create();
    [$caso, $prog] = casoProgramadoConPaquete();

    firmarDesdeElCelular($prog, 'anestesia', 'Juan Takeshi Salazar', '1113642429', $admin);
    firmarDesdeElCelular($prog, 'profesional', 'James Zapata Castano', '1144051653', $admin);
    firmarDesdeElCelular($prog, 'paciente', 'Laura Sofia Martinez', '1007837058', $admin);

    $firmas = FirmaConsentimiento::where('codrad', $caso->codrad)
        ->where('estado', FirmaConsentimiento::FIRMADA)
        ->pluck('id');

    // El navegador rehace el paquete con todas las firmas vigentes y las
    // manda juntas. Mientras el tope de la validación fue 2, la tercera
    // tumbaba el envío entero con un 422 y la firma no entraba al PDF.
    $this->actingAs($admin)
        ->post("/tools/radicar-solicitud/firma/{$prog->id}", [
            'paquete' => UploadedFile::fake()->createWithContent('firmado.pdf', paqueteConConsentimientos()),
            'paquete_base' => basename((string) $caso->paquete),
            'firmas' => $firmas->all(),
        ])
        ->assertOk();

    expect($firmas)->toHaveCount(3)
        ->and(FirmaConsentimiento::whereIn('id', $firmas)->whereNull('estampada_at')->count())
        ->toBe(0)
        // Una anotación en la bitácora por firma, no una por paquete.
        ->and(TrazabilidadCaso::where('codrad', $caso->codrad)->where('evento', 'firma')->count())
        ->toBe(3);
});

test('con solo el incremento, el paquete firmado es el original con esos bytes al final', function () {
    $admin = User::factory()->create();
    [$caso, $prog] = casoProgramadoConPaquete();
    $original = (string) $caso->paquete;
    $bytesOriginal = Almacenamiento::contenido($original);

    firmarDesdeElCelular($prog, 'anestesia', 'Juan Takeshi Salazar', '1113642429', $admin);
    $firma = FirmaConsentimiento::where('codrad', $caso->codrad)->sole();

    $datos = $this->actingAs($admin)->getJson("/tools/radicar-solicitud/firma/{$prog->id}")->json();
    expect($datos['paqueteOriginal'])->toBe(basename($original));

    // Lo que produce el navegador: objetos nuevos, xref y trailer propios.
    $incremento = "\n99 0 obj\n<< >>\nendobj\nxref\n0 1\n0000000000 65535 f \ntrailer\n<< /Size 100 >>\nstartxref\n".strlen($bytesOriginal)."\n%%EOF\n";

    $this->actingAs($admin)
        ->post("/tools/radicar-solicitud/firma/{$prog->id}", [
            'incremento' => UploadedFile::fake()->createWithContent('incremento.bin', $incremento),
            'paquete_original' => $datos['paqueteOriginal'],
            'base_bytes' => strlen($bytesOriginal),
            'paquete_base' => $datos['paqueteActual'],
            'firmas' => [$firma->id],
        ])
        ->assertOk()
        ->assertJson(['ok' => true]);

    $caso->refresh();

    expect($caso->paquete)->not->toBe($original)
        ->and(Almacenamiento::contenido($caso->paquete))->toBe($bytesOriginal.$incremento)
        // El original no se toca: de él parten las firmas siguientes.
        ->and(Almacenamiento::contenido($original))->toBe($bytesOriginal)
        ->and($firma->fresh()->estampada_at)->not->toBeNull();
});

test('un incremento calculado sobre otro archivo no se pega', function () {
    $admin = User::factory()->create();
    [$caso, $prog] = casoProgramadoConPaquete();
    $original = (string) $caso->paquete;
    $tamano = strlen((string) Almacenamiento::contenido($original));

    firmarDesdeElCelular($prog, 'anestesia', 'Juan Takeshi Salazar', '1113642429', $admin);
    $firma = FirmaConsentimiento::where('codrad', $caso->codrad)->sole();

    $incremento = "\nxref\n0 1\n0000000000 65535 f \ntrailer\n<< >>\nstartxref\n1\n%%EOF\n";
    $enviar = fn (array $cambios) => $this->actingAs($admin)
        ->postJson("/tools/radicar-solicitud/firma/{$prog->id}", array_merge([
            'incremento' => UploadedFile::fake()->createWithContent('incremento.bin', $incremento),
            'paquete_original' => basename($original),
            'base_bytes' => $tamano,
            'paquete_base' => basename($original),
            'firmas' => [$firma->id],
        ], $cambios));

    // Sus posiciones apuntan dentro de ese archivo exacto: otro nombre u otro
    // tamaño darían un PDF roto.
    $enviar(['paquete_original' => 'otro.pdf'])->assertStatus(409);
    $enviar(['base_bytes' => $tamano + 1])->assertStatus(409);
    // Y tiene que ser una actualización de PDF.
    $enviar(['incremento' => UploadedFile::fake()->createWithContent('x.bin', 'cualquier cosa')])
        ->assertStatus(422);

    expect($caso->fresh()->paquete)->toBe($original)
        ->and($firma->fresh()->estampada_at)->toBeNull();
});

test('si otro usuario cambió el paquete mientras tanto, no se pisa', function () {
    $admin = User::factory()->create();
    [$caso, $prog] = casoProgramadoConPaquete();

    firmarDesdeElCelular($prog, 'anestesia', 'Juan Takeshi Salazar', '1113642429', $admin);
    $firma = FirmaConsentimiento::where('codrad', $caso->codrad)->sole();

    $this->actingAs($admin)
        ->postJson("/tools/radicar-solicitud/firma/{$prog->id}", [
            'paquete' => UploadedFile::fake()->createWithContent('firmado.pdf', paqueteConConsentimientos()),
            'paquete_base' => 'otro-paquete.pdf',
            'firmas' => [$firma->id],
        ])
        ->assertStatus(409);

    expect($firma->fresh()->estampada_at)->toBeNull();
});

test('volver a firmar deja una sola firma vigente y se rehace desde el original', function () {
    $admin = User::factory()->create();
    [$caso, $prog] = casoProgramadoConPaquete();
    $original = $caso->paquete;

    // Primera firma, aplicada al PDF.
    firmarDesdeElCelular($prog, 'anestesia', 'Primera Firma Erronea', '11110', $admin);
    $primera = FirmaConsentimiento::where('codrad', $caso->codrad)->sole();
    $this->actingAs($admin)->post("/tools/radicar-solicitud/firma/{$prog->id}", [
        'paquete' => UploadedFile::fake()->createWithContent('firmado.pdf', paqueteConConsentimientos()),
        'paquete_base' => basename((string) $caso->paquete),
        'firmas' => [$primera->id],
    ])->assertOk();

    // Segunda firma del mismo tipo.
    firmarDesdeElCelular($prog, 'anestesia', 'Segunda Firma Buena', '22220', $admin);

    $vigentes = FirmaConsentimiento::where('codrad', $caso->codrad)
        ->whereIn('estado', ['pendiente', 'firmada'])
        ->get();

    expect($vigentes)->toHaveCount(1)
        ->and($vigentes->first()->nombre)->toBe('SEGUNDA FIRMA BUENA')
        ->and($primera->fresh()->estado)->toBe('reemplazada');

    // Se vuelve a partir del paquete original, no del que ya llevaba la firma
    // anterior: así la primera desaparece de verdad en lugar de quedar tapada.
    $datos = $this->actingAs($admin)
        ->getJson("/tools/radicar-solicitud/firma/{$prog->id}")
        ->assertOk()
        ->json();

    expect($datos['esOriginal'])->toBeTrue()
        ->and($datos['firmas'])->toHaveCount(1)
        ->and($datos['firmas'][0]['nombre'])->toBe('SEGUNDA FIRMA BUENA');

    $this->actingAs($admin)
        ->get("/tools/radicar-solicitud/paquete-firma/{$prog->id}")
        ->assertOk();

    expect(Almacenamiento::existe($original))->toBeTrue();
});

test('al volver a firmar, el modal espera la firma nueva y no la anterior', function () {
    $admin = User::factory()->create();
    [, $prog] = casoProgramadoConPaquete();

    firmarDesdeElCelular($prog, 'anestesia', 'Primera Firma', '11110', $admin);

    $this->actingAs($admin)
        ->getJson("/tools/radicar-solicitud/firma/{$prog->id}/anestesia")
        ->assertJsonPath('estado', 'firmada');

    // Con el QR nuevo en pantalla el estado vuelve a "pendiente": si siguiera
    // diciendo "firmada", el modal daría por buena la firma anterior y se
    // cerraría sin esperar la que se acaba de pedir.
    $this->actingAs($admin)
        ->postJson("/tools/radicar-solicitud/firma/{$prog->id}/anestesia")
        ->assertOk()
        ->assertJsonPath('estado', 'pendiente');
});

test('un enlace ya usado, reemplazado o vencido no vuelve a firmar', function () {
    $admin = User::factory()->create();
    [$caso, $prog] = casoProgramadoConPaquete();

    $url = $this->actingAs($admin)
        ->postJson("/tools/radicar-solicitud/firma/{$prog->id}/anestesia")
        ->json('url');
    $token = basename((string) $url);

    $cuerpo = ['nombre' => 'Juan Salazar', 'documento' => '1113642429', 'firma' => dataUrlDeFirma()];

    $this->post("/tools/firma-consentimiento/{$token}", $cuerpo)->assertOk();
    $this->postJson("/tools/firma-consentimiento/{$token}", $cuerpo)
        ->assertStatus(422)
        ->assertJsonPath('message', 'Este consentimiento ya quedó firmado.');

    // Vencido: el enlace deja de servir aunque nadie lo haya usado.
    FirmaConsentimiento::where('codrad', $caso->codrad)->update([
        'estado' => 'pendiente',
        'expira_at' => now()->subMinute(),
    ]);

    $this->postJson("/tools/firma-consentimiento/{$token}", $cuerpo)->assertStatus(422);
    $this->get("/tools/firma-consentimiento/{$token}")
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('estado', 'vencido'));
});

test('un token inventado no revela nada ni deja firmar', function () {
    $falso = str_repeat('a', 64);

    $this->get("/tools/firma-consentimiento/{$falso}")
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('estado', 'invalido'));

    $this->postJson("/tools/firma-consentimiento/{$falso}", [
        'nombre' => 'Quien Sea',
        'documento' => '999',
        'firma' => dataUrlDeFirma(),
    ])->assertStatus(422);
});

test('una firma que no es un PNG de verdad se rechaza', function () {
    $admin = User::factory()->create();
    [, $prog] = casoProgramadoConPaquete();

    $url = $this->actingAs($admin)
        ->postJson("/tools/radicar-solicitud/firma/{$prog->id}/anestesia")
        ->json('url');

    $this->postJson('/tools/firma-consentimiento/'.basename((string) $url), [
        'nombre' => 'Juan Salazar',
        'documento' => '1113642429',
        'firma' => 'data:image/png;base64,'.base64_encode('esto no es un png'),
    ])->assertStatus(422);
});

test('sin paquete no hay consentimiento que firmar', function () {
    $admin = User::factory()->create();
    [$caso, $prog] = casoProgramadoConPaquete();
    $caso->update(['paquete' => null]);

    $this->actingAs($admin)
        ->postJson("/tools/radicar-solicitud/firma/{$prog->id}/anestesia")
        ->assertStatus(422)
        ->assertJsonPath('message', 'La radicación no tiene paquete PDF cargado: no hay consentimiento que firmar.');
});

test('si el consentimiento vino escaneado se pide dónde va la firma', function () {
    $admin = User::factory()->create();
    [, $prog] = casoProgramadoConPaquete(paqueteEscaneado());

    $this->actingAs($admin)
        ->postJson("/tools/radicar-solicitud/firma/{$prog->id}/anestesia")
        // 200 y no 422: un paquete escaneado es lo corriente, así que señalar
        // el sitio es un paso del trámite y no la falla de nada. Con 422 el
        // navegador dejaba un error en consola en cada firma.
        ->assertOk()
        ->assertJsonPath('requiereUbicacion', true)
        ->assertJsonPath('paginasPaquete', 1)
        // La página aproximada del formato (15) no cabe en un paquete de una
        // sola hoja: el visor abre en la que hay.
        ->assertJsonPath('paginaSugerida', 1);
});

test('el visor abre donde se señaló la última vez, aunque fuera en otro caso', function () {
    $admin = User::factory()->create();

    // Un caso anterior donde alguien ya señaló el bloque en la hoja 11.
    [, $viejo] = casoProgramadoConPaquete(paqueteEscaneado(12));
    $this->actingAs($admin)
        ->postJson("/tools/radicar-solicitud/firma/{$viejo->id}/anestesia", ['pagina_manual' => 11])
        ->assertOk();

    // El paquete de otro caso, de 20 hojas, que tampoco tiene texto.
    [, $prog] = casoProgramadoConPaquete(paqueteEscaneado(20));

    $this->actingAs($admin)
        ->postJson("/tools/radicar-solicitud/firma/{$prog->id}/anestesia")
        ->assertOk()
        ->assertJsonPath('paginaSugerida', 11);

    // Lo señalado para la anestesia no arrastra la firma del profesional:
    // cada bloque va en su hoja y aprende por separado.
    $this->actingAs($admin)
        ->postJson("/tools/radicar-solicitud/firma/{$prog->id}/profesional")
        ->assertOk()
        ->assertJsonPath('paginaSugerida', 8);
});

test('en un escaneado se puede señalar sobre la página dónde va cada dato', function () {
    $admin = User::factory()->create();
    [$caso, $prog] = casoProgramadoConPaquete(paqueteEscaneado());

    // Lo que manda el navegador tras marcar los tres puntos sobre la imagen de
    // la página: coordenadas del PDF, con el origen abajo a la izquierda.
    $this->actingAs($admin)
        ->postJson("/tools/radicar-solicitud/firma/{$prog->id}/profesional", [
            'ubicacion' => [
                'pagina' => 1,
                'nombre' => [220, 600],
                'documento' => [220, 575],
                'firma' => [90, 520],
            ],
        ])
        ->assertOk();

    $firma = FirmaConsentimiento::where('codrad', $caso->codrad)->sole();
    expect($firma->origen_pagina)->toBe('manual')
        ->and($firma->ubicaciones['profesional']['manual'])->toBeTrue();

    // Pedir otro QR no obliga a volver a señalar: lo marcado se conserva.
    $this->actingAs($admin)
        ->postJson("/tools/radicar-solicitud/firma/{$prog->id}/profesional")
        ->assertOk()
        ->assertJsonPath('pagina', 1);

    $nuevo = FirmaConsentimiento::where('codrad', $caso->codrad)
        ->where('estado', 'pendiente')
        ->sole();

    // Comparación laxa: al guardarse como JSON, un 220.0 vuelve como 220.
    expect($nuevo->ubicaciones['profesional'])->toEqual([
        'pagina' => 1,
        'nombre' => [220.0, 600.0],
        'documento' => [220.0, 575.0],
        'firma' => [90.0, 520.0],
        'manual' => true,
        'piso' => null,
    ]);
});

test('la hoja donde autoriza el paciente se ubica por su texto, y ahí se firma encima del renglón', function () {
    $admin = User::factory()->create();
    [$caso, $prog] = casoProgramadoConPaquete();

    $this->actingAs($admin)
        ->postJson("/tools/radicar-solicitud/firma/{$prog->id}/paciente")
        ->assertOk();

    $firma = FirmaConsentimiento::where('codrad', $caso->codrad)->sole();
    $sitio = $firma->ubicaciones['paciente'];

    expect($firma->pagina)->toBe(4)
        ->and($firma->origen_pagina)->toBe('texto')
        // En esta hoja se firma en el recuadro que queda ENCIMA del renglón
        // "Firma del paciente:", y no debajo como en los otros dos bloques.
        ->and($sitio['sobre'])->toBeTrue()
        // El techo es el renglón impreso que la firma no debe tapar.
        ->and($sitio['techo'])->toBeGreaterThan($sitio['firma'][1])
        // La hoja no tiene renglón "Nombre": el nombre se escribe en el
        // mismo de la firma, a su derecha.
        ->and($sitio['nombre'])->toBe($sitio['firma'])
        ->and($sitio['documento'])->not->toBeNull()
        // Y los otros dos bloques se leyeron igual que siempre.
        ->and($firma->ubicaciones['anestesia']['pagina'])->toBe(3)
        ->and($firma->ubicaciones['anestesia']['sobre'])->toBeFalse();
});

test('el paciente firma desde el celular y el navegador recibe dónde va su firma', function () {
    $admin = User::factory()->create();
    [, $prog] = casoProgramadoConPaquete();

    firmarDesdeElCelular($prog, 'paciente', 'Laura Sofia Martinez Rodriguez', '1007837058', $admin);

    $firmas = $this->actingAs($admin)
        ->getJson("/tools/radicar-solicitud/firma/{$prog->id}")
        ->assertOk()
        ->json('firmas');

    $delPaciente = collect($firmas)->firstWhere('tipo', 'paciente');

    expect($delPaciente['rotulo'])->toBe('Paciente que autoriza el procedimiento')
        // El servidor lo guarda en mayúsculas, igual que el formato impreso.
        ->and($delPaciente['nombre'])->toBe('LAURA SOFIA MARTINEZ RODRIGUEZ')
        ->and($delPaciente['documento'])->toBe('1007837058')
        ->and($delPaciente['ubicacion']['pagina'])->toBe(4)
        ->and($delPaciente['ubicacion']['sobre'])->toBeTrue();
});

test('en un paquete escaneado, el aviso dice qué hoja del paciente hay que buscar', function () {
    $admin = User::factory()->create();
    [, $prog] = casoProgramadoConPaquete(paqueteEscaneado(20));

    $datos = $this->actingAs($admin)
        ->postJson("/tools/radicar-solicitud/firma/{$prog->id}/paciente")
        ->assertOk()
        ->assertJsonPath('requiereUbicacion', true)
        ->json();

    // Así vienen casi todos los paquetes del hospital, de modo que este
    // aviso es lo que de verdad lleva al usuario a la hoja correcta.
    expect($datos['message'])->toContain('el paciente autoriza el procedimiento')
        // El visor abre por la página aproximada del formato; es solo el
        // punto de partida, porque en cuanto alguien señale una se aprende.
        ->and($datos['paginaSugerida'])
        ->toBe(FirmaConsentimiento::PAGINA_APROXIMADA[FirmaConsentimiento::PACIENTE]);
});

test('las tres columnas se asignan por separado en el Gestor de Permisos', function () {
    $claves = collect(Permiso::VISTAS)->pluck('key')->values();

    // Van justo después de los botones que abren las grillas de programados.
    expect($claves->search('radicar-solicitud-firma-anestesia'))
        ->toBe($claves->search('radicar-solicitud-ver-programados-endo') + 1)
        ->and($claves->search('radicar-solicitud-firma-profesional'))
        ->toBe($claves->search('radicar-solicitud-firma-anestesia') + 1)
        ->and($claves->search('radicar-solicitud-firma-paciente'))
        ->toBe($claves->search('radicar-solicitud-firma-profesional') + 1)
        // Vienen apagadas: hacen cambiar un documento clínico.
        ->and(Permiso::VISTAS_OPT_IN)->toContain('radicar-solicitud-firma-anestesia')
        ->and(Permiso::VISTAS_OPT_IN)->toContain('radicar-solicitud-firma-profesional')
        ->and(Permiso::VISTAS_OPT_IN)->toContain('radicar-solicitud-firma-paciente');
});

test('cada grilla de programados tiene sus tres columnas de firma en el Gestor', function () {
    $claves = collect(Permiso::VISTAS)->pluck('key')->values();

    foreach (['hemo', 'cvascular', 'endo'] as $grilla) {
        foreach (['anestesia', 'profesional', 'paciente'] as $columna) {
            $clave = "radicar-solicitud-firma-{$columna}-{$grilla}";

            expect($claves->all())->toContain($clave)
                // Apagadas igual que las de cirugía: cambian un documento
                // clínico y no se reparten solas.
                ->and(Permiso::VISTAS_OPT_IN)->toContain($clave);
        }
    }

    // Las doce van seguidas, detrás de los botones que abren las grillas, para
    // que en el Gestor se lean como un bloque.
    expect($claves->search('radicar-solicitud-firma-paciente-endo'))
        ->toBe($claves->search('radicar-solicitud-firma-anestesia') + 11);
});

test('la columna de cirugía no deja firmar lo que sale en la grilla de Hemodinamia', function () {
    $rol = Role::create(['Nombre' => 'Solo Cirugia', 'Estado' => true]);
    Permiso::create(['role_id' => $rol->id, 'vista' => 'radicar-solicitud', 'ver' => true]);
    Permiso::create(['role_id' => $rol->id, 'vista' => 'radicar-solicitud-firma-anestesia', 'ver' => true]);
    $usuario = User::factory()->create(['rol' => 'Solo Cirugia']);

    [, $prog] = casoProgramadoConPaquete();
    $hemo = EstRadisecundario::create(['Nombre' => 'Programado x Hemodinamia', 'Estado' => true]);
    $prog->update(['codestsecundario' => (string) $hemo->id]);

    // La grilla donde sale la fila la fija su Estado QX, no quien pide la
    // firma: con la columna de cirugía no se llega al consentimiento de
    // Hemodinamia por más que se conozca el id de la programación.
    $this->actingAs($usuario)
        ->postJson("/tools/radicar-solicitud/firma/{$prog->id}/anestesia")
        ->assertForbidden();

    Permiso::create(['role_id' => $rol->id, 'vista' => 'radicar-solicitud-firma-anestesia-hemo', 'ver' => true]);

    $this->actingAs($usuario)
        ->postJson("/tools/radicar-solicitud/firma/{$prog->id}/anestesia")
        ->assertOk();
});

test('tener las columnas de los profesionales no abre la del paciente', function () {
    $rol = rolQueFirma('Quirofano Sin Paciente');
    $usuario = User::factory()->create(['rol' => $rol->Nombre]);
    [, $prog] = casoProgramadoConPaquete();

    $this->actingAs($usuario)
        ->postJson("/tools/radicar-solicitud/firma/{$prog->id}/paciente")
        ->assertForbidden();

    Permiso::create(['role_id' => $rol->id, 'vista' => 'radicar-solicitud-firma-paciente', 'ver' => true]);

    $this->actingAs($usuario)
        ->postJson("/tools/radicar-solicitud/firma/{$prog->id}/paciente")
        ->assertOk();
});

test('sin la sub-vista asignada no se puede pedir ni aplicar la firma', function () {
    $rol = Role::create(['Nombre' => 'Solo Consulta', 'Estado' => true]);
    Permiso::create(['role_id' => $rol->id, 'vista' => 'radicar-solicitud', 'ver' => true]);
    Permiso::create(['role_id' => $rol->id, 'vista' => 'radicar-solicitud-programados', 'ver' => true, 'editar' => true]);
    $usuario = User::factory()->create(['rol' => 'Solo Consulta']);
    [, $prog] = casoProgramadoConPaquete();

    // Ni siquiera con la grilla de programados asignada: la firma es suya.
    $this->actingAs($usuario)
        ->postJson("/tools/radicar-solicitud/firma/{$prog->id}/anestesia")
        ->assertForbidden();
    $this->actingAs($usuario)
        ->getJson("/tools/radicar-solicitud/firma/{$prog->id}/anestesia")
        ->assertForbidden();
    $this->actingAs($usuario)
        ->getJson("/tools/radicar-solicitud/firma/{$prog->id}")
        ->assertForbidden();

    Permiso::create(['role_id' => $rol->id, 'vista' => 'radicar-solicitud-firma-anestesia', 'ver' => true]);

    $this->actingAs($usuario)
        ->postJson("/tools/radicar-solicitud/firma/{$prog->id}/anestesia")
        ->assertOk();
});

test('cada columna se asigna por su lado: la una no abre la otra', function () {
    $rol = Role::create(['Nombre' => 'Solo Anestesia', 'Estado' => true]);
    Permiso::create(['role_id' => $rol->id, 'vista' => 'radicar-solicitud', 'ver' => true]);
    Permiso::create(['role_id' => $rol->id, 'vista' => 'radicar-solicitud-firma-anestesia', 'ver' => true]);
    $usuario = User::factory()->create(['rol' => 'Solo Anestesia']);
    [, $prog] = casoProgramadoConPaquete();

    $this->actingAs($usuario)
        ->postJson("/tools/radicar-solicitud/firma/{$prog->id}/anestesia")
        ->assertOk();
    $this->actingAs($usuario)
        ->postJson("/tools/radicar-solicitud/firma/{$prog->id}/profesional")
        ->assertForbidden();
});

test('un rol con las dos columnas asignadas hace el recorrido completo', function () {
    $rol = rolQueFirma();
    $usuario = User::factory()->create(['rol' => $rol->Nombre]);
    [$caso, $prog] = casoProgramadoConPaquete();

    firmarDesdeElCelular($prog, 'profesional', 'James Zapata Castano', '1144051653', $usuario);
    $firma = FirmaConsentimiento::where('codrad', $caso->codrad)->sole();

    $this->actingAs($usuario)
        ->get("/tools/radicar-solicitud/firma/{$prog->id}/profesional/imagen")
        ->assertOk();

    $this->actingAs($usuario)
        ->post("/tools/radicar-solicitud/firma/{$prog->id}", [
            'paquete' => UploadedFile::fake()->createWithContent('firmado.pdf', paqueteConConsentimientos()),
            'paquete_base' => basename((string) $caso->paquete),
            'firmas' => [$firma->id],
        ])
        ->assertOk();

    expect($firma->fresh()->estampada_at)->not->toBeNull();
});
