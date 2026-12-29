<?php

use App\Models\Auditoria;
use App\Models\Convenio;
use App\Models\CotizacionCaso;
use App\Models\Cups;
use App\Models\CupsAnezado;
use App\Models\CupsEps;
use App\Models\Eps;
use App\Models\Especialidad;
use App\Models\EstRadicado;
use App\Models\EstRadisecundario;
use App\Models\Motivo;
use App\Models\Permiso;
use App\Models\ProgramacionCaso;
use App\Models\RadicarCaso;
use App\Models\Role;
use App\Models\SeguimientoCaso;
use App\Models\Serasignado;
use App\Models\SubEspecialidad;
use App\Models\TrazabilidadCaso;
use App\Models\User;
use App\Support\Sede;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;

test('guests cannot access radicar solicitud', function () {
    $this->get('/tools/radicar-solicitud')->assertRedirect(route('login'));
});

test('index renders the radicar page with catalogs and default estado', function () {
    $user = User::factory()->create();
    $recibido = EstRadicado::create(['Nombre' => 'Recibido', 'Estado' => true]);

    $this->actingAs($user)
        ->get('/tools/radicar-solicitud')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('tools/radicar-solicitud')
            ->has('especialidades')
            ->has('estados')
            // 'motivos' ya no se envía: el campo Motivo salió del formulario
            // Aplicar Modificaciones y era su único consumidor.
            ->missing('motivos')
            ->where('defaultEstadoId', $recibido->id)
        );
});

test('estado selects are filtered by the assigned estados of the user role', function () {
    $operador = User::factory()->create(['rol' => 'Operador']);

    $recibido = EstRadicado::create(['Nombre' => 'Recibido', 'Estado' => true]);
    EstRadicado::create(['Nombre' => 'Rechazado', 'Estado' => true]);
    $secA = EstRadisecundario::create(['Nombre' => 'Sec A', 'Estado' => true]);
    EstRadisecundario::create(['Nombre' => 'Sec B', 'Estado' => true]);

    // El rol "Operador" solo tiene asignado un estado de cada tipo.
    $role = Role::where('Nombre', 'Operador')->firstOrFail();
    $role->estadosRadicado()->sync([$recibido->id]);
    $role->estadosSecundarios()->sync([$secA->id]);

    $this->actingAs($operador)
        ->get('/tools/radicar-solicitud')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->has('estados', 1)
            ->where('estados.0.Nombre', 'Recibido')
            ->has('estadosSecundarios', 1)
            ->where('estadosSecundarios.0.Nombre', 'Sec A')
            ->where('defaultEstadoId', $recibido->id)
        );
});

test('a role with no assigned estados sees an empty estado list', function () {
    $operador = User::factory()->create(['rol' => 'Operador']);
    EstRadicado::create(['Nombre' => 'Recibido', 'Estado' => true]);
    EstRadisecundario::create(['Nombre' => 'Sec A', 'Estado' => true]);

    // El rol "Operador" no tiene estados asignados.
    $this->actingAs($operador)
        ->get('/tools/radicar-solicitud')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->has('estados', 0)
            ->has('estadosSecundarios', 0)
            ->where('defaultEstadoId', null)
        );
});

test('super admin sees all estados regardless of role assignments', function () {
    $admin = User::factory()->create(); // rol Super Admin por defecto

    EstRadicado::create(['Nombre' => 'Recibido', 'Estado' => true]);
    EstRadicado::create(['Nombre' => 'Rechazado', 'Estado' => true]);
    EstRadisecundario::create(['Nombre' => 'Sec A', 'Estado' => true]);

    $this->actingAs($admin)
        ->get('/tools/radicar-solicitud')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->has('estados', 2)
            ->has('estadosSecundarios', 1)
        );
});

test('a caso can be radicado', function () {
    $user = User::factory()->create();
    $recibido = EstRadicado::create(['Nombre' => 'Recibido', 'Estado' => true]);
    $cups = Cups::create(['Nombre' => 'Procedimiento', 'Estado' => true]);
    User::factory()->create(['rol' => 'paciente', 'Numero_D' => '1234567890']);

    $this->actingAs($user)
        ->from('/tools/radicar-solicitud')
        ->post('/tools/radicar-solicitud', [...radicacionCompleta($user, $recibido, $cups), ...[
            'Ndocumento' => '1234567890',
        ]])
        ->assertRedirect(route('tools.radicar-solicitud'));

    $caso = RadicarCaso::where('Ndocumento', '1234567890')->firstOrFail();

    expect($caso->estRad)->toBe((string) $recibido->id)
        // OB TFX se guarda firmada con quién la escribió y cuándo.
        ->and($caso->ObservacionTFX)->toStartWith('Observación de prueba');
});

test('radicar requires the document number', function () {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->from('/tools/radicar-solicitud')
        ->post('/tools/radicar-solicitud', [])
        ->assertSessionHasErrors(['Ndocumento']);
});

test('a caso saves its procedimientos into cuvsAnezados', function () {
    $user = User::factory()->create();
    $cups = Cups::create(['Nombre' => 'Procedimiento Uno', 'Estado' => true]);
    $recibido = EstRadicado::create(['Nombre' => 'Recibido', 'Estado' => true]);
    User::factory()->create(['rol' => 'paciente', 'Numero_D' => '555']);

    $this->actingAs($user)
        ->from('/tools/radicar-solicitud')
        ->post('/tools/radicar-solicitud', [...radicacionCompleta($user, $recibido, $cups), ...[
            'Ndocumento' => '555',
            'procedimientos' => [
                ['cusv_id' => $cups->id, 'N_Autorizacion' => 'AUT-001'],
            ],
        ]])
        ->assertRedirect(route('tools.radicar-solicitud'));

    $caso = RadicarCaso::where('Ndocumento', '555')->firstOrFail();

    $this->assertDatabaseHas('cuvsAnezados', [
        'codRadicado' => (string) $caso->codrad,
        'cusv_id' => $cups->id,
        'N_Autorizacion' => 'AUT-001',
    ]);
});

test('buscar paciente returns user data by document number', function () {
    $user = User::factory()->create();
    User::factory()->create([
        'name' => 'Juan',
        'Apellido1' => 'Pérez',
        'Numero_D' => '987654',
        'tipo_Docu' => 'CC',
        'Eps' => 'Nueva EPS',
        'Telefono1' => '3000000',
    ]);

    $this->actingAs($user)
        ->getJson('/tools/radicar-solicitud/buscar-paciente?documento=987654')
        ->assertOk()
        ->assertJson([
            'found' => true,
            'tipo_Docu' => 'CC',
            'eps' => 'Nueva EPS',
        ]);
});

test('buscar paciente reports not found for unknown document', function () {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->getJson('/tools/radicar-solicitud/buscar-paciente?documento=000000')
        ->assertOk()
        ->assertJson(['found' => false]);
});

test('buscar paciente returns the cups agreements of the patient EPS', function () {
    $user = User::factory()->create();
    $eps = Eps::create(['Nombre' => 'EPS PRUEBA', 'Estado' => true]);
    $cups = Cups::create(['Nombre' => 'Paquete X', 'CodCupsHuv' => 'P00999', 'Estado' => true]);
    CupsEps::create(['eps_id' => $eps->id, 'cuvs_id' => $cups->id, 'Estado' => true]);
    User::factory()->create(['Numero_D' => '7777', 'Eps' => 'EPS PRUEBA']);

    $this->actingAs($user)
        ->getJson('/tools/radicar-solicitud/buscar-paciente?documento=7777')
        ->assertOk()
        ->assertJson(['found' => true, 'eps' => 'EPS PRUEBA'])
        ->assertJsonFragment(['CodCupsHuv' => 'P00999']);
});

test('buscar paciente returns no agreements when the EPS has none', function () {
    $user = User::factory()->create();
    Eps::create(['Nombre' => 'EPS SIN ACUERDOS', 'Estado' => true]);
    User::factory()->create(['Numero_D' => '8888', 'Eps' => 'EPS SIN ACUERDOS']);

    $this->actingAs($user)
        ->getJson('/tools/radicar-solicitud/buscar-paciente?documento=8888')
        ->assertOk()
        ->assertJson(['found' => true, 'acuerdos' => []]);
});

test('buscar caso returns the case detail by consecutivo', function () {
    $user = User::factory()->create();
    $caso = RadicarCaso::create(['Ndocumento' => '123', 'estRad' => '1']);

    $this->actingAs($user)
        ->getJson('/tools/radicar-solicitud/buscar-caso?q='.$caso->codrad)
        ->assertOk()
        ->assertJson(['found' => true])
        ->assertJsonPath('caso.codrad', $caso->codrad);
});

test('buscar caso finds a case by patient document', function () {
    $user = User::factory()->create();
    RadicarCaso::create(['Ndocumento' => '555777', 'estRad' => '1']);

    $this->actingAs($user)
        ->getJson('/tools/radicar-solicitud/buscar-caso?q=555777')
        ->assertOk()
        ->assertJson(['found' => true])
        ->assertJsonPath('caso.Ndocumento', '555777');
});

test('aplicar modificacion logs a trazabilidad record and updates the case', function () {
    $user = User::factory()->create();
    $caso = RadicarCaso::create(['Ndocumento' => '999']);

    $estadoQx = EstRadisecundario::create(['Nombre' => 'En Revisión', 'Estado' => true]);

    $this->actingAs($user)
        ->postJson("/tools/radicar-solicitud/{$caso->codrad}/seguimiento", [
            'codestsecundario' => (string) $estadoQx->id,
            'ObservacionCCX' => 'Revisión',
        ])
        ->assertOk()
        ->assertJson(['ok' => true]);

    $this->assertDatabaseHas('seguimiento_caso', [
        'codrad' => $caso->codrad,
        'codestsecundario' => (string) $estadoQx->id,
        'user_id' => $user->id,
    ]);

    $caso->refresh();
    expect($caso->codestsecundario)->toBe((string) $estadoQx->id);
    // Observaciones CCX queda firmado con quien lo anexó.
    expect($caso->ObservacionCCX)->toStartWith('Revisión')
        ->and($caso->ObservacionCCX)->toContain($user->name);
});

test('la Fecha Recibido Serv se sella sola y se ve en la consulta y en el informe', function () {
    // La fecha ya no se diligencia: la sella la radicación el día en que su
    // Estado Actual pasa a uno que lleve la palabra "Recibido". Lo que se fija
    // aquí es que desde ahí llegue a la consulta y a TODA fila del informe;
    // el sello en sí se cubre en FechaRecibidoServTest.
    Carbon::setTestNow('2026-08-24 09:00:00');

    $user = User::factory()->create();
    $cotizado = EstRadicado::create(['Nombre' => 'Cotizado para Autorizacion', 'Estado' => true]);
    $recibido = EstRadicado::create(['Nombre' => 'Recibido', 'Estado' => true]);
    // Nace en un estado que no sella: así el movimiento de abajo sí es el
    // cambio que la sella.
    $caso = RadicarCaso::create(['Ndocumento' => '9975', 'estRad' => (string) $cotizado->id]);

    $this->actingAs($user)
        ->postJson("/tools/radicar-solicitud/{$caso->codrad}/seguimiento", [
            'estRad' => (string) $recibido->id,
        ])
        ->assertOk()
        ->assertJsonPath('caso.fecreci', '2026-08-24');

    $this->assertDatabaseHas('seguimiento_caso', [
        'codrad' => $caso->codrad,
        'fecreci' => '2026-08-24',
        'user_id' => $user->id,
    ]);

    expect($caso->refresh()->fecreci->format('Y-m-d'))->toBe('2026-08-24');

    // Se rotula distinto de la fecha de radicación (created_at) para que en la
    // bitácora se distinga de la Fecha Recibido de Nueva Radicación.
    $this->assertDatabaseHas('trazabilidad_caso', [
        'codrad' => $caso->codrad,
        'campo' => 'fecreci',
        'etiqueta' => 'Fecha Recibido Serv',
        'nuevo' => '2026-08-24',
    ]);

    // Se ve en la consulta por consecutivo, no solo en el informe.
    $this->actingAs($user)
        ->getJson('/tools/radicar-solicitud/buscar-caso?q='.$caso->codrad)
        ->assertOk()
        ->assertJsonPath('caso.fecreci', '2026-08-24');

    // Y acompaña a TODA fila del informe del caso, incluidas las de la
    // bitácora, que antes la traían siempre vacía.
    $filas = collect(
        $this->actingAs($user)
            ->getJson('/tools/radicar-solicitud/informe?consecutivo='.$caso->codrad)
            ->assertOk()
            ->json('rows')
    );

    expect($filas)->not->toBeEmpty()
        ->and($filas->pluck('fechaRecibidoDev')->unique()->all())->toBe(['2026-08-24']);

    Carbon::setTestNow();
});

test('la consulta muestra vacia la Fecha Recibido Serv mientras el servicio no reciba', function () {
    // Es lo que la vista rotula "Sin recibir por el servicio": el caso existe
    // y su estado todavía no lleva la palabra "Recibido", así que nada ha
    // sellado la fecha.
    $user = User::factory()->create();
    $caso = RadicarCaso::create(['Ndocumento' => '9976', 'estRad' => '1']);

    $this->actingAs($user)
        ->getJson('/tools/radicar-solicitud/buscar-caso?q='.$caso->codrad)
        ->assertOk()
        ->assertJsonPath('caso.fecreci', null);
});

test('la consulta recupera la Fecha Recibido Serv del seguimiento cuando el caso no la tiene', function () {
    // Radicaciones antiguas guardaron la fecha solo en la foto del
    // seguimiento. Sin este respaldo se consultarían como no recibidas.
    $user = User::factory()->create();
    $caso = RadicarCaso::create(['Ndocumento' => '9977', 'estRad' => '1']);

    SeguimientoCaso::create([
        'codrad' => $caso->codrad,
        'user_id' => $user->id,
        'fecreci' => '2026-08-10',
    ]);
    // El seguimiento más reciente que sí trae fecha es el que manda.
    SeguimientoCaso::create([
        'codrad' => $caso->codrad,
        'user_id' => $user->id,
        'fecreci' => '2026-08-18',
    ]);
    SeguimientoCaso::create([
        'codrad' => $caso->codrad,
        'user_id' => $user->id,
        'ObservacionCCX' => 'Sin fecha: no debe borrar la anterior',
    ]);

    expect($caso->refresh()->fecreci)->toBeNull();

    $this->actingAs($user)
        ->getJson('/tools/radicar-solicitud/buscar-caso?q='.$caso->codrad)
        ->assertOk()
        ->assertJsonPath('caso.fecreci', '2026-08-18');
});

test('MAOS se guarda, queda en la bitacora y llega a la grilla de informes', function () {
    $user = User::factory()->create();
    $caso = RadicarCaso::create(['Ndocumento' => '9980', 'estRad' => '1']);

    $this->actingAs($user)
        ->postJson("/tools/radicar-solicitud/{$caso->codrad}/seguimiento", [
            'maos' => true,
        ])
        ->assertOk();

    expect($caso->refresh()->maos)->toBeTrue();

    $this->assertDatabaseHas('trazabilidad_caso', [
        'codrad' => $caso->codrad,
        'evento' => 'seguimiento',
        'campo' => 'maos',
        'etiqueta' => 'MAOS',
        'anterior' => 'No',
        'nuevo' => 'Sí',
    ]);

    $fila = collect(
        $this->actingAs($user)
            ->getJson('/tools/radicar-solicitud/informe?consecutivo='.$caso->codrad)
            ->assertOk()
            ->json('rows')
    )->first();
    expect($fila['maos'])->toBeTrue();

    // Desmarcarlo también se aplica: "No" es un valor, no un campo vacío.
    $this->actingAs($user)
        ->postJson("/tools/radicar-solicitud/{$caso->codrad}/seguimiento", [
            'maos' => false,
        ])
        ->assertOk();

    expect($caso->refresh()->maos)->toBeFalse();
    $this->assertDatabaseHas('trazabilidad_caso', [
        'codrad' => $caso->codrad,
        'campo' => 'maos',
        'anterior' => 'Sí',
        'nuevo' => 'No',
    ]);
});

test('aplicar modificacion ya no acepta el motivo', function () {
    $user = User::factory()->create();
    $caso = RadicarCaso::create(['Ndocumento' => '9970']);
    $motivo = Motivo::create(['Nombre' => 'Paquete Incompleto', 'Estado' => true]);

    // El campo salió del formulario: aunque llegue en la petición, se ignora.
    $this->actingAs($user)
        ->postJson("/tools/radicar-solicitud/{$caso->codrad}/seguimiento", [
            'estcod' => (string) $motivo->id,
        ])
        ->assertOk();

    expect($caso->refresh()->estcod)->toBeNull();
    $this->assertDatabaseMissing('seguimiento_caso', [
        'codrad' => $caso->codrad,
        'estcod' => (string) $motivo->id,
    ]);
});

test('informe returns the trazabilidad rows with subespecialidad and observacion', function () {
    $user = User::factory()->create();
    $caso = RadicarCaso::create(['Ndocumento' => '321', 'estRad' => '1']);
    SubEspecialidad::create([
        'Nombre' => 'SubX',
        'cod_SubEspecialidad' => 'SX1',
        'Estado' => true,
    ]);
    SeguimientoCaso::create([
        'codrad' => $caso->codrad,
        'codsubesp' => 'SX1',
        'ObservacionCCX' => 'Obs prueba',
        'user_id' => $user->id,
    ]);

    $this->actingAs($user)
        ->getJson('/tools/radicar-solicitud/informe')
        ->assertOk()
        ->assertJsonFragment(['codrad' => $caso->codrad])
        ->assertJsonFragment(['subespecialidad' => 'SubX'])
        ->assertJsonFragment(['observacion' => 'Obs prueba']);
});

test('el informe muestra TODAS las radicaciones aunque no tengan cambios', function () {
    $user = User::factory()->create();
    $unoSinCambios = RadicarCaso::create(['Ndocumento' => '8001', 'estRad' => '1']);
    $otroSinCambios = RadicarCaso::create(['Ndocumento' => '8002', 'estRad' => '1']);

    $rows = $this->actingAs($user)
        ->getJson('/tools/radicar-solicitud/informe')
        ->assertOk()
        ->json('rows');

    $casos = collect($rows)->pluck('codrad')->unique();
    expect($casos)->toContain($unoSinCambios->codrad)
        ->and($casos)->toContain($otroSinCambios->codrad);
});

test('cambiar el estado desde Modificar Radicado deja registro con el antes y el despues', function () {
    $admin = User::factory()->create();
    $recibido = EstRadicado::create(['Nombre' => 'Recibido', 'Estado' => true]);
    $autorizado = EstRadicado::create(['Nombre' => 'Autorizado', 'Estado' => true]);
    $cups = Cups::create(['Nombre' => 'Proc Uno', 'Estado' => true]);
    $caso = RadicarCaso::create([
        'Ndocumento' => '8100',
        'estRad' => (string) $recibido->id,
    ]);

    $this->actingAs($admin)->putJson("/tools/radicar-solicitud/{$caso->codrad}", [
        'codservicio' => servicioDePrueba(),
        'Codesp' => especialidadDePrueba(),
        'codMed' => (string) $admin->id,
        'estRad' => (string) $autorizado->id,
        'fecAutorizacion' => '2026-07-28',
        'fechavenautorizacion' => '2026-08-28',
        'procedimientos' => [['cusv_id' => $cups->id, 'N_Autorizacion' => 'A1']],
    ])->assertOk();

    $this->assertDatabaseHas('trazabilidad_caso', [
        'codrad' => $caso->codrad,
        'evento' => 'modificacion',
        'campo' => 'estRad',
        'etiqueta' => 'Estado Actual',
        'anterior' => 'Recibido',
        'nuevo' => 'Autorizado',
        'user_id' => $admin->id,
    ]);

    // Y ese cambio se ve en la grilla del informe.
    $rows = $this->actingAs($admin)
        ->getJson('/tools/radicar-solicitud/informe')
        ->assertOk()
        ->json('rows');

    $cambio = collect($rows)->firstWhere('campo', 'Estado Actual');
    expect($cambio)->not->toBeNull()
        ->and($cambio['anterior'])->toBe('Recibido')
        ->and($cambio['nuevo'])->toBe('Autorizado')
        ->and($cambio['tipo'])->toBe('Cambio');
});

test('radicar un caso deja el evento de creacion en la bitacora', function () {
    $user = User::factory()->create();
    $caso = RadicarCaso::create(['Ndocumento' => '8200', 'estRad' => '1']);

    // Un caso creado directamente (sin pasar por store) no tiene bitácora,
    // pero igual debe aparecer en el informe como radicación sin cambios.
    $rows = $this->actingAs($user)
        ->getJson('/tools/radicar-solicitud/informe')
        ->assertOk()
        ->json('rows');

    $fila = collect($rows)->firstWhere('codrad', $caso->codrad);
    expect($fila)->not->toBeNull()
        ->and($fila['tipo'])->toBe('Radicación')
        ->and($fila['campo'])->toBe('Sin cambios registrados');
});

test('aplicar modificacion cambia el estado y solo acepta los del rol', function () {
    $rol = Role::create(['Nombre' => 'Gestor Seg', 'Estado' => true]);
    $operador = User::factory()->create(['rol' => 'Gestor Seg']);
    Permiso::create([
        'role_id' => $rol->id,
        'vista' => 'radicar-solicitud',
        'ver' => true,
        'crear' => true,
        'editar' => true,
        'borrar' => true,
    ]);

    $recibido = EstRadicado::create(['Nombre' => 'Recibido', 'Estado' => true]);
    $autorizado = EstRadicado::create(['Nombre' => 'Autorizado', 'Estado' => true]);
    $ajeno = EstRadicado::create(['Nombre' => 'Anulado', 'Estado' => true]);

    // Al rol solo se le asignan dos de los tres estados.
    $rol->estadosRadicado()->sync([$recibido->id, $autorizado->id]);

    $caso = RadicarCaso::create([
        'Ndocumento' => '9960',
        'estRad' => (string) $recibido->id,
    ]);

    $this->actingAs($operador)
        ->postJson("/tools/radicar-solicitud/{$caso->codrad}/seguimiento", [
            'estRad' => (string) $autorizado->id,
        ])
        ->assertOk();

    expect($caso->refresh()->estRad)->toBe((string) $autorizado->id);

    $this->assertDatabaseHas('trazabilidad_caso', [
        'codrad' => $caso->codrad,
        'evento' => 'seguimiento',
        'campo' => 'estRad',
        'etiqueta' => 'Estado Actual',
        'anterior' => 'Recibido',
        'nuevo' => 'Autorizado',
    ]);

    // Un estado que el rol no tiene asignado se rechaza y el caso no cambia.
    $this->actingAs($operador)
        ->postJson("/tools/radicar-solicitud/{$caso->codrad}/seguimiento", [
            'estRad' => (string) $ajeno->id,
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['estRad']);

    expect($caso->refresh()->estRad)->toBe((string) $autorizado->id);
});

test('aplicar modificacion registra el cambio campo a campo', function () {
    $user = User::factory()->create();
    $sub = SubEspecialidad::create([
        'Nombre' => 'Cirugía de Mano',
        'cod_SubEspecialidad' => 'CM1',
        'Estado' => true,
    ]);
    $caso = RadicarCaso::create(['Ndocumento' => '8300', 'estRad' => '1']);

    $this->actingAs($user)
        ->postJson("/tools/radicar-solicitud/{$caso->codrad}/seguimiento", [
            'codsubesp' => $sub->cod_SubEspecialidad,
            'codestsecundario' => (string) EstRadisecundario::create([
                'Nombre' => 'Programado',
                'Estado' => true,
            ])->id,
            'venc_anestesia' => '2026-09-01',
        ])
        ->assertOk();

    $this->assertDatabaseHas('trazabilidad_caso', [
        'codrad' => $caso->codrad,
        'evento' => 'seguimiento',
        'campo' => 'codsubesp',
        'etiqueta' => 'Subespecialidad',
        'nuevo' => 'Cirugía de Mano',
    ]);
    // El estado secundario ahora se llama Estado QX en toda la interfaz.
    $this->assertDatabaseHas('trazabilidad_caso', [
        'codrad' => $caso->codrad,
        'campo' => 'codestsecundario',
        'etiqueta' => 'Estado QX',
        'nuevo' => 'Programado',
    ]);
    $this->assertDatabaseHas('trazabilidad_caso', [
        'codrad' => $caso->codrad,
        'campo' => 'venc_anestesia',
        'etiqueta' => 'Vencimiento Anestesia',
        'nuevo' => '2026-09-01',
    ]);
});

test('el informe NO se recorta por los estados del rol, pero la grilla del Historial sí', function () {
    // La pestaña INFORMES es la vista de auditoría: muestra todas las
    // radicaciones sin importar el estado ni el rol de quien consulta. El
    // Historial conserva su restricción, que es justo lo que las diferencia.
    $rol = Role::create(['Nombre' => 'Gestor Ciau', 'Estado' => true]);
    $operador = User::factory()->create(['rol' => 'Gestor Ciau']);

    $permitido = EstRadicado::create(['Nombre' => 'Recibido', 'Estado' => true]);
    $vetado = EstRadicado::create(['Nombre' => 'Anulado', 'Estado' => true]);

    // El rol solo tiene autorizado ver las radicaciones en "Recibido".
    $rol->estadosGrilla()->sync([$permitido->id]);

    $enEstadoDelRol = RadicarCaso::create([
        'Ndocumento' => '8700',
        'estRad' => (string) $permitido->id,
    ]);
    $enOtroEstado = RadicarCaso::create([
        'Ndocumento' => '8701',
        'estRad' => (string) $vetado->id,
    ]);

    Permiso::create([
        'role_id' => $rol->id,
        'vista' => 'radicar-solicitud',
        'ver' => true,
        'crear' => true,
        'editar' => true,
        'borrar' => true,
    ]);
    // Con la grilla del Historial encendida se puede comprobar que ESA sí
    // sigue recortada.
    Permiso::create(['role_id' => $rol->id, 'vista' => 'radicar-solicitud-grilla', 'ver' => true]);

    $codrads = collect(
        $this->actingAs($operador)
            ->getJson('/tools/radicar-solicitud/informe')
            ->assertOk()
            ->json('rows')
    )->pluck('codrad');

    expect($codrads)->toContain($enEstadoDelRol->codrad)
        ->and($codrads)->toContain($enOtroEstado->codrad);

    // La grilla del Historial sigue mostrando solo los estados del rol.
    $this->actingAs($operador)
        ->get('/tools/radicar-solicitud')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('casosLista', fn ($lista) => collect($lista)->pluck('codrad')->contains($enEstadoDelRol->codrad)
                && ! collect($lista)->pluck('codrad')->contains($enOtroEstado->codrad))
            ->etc()
        );

    // Un Super Admin ve lo mismo en el informe.
    $root = User::factory()->create();
    $codradsRoot = collect(
        $this->actingAs($root)
            ->getJson('/tools/radicar-solicitud/informe')
            ->assertOk()
            ->json('rows')
    )->pluck('codrad');

    expect($codradsRoot)->toContain($enEstadoDelRol->codrad)
        ->and($codradsRoot)->toContain($enOtroEstado->codrad);
});

test('el estado secundario asignado al rol no filtra la grilla', function () {
    $rol = Role::create(['Nombre' => 'Gestor Sec', 'Estado' => true]);
    $operador = User::factory()->create(['rol' => 'Gestor Sec']);

    $secPermitido = EstRadisecundario::create(['Nombre' => 'En trámite', 'Estado' => true]);
    $secVetado = EstRadisecundario::create(['Nombre' => 'Devuelto', 'Estado' => true]);

    // El rol tiene un estado secundario asignado, pero eso no debe recortar
    // lo que ve: el campo tiene otras funciones todavía por definir y las
    // radicaciones nacen sin él, así que filtrar por ahí vaciaba la grilla.
    $rol->estadosSecGrilla()->sync([$secPermitido->id]);

    $conEseSecundario = RadicarCaso::create([
        'Ndocumento' => '8800',
        'estRad' => '1',
        'codestsecundario' => (string) $secPermitido->id,
    ]);
    $conOtroSecundario = RadicarCaso::create([
        'Ndocumento' => '8801',
        'estRad' => '1',
        'codestsecundario' => (string) $secVetado->id,
    ]);
    $sinSecundario = RadicarCaso::create([
        'Ndocumento' => '8802',
        'estRad' => '1',
    ]);

    Permiso::create([
        'role_id' => $rol->id,
        'vista' => 'radicar-solicitud',
        'ver' => true,
        'crear' => true,
        'editar' => true,
        'borrar' => true,
    ]);

    $codrads = collect(
        $this->actingAs($operador)
            ->getJson('/tools/radicar-solicitud/informe')
            ->assertOk()
            ->json('rows')
    )->pluck('codrad');

    expect($codrads)->toContain($conEseSecundario->codrad)
        ->and($codrads)->toContain($conOtroSecundario->codrad)
        ->and($codrads)->toContain($sinSecundario->codrad);
});

test('cambiar fecha, estado u observacion de una cotizacion deja registro', function () {
    $admin = User::factory()->create();
    $caso = RadicarCaso::create(['Ndocumento' => '8500', 'estRad' => '1']);
    $cot = CotizacionCaso::create([
        'codrad' => $caso->codrad,
        'user_id' => $admin->id,
        'tercero' => 'Proveedor A',
        'valor' => 1000000,
        'fecha_cotizacion' => '2026-07-01',
        'estado' => '2',
        'observacion' => 'Sin IVA',
    ]);

    // Se cambian solo fecha, estado y observación: tercero y valor intactos.
    $this->actingAs($admin)
        ->postJson("/tools/radicar-solicitud/{$caso->codrad}/cotizaciones", [
            'cotizaciones' => [[
                'id' => $cot->id,
                'tercero' => 'Proveedor A',
                'valor' => 1000000,
                'fecha_cotizacion' => '2026-08-15',
                'estado' => '5',
                'observacion' => 'Con IVA',
            ]],
        ])
        ->assertOk();

    $this->assertDatabaseHas('trazabilidad_caso', [
        'codrad' => $caso->codrad,
        'evento' => 'cotizacion',
        'etiqueta' => 'Cotizaciones',
    ]);
});

test('un caso con cambios nunca se rotula como sin cambios registrados', function () {
    $admin = User::factory()->create();
    $caso = RadicarCaso::create(['Ndocumento' => '8600', 'estRad' => '1']);
    TrazabilidadCaso::create([
        'codrad' => $caso->codrad,
        'user_id' => $admin->id,
        'evento' => 'modificacion',
        'campo' => 'estRad',
        'etiqueta' => 'Estado Actual',
        'anterior' => 'Recibido',
        'nuevo' => 'Autorizado',
    ]);

    $rows = $this->actingAs($admin)
        ->getJson('/tools/radicar-solicitud/informe')
        ->assertOk()
        ->json('rows');

    $filas = collect($rows)->where('codrad', $caso->codrad);
    expect($filas->pluck('campo'))->not->toContain('Sin cambios registrados');
    expect($filas->pluck('campo'))->toContain('Estado Actual');
});

test('el copago se guarda con su valor y queda en la bitacora', function () {
    $admin = User::factory()->create();
    $cups = Cups::create(['Nombre' => 'Proc', 'Estado' => true]);
    $caso = RadicarCaso::create(['Ndocumento' => '9100', 'estRad' => '1']);

    $this->actingAs($admin)->putJson("/tools/radicar-solicitud/{$caso->codrad}", [
        'codservicio' => servicioDePrueba(),
        'Codesp' => especialidadDePrueba(),
        'codMed' => (string) $admin->id,
        'estRad' => '1',
        'copago' => true,
        'valor_copago' => 85000.50,
        'fecAutorizacion' => '2026-07-29',
        'fechavenautorizacion' => '2026-08-29',
        'procedimientos' => [['cusv_id' => $cups->id, 'N_Autorizacion' => 'A1']],
    ])->assertOk();

    $caso->refresh();
    expect($caso->copago)->toBeTrue()
        ->and((float) $caso->valor_copago)->toBe(85000.50);

    $this->assertDatabaseHas('trazabilidad_caso', [
        'codrad' => $caso->codrad,
        'campo' => 'copago',
        'etiqueta' => 'Copago',
        'anterior' => 'No',
        'nuevo' => 'Sí',
    ]);
});

test('marcar copago sin valor es rechazado', function () {
    $admin = User::factory()->create();
    $cups = Cups::create(['Nombre' => 'Proc', 'Estado' => true]);
    $caso = RadicarCaso::create(['Ndocumento' => '9200', 'estRad' => '1']);

    $this->actingAs($admin)
        ->putJson("/tools/radicar-solicitud/{$caso->codrad}", [
            'codservicio' => servicioDePrueba(),
            'Codesp' => especialidadDePrueba(),
            'codMed' => (string) $admin->id,
            'estRad' => '1',
            'copago' => true,
            'fecAutorizacion' => '2026-07-29',
            'fechavenautorizacion' => '2026-08-29',
            'procedimientos' => [['cusv_id' => $cups->id, 'N_Autorizacion' => 'A1']],
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['valor_copago']);
});

test('radicar con un año de mas de 4 digitos se rechaza en el campo', function () {
    // El calendario del navegador deja digitar años como 20226: la regla date
    // los aceptaba y MySQL rechazaba el insert con un error SQL.
    $this->actingAs(User::factory()->create())
        ->from('/tools/radicar-solicitud')
        ->post('/tools/radicar-solicitud', [
            'fentregapro' => '2026-09-15',
            'fecAutorizacion' => '20226-06-25',
            'fechavenautorizacion' => '2026-12-20',
        ])
        ->assertRedirect('/tools/radicar-solicitud')
        ->assertSessionHasErrors([
            'fecAutorizacion' => 'La fecha autorización no es válida: revise el año, debe tener 4 dígitos.',
        ])
        ->assertSessionDoesntHaveErrors(['fentregapro', 'fechavenautorizacion']);
});

test('modificar un radicado con un año de mas de 4 digitos se rechaza', function () {
    $admin = User::factory()->create();
    $cups = Cups::create(['Nombre' => 'Proc', 'Estado' => true]);
    $caso = RadicarCaso::create(['Ndocumento' => '9250', 'estRad' => '1', 'fechavenautorizacion' => '2026-08-29']);

    $this->actingAs($admin)
        ->putJson("/tools/radicar-solicitud/{$caso->codrad}", [
            'codservicio' => servicioDePrueba(),
            'Codesp' => especialidadDePrueba(),
            'codMed' => (string) $admin->id,
            'estRad' => '1',
            'copago' => false,
            'fecAutorizacion' => '2026-07-29',
            'fechavenautorizacion' => '20226-08-29',
            'procedimientos' => [['cusv_id' => $cups->id, 'N_Autorizacion' => 'A1']],
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors([
            'fechavenautorizacion' => 'La fecha vencimiento autorización no es válida: revise el año, debe tener 4 dígitos.',
        ]);

    expect($caso->fresh()->fechavenautorizacion->format('Y-m-d'))->toBe('2026-08-29');
});

test('desmarcar el copago borra el valor guardado', function () {
    $admin = User::factory()->create();
    $cups = Cups::create(['Nombre' => 'Proc', 'Estado' => true]);
    $caso = RadicarCaso::create([
        'Ndocumento' => '9300',
        'estRad' => '1',
        'copago' => true,
        'valor_copago' => 50000,
    ]);

    $this->actingAs($admin)->putJson("/tools/radicar-solicitud/{$caso->codrad}", [
        'codservicio' => servicioDePrueba(),
        'Codesp' => especialidadDePrueba(),
        'codMed' => (string) $admin->id,
        'estRad' => '1',
        'copago' => false,
        // Aunque llegue un valor, sin copago no debe conservarse.
        'valor_copago' => 50000,
        'fecAutorizacion' => '2026-07-29',
        'fechavenautorizacion' => '2026-08-29',
        'procedimientos' => [['cusv_id' => $cups->id, 'N_Autorizacion' => 'A1']],
    ])->assertOk();

    $caso->refresh();
    expect($caso->copago)->toBeFalse()
        ->and($caso->valor_copago)->toBeNull();
});

test('el copago aparece en la grilla de informes', function () {
    $user = User::factory()->create();
    $conCopago = RadicarCaso::create([
        'Ndocumento' => '9500',
        'estRad' => '1',
        'copago' => true,
        'valor_copago' => 85000.50,
    ]);
    $sinCopago = RadicarCaso::create(['Ndocumento' => '9501', 'estRad' => '1']);

    $rows = collect(
        $this->actingAs($user)
            ->getJson('/tools/radicar-solicitud/informe')
            ->assertOk()
            ->json('rows')
    );

    $con = $rows->firstWhere('codrad', $conCopago->codrad);
    $sin = $rows->firstWhere('codrad', $sinCopago->codrad);

    expect($con['copago'])->toBeTrue()
        ->and($con['valorCopago'])->toBe('85000.50')
        ->and($sin['copago'])->toBeFalse()
        ->and($sin['valorCopago'])->toBeNull();
});

test('el paquete se sube, se reemplaza y borra el archivo anterior', function () {
    Storage::fake('public');
    $admin = User::factory()->create();
    $cups = Cups::create(['Nombre' => 'Proc', 'Estado' => true]);
    $caso = RadicarCaso::create(['Ndocumento' => '9600', 'estRad' => '1']);

    $base = [
        'codservicio' => servicioDePrueba(),
        'Codesp' => especialidadDePrueba(),
        'codMed' => (string) $admin->id,
        'estRad' => '1',
        'copago' => false,
        'fecAutorizacion' => '2026-07-29',
        'fechavenautorizacion' => '2026-08-29',
        'procedimientos' => [['cusv_id' => $cups->id, 'N_Autorizacion' => 'A1']],
    ];

    $this->actingAs($admin)->put("/tools/radicar-solicitud/{$caso->codrad}", $base + [
        'paquete' => UploadedFile::fake()->create('uno.pdf', 1024, 'application/pdf'),
    ])->assertOk();

    $primero = $caso->refresh()->paquete;
    expect($primero)->not->toBeNull();
    Storage::disk('public')->assertExists($primero);

    // Al reemplazarlo, el anterior no debe quedar ocupando disco.
    $this->actingAs($admin)->put("/tools/radicar-solicitud/{$caso->codrad}", $base + [
        'paquete' => UploadedFile::fake()->create('dos.pdf', 512, 'application/pdf'),
    ])->assertOk();

    $segundo = $caso->refresh()->paquete;
    expect($segundo)->not->toBe($primero);
    Storage::disk('public')->assertExists($segundo);
    Storage::disk('public')->assertMissing($primero);

    // Sin archivo nuevo se conserva el que ya tenía.
    $this->actingAs($admin)
        ->put("/tools/radicar-solicitud/{$caso->codrad}", $base)
        ->assertOk();
    expect($caso->refresh()->paquete)->toBe($segundo);
});

test('el botón Subir paquete reemplaza el PDF y solo lo usa el rol asignado', function () {
    Storage::fake('public');
    $rol = Role::create(['Nombre' => 'Sube Paquete', 'Estado' => true]);
    $usuario = User::factory()->create(['rol' => 'Sube Paquete']);
    Permiso::create(['role_id' => $rol->id, 'vista' => 'radicar-solicitud', 'ver' => true]);
    $caso = RadicarCaso::create(['Ndocumento' => '9700', 'estRad' => '1']);

    // Sin asignar "Asignar subir paquete" no se permite.
    $this->actingAs($usuario)
        ->postJson("/tools/radicar-solicitud/{$caso->codrad}/paquete", [
            'paquete' => UploadedFile::fake()->create('uno.pdf', 64, 'application/pdf'),
        ])
        ->assertForbidden();

    Permiso::create(['role_id' => $rol->id, 'vista' => 'radicar-solicitud-subir-paquete', 'ver' => true]);

    $this->actingAs($usuario)
        ->postJson("/tools/radicar-solicitud/{$caso->codrad}/paquete", [
            'paquete' => UploadedFile::fake()->create('uno.pdf', 64, 'application/pdf'),
        ])
        ->assertOk()
        ->assertJsonPath('ok', true);

    $primero = $caso->refresh()->paquete;
    Storage::disk('public')->assertExists($primero);

    $this->actingAs($usuario)
        ->postJson("/tools/radicar-solicitud/{$caso->codrad}/paquete", [
            'paquete' => UploadedFile::fake()->create('dos.pdf', 64, 'application/pdf'),
        ])
        ->assertOk();

    $segundo = $caso->refresh()->paquete;
    expect($segundo)->not->toBe($primero);
    Storage::disk('public')->assertExists($segundo);
    Storage::disk('public')->assertMissing($primero);

    // Sin archivo, o con uno que no es PDF, se rechaza.
    $this->actingAs($usuario)
        ->postJson("/tools/radicar-solicitud/{$caso->codrad}/paquete", [])
        ->assertUnprocessable();
    $this->actingAs($usuario)
        ->postJson("/tools/radicar-solicitud/{$caso->codrad}/paquete", [
            'paquete' => UploadedFile::fake()->create('foto.png', 10, 'image/png'),
        ])
        ->assertUnprocessable();

    expect(Permiso::VISTAS_OPT_IN)->toContain('radicar-solicitud-subir-paquete');
});

test('anexar al paquete guarda la unión, deja rastro de los anexos y no pisa un cambio ajeno', function () {
    Storage::fake('public');
    $admin = User::factory()->create();
    $caso = RadicarCaso::create(['Ndocumento' => '9710', 'estRad' => '1']);
    $url = "/tools/radicar-solicitud/{$caso->codrad}/paquete";

    $this->actingAs($admin)
        ->postJson($url, ['paquete' => UploadedFile::fake()->create('original.pdf', 64, 'application/pdf')])
        ->assertOk();
    $original = $caso->refresh()->paquete;

    // El navegador une el paquete vigente con los anexos y manda el resultado.
    $this->actingAs($admin)
        ->postJson($url, [
            'paquete' => UploadedFile::fake()->create('paquete.pdf', 128, 'application/pdf'),
            'modo' => 'anexar',
            'paquete_base' => basename($original),
            'anexos' => ['historia.pdf', 'orden.pdf'],
            'paginas_anexadas' => 3,
        ])
        ->assertOk();

    $unido = $caso->refresh()->paquete;
    expect($unido)->not->toBe($original);
    Storage::disk('public')->assertExists($unido);
    Storage::disk('public')->assertMissing($original);
    expect(TrazabilidadCaso::where('codrad', $caso->codrad)->where('etiqueta', 'Anexo al paquete')->value('nuevo'))
        ->toBe('historia.pdf, orden.pdf (3 páginas)');

    // Si el paquete cambió mientras se unía (otro usuario anexó o lo cambió),
    // se rechaza y se conserva el vigente.
    $this->actingAs($admin)
        ->postJson($url, [
            'paquete' => UploadedFile::fake()->create('paquete.pdf', 128, 'application/pdf'),
            'modo' => 'anexar',
            'paquete_base' => basename($original),
            'anexos' => ['tarde.pdf'],
        ])
        ->assertStatus(409);

    expect($caso->refresh()->paquete)->toBe($unido)
        ->and(Storage::disk('public')->allFiles('paquetes'))->toHaveCount(1);
});

test('el paquete se guarda con el radicado y el documento del paciente en el nombre', function () {
    Storage::fake('public');
    $admin = User::factory()->create();
    $cups = Cups::create(['Nombre' => 'Proc', 'Estado' => true]);
    $caso = RadicarCaso::create(['Ndocumento' => '1088223344', 'estRad' => '1']);

    $this->actingAs($admin)->put("/tools/radicar-solicitud/{$caso->codrad}", [
        'codservicio' => servicioDePrueba(),
        'Codesp' => especialidadDePrueba(),
        'codMed' => (string) $admin->id,
        'estRad' => '1',
        'copago' => false,
        'fecAutorizacion' => '2026-07-29',
        'fechavenautorizacion' => '2026-08-29',
        'procedimientos' => [['cusv_id' => $cups->id, 'N_Autorizacion' => 'A1']],
        'paquete' => UploadedFile::fake()->create('escaneo.pdf', 64, 'application/pdf'),
    ])->assertOk();

    // El nombre debe poder leerse desde la consola de S3 sin cruzarlo contra
    // la base: radicado, paciente, y un sufijo que lo hace único por subida.
    expect(basename($caso->refresh()->paquete))
        ->toMatch('/^rad-'.$caso->codrad.'_doc-1088223344_\d{8}-\d{6}-[a-z0-9]{4}\.pdf$/');
});
test('modificar el radicado y subir el PDF no exige ni toca las fechas que manda la petición', function () {
    // Entrega al Servicio y Fecha Recibido Serv salieron del modal Modificar
    // Radicado: son fechas de trazabilidad que diligencian la radicación y el
    // servicio. El modal ya no las manda, y si llegaran se ignoran: aquí van
    // con valores distintos a los guardados y el caso conserva los suyos.
    Storage::fake('public');
    $admin = User::factory()->create();
    $cups = Cups::create(['Nombre' => 'Proc', 'Estado' => true]);
    Especialidad::create(['espcodser' => 'EF1', 'Nombre' => 'Cirugía', 'Estado' => true]);
    // Ninguna de las dos es asignable: las pone sola la radicación al pasar a
    // un estado "Entregado" o "Recibido". Para montar un caso que ya las
    // tenga, se fuerzan.
    $caso = RadicarCaso::create(['Ndocumento' => '9701', 'estRad' => '1']);
    $caso->forceFill(['fentregapro' => '2026-08-20', 'fecreci' => '2026-08-21'])->save();

    $this->actingAs($admin)
        ->put("/tools/radicar-solicitud/{$caso->codrad}", [
            'codservicio' => servicioDePrueba(),
            'Codesp' => 'EF1',
            'codMed' => (string) $admin->id,
            'estRad' => '1',
            'copago' => false,
            // Van con basura a propósito: el endpoint no las valida ni las
            // guarda. Antes 'fecreci' vacía borraba la fecha del caso.
            'fentregapro' => '2026-08-25',
            'fecreci' => '',
            'fecAutorizacion' => '2026-08-19',
            'fechavenautorizacion' => '2026-11-17',
            'procedimientos' => [['cusv_id' => $cups->id, 'N_Autorizacion' => '456710715']],
            'paquete' => UploadedFile::fake()->create('25082026_003.pdf', 64, 'application/pdf'),
        ])
        ->assertOk();

    $caso->refresh();
    expect($caso->fentregapro->format('Y-m-d'))->toBe('2026-08-20')
        ->and($caso->fecreci->format('Y-m-d'))->toBe('2026-08-21')
        ->and($caso->paquete)->not->toBeNull();
});

// Ojo con el alcance de estas dos: comprueban que el endpoint IGNORA lo que
// venga en la petición para esas dos fechas, con el Estado Actual sin cambiar
// (estRad => '1' en los dos casos). Eso no significa que sean inamovibles
// desde aquí: si el estado cambia a uno que lleve la palabra "Entregado" o la
// palabra "Recibido", la radicación sella la fecha que corresponda con el día
// de hoy. Eso se comprueba en EntregaAlServicioTest y en
// FechaRecibidoServTest.
test('Modificar Radicado ignora la Entrega al Servicio y la Fecha Recibido Serv que mande la petición', function () {
    // Las dos salieron del modal porque no las diligencia ningún usuario: las
    // sella sola la radicación con el cambio de Estado Actual. El endpoint ya
    // no las valida ni las acepta: ni las exige si faltan, ni las toca si
    // llegan.
    $admin = User::factory()->create();
    $cups = Cups::create(['Nombre' => 'Proc', 'Estado' => true]);
    Especialidad::create(['espcodser' => 'EF2', 'Nombre' => 'Cirugía', 'Estado' => true]);
    $caso = RadicarCaso::create(['Ndocumento' => '9702', 'estRad' => '1']);
    $caso->forceFill(['fentregapro' => '2026-09-10', 'fecreci' => '2026-09-12'])->save();

    $payload = [
        'codservicio' => servicioDePrueba(),
        'Codesp' => 'EF2',
        'codMed' => (string) $admin->id,
        'estRad' => '1',
        'copago' => false,
        'fecAutorizacion' => '2026-09-14',
        'fechavenautorizacion' => '2026-12-14',
        'ObservacionTFX' => 'Observación nueva',
        'procedimientos' => [['cusv_id' => $cups->id, 'N_Autorizacion' => 'A1']],
    ];

    // Sin mandarlas: el guardado pasa, no se vuelven obligatorias.
    $this->actingAs($admin)
        ->putJson("/tools/radicar-solicitud/{$caso->codrad}", $payload)
        ->assertOk();

    // Mandándolas: se descartan, el caso conserva las suyas.
    $this->actingAs($admin)
        ->putJson("/tools/radicar-solicitud/{$caso->codrad}", [
            ...$payload,
            'fentregapro' => '2026-01-01',
            'fecreci' => '2026-01-02',
        ])
        ->assertOk()
        ->assertJsonPath('caso.entregaProg', '2026-09-10')
        ->assertJsonPath('caso.fecreci', '2026-09-12');

    $caso->refresh();
    // Las fechas intactas, pero el resto del radicado sí se guardó: lo que se
    // ignora son esas dos, no la petición entera.
    expect($caso->fentregapro->format('Y-m-d'))->toBe('2026-09-10')
        ->and($caso->fecreci->format('Y-m-d'))->toBe('2026-09-12')
        ->and($caso->fecAutorizacion->format('Y-m-d'))->toBe('2026-09-14')
        ->and($caso->ObservacionTFX)->toContain('Observación nueva');

    // Y no queda rastro en la bitácora de un cambio que nunca ocurrió.
    expect(TrazabilidadCaso::where('codrad', $caso->codrad)
        ->whereIn('campo', ['fentregapro', 'fecreci'])
        ->count())->toBe(0);
});

test('el paquete acepta PDF de hasta 100 MB y rechaza los que no sean PDF o pasen de 100 MB', function () {
    Storage::fake('public');
    $admin = User::factory()->create();
    $cups = Cups::create(['Nombre' => 'Proc', 'Estado' => true]);
    $caso = RadicarCaso::create(['Ndocumento' => '9700', 'estRad' => '1']);

    $base = [
        'codservicio' => servicioDePrueba(),
        'Codesp' => especialidadDePrueba(),
        'codMed' => (string) $admin->id,
        'estRad' => '1',
        'copago' => false,
        'fecAutorizacion' => '2026-07-29',
        'fechavenautorizacion' => '2026-08-29',
        'procedimientos' => [['cusv_id' => $cups->id, 'N_Autorizacion' => 'A1']],
    ];

    $this->actingAs($admin)
        ->putJson("/tools/radicar-solicitud/{$caso->codrad}", $base + [
            'paquete' => UploadedFile::fake()->create('grande.pdf', 101 * 1024, 'application/pdf'),
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['paquete' => 'El paquete no puede superar 100 MB.']);

    $this->actingAs($admin)
        ->putJson("/tools/radicar-solicitud/{$caso->codrad}", $base + [
            'paquete' => UploadedFile::fake()->create('hoja.xlsx', 10),
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['paquete']);

    expect($caso->refresh()->paquete)->toBeNull();

    // Antes el tope era 30 MB: uno de 50 MB ahora sí se acepta.
    $this->actingAs($admin)
        ->putJson("/tools/radicar-solicitud/{$caso->codrad}", $base + [
            'paquete' => UploadedFile::fake()->create('escaneo-grande.pdf', 50 * 1024, 'application/pdf'),
        ])
        ->assertOk();

    expect($caso->refresh()->paquete)->not->toBeNull();
});

test('las fechas del caso llegan como Y-m-d y no en formato ISO', function () {
    $user = User::factory()->create();
    $caso = RadicarCaso::create([
        'Ndocumento' => '9920',
        'estRad' => '1',
        'fecAutorizacion' => '2026-05-04',
        'fechavenautorizacion' => '2026-11-04',
    ]);
    // Las dos fechas del traslado al servicio no son asignables: se fuerzan
    // para montar un caso que ya las tenga (ver FechaRecibidoServTest).
    $caso->forceFill(['fentregapro' => '2026-07-30', 'fecreci' => '2026-07-30'])->save();

    // Sin formatear saldrían como 2026-07-30T00:00:00.000000Z, que además
    // deja vacío el <input type="date"> del modal Modificar Radicado.
    $this->actingAs($user)
        ->getJson('/tools/radicar-solicitud/buscar-caso?q='.$caso->codrad)
        ->assertOk()
        ->assertJsonPath('caso.fecreci', '2026-07-30')
        ->assertJsonPath('caso.entregaProg', '2026-07-30')
        ->assertJsonPath('caso.fechaAutorizacion', '2026-05-04')
        ->assertJsonPath('caso.vencimientoAut', '2026-11-04');
});

test('las fechas del informe llegan como Y-m-d', function () {
    $user = User::factory()->create();
    $caso = RadicarCaso::create(['Ndocumento' => '9930', 'estRad' => '1']);
    SeguimientoCaso::create([
        'codrad' => $caso->codrad,
        'user_id' => $user->id,
        'fecreci' => '2026-07-15',
        'venc_anestesia' => '2026-09-01',
    ]);

    $fila = collect(
        $this->actingAs($user)
            ->getJson('/tools/radicar-solicitud/informe?consecutivo='.$caso->codrad)
            ->assertOk()
            ->json('rows')
    )->firstWhere('tipo', 'Seguimiento');

    expect($fila['fechaRecibidoDev'])->toBe('2026-07-15')
        ->and($fila['vencAnestesia'])->toBe('2026-09-01');
});

test('modificar el radicado funciona por POST con _method=PUT y multipart', function () {
    // Es exactamente lo que hace el modal Modificar Radicado: PHP no
    // interpreta el cuerpo de un PUT multipart, así que el navegador manda
    // POST con _method=PUT. Las demás pruebas usan ->put() y no cubren
    // este camino.
    Storage::fake('public');
    $admin = User::factory()->create();
    $cups = Cups::create(['Nombre' => 'Proc', 'Estado' => true]);
    $caso = RadicarCaso::create(['Ndocumento' => '9940', 'estRad' => '1']);

    $this->actingAs($admin)->post("/tools/radicar-solicitud/{$caso->codrad}", [
        '_method' => 'PUT',
        'codservicio' => servicioDePrueba(),
        'Codesp' => especialidadDePrueba(),
        'codMed' => (string) $admin->id,
        'estRad' => '1',
        'copago' => '1',
        'valor_copago' => '3600000',
        'fecAutorizacion' => '2026-08-07',
        'fechavenautorizacion' => '2026-08-14',
        'ObservacionTFX' => 'pendientes de tramite',
        'paquete' => UploadedFile::fake()->create('adj.pdf', 300, 'application/pdf'),
        'procedimientos' => [
            ['cusv_id' => (string) $cups->id, 'N_Autorizacion' => '36235'],
        ],
    ])->assertOk();

    $caso->refresh();
    expect($caso->copago)->toBeTrue()
        ->and((float) $caso->valor_copago)->toBe(3600000.0)
        ->and($caso->paquete)->not->toBeNull();
});

test('si el guardado falla, el PDF anterior sobrevive y el nuevo no queda huerfano', function () {
    // Escenario real: el update reventó en el servidor (columna faltante) con
    // un PDF ya subido. El disco no participa de la transacción, así que hay
    // que limpiarlo a mano; si se borrara el anterior antes de guardar, un
    // fallo dejaría la fila apuntando a un archivo inexistente.
    Storage::fake('public');
    $admin = User::factory()->create();
    $cups = Cups::create(['Nombre' => 'Proc', 'Estado' => true]);

    $anterior = UploadedFile::fake()
        ->create('anterior.pdf', 100, 'application/pdf')
        ->store('paquetes', 'public');
    $caso = RadicarCaso::create([
        'Ndocumento' => '9950',
        'estRad' => '1',
        'paquete' => $anterior,
    ]);

    // Un CUPS inexistente hace fallar la validación de procedimientos.
    $this->actingAs($admin)
        ->putJson("/tools/radicar-solicitud/{$caso->codrad}", [
            'codservicio' => servicioDePrueba(),
            'Codesp' => especialidadDePrueba(),
            'codMed' => (string) $admin->id,
            'estRad' => '1',
            'copago' => false,
            'fecAutorizacion' => '2026-08-04',
            'fechavenautorizacion' => '2026-08-05',
            'paquete' => UploadedFile::fake()->create('nuevo.pdf', 100, 'application/pdf'),
            'procedimientos' => [['cusv_id' => 999999999, 'N_Autorizacion' => 'X']],
        ])
        ->assertStatus(422);

    // El caso conserva su PDF y el archivo sigue existiendo.
    expect($caso->refresh()->paquete)->toBe($anterior);
    Storage::disk('public')->assertExists($anterior);

    // Y no quedó un segundo archivo suelto en el disco.
    expect(Storage::disk('public')->files('paquetes'))->toHaveCount(1);

    // Con datos correctos el reemplazo sí ocurre y limpia el anterior.
    $this->actingAs($admin)
        ->put("/tools/radicar-solicitud/{$caso->codrad}", [
            'codservicio' => servicioDePrueba(),
            'Codesp' => especialidadDePrueba(),
            'codMed' => (string) $admin->id,
            'estRad' => '1',
            'copago' => false,
            'fecAutorizacion' => '2026-08-04',
            'fechavenautorizacion' => '2026-08-05',
            'paquete' => UploadedFile::fake()->create('nuevo.pdf', 100, 'application/pdf'),
            'procedimientos' => [['cusv_id' => $cups->id, 'N_Autorizacion' => 'A1']],
        ])
        ->assertOk();

    Storage::disk('public')->assertMissing($anterior);
    expect(Storage::disk('public')->files('paquetes'))->toHaveCount(1);
});

test('el paquete se visualiza en linea por una ruta protegida', function () {
    Storage::fake('public');
    $user = User::factory()->create();
    $caso = RadicarCaso::create(['Ndocumento' => '9900', 'estRad' => '1']);
    $ruta = UploadedFile::fake()
        ->create('paquete.pdf', 200, 'application/pdf')
        ->store('paquetes', 'public');
    $caso->update(['paquete' => $ruta]);

    $res = $this->actingAs($user)
        ->get("/tools/radicar-solicitud/{$caso->codrad}/paquete")
        ->assertOk();

    // Inline para que el navegador lo muestre en vez de descargarlo.
    expect($res->headers->get('Content-Type'))->toBe('application/pdf');
    expect($res->headers->get('Content-Disposition'))->toContain('inline');

    // Un invitado no puede verlo.
    auth()->logout();
    $this->get("/tools/radicar-solicitud/{$caso->codrad}/paquete")
        ->assertRedirect(route('login'));
});

test('con S3 el paquete se abre en la URL del bucket y la pantalla lo sigue leyendo por el sitio', function () {
    config(['filesystems.default' => 's3', 'filesystems.disks.s3.driver' => 's3', 'filesystems.disks.s3.url' => null]);
    Storage::fake('s3');
    config(['filesystems.disks.s3.driver' => 's3']);
    $opciones = [];
    Storage::disk('s3')->buildTemporaryUrlsUsing(function ($ruta, $vence, $opts) use (&$opciones) {
        $opciones = $opts;

        return "https://bucket-prueba.s3.amazonaws.com/{$ruta}?X-Amz-Signature=abc";
    });
    Storage::disk('s3')->put('paquetes/rad-1.pdf', '%PDF-1.4');

    // El Super Admin no se audita.
    App\Models\Role::firstOrCreate(['Nombre' => 'Operador'], ['Estado' => true]);
    $user = User::factory()->create(['rol' => 'Operador']);
    $caso = RadicarCaso::create(['Ndocumento' => '9905', 'estRad' => '1', 'paquete' => 'paquetes/rad-1.pdf']);
    $url = "/tools/radicar-solicitud/{$caso->codrad}/paquete";

    $this->actingAs($user)
        ->get($url, ['Accept' => 'text/html,application/xhtml+xml,*/*;q=0.8'])
        ->assertRedirect('https://bucket-prueba.s3.amazonaws.com/paquetes/rad-1.pdf?X-Amz-Signature=abc');
    expect($opciones['ResponseContentDisposition'])->toContain('inline')
        ->and($opciones['ResponseContentType'])->toBe('application/pdf')
        ->and(Auditoria::where('descripcion', 'like', "Abrió el paquete%#{$caso->codrad}%")->count())->toBe(1);

    // fetch() y el visor de firmas: S3 es otro dominio y el navegador lo bloquearía.
    $this->get($url, ['Accept' => '*/*'])->assertOk()->assertHeader('Content-Type', 'application/pdf');

    // El permiso se revisa antes de entregar la URL del bucket.
    auth()->logout();
    $this->get($url, ['Accept' => 'text/html'])->assertRedirect(route('login'));
});

test('un caso sin paquete responde 404 al pedir el PDF', function () {
    $user = User::factory()->create();
    $caso = RadicarCaso::create(['Ndocumento' => '9910', 'estRad' => '1']);

    $this->actingAs($user)
        ->get("/tools/radicar-solicitud/{$caso->codrad}/paquete")
        ->assertNotFound();
});

test('desactivar un caso conserva el PDF del paquete', function () {
    Storage::fake('public');
    $admin = User::factory()->create();
    $caso = RadicarCaso::create(['Ndocumento' => '9800', 'estRad' => '1']);
    $ruta = UploadedFile::fake()
        ->create('adj.pdf', 100, 'application/pdf')
        ->store('paquetes', 'public');
    $caso->update(['paquete' => $ruta]);

    Storage::disk('public')->assertExists($ruta);

    $this->actingAs($admin)
        ->deleteJson("/tools/radicar-solicitud/{$caso->codrad}", [
            'motivo' => 'Radicación duplicada',
        ])
        ->assertOk();

    // El botón ya no borra: desactiva. El PDF se queda donde está, porque la
    // radicación se puede seguir consultando desde "Ver desactivadas".
    Storage::disk('public')->assertExists($ruta);
});

test('el copago viaja en la consulta del caso', function () {
    $user = User::factory()->create();
    $caso = RadicarCaso::create([
        'Ndocumento' => '9400',
        'estRad' => '1',
        'copago' => true,
        'valor_copago' => 12345.67,
    ]);

    $this->actingAs($user)
        ->getJson('/tools/radicar-solicitud/buscar-caso?q='.$caso->codrad)
        ->assertOk()
        ->assertJsonPath('caso.copago', true)
        ->assertJsonPath('caso.valorCopago', '12345.67');
});

test('desactivar un caso conserva su bitacora y le anota la baja con el motivo', function () {
    $admin = User::factory()->create();
    $caso = RadicarCaso::create(['Ndocumento' => '8400', 'estRad' => '1']);
    TrazabilidadCaso::create([
        'codrad' => $caso->codrad,
        'user_id' => $admin->id,
        'evento' => 'creacion',
        'etiqueta' => 'Radicación creada',
    ]);

    $this->actingAs($admin)
        ->deleteJson("/tools/radicar-solicitud/{$caso->codrad}", [
            'motivo' => 'Se radicó en la sede equivocada',
        ])
        ->assertOk();

    // La bitácora no se toca y la desactivación queda como un evento más, con
    // el motivo: es el rastro de quién dio de baja la radicación y por qué.
    $this->assertDatabaseHas('trazabilidad_caso', [
        'codrad' => $caso->codrad,
        'evento' => 'creacion',
    ]);
    $this->assertDatabaseHas('trazabilidad_caso', [
        'codrad' => $caso->codrad,
        'evento' => 'desactivacion',
        'etiqueta' => 'Radicación desactivada',
        'nuevo' => 'Se radicó en la sede equivocada',
        'user_id' => $admin->id,
    ]);
});

test('informe filtra por numero de documento del paciente', function () {
    $user = User::factory()->create();
    $delPaciente = RadicarCaso::create(['Ndocumento' => '3131', 'estRad' => '1']);
    $deOtro = RadicarCaso::create(['Ndocumento' => '9292', 'estRad' => '1']);

    SeguimientoCaso::create(['codrad' => $delPaciente->codrad, 'user_id' => $user->id]);
    SeguimientoCaso::create(['codrad' => $deOtro->codrad, 'user_id' => $user->id]);

    $this->actingAs($user)
        ->getJson('/tools/radicar-solicitud/informe?documento=3131')
        ->assertOk()
        ->assertJsonCount(1, 'rows')
        ->assertJsonPath('rows.0.codrad', $delPaciente->codrad);
});

test('informe por documento inexistente no devuelve filas', function () {
    $user = User::factory()->create();
    $caso = RadicarCaso::create(['Ndocumento' => '3232', 'estRad' => '1']);
    SeguimientoCaso::create(['codrad' => $caso->codrad, 'user_id' => $user->id]);

    $this->actingAs($user)
        ->getJson('/tools/radicar-solicitud/informe?documento=000000')
        ->assertOk()
        ->assertJsonCount(0, 'rows');
});

test('informe filters by subespecialidad of the case', function () {
    $user = User::factory()->create();
    $caso1 = RadicarCaso::create(['Ndocumento' => '111', 'Codesp' => 'E1', 'codsubesp' => 'S1']);
    $caso2 = RadicarCaso::create(['Ndocumento' => '222', 'Codesp' => 'E2', 'codsubesp' => 'S2']);
    SeguimientoCaso::create(['codrad' => $caso1->codrad, 'user_id' => $user->id]);
    SeguimientoCaso::create(['codrad' => $caso2->codrad, 'user_id' => $user->id]);

    $this->actingAs($user)
        ->getJson('/tools/radicar-solicitud/informe?subespecialidad=S1')
        ->assertOk()
        ->assertJsonFragment(['codrad' => $caso1->codrad])
        ->assertJsonMissing(['codrad' => $caso2->codrad]);
});

test('informe hides trazabilidad authored by a super admin from other roles', function () {
    $operador = User::factory()->create(['rol' => 'Operador']);
    $root = User::factory()->create(['rol' => 'Super Admin']);

    $casoOp = RadicarCaso::create(['Ndocumento' => '900', 'estRad' => '1']);
    $casoAdmin = RadicarCaso::create(['Ndocumento' => '901', 'estRad' => '1']);

    SeguimientoCaso::create(['codrad' => $casoOp->codrad, 'user_id' => $operador->id]);
    SeguimientoCaso::create(['codrad' => $casoAdmin->codrad, 'user_id' => $root->id]);

    // El operador NO ve la modificación hecha por el Super Admin, pero la
    // radicación sí aparece: el informe debe listarlas todas. Se muestra como
    // radicación sin cambios, sin revelar autor ni qué se tocó.
    $rows = $this->actingAs($operador)
        ->getJson('/tools/radicar-solicitud/informe')
        ->assertOk()
        ->assertJsonFragment(['codrad' => $casoOp->codrad])
        ->json('rows');

    $filasAdmin = collect($rows)->where('codrad', $casoAdmin->codrad);
    expect($filasAdmin)->toHaveCount(1);
    expect($filasAdmin->first()['tipo'])->toBe('Radicación')
        ->and($filasAdmin->first()['campo'])->toBe('Sin cambios registrados')
        ->and($filasAdmin->first()['usuario'])->toBe('—');

    // Y no se filtró ninguna fila de seguimiento del Super Admin.
    expect(collect($rows)->where('tipo', 'Seguimiento')->pluck('codrad')->all())
        ->toBe([$casoOp->codrad]);

    // Un Super Admin sí ve ambas.
    $this->actingAs($root)
        ->getJson('/tools/radicar-solicitud/informe')
        ->assertOk()
        ->assertJsonFragment(['codrad' => $casoOp->codrad])
        ->assertJsonFragment(['codrad' => $casoAdmin->codrad]);
});

test('index shares the filter catalogs from existing cases', function () {
    $user = User::factory()->create();
    Especialidad::create(['espcodser' => 'EX', 'Nombre' => 'Especialidad X', 'Estado' => true]);
    SubEspecialidad::create(['cod_SubEspecialidad' => 'SX', 'Nombre' => 'SubX', 'Estado' => true, 'codespcodser' => 'EX']);
    RadicarCaso::create(['Ndocumento' => '333', 'Codesp' => 'EX', 'codsubesp' => 'SX']);

    $this->actingAs($user)
        ->get('/tools/radicar-solicitud')
        ->assertInertia(fn (Assert $page) => $page
            ->has('especialidadesFiltro', 1)
            ->has('subespecialidadesFiltro', 1)
        );
});

test('la subespecialidad del filtro de informes se encadena a las especialidades de sus casos', function () {
    $user = User::factory()->create();
    Especialidad::create(['espcodser' => '154', 'Nombre' => 'Neurotologia', 'Estado' => true]);
    Especialidad::create(['espcodser' => '137', 'Nombre' => 'Cirugia General', 'Estado' => true]);
    // El codespcodser del catálogo no coincide con ninguna especialidad: la
    // cascada no puede depender de él.
    SubEspecialidad::create(['cod_SubEspecialidad' => 'sb40', 'Nombre' => 'Abdominoplastia', 'Estado' => true, 'codespcodser' => 'serv40']);
    RadicarCaso::create(['Ndocumento' => '1', 'Codesp' => '154', 'codsubesp' => 'sb40']);
    RadicarCaso::create(['Ndocumento' => '2', 'Codesp' => '137', 'codsubesp' => 'SB40']);

    $this->actingAs($user)
        ->get('/tools/radicar-solicitud')
        ->assertInertia(fn (Assert $page) => $page
            ->has('subespecialidadesFiltro', 1)
            ->where('subespecialidadesFiltro.0.cod_SubEspecialidad', 'sb40')
            ->where('subespecialidadesFiltro.0.especialidades', fn ($esp) => collect($esp)->sort()->values()->all() === ['137', '154'])
        );
});

test('cada filtro del informe deja solo las radicaciones que le corresponden', function () {
    $user = User::factory()->create();
    $recibido = EstRadicado::create(['Nombre' => 'Recibido', 'Estado' => true]);
    $programado = EstRadicado::create(['Nombre' => 'Programado', 'Estado' => true]);
    Especialidad::create(['espcodser' => 'E1', 'Nombre' => 'Esp Uno', 'Estado' => true]);
    Especialidad::create(['espcodser' => 'E2', 'Nombre' => 'Esp Dos', 'Estado' => true]);
    SubEspecialidad::create(['cod_SubEspecialidad' => 'S1', 'Nombre' => 'Sub Uno', 'Estado' => true]);
    $medicoA = User::factory()->create(['rol' => 'Medico', 'name' => 'ALEXANDER', 'Apellido1' => 'OBANDO', 'apellido2' => 'RODALLEGA']);
    $medicoB = User::factory()->create(['rol' => 'Medico', 'name' => 'ALEXANDER', 'Apellido1' => 'PEREZ', 'apellido2' => '']);

    $a = RadicarCaso::create([
        'Ndocumento' => '1001', 'estRad' => (string) $recibido->id, 'Codesp' => 'E1',
        'codsubesp' => 'S1', 'codMed' => (string) $medicoA->id,
    ]);
    $b = RadicarCaso::create([
        'Ndocumento' => '1002', 'estRad' => (string) $programado->id, 'Codesp' => 'E2',
        'codMed' => (string) $medicoB->id,
    ]);

    $casos = fn (string $query) => collect(
        $this->actingAs($user)->getJson('/tools/radicar-solicitud/informe?'.$query)->assertOk()->json('rows')
    )->pluck('codrad')->unique()->sort()->values()->all();

    expect($casos(''))->toBe([$a->codrad, $b->codrad])
        ->and($casos('estado='.$programado->id))->toBe([$b->codrad])
        ->and($casos('especialidad=E1'))->toBe([$a->codrad])
        ->and($casos('subespecialidad=S1'))->toBe([$a->codrad])
        ->and($casos('especialidad=E2&subespecialidad=S1'))->toBe([])
        ->and($casos('documento=1002'))->toBe([$b->codrad])
        ->and($casos('consecutivo='.$a->codrad))->toBe([$a->codrad])
        // El médico se encuentra por nombre completo, en cualquier orden, y
        // no solo por una palabra suelta.
        ->and($casos('medico=ALEXANDER'))->toBe([$a->codrad, $b->codrad])
        ->and($casos('medico='.urlencode('ALEXANDER OBANDO')))->toBe([$a->codrad])
        ->and($casos('medico='.urlencode('obando alexander rodallega')))->toBe([$a->codrad])
        ->and($casos('medico='.urlencode('ALEXANDER GOMEZ')))->toBe([]);
});

test('el médico escogido de la lista filtra exacto en informes y consultas', function () {
    $user = User::factory()->create();
    $estado = EstRadicado::create(['Nombre' => 'Recibido', 'Estado' => true]);
    // Por palabras, "ANA RUIZ" también encaja en "ANA MARIA RUIZ LOPEZ".
    $ana = User::factory()->create(['rol' => 'Medico', 'name' => 'ANA', 'Apellido1' => 'RUIZ', 'apellido2' => null]);
    $anaMaria = User::factory()->create(['rol' => 'Medico', 'name' => 'ANA MARIA', 'Apellido1' => 'RUIZ', 'apellido2' => 'LOPEZ']);

    $deAna = RadicarCaso::create(['Ndocumento' => '1101', 'estRad' => (string) $estado->id, 'codMed' => (string) $ana->id]);
    $deAnaMaria = RadicarCaso::create(['Ndocumento' => '1102', 'estRad' => (string) $estado->id, 'codMed' => (string) $anaMaria->id]);

    $casos = fn (string $endpoint, string $query) => collect(
        $this->actingAs($user)->getJson("/tools/radicar-solicitud/{$endpoint}?{$query}")->assertOk()->json('rows')
    )->pluck('codrad')->unique()->sort()->values()->all();

    foreach (['informe', 'consulta'] as $endpoint) {
        // Digitado: por palabras, trae a las dos.
        expect($casos($endpoint, 'medico='.urlencode('ANA RUIZ')))->toBe([$deAna->codrad, $deAnaMaria->codrad])
            // Escogido de la lista: solo el suyo, aunque el texto encaje en otros.
            ->and($casos($endpoint, 'medico='.urlencode('ANA RUIZ').'&medicoId='.$ana->id))->toBe([$deAna->codrad])
            // Un id que no es número se ignora y vuelve a la búsqueda por palabras.
            ->and($casos($endpoint, 'medico='.urlencode('ANA RUIZ').'&medicoId=abc'))->toBe([$deAna->codrad, $deAnaMaria->codrad]);
    }
});

test('Fecha Inicial y Final del informe filtran por el momento de los movimientos', function () {
    $user = User::factory()->create();

    // Radicado antes del período, pero con un cambio dentro de él.
    $conCambio = RadicarCaso::create(['Ndocumento' => '2001']);
    $conCambio->created_at = '2026-01-10 10:00:00';
    $conCambio->save();
    $traza = TrazabilidadCaso::create([
        'codrad' => $conCambio->codrad, 'user_id' => $user->id, 'evento' => 'modificacion',
        'campo' => 'estRad', 'etiqueta' => 'Estado Actual', 'anterior' => 'A', 'nuevo' => 'B',
    ]);
    $traza->created_at = '2026-03-15 09:00:00';
    $traza->save();

    // Radicado y modificado fuera del período.
    $fuera = RadicarCaso::create(['Ndocumento' => '2002']);
    $fuera->created_at = '2026-01-11 10:00:00';
    $fuera->save();

    $rows = collect($this->actingAs($user)
        ->getJson('/tools/radicar-solicitud/informe?fechaInicial=2026-03-01&fechaFinal=2026-03-31')
        ->assertOk()
        ->json('rows'));

    expect($rows->pluck('codrad')->unique()->values()->all())->toBe([$conCambio->codrad])
        ->and($rows->first()['campo'])->toBe('Estado Actual');

    // Una fecha mal formada se rechaza en lugar de dar un informe incoherente.
    $this->actingAs($user)
        ->getJson('/tools/radicar-solicitud/informe?fechaInicial=no-es-fecha')
        ->assertUnprocessable()
        ->assertJsonValidationErrors('fechaInicial');
});

test('super admin desactiva un caso sin borrar sus procedimientos ni sus seguimientos', function () {
    $admin = User::factory()->create(); // el factory crea Super Admin por defecto
    $caso = RadicarCaso::create(['Ndocumento' => '4321']);
    $cups = Cups::create(['Nombre' => 'P', 'Estado' => true]);
    CupsAnezado::create([
        'codRadicado' => (string) $caso->codrad,
        'cusv_id' => $cups->id,
        'N_Autorizacion' => 'A',
    ]);
    SeguimientoCaso::create([
        'codrad' => $caso->codrad,
        'user_id' => $admin->id,
    ]);

    $this->actingAs($admin)
        ->deleteJson("/tools/radicar-solicitud/{$caso->codrad}", [
            'motivo' => 'La EPS retiró la solicitud',
        ])
        ->assertOk()
        ->assertJson(['ok' => true])
        ->assertJsonPath('desactivado.codrad', $caso->codrad)
        ->assertJsonPath('desactivado.motivo', 'La EPS retiró la solicitud')
        ->assertJsonPath('desactivado.desactivadoPor', $admin->name);

    // Nada se borra: la radicación, sus CUPS y sus seguimientos siguen ahí.
    $this->assertDatabaseHas('RadicarCaso', ['codrad' => $caso->codrad]);
    $this->assertDatabaseHas('cuvsAnezados', ['codRadicado' => (string) $caso->codrad]);
    $this->assertDatabaseHas('seguimiento_caso', ['codrad' => $caso->codrad]);

    // Lo que cambia es que queda marcada, con quién la desactivó y por qué.
    $desactivado = RadicarCaso::withoutGlobalScope('activo')->find($caso->codrad);
    expect($desactivado->desactivado_en)->not->toBeNull()
        ->and($desactivado->desactivado_por)->toBe($admin->id)
        ->and($desactivado->desactivado_motivo)->toBe('La EPS retiró la solicitud');

    // Y el sistema deja de contar con ella: ni la encuentra por su
    // consecutivo (alcance global del modelo) ni sale en el informe.
    expect(RadicarCaso::find($caso->codrad))->toBeNull();
});

test('desactivar exige el motivo y sin el la radicacion sigue activa', function () {
    $admin = User::factory()->create();
    $caso = RadicarCaso::create(['Ndocumento' => '4323']);

    $this->actingAs($admin)
        ->deleteJson("/tools/radicar-solicitud/{$caso->codrad}")
        ->assertUnprocessable()
        ->assertJsonValidationErrors('motivo');

    // Un motivo de una palabra tampoco sirve: la baja se audita después.
    $this->actingAs($admin)
        ->deleteJson("/tools/radicar-solicitud/{$caso->codrad}", ['motivo' => 'no'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('motivo');

    expect(RadicarCaso::find($caso->codrad))->not->toBeNull();
});

test('una radicacion desactivada sale del Historial, del informe y de la grilla', function () {
    $admin = User::factory()->create();
    $activa = RadicarCaso::create(['Ndocumento' => '4330', 'estRad' => '1']);
    $baja = RadicarCaso::create(['Ndocumento' => '4331', 'estRad' => '1']);

    $this->actingAs($admin)
        ->deleteJson("/tools/radicar-solicitud/{$baja->codrad}", [
            'motivo' => 'Paciente atendido en otra institución',
        ])
        ->assertOk();

    // Búsqueda del Historial: no la entrega, pero avisa que está desactivada
    // con su fecha y su motivo en vez de responder que no existe.
    $this->actingAs($admin)
        ->getJson('/tools/radicar-solicitud/buscar-caso?q='.$baja->codrad)
        ->assertOk()
        ->assertJsonPath('found', false)
        ->assertJsonPath('desactivado.codrad', $baja->codrad)
        ->assertJsonPath('desactivado.motivo', 'Paciente atendido en otra institución')
        ->assertJsonPath('desactivado.desactivadoPor', $admin->name);

    // La activa se sigue consultando igual.
    $this->actingAs($admin)
        ->getJson('/tools/radicar-solicitud/buscar-caso?q='.$activa->codrad)
        ->assertOk()
        ->assertJsonPath('found', true);

    // El informe de trazabilidad tampoco la cuenta.
    $codrads = collect($this->actingAs($admin)
        ->getJson('/tools/radicar-solicitud/informe')
        ->assertOk()
        ->json('rows'))->pluck('codrad')->unique()->values()->all();

    expect($codrads)->toContain($activa->codrad)
        ->and($codrads)->not->toContain($baja->codrad);

    // Ni la grilla de radicaciones del Historial.
    $this->actingAs($admin)
        ->get('/tools/radicar-solicitud')
        ->assertOk()
        ->assertInertia(function (Assert $page) use ($activa, $baja) {
            $codrads = collect($page->toArray()['props']['casosLista'])
                ->pluck('codrad')->all();

            expect($codrads)->toContain($activa->codrad)
                ->and($codrads)->not->toContain($baja->codrad);

            return $page;
        });

    // Y deja de poderse modificar: el modal Modificar Radicado no la alcanza.
    $this->actingAs($admin)
        ->putJson("/tools/radicar-solicitud/{$baja->codrad}", [])
        ->assertNotFound();
});

test('el modal de desactivadas lista la baja con su fecha, hora, autor y motivo', function () {
    $admin = User::factory()->create(['name' => 'Ana', 'Apellido1' => 'Gómez']);
    User::factory()->create([
        'rol' => 'paciente',
        'Numero_D' => '4340',
        'name' => 'Pedro',
        'Apellido1' => 'Ruiz',
        'tipo_Docu' => 'CC',
        'Eps' => 'EPS Z',
    ]);
    $activa = RadicarCaso::create(['Ndocumento' => '4341', 'estRad' => '1']);
    $baja = RadicarCaso::create(['Ndocumento' => '4340', 'estRad' => '1']);

    $this->actingAs($admin)
        ->deleteJson("/tools/radicar-solicitud/{$baja->codrad}", [
            'motivo' => 'Error de digitación en la autorización',
        ])
        ->assertOk();

    $rows = collect($this->actingAs($admin)
        ->getJson('/tools/radicar-solicitud/desactivadas')
        ->assertOk()
        ->json('rows'));

    // Solo las desactivadas, nunca las activas.
    expect($rows->pluck('codrad')->all())->toBe([$baja->codrad]);

    $fila = $rows->first();
    expect($fila['motivo'])->toBe('Error de digitación en la autorización')
        ->and($fila['desactivadoPor'])->toBe('Ana Gómez')
        // 'AAAA-MM-DD HH:mm': la vista muestra fecha y hora de la baja.
        ->and($fila['desactivadoEn'])->toMatch('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}$/')
        ->and($fila['paciente'])->toBe('Pedro Ruiz')
        ->and($fila['documento'])->toBe('4340')
        ->and($fila['eps'])->toBe('EPS Z')
        ->and($fila['radicado'])->toBe((string) $baja->codrad);

    expect($activa->refresh()->desactivado_en)->toBeNull();
});

// Los dos botones se asignan por rol en el Gestor de Permisos (sub-vistas
// radicar-solicitud-borrar-caso y radicar-solicitud-desactivadas); el reparto
// se prueba en DesactivarRadicacionTest. Aquí solo se comprueba que sin
// asignar no los tiene nadie más que el Super Admin.

test('sin el botón asignado no se consultan las radicaciones desactivadas', function () {
    $operador = User::factory()->create(['rol' => 'Operador']);

    $this->actingAs($operador)
        ->getJson('/tools/radicar-solicitud/desactivadas')
        ->assertForbidden();
});

test('sin el botón Borrar caso asignado no se desactiva una radicación', function () {
    $operador = User::factory()->create(['rol' => 'Operador']);
    $caso = RadicarCaso::create(['Ndocumento' => '4322']);

    $this->actingAs($operador)
        ->deleteJson("/tools/radicar-solicitud/{$caso->codrad}", [
            'motivo' => 'Prueba de permisos',
        ])
        ->assertForbidden();

    $this->assertDatabaseHas('RadicarCaso', ['codrad' => $caso->codrad]);
    expect($caso->refresh()->desactivado_en)->toBeNull();
});

test('crear paciente creates a user and returns its data with agreements', function () {
    $user = User::factory()->create();
    $eps = Eps::create(['Nombre' => 'EPS X', 'Estado' => true]);
    $cups = Cups::create(['Nombre' => 'Paquete Z', 'CodCupsHuv' => 'P00111', 'Estado' => true]);
    CupsEps::create(['eps_id' => $eps->id, 'cuvs_id' => $cups->id, 'Estado' => true]);

    $this->actingAs($user)->postJson('/tools/radicar-solicitud/crear-paciente', [
        'name' => 'Nuevo',
        'rol' => 'paciente',
        'Apellido1' => 'Paciente',
        'Numero_D' => '11223344',
        'email' => 'nuevo.paciente@example.com',
        'Eps' => 'EPS X',
        'password' => 'password',
        'password_confirmation' => 'password',
    ])
        ->assertOk()
        ->assertJson(['found' => true, 'documento' => '11223344', 'eps' => 'EPS X'])
        ->assertJsonFragment(['CodCupsHuv' => 'P00111']);

    $this->assertDatabaseHas('users', [
        'email' => 'nuevo.paciente@example.com',
        'Numero_D' => '11223344',
        'rol' => 'paciente',
    ]);
});

test('crear paciente validates required fields', function () {
    $user = User::factory()->create();

    // El paciente no inicia sesión: la contraseña ya no se exige, el correo sí.
    $this->actingAs($user)
        ->postJson('/tools/radicar-solicitud/crear-paciente', ['rol' => 'paciente'])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['name', 'email'])
        ->assertJsonMissingValidationErrors(['password']);
});

test('crear paciente no exige contraseña', function () {
    $user = User::factory()->create();

    $this->actingAs($user)->postJson('/tools/radicar-solicitud/crear-paciente', [
        'name' => 'Sin',
        'rol' => 'paciente',
        'Apellido1' => 'Clave',
        'Numero_D' => '55667788',
        'email' => 'sin.clave@example.com',
    ])->assertOk();

    $creado = User::where('email', 'sin.clave@example.com')->firstOrFail();
    expect($creado->password)->toBeNull();
});

test('crear medico no exige correo ni contraseña', function () {
    $user = User::factory()->create();
    Role::firstOrCreate(['Nombre' => 'Medico'], ['Estado' => true]);
    $esp = Especialidad::create([
        'Nombre' => 'Cirugía General',
        'espcodser' => '137',
        'Estado' => true,
    ]);

    $this->actingAs($user)->postJson('/tools/radicar-solicitud/crear-paciente', [
        'name' => 'Doctor',
        'rol' => 'Medico',
        'Apellido1' => 'Prueba',
        'codesp' => $esp->espcodser,
    ])->assertOk();

    $medico = User::where('name', 'Doctor')->where('rol', 'Medico')->firstOrFail();
    expect($medico->email)->toBeNull()
        ->and($medico->password)->toBeNull()
        ->and($medico->codesp)->toBe('137');
});

test('un medico se crea solo con nombre, apellidos y documento', function () {
    $user = User::factory()->create();
    Role::firstOrCreate(['Nombre' => 'Medico'], ['Estado' => true]);

    // Sin especialidad, correo, contraseña, teléfonos, dirección ni EPS:
    // son los únicos campos que el formulario pide para el rol Medico.
    $this->actingAs($user)->postJson('/tools/radicar-solicitud/crear-paciente', [
        'rol' => 'Medico',
        'name' => 'Ana',
        'Apellido1' => 'Gómez',
        'apellido2' => 'Ruiz',
        'tipo_Docu' => 'Cédula de Ciudadanía',
        'Numero_D' => '123123',
    ])->assertOk();

    $medico = User::where('Numero_D', '123123')->firstOrFail();
    expect($medico->rol)->toBe('Medico')
        ->and($medico->name)->toBe('Ana')
        ->and($medico->Apellido1)->toBe('Gómez')
        ->and($medico->apellido2)->toBe('Ruiz')
        ->and($medico->tipo_Docu)->toBe('Cédula de Ciudadanía')
        ->and($medico->codesp)->toBeNull()
        ->and($medico->email)->toBeNull()
        ->and($medico->password)->toBeNull()
        ->and($medico->Telefono1)->toBeNull()
        ->and($medico->Eps)->toBeNull();
});

test('la sub-vista del formulario básico existe y va justo debajo de Cotizaciones', function () {
    $claves = collect(Permiso::VISTAS)->pluck('key')->values();
    $vista = collect(Permiso::VISTAS)
        ->firstWhere('key', 'radicar-solicitud-seguimiento-basico');

    expect($vista)->not->toBeNull()
        ->and($vista['titulo'])->toBe('Formulario básico Cotizaciones de Conceptos No Convenidos (Historial)')
        // El Gestor de Permisos pinta las opciones en el orden del catálogo.
        ->and($claves->search('radicar-solicitud-seguimiento-basico'))
        ->toBe($claves->search('radicar-solicitud-cotizaciones') + 1);
});

test('un rol que solo tiene el formulario básico puede guardar el seguimiento', function () {
    // Es el caso que importa: con el permiso del formulario completo apagado,
    // el middleware rechazaba la petición y el básico no podía guardar nada.
    Carbon::setTestNow('2026-08-26 09:00:00');

    $rol = Role::create(['Nombre' => 'Servicio Basico', 'Estado' => true]);
    $usuario = User::factory()->create(['rol' => 'Servicio Basico']);

    Permiso::create(['role_id' => $rol->id, 'vista' => 'radicar-solicitud', 'ver' => true]);
    Permiso::create(['role_id' => $rol->id, 'vista' => 'radicar-solicitud-seguimiento', 'ver' => false]);
    Permiso::create(['role_id' => $rol->id, 'vista' => 'radicar-solicitud-seguimiento-basico', 'ver' => true]);

    // El caso nace en el estado neutro para que el movimiento sí sea un
    // cambio: la fecha la sella el cambio, no el guardado.
    $inicial = EstRadicado::create(['Nombre' => 'Cotizado para Autorizacion', 'Estado' => true]);
    $estado = EstRadicado::create(['Nombre' => 'Recibido Serv', 'Estado' => true]);
    $rol->estadosRadicado()->sync([$estado->id]);

    $caso = RadicarCaso::create(['Ndocumento' => '9990', 'estRad' => (string) $inicial->id]);

    $this->actingAs($usuario)
        ->postJson("/tools/radicar-solicitud/{$caso->codrad}/seguimiento", [
            'estRad' => (string) $estado->id,
            'ObservacionCCX' => 'Recibido por el servicio',
        ])
        ->assertOk();

    $caso->refresh();
    // La Fecha Recibido Serv ya no viaja en el formulario: la sella el cambio
    // de estado, y "Recibido Serv" lleva la palabra (ver FechaRecibidoServTest).
    expect($caso->fecreci->format('Y-m-d'))->toBe('2026-08-26')
        ->and($caso->ObservacionCCX)->toStartWith('Recibido por el servicio')
        ->and($caso->ObservacionCCX)->toContain($usuario->name);

    Carbon::setTestNow();
});

test('la sub-vista del formulario Hemo existe y va justo debajo del básico', function () {
    $claves = collect(Permiso::VISTAS)->pluck('key')->values();
    $vista = collect(Permiso::VISTAS)
        ->firstWhere('key', 'radicar-solicitud-seguimiento-hemo');

    expect($vista)->not->toBeNull()
        ->and($vista['titulo'])->toBe('Formulario Aplicar Modificaciones (Historial) Hemo')
        ->and($claves->search('radicar-solicitud-seguimiento-hemo'))
        ->toBe($claves->search('radicar-solicitud-seguimiento-basico') + 1);
});

test('un rol que solo tiene el formulario Hemo puede guardar el seguimiento', function () {
    Carbon::setTestNow('2026-09-22 09:00:00');

    $rol = Role::create(['Nombre' => 'Servicio Hemo', 'Estado' => true]);
    $usuario = User::factory()->create(['rol' => 'Servicio Hemo']);

    Permiso::create(['role_id' => $rol->id, 'vista' => 'radicar-solicitud', 'ver' => true]);
    Permiso::create(['role_id' => $rol->id, 'vista' => 'radicar-solicitud-seguimiento', 'ver' => false]);
    Permiso::create(['role_id' => $rol->id, 'vista' => 'radicar-solicitud-seguimiento-hemo', 'ver' => true]);

    // Igual que en el básico: nace en el estado neutro para que el movimiento
    // sí sea un cambio.
    $inicial = EstRadicado::create(['Nombre' => 'Cotizado para Autorizacion', 'Estado' => true]);
    $estado = EstRadicado::create(['Nombre' => 'Recibido Hemo', 'Estado' => true]);
    $rol->estadosRadicado()->sync([$estado->id]);

    $caso = RadicarCaso::create(['Ndocumento' => '9993', 'estRad' => (string) $inicial->id]);

    $this->actingAs($usuario)
        ->postJson("/tools/radicar-solicitud/{$caso->codrad}/seguimiento", [
            'estRad' => (string) $estado->id,
            'ObservacionCCX' => 'Recibido por Hemo',
        ])
        ->assertOk();

    $caso->refresh();
    // "Recibido Hemo" lleva la palabra: la fecha la sella el cambio de estado.
    expect($caso->fecreci->format('Y-m-d'))->toBe('2026-09-22')
        ->and($caso->ObservacionCCX)->toStartWith('Recibido por Hemo');

    Carbon::setTestNow();
});

test('el formulario Hemo guarda el Estado QX y la programación de cirugía', function () {
    $rol = Role::create(['Nombre' => 'Servicio Hemo QX', 'Estado' => true]);
    $usuario = User::factory()->create(['rol' => 'Servicio Hemo QX']);

    Permiso::create(['role_id' => $rol->id, 'vista' => 'radicar-solicitud', 'ver' => true]);
    Permiso::create(['role_id' => $rol->id, 'vista' => 'radicar-solicitud-seguimiento', 'ver' => false]);
    Permiso::create(['role_id' => $rol->id, 'vista' => 'radicar-solicitud-seguimiento-hemo', 'ver' => true]);

    $programados = EstRadisecundario::create(['Nombre' => 'Programados', 'Estado' => true]);
    $especialista = User::factory()->create(['rol' => 'Medico']);
    $caso = RadicarCaso::create(['Ndocumento' => '9994', 'estRad' => '1']);

    $this->actingAs($usuario)
        ->postJson("/tools/radicar-solicitud/{$caso->codrad}/seguimiento", [
            'codestsecundario' => (string) $programados->id,
            'fecha_programacion' => '2026-09-25T08:00',
            'especialista_medico_id' => $especialista->id,
            'observaciones_prg' => 'Cateterismo',
        ])
        ->assertOk();

    $prog = ProgramacionCaso::where('codrad', $caso->codrad)->first();

    expect($caso->refresh()->codestsecundario)->toBe((string) $programados->id)
        ->and($prog)->not->toBeNull()
        ->and($prog->fecha_programacion->format('Y-m-d H:i'))->toBe('2026-09-25 08:00')
        ->and($prog->especialista_medico_id)->toBe($especialista->id)
        // Firmada con el nombre de quien la escribe, como Observaciones CCX.
        ->and($prog->observaciones_prg)->toStartWith("Cateterismo\n— ");
});

test('sin ninguno de los dos formularios asignados no se puede guardar el seguimiento', function () {
    $rol = Role::create(['Nombre' => 'Solo Lectura Seg', 'Estado' => true]);
    $usuario = User::factory()->create(['rol' => 'Solo Lectura Seg']);

    Permiso::create(['role_id' => $rol->id, 'vista' => 'radicar-solicitud', 'ver' => true]);
    Permiso::create(['role_id' => $rol->id, 'vista' => 'radicar-solicitud-seguimiento', 'ver' => false]);
    Permiso::create(['role_id' => $rol->id, 'vista' => 'radicar-solicitud-seguimiento-basico', 'ver' => false]);

    $caso = RadicarCaso::create(['Ndocumento' => '9991', 'estRad' => '1']);

    $this->actingAs($usuario)
        ->postJson("/tools/radicar-solicitud/{$caso->codrad}/seguimiento", [
            'ObservacionCCX' => 'No debería entrar',
        ])
        ->assertForbidden();

    expect($caso->refresh()->ObservacionCCX)->toBeNull();
});

test('el formulario básico no borra los campos que solo trae el completo', function () {
    // El básico manda dos campos. Los que no viajan no deben tocarse: si los
    // mandara vacíos, borraría MAOS, subespecialidad o Estado QX.
    $usuario = User::factory()->create();
    $caso = RadicarCaso::create([
        'Ndocumento' => '9992',
        'estRad' => '1',
        'maos' => true,
        'codsubesp' => 'SB1',
        'venc_anestesia' => '2026-09-01',
    ]);
    $caso->forceFill(['fecreci' => '2026-08-26'])->save();

    $this->actingAs($usuario)
        ->postJson("/tools/radicar-solicitud/{$caso->codrad}/seguimiento", [
            'estRad' => '',
            'ObservacionCCX' => 'Solo recepción',
        ])
        ->assertOk();

    $caso->refresh();
    expect($caso->maos)->toBeTrue()
        ->and($caso->codsubesp)->toBe('SB1')
        ->and(optional($caso->venc_anestesia)->format('Y-m-d'))->toBe('2026-09-01')
        // Sin cambio de estado la Fecha Recibido Serv tampoco se mueve: el
        // movimiento no es una recepción nueva.
        ->and($caso->fecreci->format('Y-m-d'))->toBe('2026-08-26');
});

test('la grilla trae el PDF de los conceptos cotizados', function () {
    Storage::fake('public');
    $rol = Role::create(['Nombre' => 'Gestor Contratación', 'Estado' => true]);
    $gestor = User::factory()->create(['rol' => 'Gestor Contratación']);
    Permiso::create(['role_id' => $rol->id, 'vista' => 'radicar-solicitud', 'ver' => true]);
    Permiso::create(['role_id' => $rol->id, 'vista' => 'radicar-solicitud-cotizaciones', 'ver' => true]);
    Permiso::create(['role_id' => $rol->id, 'vista' => 'radicar-solicitud-grilla', 'ver' => true]);

    $caso = RadicarCaso::create(['Ndocumento' => '9993', 'estRad' => '1']);

    CotizacionCaso::create([
        'codrad' => $caso->codrad,
        'tercero' => 'Proveedor Uno',
        'fecha_cotizacion' => '2026-08-20',
        'valor' => 1000,
        'adjunto' => 'cotizaciones/uno.pdf',
    ]);
    // Sin adjunto: no debe aparecer, no hay archivo que abrir.
    CotizacionCaso::create([
        'codrad' => $caso->codrad,
        'tercero' => 'Proveedor Sin PDF',
        'fecha_cotizacion' => '2026-08-21',
        'valor' => 2000,
    ]);

    $fila = collect(
        $this->actingAs($gestor)
            ->get('/tools/radicar-solicitud')
            ->assertOk()
            ->viewData('page')['props']['casosLista']
    )->firstWhere('codrad', $caso->codrad);

    expect($fila['cotizaciones'])->toHaveCount(1)
        ->and($fila['cotizaciones'][0]['tercero'])->toBe('Proveedor Uno')
        ->and($fila['cotizaciones'][0]['url'])->toContain('/cotizacion/');
});

test('la grilla del Historial muestra los códigos CUPS y procedimientos de cada caso', function () {
    $admin = User::factory()->create();
    $caso = RadicarCaso::create(['Ndocumento' => '7700', 'estRad' => '1']);
    $uno = Cups::create(['Nombre' => 'Cateterismo cardiaco', 'CodCupsHuv' => '372100', 'Estado' => true]);
    $dos = Cups::create(['Nombre' => 'Angioplastia', 'CodCupsHuv' => '360600', 'Estado' => true]);

    foreach ([$uno, $dos] as $cups) {
        CupsAnezado::create([
            'codRadicado' => (string) $caso->codrad,
            'cusv_id' => $cups->id,
            'N_Autorizacion' => 'A',
        ]);
    }

    $fila = collect(
        $this->actingAs($admin)
            ->get('/tools/radicar-solicitud')
            ->assertOk()
            ->viewData('page')['props']['casosLista']
    )->firstWhere('codrad', $caso->codrad);

    expect($fila['procedimientos'])->toBe([
        ['codigo' => '372100', 'descripcion' => 'Cateterismo cardiaco'],
        ['codigo' => '360600', 'descripcion' => 'Angioplastia'],
    ]);
});

test('quien ve la grilla abre el paquete de cada radicación', function () {
    Storage::fake('public');
    $rol = Role::create(['Nombre' => 'Solo Grilla', 'Estado' => true]);
    $usuario = User::factory()->create(['rol' => 'Solo Grilla']);
    Permiso::create(['role_id' => $rol->id, 'vista' => 'radicar-solicitud', 'ver' => true]);
    Permiso::create(['role_id' => $rol->id, 'vista' => 'radicar-solicitud-grilla', 'ver' => true]);

    $ruta = UploadedFile::fake()
        ->create('paquete.pdf', 20, 'application/pdf')
        ->store('paquetes', 'public');
    $conPaquete = RadicarCaso::create(['Ndocumento' => '9995', 'estRad' => '1', 'paquete' => $ruta]);
    $sinPaquete = RadicarCaso::create(['Ndocumento' => '9996', 'estRad' => '1']);

    $filas = collect(
        $this->actingAs($usuario)
            ->get('/tools/radicar-solicitud')
            ->assertOk()
            ->viewData('page')['props']['casosLista']
    )->keyBy('codrad');

    expect($filas[$conPaquete->codrad]['paqueteUrl'])->toContain("/{$conPaquete->codrad}/paquete")
        ->and($filas[$sinPaquete->codrad]['paqueteUrl'])->toBeNull();

    // Y la ruta del archivo lo deja pasar: sin esto el enlace daría 403.
    $this->actingAs($usuario)
        ->get($filas[$conPaquete->codrad]['paqueteUrl'])
        ->assertOk();
});

test('quien ve la grilla verifica las cotizaciones aunque no las gestione', function () {
    // La columna existe para que cualquiera pueda verificar lo cotizado, así
    // que no depende del permiso del formulario de cotizaciones. Basta con ver
    // la grilla.
    Storage::fake('public');
    $rol = Role::create(['Nombre' => 'Sin Cotiz', 'Estado' => true]);
    $usuario = User::factory()->create(['rol' => 'Sin Cotiz']);
    Permiso::create(['role_id' => $rol->id, 'vista' => 'radicar-solicitud', 'ver' => true]);
    Permiso::create(['role_id' => $rol->id, 'vista' => 'radicar-solicitud-cotizaciones', 'ver' => false]);
    Permiso::create(['role_id' => $rol->id, 'vista' => 'radicar-solicitud-grilla', 'ver' => true]);

    $caso = RadicarCaso::create(['Ndocumento' => '9994', 'estRad' => '1']);
    $ruta = UploadedFile::fake()
        ->create('cotizacion.pdf', 20, 'application/pdf')
        ->store('cotizaciones', 'public');
    $cot = CotizacionCaso::create([
        'codrad' => $caso->codrad,
        'tercero' => 'Proveedor Uno',
        'fecha_cotizacion' => '2026-08-20',
        'valor' => 1000,
        'adjunto' => $ruta,
    ]);

    $fila = collect(
        $this->actingAs($usuario)
            ->get('/tools/radicar-solicitud')
            ->assertOk()
            ->viewData('page')['props']['casosLista']
    )->firstWhere('codrad', $caso->codrad);

    expect($fila['cotizaciones'])->toHaveCount(1)
        ->and($fila['cotizaciones'][0]['tercero'])->toBe('Proveedor Uno');

    // Y la ruta del archivo lo deja pasar: sin esto el enlace daría 403.
    $this->actingAs($usuario)
        ->get("/tools/radicar-solicitud/cotizacion/{$cot->id}/adjunto")
        ->assertOk();
});

test('sin grilla ni cotizaciones, la pestaña Informes sin configurar deja abrir el PDF', function () {
    // La pestaña Informes sigue la regla del resto de sub-vistas: sin
    // configurar se permite. Como desde el informe también se verifica lo
    // cotizado, el archivo se abre. Para cerrarlo hay que apagarla
    // expresamente, y eso lo cubre la prueba siguiente.
    Storage::fake('public');
    $rol = Role::create(['Nombre' => 'Sin Nada Cotiz', 'Estado' => true]);
    $usuario = User::factory()->create(['rol' => 'Sin Nada Cotiz']);
    Permiso::create(['role_id' => $rol->id, 'vista' => 'radicar-solicitud', 'ver' => true]);
    Permiso::create(['role_id' => $rol->id, 'vista' => 'radicar-solicitud-cotizaciones', 'ver' => false]);
    Permiso::create(['role_id' => $rol->id, 'vista' => 'radicar-solicitud-grilla', 'ver' => false]);

    $caso = RadicarCaso::create(['Ndocumento' => '9995', 'estRad' => '1']);
    $ruta = UploadedFile::fake()
        ->create('cotizacion.pdf', 20, 'application/pdf')
        ->store('cotizaciones', 'public');
    $cot = CotizacionCaso::create([
        'codrad' => $caso->codrad,
        'tercero' => 'Proveedor Uno',
        'fecha_cotizacion' => '2026-08-20',
        'valor' => 1000,
        'adjunto' => $ruta,
    ]);

    $this->actingAs($usuario)
        ->get("/tools/radicar-solicitud/cotizacion/{$cot->id}/adjunto")
        ->assertOk();
});

test('el informe trae el PDF de los conceptos cotizados en todas las filas del caso', function () {
    Storage::fake('public');
    $usuario = User::factory()->create();
    $caso = RadicarCaso::create(['Ndocumento' => '9996', 'estRad' => '1']);

    $ruta = UploadedFile::fake()
        ->create('cotizacion.pdf', 20, 'application/pdf')
        ->store('cotizaciones', 'public');
    CotizacionCaso::create([
        'codrad' => $caso->codrad,
        'tercero' => 'Proveedor Informe',
        'fecha_cotizacion' => '2026-08-20',
        'valor' => 1000,
        'adjunto' => $ruta,
    ]);
    // Sin adjunto: no hay archivo que abrir, no debe listarse.
    CotizacionCaso::create([
        'codrad' => $caso->codrad,
        'tercero' => 'Proveedor Sin PDF',
        'fecha_cotizacion' => '2026-08-21',
        'valor' => 2000,
    ]);

    // Un seguimiento para que el caso tenga más de una fila en el informe.
    SeguimientoCaso::create([
        'codrad' => $caso->codrad,
        'user_id' => $usuario->id,
        'ObservacionCCX' => 'Movimiento',
    ]);

    $filas = collect(
        $this->actingAs($usuario)
            ->getJson('/tools/radicar-solicitud/informe?consecutivo='.$caso->codrad)
            ->assertOk()
            ->json('rows')
    );

    expect($filas)->not->toBeEmpty();
    // El dato es del caso, así que acompaña a TODAS sus filas.
    $filas->each(function ($fila) {
        expect($fila['cotizaciones'])->toHaveCount(1)
            ->and($fila['cotizaciones'][0]['tercero'])->toBe('Proveedor Informe');
    });
});

test('quien ve el informe puede abrir el PDF aunque no tenga la grilla', function () {
    // Sin esto la columna nueva del informe mostraría enlaces que responden
    // 403 a los roles que solo tienen la pestaña Informes.
    Storage::fake('public');
    $rol = Role::create(['Nombre' => 'Solo Informes', 'Estado' => true]);
    $usuario = User::factory()->create(['rol' => 'Solo Informes']);
    Permiso::create(['role_id' => $rol->id, 'vista' => 'radicar-solicitud', 'ver' => true]);
    Permiso::create(['role_id' => $rol->id, 'vista' => 'radicar-solicitud-cotizaciones', 'ver' => false]);
    Permiso::create(['role_id' => $rol->id, 'vista' => 'radicar-solicitud-grilla', 'ver' => false]);
    Permiso::create(['role_id' => $rol->id, 'vista' => 'radicar-solicitud-informes', 'ver' => true]);

    $caso = RadicarCaso::create(['Ndocumento' => '9997', 'estRad' => '1']);
    $ruta = UploadedFile::fake()
        ->create('cotizacion.pdf', 20, 'application/pdf')
        ->store('cotizaciones', 'public');
    $cot = CotizacionCaso::create([
        'codrad' => $caso->codrad,
        'tercero' => 'Proveedor Uno',
        'fecha_cotizacion' => '2026-08-20',
        'valor' => 1000,
        'adjunto' => $ruta,
    ]);

    $this->actingAs($usuario)
        ->get("/tools/radicar-solicitud/cotizacion/{$cot->id}/adjunto")
        ->assertOk();
});

test('con la pestaña Informes apagada y sin grilla el PDF sigue cerrado', function () {
    Storage::fake('public');
    $rol = Role::create(['Nombre' => 'Nada De Nada', 'Estado' => true]);
    $usuario = User::factory()->create(['rol' => 'Nada De Nada']);
    Permiso::create(['role_id' => $rol->id, 'vista' => 'radicar-solicitud', 'ver' => true]);
    Permiso::create(['role_id' => $rol->id, 'vista' => 'radicar-solicitud-cotizaciones', 'ver' => false]);
    Permiso::create(['role_id' => $rol->id, 'vista' => 'radicar-solicitud-grilla', 'ver' => false]);
    Permiso::create(['role_id' => $rol->id, 'vista' => 'radicar-solicitud-informes', 'ver' => false]);

    $caso = RadicarCaso::create(['Ndocumento' => '9998', 'estRad' => '1']);
    $cot = CotizacionCaso::create([
        'codrad' => $caso->codrad,
        'tercero' => 'Proveedor Uno',
        'fecha_cotizacion' => '2026-08-20',
        'valor' => 1000,
        'adjunto' => 'cotizaciones/uno.pdf',
    ]);

    $this->actingAs($usuario)
        ->get("/tools/radicar-solicitud/cotizacion/{$cot->id}/adjunto")
        ->assertForbidden();
});

test('Observaciones CCX solo se puede anexar: lo anterior no se borra ni se reescribe', function () {
    // Cada usuario manda únicamente su tramo. El contenido previo no viaja en
    // la petición, así que no hay forma de borrarlo desde ningún formulario.
    $primero = User::factory()->create(['name' => 'Ana', 'Apellido1' => 'Gómez']);
    $segundo = User::factory()->create(['name' => 'Luis', 'Apellido1' => 'Pérez']);
    $caso = RadicarCaso::create(['Ndocumento' => '9995', 'estRad' => '1']);

    $this->actingAs($primero)
        ->postJson("/tools/radicar-solicitud/{$caso->codrad}/seguimiento", [
            'ObservacionCCX' => 'Falta soporte de la EPS',
        ])
        ->assertOk();

    $this->actingAs($segundo)
        ->postJson("/tools/radicar-solicitud/{$caso->codrad}/seguimiento", [
            'ObservacionCCX' => 'Soporte recibido',
        ])
        ->assertOk();

    $acumulado = $caso->refresh()->ObservacionCCX;

    expect($acumulado)->toContain('Falta soporte de la EPS')
        ->and($acumulado)->toContain('Ana Gómez')
        ->and($acumulado)->toContain('Soporte recibido')
        ->and($acumulado)->toContain('Luis Pérez')
        // El orden importa: lo nuevo se agrega al final, detrás de lo que ya
        // estaba registrado.
        ->and(mb_strpos($acumulado, 'Falta soporte de la EPS'))
        ->toBeLessThan(mb_strpos($acumulado, 'Soporte recibido'));
});

test('mandar Observaciones CCX vacío no borra lo que ya estaba registrado', function () {
    $usuario = User::factory()->create();
    $caso = RadicarCaso::create(['Ndocumento' => '9996', 'estRad' => '1']);

    $this->actingAs($usuario)
        ->postJson("/tools/radicar-solicitud/{$caso->codrad}/seguimiento", [
            'ObservacionCCX' => 'Anotación inicial',
        ])
        ->assertOk();

    $antes = $caso->refresh()->ObservacionCCX;

    // Un movimiento que solo diligencia otro campo deja intacto el acumulado.
    $this->actingAs($usuario)
        ->postJson("/tools/radicar-solicitud/{$caso->codrad}/seguimiento", [
            'venc_anestesia' => '2026-08-26',
            'ObservacionCCX' => '',
        ])
        ->assertOk();

    expect($caso->refresh()->ObservacionCCX)->toBe($antes);
});

test('el seguimiento guarda solo el tramo anexado, no el acumulado del caso', function () {
    $usuario = User::factory()->create();
    $caso = RadicarCaso::create(['Ndocumento' => '9997', 'estRad' => '1']);

    $this->actingAs($usuario)
        ->postJson("/tools/radicar-solicitud/{$caso->codrad}/seguimiento", [
            'ObservacionCCX' => 'Primer tramo',
        ])
        ->assertOk();

    $this->actingAs($usuario)
        ->postJson("/tools/radicar-solicitud/{$caso->codrad}/seguimiento", [
            'ObservacionCCX' => 'Segundo tramo',
        ])
        ->assertOk();

    $ultimo = SeguimientoCaso::where('codrad', $caso->codrad)->orderByDesc('id')->first();

    expect($ultimo->ObservacionCCX)->toContain('Segundo tramo')
        ->and($ultimo->ObservacionCCX)->not->toContain('Primer tramo');
});

test('la consulta del caso trae el Vencimiento Anestesia y el acumulado de CCX', function () {
    $usuario = User::factory()->create();
    $caso = RadicarCaso::create(['Ndocumento' => '9998', 'estRad' => '1']);

    $this->actingAs($usuario)
        ->postJson("/tools/radicar-solicitud/{$caso->codrad}/seguimiento", [
            'venc_anestesia' => '2027-01-15',
            'ObservacionCCX' => 'Anestesia vigente',
        ])
        ->assertOk();

    $this->actingAs($usuario)
        ->getJson('/tools/radicar-solicitud/buscar-caso?q='.$caso->codrad)
        ->assertOk()
        ->assertJsonPath('caso.vencAnestesia', '2027-01-15')
        ->assertJsonPath(
            'caso.ObservacionCCX',
            fn ($valor) => str_contains((string) $valor, 'Anestesia vigente'),
        );
});

test('el Vencimiento Anestesia se consulta del último seguimiento cuando el caso no lo tiene', function () {
    // Mismo respaldo que la Fecha Recibido Serv: si la columna del caso quedó
    // vacía, manda el último seguimiento que sí lo diligenció.
    $usuario = User::factory()->create();
    $caso = RadicarCaso::create(['Ndocumento' => '9999', 'estRad' => '1']);

    SeguimientoCaso::create([
        'codrad' => $caso->codrad,
        'user_id' => $usuario->id,
        'venc_anestesia' => '2026-11-30',
    ]);

    expect($caso->refresh()->venc_anestesia)->toBeNull();

    $this->actingAs($usuario)
        ->getJson('/tools/radicar-solicitud/buscar-caso?q='.$caso->codrad)
        ->assertOk()
        ->assertJsonPath('caso.vencAnestesia', '2026-11-30');
});

test('desde el informe cualquier rol abre el PDF del paquete y el del concepto cotizado', function () {
    // El rol no tiene la grilla del Historial ni el permiso de cotizaciones, y
    // la radicación está en un estado que no es el suyo. Aun así, los PDF que
    // enseña la grilla de INFORMES se abren: es la excepción pedida para esa
    // pestaña.
    Storage::fake('public');

    $rol = Role::create(['Nombre' => 'Consulta Informes', 'Estado' => true]);
    $usuario = User::factory()->create(['rol' => 'Consulta Informes']);

    $suyo = EstRadicado::create(['Nombre' => 'Recibido', 'Estado' => true]);
    $ajeno = EstRadicado::create(['Nombre' => 'Anulado', 'Estado' => true]);
    $rol->estadosGrilla()->sync([$suyo->id]);

    Permiso::create(['role_id' => $rol->id, 'vista' => 'radicar-solicitud', 'ver' => true]);
    Permiso::create(['role_id' => $rol->id, 'vista' => 'radicar-solicitud-grilla', 'ver' => false]);
    Permiso::create(['role_id' => $rol->id, 'vista' => 'radicar-solicitud-cotizaciones', 'ver' => false]);

    $paquete = UploadedFile::fake()
        ->create('paquete.pdf', 60, 'application/pdf')
        ->store('paquetes', 'public');
    $caso = RadicarCaso::create([
        'Ndocumento' => '8800',
        'estRad' => (string) $ajeno->id,
        'paquete' => $paquete,
    ]);

    $adjunto = UploadedFile::fake()
        ->create('cotizacion.pdf', 60, 'application/pdf')
        ->store('cotizaciones', 'public');
    $cotizacion = CotizacionCaso::create([
        'codrad' => $caso->codrad,
        'tercero' => 'Proveedor X',
        'fecha_cotizacion' => '2026-08-20',
        'valor' => 1000,
        'adjunto' => $adjunto,
    ]);

    // La radicación aparece en el informe con los dos enlaces.
    $fila = collect(
        $this->actingAs($usuario)
            ->getJson('/tools/radicar-solicitud/informe')
            ->assertOk()
            ->json('rows')
    )->firstWhere('codrad', $caso->codrad);

    expect($fila)->not->toBeNull()
        ->and($fila['paqueteUrl'])->not->toBeNull()
        ->and($fila['cotizaciones'])->toHaveCount(1);

    // Y ambos se abren.
    $this->actingAs($usuario)->get($fila['paqueteUrl'])->assertOk();
    $this->actingAs($usuario)
        ->get("/tools/radicar-solicitud/cotizacion/{$cotizacion->id}/adjunto")
        ->assertOk();
});

test('sin la pestaña de informes el PDF del concepto cotizado sigue cerrado', function () {
    // La excepción es solo para quien ve esa grilla: apagada la pestaña, el
    // adjunto vuelve a regirse por los permisos de siempre.
    Storage::fake('public');

    $rol = Role::create(['Nombre' => 'Sin Informes', 'Estado' => true]);
    $usuario = User::factory()->create(['rol' => 'Sin Informes']);

    Permiso::create(['role_id' => $rol->id, 'vista' => 'radicar-solicitud', 'ver' => true]);
    Permiso::create(['role_id' => $rol->id, 'vista' => 'radicar-solicitud-grilla', 'ver' => false]);
    Permiso::create(['role_id' => $rol->id, 'vista' => 'radicar-solicitud-cotizaciones', 'ver' => false]);
    Permiso::create(['role_id' => $rol->id, 'vista' => 'radicar-solicitud-informes', 'ver' => false]);

    $caso = RadicarCaso::create(['Ndocumento' => '8801', 'estRad' => '1']);
    $cotizacion = CotizacionCaso::create([
        'codrad' => $caso->codrad,
        'tercero' => 'Proveedor Y',
        'fecha_cotizacion' => '2026-08-20',
        'valor' => 500,
        'adjunto' => UploadedFile::fake()
            ->create('cot.pdf', 60, 'application/pdf')
            ->store('cotizaciones', 'public'),
    ]);

    $this->actingAs($usuario)
        ->get("/tools/radicar-solicitud/cotizacion/{$cotizacion->id}/adjunto")
        ->assertForbidden();
});

test('cada fila del informe lleva la radicación completa', function () {
    $usuario = User::factory()->create();

    Especialidad::create(['espcodser' => 'E9', 'Nombre' => 'Cirugía del Tórax', 'Estado' => true]);
    Eps::create(['Nombre' => 'EMSSANAR', 'nit_empresa' => 'NIT-E9', 'Estado' => true]);
    Convenio::create([
        'nit_Convenio' => 'NIT-9',
        'nombre' => 'EMSSANAR EPS SAS',
        'regimen' => 'Subsidiado',
        'tarifa' => 'SOAT',
        'nit_empresa' => 'NIT-E9',
        'Estado' => true,
    ]);
    $cups = Cups::create(['Nombre' => 'Toracoscopia', 'CodCupsHuv' => 'HUV-321', 'Estado' => true]);

    User::factory()->create([
        'rol' => 'paciente',
        'Numero_D' => '19208693',
        'name' => 'Luis',
        'Apellido1' => 'Tavera',
        'Eps' => 'EMSSANAR EPS SAS',
        'Telefono1' => '3185946740',
        'telefono2' => '3167579149',
    ]);

    $caso = RadicarCaso::create([
        'Ndocumento' => '19208693',
        'estRad' => '1',
        'Codesp' => 'E9',
        'convenio' => 'NIT-9',
        'fecAutorizacion' => '2026-08-20',
        'fechavenautorizacion' => '2027-02-20',
        'ObservacionTFX' => 'Texto TFX',
        'ObservacionCCX' => 'Anotación de contratación',
    ]);
    $caso->forceFill(['fentregapro' => '2026-08-26'])->save();
    CupsAnezado::create([
        'codRadicado' => (string) $caso->codrad,
        'cusv_id' => $cups->id,
        'N_Autorizacion' => 'AUT-777',
    ]);

    $fila = collect(
        $this->actingAs($usuario)
            ->getJson('/tools/radicar-solicitud/informe?consecutivo='.$caso->codrad)
            ->assertOk()
            ->json('rows')
    )->firstWhere('codrad', $caso->codrad);

    expect($fila['telefonos'])->toBe('3185946740 / 3167579149')
        ->and($fila['eps'])->toBe('EMSSANAR EPS SAS')
        ->and($fila['convenio'])->toBe('EMSSANAR EPS SAS')
        ->and($fila['entregaProg'])->toBe('2026-08-26')
        ->and($fila['fechaAutorizacion'])->toBe('2026-08-20')
        ->and($fila['vencimientoAut'])->toBe('2027-02-20')
        ->and($fila['observacionTfx'])->toBe('Texto TFX')
        ->and($fila['observacionCcxCaso'])->toBe('Anotación de contratación')
        ->and($fila['cups'])->toBe(['HUV-321'])
        ->and($fila['autorizacionesCups'])->toBe(['AUT-777']);
});

test('el filtro de estados de informes ofrece el catálogo completo', function () {
    // Si el filtro se quedara con los estados del rol, la grilla mostraría
    // radicaciones en estados que nadie podría seleccionar.
    $rol = Role::create(['Nombre' => 'Gestor Filtro', 'Estado' => true]);
    $usuario = User::factory()->create(['rol' => 'Gestor Filtro']);

    $suyo = EstRadicado::create(['Nombre' => 'Recibido', 'Estado' => true]);
    EstRadicado::create(['Nombre' => 'Anulado', 'Estado' => true]);
    $rol->estadosRadicado()->sync([$suyo->id]);

    Permiso::create(['role_id' => $rol->id, 'vista' => 'radicar-solicitud', 'ver' => true]);

    $this->actingAs($usuario)
        ->get('/tools/radicar-solicitud')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            // El rol solo tiene uno asignado…
            ->has('estados', 1)
            // …pero el filtro del informe los ofrece todos.
            ->has('estadosFiltro', 2)
            ->etc()
        );
});

test('cambiar la cédula del paciente lleva sus radicaciones con él', function () {
    // Las radicaciones apuntan al paciente por su documento. Sin repuntarlas,
    // cambiar la cédula las dejaba huérfanas: la consulta mostraba el paciente
    // en blanco y la búsqueda por cédula ya no las encontraba.
    $admin = User::factory()->create();
    $paciente = User::factory()->create([
        'rol' => 'paciente',
        'Numero_D' => '111',
        'name' => 'Ana',
        'Apellido1' => 'Gómez',
        'Telefono1' => '3000000',
        'Eps' => 'EPS UNO',
    ]);

    $caso = RadicarCaso::create(['Ndocumento' => '111', 'estRad' => '1']);

    $this->actingAs($admin)
        ->putJson("/tools/radicar-solicitud/paciente/{$paciente->id}", [
            'name' => 'Ana María',
            'rol' => 'paciente',
            'Apellido1' => 'Gómez',
            'apellido2' => 'Ruiz',
            'Numero_D' => '222',
            'email' => $paciente->email,
        ])
        ->assertOk();

    expect($caso->refresh()->Ndocumento)->toBe('222');

    // Y la consulta del caso trae ya los datos nuevos.
    $this->actingAs($admin)
        ->getJson('/tools/radicar-solicitud/buscar-caso?q='.$caso->codrad)
        ->assertOk()
        ->assertJsonPath('caso.Ndocumento', '222')
        ->assertJsonPath('caso.paciente', 'Ana María Gómez Ruiz');

    // La búsqueda por la cédula nueva encuentra el caso; por la vieja, no.
    $this->actingAs($admin)
        ->getJson('/tools/radicar-solicitud/buscar-caso?q=222')
        ->assertOk()
        ->assertJsonPath('found', true);
});

test('cambiar la cédula desde Gestión de Usuarios también repunta las radicaciones', function () {
    $admin = User::factory()->create();
    $paciente = User::factory()->create([
        'rol' => 'paciente',
        'Numero_D' => '333',
        'name' => 'Luis',
    ]);
    $caso = RadicarCaso::create(['Ndocumento' => '333', 'estRad' => '1']);

    $this->actingAs($admin)
        ->put("/tools/gestion-usuarios/{$paciente->id}", [
            'name' => 'Luis',
            'rol' => 'paciente',
            'Numero_D' => '444',
            'email' => $paciente->email,
        ])
        ->assertRedirect();

    expect($caso->refresh()->Ndocumento)->toBe('444');
});

test('el cambio de cédula queda en la trazabilidad del caso', function () {
    $admin = User::factory()->create();
    $paciente = User::factory()->create(['rol' => 'paciente', 'Numero_D' => '555']);
    $caso = RadicarCaso::create(['Ndocumento' => '555', 'estRad' => '1']);

    $this->actingAs($admin)
        ->putJson("/tools/radicar-solicitud/paciente/{$paciente->id}", [
            'name' => 'Paciente',
            'rol' => 'paciente',
            'Numero_D' => '556',
            'email' => $paciente->email,
        ])
        ->assertOk();

    $this->assertDatabaseHas('trazabilidad_caso', [
        'codrad' => $caso->codrad,
        'campo' => 'Ndocumento',
        'anterior' => '555',
        'nuevo' => '556',
        'user_id' => $admin->id,
    ]);
});

test('con la cédula anterior repetida en otro usuario las radicaciones no se mueven', function () {
    // Un documento compartido por dos usuarios es ambiguo: el sistema entero
    // lo resuelve con el primero que lo tenga. Antes que llevarse las
    // radicaciones del paciente equivocado, se dejan donde están.
    $admin = User::factory()->create();
    $uno = User::factory()->create(['rol' => 'paciente', 'Numero_D' => '777']);
    User::factory()->create(['rol' => 'paciente', 'Numero_D' => '777']);

    $caso = RadicarCaso::create(['Ndocumento' => '777', 'estRad' => '1']);

    $this->actingAs($admin)
        ->putJson("/tools/radicar-solicitud/paciente/{$uno->id}", [
            'name' => 'Paciente',
            'rol' => 'paciente',
            'Numero_D' => '778',
            'email' => $uno->email,
        ])
        ->assertOk();

    expect($caso->refresh()->Ndocumento)->toBe('777');
});

test('cambiar solo el nombre del paciente se ve enseguida en la consulta del caso', function () {
    // El nombre no se copia en la radicación: se resuelve al consultarla. La
    // prueba deja constancia de que así debe seguir siendo.
    $admin = User::factory()->create();
    $paciente = User::factory()->create([
        'rol' => 'paciente',
        'Numero_D' => '888',
        'name' => 'Nombre Viejo',
        'Apellido1' => 'Apellido Viejo',
    ]);
    $caso = RadicarCaso::create(['Ndocumento' => '888', 'estRad' => '1']);

    $this->actingAs($admin)
        ->putJson("/tools/radicar-solicitud/paciente/{$paciente->id}", [
            'name' => 'Nombre Nuevo',
            'rol' => 'paciente',
            'Apellido1' => 'Apellido Nuevo',
            'Numero_D' => '888',
            'email' => $paciente->email,
        ])
        ->assertOk();

    // Cualquier usuario, sea cual sea su rol, ve el dato actualizado.
    $otro = User::factory()->create(['rol' => 'Operador']);

    $this->actingAs($otro)
        ->getJson('/tools/radicar-solicitud/buscar-caso?q='.$caso->codrad)
        ->assertOk()
        ->assertJsonPath('caso.paciente', 'Nombre Nuevo Apellido Nuevo');

    expect($caso->refresh()->Ndocumento)->toBe('888');
});

// Convenio activo para radicar: Nueva Radicación lo exige y debe existir en la
// tabla convenio, colgado de una EPS.
function convenioDePrueba(): string
{
    $existente = Convenio::where('nit_Convenio', 'NIT-PRUEBA')->first();

    if ($existente === null) {
        Eps::firstOrCreate(
            ['Nombre' => 'EPS de prueba'],
            ['nit_empresa' => 'NIT-EPS-PRUEBA', 'Estado' => true],
        );

        $existente = Convenio::create([
            'nit_Convenio' => 'NIT-PRUEBA',
            'nombre' => 'Convenio de prueba',
            'regimen' => 'Contributivo',
            'tarifa' => 'SOAT',
            'nit_empresa' => 'NIT-EPS-PRUEBA',
            'Estado' => true,
        ]);
    }

    return $existente->nit_Convenio;
}

// Payload completo de Nueva Radicación. Todos los campos de esa vista son
// obligatorios, así que las pruebas parten de este arreglo y solo sobrescriben
// lo que están comprobando.
function radicacionCompleta(User $usuario, EstRadicado $estado, Cups $cups): array
{
    return [
        'codservicio' => servicioDePrueba(),
        'Codesp' => especialidadDePrueba(),
        'codMed' => (string) $usuario->id,
        'convenio' => convenioDePrueba(),
        'copago' => false,
        'estRad' => (string) $estado->id,
        'fentregapro' => '2026-06-22',
        'fecAutorizacion' => '2026-06-22',
        'fechavenautorizacion' => '2026-12-22',
        'ObservacionTFX' => 'Observación de prueba',
        'ObservacionCCX' => 'Observación CCX de prueba',
        'procedimientos' => [['cusv_id' => $cups->id, 'N_Autorizacion' => 'AUT-000']],
    ];
}

// Especialidad para los payloads de Modificar Radicado: el endpoint la exige
// (es obligatoria desde que se agregó al modal) y solo valida que sea una
// cadena, pero se registra de verdad para que el caso quede como en la vista.
function especialidadDePrueba(): string
{
    $existente = Especialidad::where('espcodser', 'EP1')->first();

    return ($existente ?? Especialidad::create([
        'espcodser' => 'EP1',
        'Nombre' => 'Especialidad de prueba',
        'Estado' => true,
    ]))->espcodser;
}

/**
 * Código de un servicio activo de la Sede Cali (donde nacen las radicaciones de
 * estas pruebas). Modificar Radicado exige el servicio asignado.
 */
function servicioDePrueba(): int
{
    $existente = Serasignado::withoutGlobalScope('sede')
        ->where('nombre', 'Servicio de prueba')
        ->where('sede', Sede::CALI)
        ->first();

    return ($existente ?? Serasignado::withoutGlobalScope('sede')->forceCreate([
        'nombre' => 'Servicio de prueba',
        'estado' => true,
        'sede' => Sede::CALI,
    ]))->codigo;
}

test('modificar radicado asigna el servicio a una radicacion antigua', function () {
    $admin = User::factory()->create();
    $cups = Cups::create(['Nombre' => 'Proc', 'Estado' => true]);
    // Radicación anterior al campo: sin servicio.
    $caso = RadicarCaso::create(['Ndocumento' => '9960', 'estRad' => '1']);
    $servicio = servicioDePrueba();

    $this->actingAs($admin)->putJson("/tools/radicar-solicitud/{$caso->codrad}", [
        'codservicio' => $servicio,
        'Codesp' => especialidadDePrueba(),
        'codMed' => (string) $admin->id,
        'estRad' => '1',
        'fecAutorizacion' => '2026-09-01',
        'fechavenautorizacion' => '2026-12-01',
        'ObservacionTFX' => 'OB',
        'procedimientos' => [['cusv_id' => $cups->id, 'N_Autorizacion' => 'A1']],
    ])->assertOk()->assertJsonPath('caso.codservicio', (string) $servicio);

    expect($caso->refresh()->codservicio)->toBe($servicio)
        // Queda en la trazabilidad con el nombre del servicio.
        ->and(TrazabilidadCaso::where('codrad', $caso->codrad)->where('campo', 'codservicio')->value('nuevo'))
        ->toBe('Servicio de prueba');
});

test('modificar radicado exige el servicio y no acepta uno de otra sede', function () {
    $admin = User::factory()->create();
    $cups = Cups::create(['Nombre' => 'Proc', 'Estado' => true]);
    $caso = RadicarCaso::create(['Ndocumento' => '9961', 'estRad' => '1']);
    $cartago = Serasignado::withoutGlobalScope('sede')
        ->forceCreate(['nombre' => 'De Cartago', 'estado' => true, 'sede' => Sede::CARTAGO]);

    $base = [
        'Codesp' => especialidadDePrueba(),
        'codMed' => (string) $admin->id,
        'estRad' => '1',
        'fecAutorizacion' => '2026-09-01',
        'fechavenautorizacion' => '2026-12-01',
        'ObservacionTFX' => 'OB',
        'procedimientos' => [['cusv_id' => $cups->id, 'N_Autorizacion' => 'A1']],
    ];

    $this->actingAs($admin)->putJson("/tools/radicar-solicitud/{$caso->codrad}", $base)
        ->assertUnprocessable()->assertJsonValidationErrors(['codservicio']);

    $this->actingAs($admin)->putJson("/tools/radicar-solicitud/{$caso->codrad}", [...$base, 'codservicio' => $cartago->codigo])
        ->assertUnprocessable()->assertJsonValidationErrors(['codservicio']);

    expect($caso->refresh()->codservicio)->toBeNull();
});

test('modificar radicado conserva un servicio que se desactivo despues', function () {
    $admin = User::factory()->create();
    $cups = Cups::create(['Nombre' => 'Proc', 'Estado' => true]);
    $servicio = servicioDePrueba();
    $caso = RadicarCaso::create(['Ndocumento' => '9962', 'estRad' => '1', 'codservicio' => $servicio]);
    Serasignado::withoutGlobalScope('sede')->whereKey($servicio)->update(['estado' => false]);

    $this->actingAs($admin)->putJson("/tools/radicar-solicitud/{$caso->codrad}", [
        'codservicio' => $servicio,
        'Codesp' => especialidadDePrueba(),
        'codMed' => (string) $admin->id,
        'estRad' => '1',
        'fecAutorizacion' => '2026-09-01',
        'fechavenautorizacion' => '2026-12-01',
        'ObservacionTFX' => 'Cambio de observación',
        'procedimientos' => [['cusv_id' => $cups->id, 'N_Autorizacion' => 'A1']],
    ])->assertOk()->assertJsonPath('caso.servicioInactivo', true);

    // OB TFX es de solo-anexar: lo guardado lleva el texto nuevo firmado con
    // quién lo escribió y cuándo, igual que las Observaciones CCX.
    expect($caso->refresh()->ObservacionTFX)->toStartWith('Cambio de observación')
        ->and($caso->ObservacionTFX)->toContain($admin->name);
});

test('la grilla del historial muestra el servicio asignado y filtra por el', function () {
    $admin = User::factory()->create();
    $servicio = servicioDePrueba();
    $conServicio = RadicarCaso::create(['Ndocumento' => '9970', 'estRad' => '1', 'codservicio' => $servicio]);
    $sinServicio = RadicarCaso::create(['Ndocumento' => '9971', 'estRad' => '1']);

    $lista = fn (string $query) => collect(
        $this->actingAs($admin)->get('/tools/radicar-solicitud'.$query)
            ->assertOk()->viewData('page')['props']['casosLista']
    );

    $todas = $lista('');
    expect($todas->firstWhere('codrad', $conServicio->codrad)['servicio'])->toBe('Servicio de prueba')
        ->and($todas->firstWhere('codrad', $sinServicio->codrad)['servicio'])->toBe('—');

    expect($lista('?grid_servicio='.$servicio)->pluck('codrad')->all())->toBe([$conServicio->codrad])
        ->and($lista('?grid_servicio=sin')->pluck('codrad')->all())->toBe([$sinServicio->codrad]);
});

test('la grilla del historial filtra por fecha de creacion', function () {
    $admin = User::factory()->create();
    $agosto = RadicarCaso::create(['Ndocumento' => '9972', 'estRad' => '1']);
    $agosto->forceFill(['created_at' => '2026-08-10 09:00:00'])->saveQuietly();
    $septiembre = RadicarCaso::create(['Ndocumento' => '9973', 'estRad' => '1']);
    $septiembre->forceFill(['created_at' => '2026-09-15 09:00:00'])->saveQuietly();

    $codrads = fn (string $query) => collect(
        $this->actingAs($admin)->get('/tools/radicar-solicitud'.$query)
            ->viewData('page')['props']['casosLista']
    )->pluck('codrad')->all();

    expect($codrads('?grid_desde=2026-09-01'))->toBe([$septiembre->codrad])
        ->and($codrads('?grid_hasta=2026-08-31'))->toBe([$agosto->codrad])
        // El día final se incluye completo.
        ->and($codrads('?grid_desde=2026-08-10&grid_hasta=2026-08-10'))->toBe([$agosto->codrad]);
});

test('la grilla del historial ignora filtros mal formados', function () {
    $admin = User::factory()->create();
    RadicarCaso::create(['Ndocumento' => '9974', 'estRad' => '1']);

    $this->actingAs($admin)
        ->get('/tools/radicar-solicitud?grid_desde=ayer&grid_servicio=1%20or%201=1&grid_ambito=urgencias&grid_medico=abc')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('casosListaFiltros', ['desde' => '', 'hasta' => '', 'servicio' => '', 'ambito' => '', 'especialidad' => '', 'medico' => ''])
            ->where('casosListaTope', 200)
            ->has('casosLista', 1)
        );
});

test('la grilla del historial filtra por especialidad y por medico', function () {
    $admin = User::factory()->create();
    $medicoA = User::factory()->create(['rol' => 'Medico']);
    $medicoB = User::factory()->create(['rol' => 'Medico']);
    $cardio = RadicarCaso::create(['Ndocumento' => '9975', 'estRad' => '1', 'Codesp' => 'CAR', 'codMed' => $medicoA->id]);
    $orto = RadicarCaso::create(['Ndocumento' => '9976', 'estRad' => '1', 'Codesp' => 'ORT', 'codMed' => $medicoB->id]);
    $cardioB = RadicarCaso::create(['Ndocumento' => '9977', 'estRad' => '1', 'Codesp' => 'CAR', 'codMed' => $medicoB->id]);

    $codrads = fn (string $query) => collect(
        $this->actingAs($admin)->get('/tools/radicar-solicitud'.$query)
            ->viewData('page')['props']['casosLista']
    )->pluck('codrad')->sort()->values()->all();

    expect($codrads('?grid_especialidad=CAR'))->toBe([$cardio->codrad, $cardioB->codrad])
        ->and($codrads('?grid_medico='.$medicoB->id))->toBe([$orto->codrad, $cardioB->codrad])
        ->and($codrads('?grid_especialidad=CAR&grid_medico='.$medicoB->id))->toBe([$cardioB->codrad]);
});

test('modificar radicado cambia el convenio por otro de la eps del paciente', function () {
    $admin = User::factory()->create();
    $cups = Cups::create(['Nombre' => 'Proc', 'Estado' => true]);
    Especialidad::create(['espcodser' => 'EC1', 'Nombre' => 'Cardiología', 'Estado' => true]);
    Eps::create(['Nombre' => 'EPS CONVENIOS', 'nit_empresa' => 'NIT-EC', 'Estado' => true]);
    Eps::create(['Nombre' => 'OTRA EPS', 'nit_empresa' => 'NIT-OT', 'Estado' => true]);
    foreach ([['CONV-A', 'NIT-EC'], ['CONV-B', 'NIT-EC'], ['CONV-X', 'NIT-OT']] as [$nit, $empresa]) {
        Convenio::create([
            'nit_Convenio' => $nit,
            'nombre' => "Convenio {$nit}",
            'regimen' => 'Contributivo',
            'tarifa' => 'SOAT',
            'nit_empresa' => $empresa,
            'Estado' => true,
        ]);
    }
    User::factory()->create(['rol' => 'paciente', 'Numero_D' => '9990', 'Eps' => 'EPS CONVENIOS']);
    $caso = RadicarCaso::create(['Ndocumento' => '9990', 'estRad' => '1', 'convenio' => 'CONV-A']);

    $base = [
        'codservicio' => servicioDePrueba(),
        'Codesp' => 'EC1',
        'codMed' => (string) $admin->id,
        'estRad' => '1',
        'fecAutorizacion' => '2026-09-01',
        'fechavenautorizacion' => '2026-12-01',
        'procedimientos' => [['cusv_id' => $cups->id, 'N_Autorizacion' => 'A1']],
    ];

    // Un convenio de otra EPS no se acepta.
    $this->actingAs($admin)->putJson("/tools/radicar-solicitud/{$caso->codrad}", [...$base, 'convenio' => 'CONV-X'])
        ->assertUnprocessable()->assertJsonValidationErrors(['convenio']);

    $this->actingAs($admin)->putJson("/tools/radicar-solicitud/{$caso->codrad}", [...$base, 'convenio' => 'CONV-B'])
        ->assertOk()
        ->assertJsonPath('caso.codConvenio', 'CONV-B')
        ->assertJsonPath('caso.convenio', 'Convenio CONV-B')
        ->assertJsonCount(2, 'caso.conveniosDisponibles');

    expect($caso->refresh()->convenio)->toBe('CONV-B')
        ->and(TrazabilidadCaso::where('codrad', $caso->codrad)->where('campo', 'convenio')->value('nuevo'))
        ->toBe('Convenio CONV-B');
});

test('modificar radicado cambia la eps del paciente y acepta un convenio de la nueva eps', function () {
    $admin = User::factory()->create();
    $cups = Cups::create(['Nombre' => 'Proc', 'Estado' => true]);
    Especialidad::create(['espcodser' => 'EC1', 'Nombre' => 'Cardiología', 'Estado' => true]);
    Eps::create(['Nombre' => 'EPS VIEJA', 'nit_empresa' => 'NIT-VI', 'Estado' => true]);
    Eps::create(['Nombre' => 'EPS NUEVA', 'nit_empresa' => 'NIT-NU', 'Estado' => true]);
    foreach ([['CONV-V', 'NIT-VI'], ['CONV-N', 'NIT-NU']] as [$nit, $empresa]) {
        Convenio::create([
            'nit_Convenio' => $nit,
            'nombre' => "Convenio {$nit}",
            'regimen' => 'Contributivo',
            'tarifa' => 'SOAT',
            'nit_empresa' => $empresa,
            'Estado' => true,
        ]);
    }
    $paciente = User::factory()->create(['rol' => 'paciente', 'Numero_D' => '9991', 'Eps' => 'EPS VIEJA']);
    $caso = RadicarCaso::create(['Ndocumento' => '9991', 'estRad' => '1', 'convenio' => 'CONV-V']);

    $base = [
        'codservicio' => servicioDePrueba(),
        'Codesp' => 'EC1',
        'codMed' => (string) $admin->id,
        'estRad' => '1',
        'fecAutorizacion' => '2026-09-01',
        'fechavenautorizacion' => '2026-12-01',
        'procedimientos' => [['cusv_id' => $cups->id, 'N_Autorizacion' => 'A1']],
    ];

    // El modal pide los convenios de la EPS escogida: los suyos y el del caso.
    $this->actingAs($admin)
        ->getJson("/tools/radicar-solicitud/{$caso->codrad}/convenios?eps=".urlencode('EPS NUEVA'))
        ->assertOk()
        ->assertJsonPath('deLaEps', ['CONV-N'])
        ->assertJsonCount(2, 'convenios');

    // Con la EPS de siempre, el convenio de la nueva no se acepta.
    $this->actingAs($admin)->putJson("/tools/radicar-solicitud/{$caso->codrad}", [...$base, 'convenio' => 'CONV-N'])
        ->assertUnprocessable()->assertJsonValidationErrors(['convenio']);

    // Una EPS que no existe tampoco.
    $this->actingAs($admin)->putJson("/tools/radicar-solicitud/{$caso->codrad}", [...$base, 'eps' => 'NO EXISTE', 'convenio' => 'CONV-V'])
        ->assertUnprocessable()->assertJsonValidationErrors(['eps']);

    $this->actingAs($admin)->putJson("/tools/radicar-solicitud/{$caso->codrad}", [...$base, 'eps' => 'EPS NUEVA', 'convenio' => 'CONV-N'])
        ->assertOk()
        ->assertJsonPath('caso.eps', 'EPS NUEVA')
        ->assertJsonPath('caso.codConvenio', 'CONV-N');

    expect($paciente->refresh()->Eps)->toBe('EPS NUEVA')
        ->and($caso->refresh()->convenio)->toBe('CONV-N');

    $rastro = TrazabilidadCaso::where('codrad', $caso->codrad)->where('etiqueta', 'EPS del paciente')->first();
    expect($rastro->anterior)->toBe('EPS VIEJA')
        ->and($rastro->nuevo)->toBe('EPS NUEVA');

    // Sin mandar la EPS, el paciente conserva la que tiene.
    $this->actingAs($admin)->putJson("/tools/radicar-solicitud/{$caso->codrad}", [...$base, 'convenio' => 'CONV-N'])
        ->assertOk();
    expect($paciente->refresh()->Eps)->toBe('EPS NUEVA');
});

test('la consulta deja una sola fila por radicacion: su ultima modificacion', function () {
    $admin = User::factory()->create(['rol' => User::SUPER_ADMIN]);
    $otro = User::factory()->create();
    $caso = RadicarCaso::create(['Ndocumento' => '6101', 'estRad' => '1']);
    $sinCambios = RadicarCaso::create(['Ndocumento' => '6102', 'estRad' => '1']);

    TrazabilidadCaso::create([
        'codrad' => $caso->codrad, 'user_id' => $otro->id, 'evento' => 'cambio',
        'campo' => 'estRad', 'etiqueta' => 'Estado Actual', 'anterior' => 'A', 'nuevo' => 'B',
    ])->forceFill(['created_at' => now()->subDays(2)])->save();
    SeguimientoCaso::create([
        'codrad' => $caso->codrad, 'ObservacionCCX' => 'Intermedio', 'user_id' => $otro->id,
    ])->forceFill(['created_at' => now()->subDay()])->save();
    TrazabilidadCaso::create([
        'codrad' => $caso->codrad, 'user_id' => $otro->id, 'evento' => 'cambio',
        'campo' => 'estRad', 'etiqueta' => 'Estado Actual', 'anterior' => 'B', 'nuevo' => 'C',
    ]);

    $rows = collect($this->actingAs($admin)
        ->getJson('/tools/radicar-solicitud/consulta')
        ->assertOk()
        ->json('rows'));

    $delCaso = $rows->where('codrad', $caso->codrad)->values();
    expect($delCaso)->toHaveCount(1)
        ->and($delCaso[0]['nuevo'])->toBe('C')
        ->and($rows->where('codrad', $sinCambios->codrad))->toHaveCount(1);

    // El informe, en cambio, conserva todos los movimientos.
    $informe = collect($this->actingAs($admin)
        ->getJson('/tools/radicar-solicitud/informe')
        ->json('rows'));
    expect($informe->where('codrad', $caso->codrad))->toHaveCount(3);
});

test('la consulta filtra por la EPS del paciente', function () {
    $admin = User::factory()->create(['rol' => User::SUPER_ADMIN]);
    User::factory()->create(['Numero_D' => '6201', 'Eps' => 'EPS UNO']);
    User::factory()->create(['Numero_D' => '6202', 'Eps' => 'EPS DOS']);
    $uno = RadicarCaso::create(['Ndocumento' => '6201', 'estRad' => '1']);
    $dos = RadicarCaso::create(['Ndocumento' => '6202', 'estRad' => '1']);

    $codrads = collect($this->actingAs($admin)
        ->getJson('/tools/radicar-solicitud/consulta?eps='.urlencode('EPS UNO'))
        ->assertOk()
        ->json('rows'))->pluck('codrad');

    expect($codrads)->toContain($uno->codrad)->not->toContain($dos->codrad);
});

test('la pestaña Consultas viene apagada hasta asignarla al rol', function () {
    $rol = Role::create(['Nombre' => 'Consultor', 'Estado' => true]);
    $usuario = User::factory()->create(['rol' => 'Consultor']);
    Permiso::create(['role_id' => $rol->id, 'vista' => 'radicar-solicitud', 'ver' => true]);

    expect(Permiso::VISTAS_OPT_IN)->toContain('radicar-solicitud-consultas');

    $this->actingAs($usuario)
        ->getJson('/tools/radicar-solicitud/consulta')
        ->assertForbidden();

    Permiso::create(['role_id' => $rol->id, 'vista' => 'radicar-solicitud-consultas', 'ver' => true]);

    $this->actingAs($usuario)
        ->getJson('/tools/radicar-solicitud/consulta')
        ->assertOk();
});

test('la consulta sin filtros se corta en pantalla y avisa, pero el Excel la trae completa', function () {
    $admin = User::factory()->create(['rol' => User::SUPER_ADMIN]);

    // Cinco más que el tope de la consulta (5000). Se insertan en bloque y no
    // una por una: cinco mil creaciones con Eloquent harían larga la suite.
    $filas = [];
    foreach (range(1, 5005) as $i) {
        $filas[] = [
            'Ndocumento' => (string) (900000 + $i),
            'estRad' => '1',
            'created_at' => '2026-09-15 08:00:00',
            'updated_at' => '2026-09-15 08:00:00',
        ];
    }
    foreach (array_chunk($filas, 500) as $lote) {
        DB::table((new RadicarCaso)->getTable())->insert($lote);
    }

    // Antes la consulta no llevaba tope, porque trae una sola fila por
    // radicación. Con las de varios meses son miles de filas armadas en
    // memoria y un JSON de megas: la petición se quedaba sin tiempo y la
    // pestaña respondía 500 en producción.
    $pantalla = $this->actingAs($admin)
        ->getJson('/tools/radicar-solicitud/consulta')
        ->assertOk();

    expect(collect($pantalla->json('rows'))->pluck('codrad')->unique())->toHaveCount(5000)
        ->and($pantalla->json('truncado'))->toBeTrue();

    $excel = $this->actingAs($admin)
        ->getJson('/tools/radicar-solicitud/consulta?exportar=1')
        ->assertOk();

    expect(collect($excel->json('rows'))->pluck('codrad')->unique())->toHaveCount(5005)
        ->and($excel->json('truncado'))->toBeFalse();
});

test('exportar el informe trae todas las radicaciones, sin el tope de la grilla', function () {
    $admin = User::factory()->create(['rol' => User::SUPER_ADMIN]);
    foreach (range(1, 2005) as $i) {
        RadicarCaso::create(['Ndocumento' => (string) (910000 + $i), 'estRad' => '1']);
    }

    $grilla = $this->actingAs($admin)->getJson('/tools/radicar-solicitud/informe')->assertOk();
    expect($grilla->json('truncado'))->toBeTrue()
        ->and(collect($grilla->json('rows'))->pluck('codrad')->unique())->toHaveCount(2000);

    $excel = $this->actingAs($admin)->getJson('/tools/radicar-solicitud/informe?exportar=1')->assertOk();
    expect($excel->json('truncado'))->toBeFalse()
        ->and(collect($excel->json('rows'))->pluck('codrad')->unique())->toHaveCount(2005);
});

test('exportar la grilla del Historial trae todas las radicaciones, sin el tope de 200', function () {
    $admin = User::factory()->create(['rol' => User::SUPER_ADMIN]);
    foreach (range(1, 205) as $i) {
        RadicarCaso::create(['Ndocumento' => (string) (920000 + $i), 'estRad' => '1', 'ambito' => 'ambulatorio']);
    }
    RadicarCaso::create(['Ndocumento' => '929999', 'estRad' => '1', 'ambito' => 'hospitalario']);

    $todas = $this->actingAs($admin)->getJson('/tools/radicar-solicitud/grilla-exportar')->assertOk()->json('rows');
    expect($todas)->toHaveCount(206);

    // Con los mismos filtros que la grilla.
    $filtradas = $this->actingAs($admin)
        ->getJson('/tools/radicar-solicitud/grilla-exportar?grid_ambito=hospitalario')
        ->assertOk()->json('rows');
    expect($filtradas)->toHaveCount(1);
});

test('exportar la grilla del Historial exige poder ver la grilla', function () {
    $rol = Role::create(['Nombre' => 'Sin Grilla', 'Estado' => true]);
    $usuario = User::factory()->create(['rol' => 'Sin Grilla']);
    Permiso::create(['role_id' => $rol->id, 'vista' => 'radicar-solicitud', 'ver' => true]);
    Permiso::create(['role_id' => $rol->id, 'vista' => 'radicar-solicitud-grilla', 'ver' => false]);

    $this->actingAs($usuario)->getJson('/tools/radicar-solicitud/grilla-exportar')->assertForbidden();
});
