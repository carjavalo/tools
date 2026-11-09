<?php

use App\Models\Convenio;
use App\Models\Cups;
use App\Models\Eps;
use App\Models\Especialidad;
use App\Models\EstRadicado;
use App\Models\Permiso;
use App\Models\RadicarCaso;
use App\Models\Role;
use App\Models\SeguimientoCaso;
use App\Models\Serasignado;
use App\Models\User;
use Illuminate\Support\Carbon;

// "Fecha Recibido Serv" (RadicarCaso.fecreci) la pone sola la radicación, con
// la fecha del día, cuando su Estado Actual pasa a uno que lleve la palabra
// "Recibido". Ningún usuario puede diligenciarla ni cambiarla: la columna no es
// asignable y ningún endpoint la valida. Es la hermana de "Entrega al Servicio"
// (ver EntregaAlServicioTest), y entre las dos dejan auditado el traslado al
// servicio en el modal "Seguimiento Radicados".
//
// Los ayudantes llevan sufijo propio: cada archivo de pruebas tiene que poder
// correr solo, y los de EntregaAlServicioTest no están cargados cuando se
// ejecuta únicamente este.

/** Estado del catálogo, por nombre. */
function estadoRec(string $nombre): EstRadicado
{
    return EstRadicado::create(['Nombre' => $nombre, 'Estado' => true]);
}

/** Payload completo de Nueva Radicación; no incluye ninguna de las dos fechas. */
function payloadRadicacionRec(string $documento, EstRadicado $estRad): array
{
    $servicio = Serasignado::withoutGlobalScope('sede')
        ->forceCreate(['nombre' => 'Servicio '.$documento, 'estado' => true, 'sede' => 'cali']);
    $medico = User::factory()->create(['rol' => 'Medico']);
    User::factory()->create(['rol' => 'paciente', 'Numero_D' => $documento]);
    Eps::firstOrCreate(['nit_empresa' => '900200'], ['Nombre' => 'EPS Recibo', 'Estado' => true]);
    $convenio = Convenio::firstOrCreate(['nit_Convenio' => 'CONV-R'], [
        'nombre' => 'Convenio Recibo',
        'regimen' => 'Contributivo',
        'tarifa' => 'SOAT',
        'nit_empresa' => '900200',
    ]);
    Especialidad::firstOrCreate(['espcodser' => 'ER1'], ['Nombre' => 'Cirugía', 'Estado' => true]);
    $cups = Cups::create(['Nombre' => 'Procedimiento '.$documento, 'Estado' => true]);

    return [
        'codservicio' => $servicio->codigo,
        'Codesp' => 'ER1',
        'codMed' => (string) $medico->id,
        'Ndocumento' => $documento,
        'convenio' => $convenio->nit_Convenio,
        'copago' => false,
        'estRad' => (string) $estRad->id,
        'fecAutorizacion' => '2026-09-01',
        'fechavenautorizacion' => '2026-12-01',
        'ObservacionTFX' => 'Observación TFX',
        'ObservacionCCX' => 'Observación CCX',
        'procedimientos' => [['cusv_id' => $cups->id, 'N_Autorizacion' => 'AUT-1']],
    ];
}

/** Rol con la vista abierta y los estados indicados asignados. */
function rolQueRecibe(string $nombre, array $estados, array $vistas = []): Role
{
    $rol = Role::create(['Nombre' => $nombre, 'Estado' => true]);
    Permiso::create([
        'role_id' => $rol->id,
        'vista' => 'radicar-solicitud',
        'ver' => true,
        'crear' => true,
        'editar' => true,
        'borrar' => true,
    ]);

    foreach ($vistas as $vista) {
        Permiso::create([
            'role_id' => $rol->id,
            'vista' => $vista,
            'ver' => true,
            'crear' => true,
            'editar' => true,
            'borrar' => true,
        ]);
    }

    $rol->estadosRadicado()->sync(collect($estados)->pluck('id')->all());

    return $rol;
}

test('radicar en el estado Recibido no sella la fecha: radicar no es recibir', function () {
    // "Recibido" es el estado por omisión de Nueva Radicación, así que radicar
    // no significa que el servicio haya recibido nada: es la radicación
    // entrando al sistema, y esa fecha es created_at (la "Fecha Recibido" de
    // la vista, que es otra). Si se sellara aquí, toda radicación nueva
    // nacería "recibida" y el aviso "Sin recibir por el servicio" del
    // Historial no volvería a salir nunca.
    Carbon::setTestNow('2026-11-09 10:30:00');

    $admin = User::factory()->create();
    $recibido = estadoRec('Recibido');

    $this->actingAs($admin)
        ->post('/tools/radicar-solicitud', payloadRadicacionRec('7701', $recibido))
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    $caso = RadicarCaso::where('Ndocumento', '7701')->firstOrFail();
    expect($caso->fecreci)->toBeNull()
        ->and($caso->created_at->format('Y-m-d'))->toBe('2026-11-09');

    Carbon::setTestNow();
});

test('la Entrega al Servicio sí sella al radicar, y es a propósito que difieran', function () {
    // "Entregado" nunca es el estado por omisión: escogerlo al radicar es un
    // acto deliberado y sí es una entrega. Esta prueba fija la asimetría para
    // que no se "arregle" igualando las dos reglas.
    Carbon::setTestNow('2026-11-09 10:30:00');

    $admin = User::factory()->create();
    $entregado = estadoRec('Entregado a Programacion');

    $this->actingAs($admin)
        ->post('/tools/radicar-solicitud', payloadRadicacionRec('7705', $entregado))
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    $caso = RadicarCaso::where('Ndocumento', '7705')->firstOrFail();
    expect($caso->fentregapro->format('Y-m-d'))->toBe('2026-11-09')
        ->and($caso->fecreci)->toBeNull();

    Carbon::setTestNow();
});

test('radicar con un estado que no es Recibido deja la fecha vacía y no la exige', function () {
    $admin = User::factory()->create();
    $cotizado = estadoRec('Cotizado para Autorizacion');

    // El campo salió del formulario: no mandarlo ya no es un error.
    $this->actingAs($admin)
        ->post('/tools/radicar-solicitud', payloadRadicacionRec('7702', $cotizado))
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    expect(RadicarCaso::where('Ndocumento', '7702')->firstOrFail()->fecreci)->toBeNull();
});

test('la fecha que mande la petición al radicar se ignora, venga como venga', function () {
    Carbon::setTestNow('2026-11-09 10:30:00');

    $admin = User::factory()->create();
    $recibido = estadoRec('Recibido');
    $cotizado = estadoRec('Cotizado para Autorizacion');

    // Con cualquiera de los dos estados: la fecha de la petición se descarta y
    // la radicación queda sin recibir, porque radicar no es recibir.
    foreach ([['7703', $recibido], ['7704', $cotizado]] as [$documento, $estado]) {
        $this->actingAs($admin)
            ->post('/tools/radicar-solicitud', [
                ...payloadRadicacionRec($documento, $estado),
                'fecreci' => '2020-01-01',
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        expect(RadicarCaso::where('Ndocumento', $documento)->firstOrFail()->fecreci)
            ->toBeNull("la fecha de la petición no debería guardarse (documento {$documento})");
    }

    Carbon::setTestNow();
});

test('cambiar el estado desde Aplicar Modificaciones sella la fecha y la deja en la bitácora', function () {
    Carbon::setTestNow('2026-11-09 08:00:00');

    $cotizado = estadoRec('Cotizado para Autorizacion');
    $recibido = estadoRec('Recibido');
    rolQueRecibe('Gestor Recibo', [$cotizado, $recibido]);
    $usuario = User::factory()->create(['rol' => 'Gestor Recibo']);

    $caso = RadicarCaso::create(['Ndocumento' => '7710', 'estRad' => (string) $cotizado->id]);
    expect($caso->fecreci)->toBeNull();

    $this->actingAs($usuario)
        ->postJson("/tools/radicar-solicitud/{$caso->codrad}/seguimiento", [
            'estRad' => (string) $recibido->id,
        ])
        ->assertOk()
        ->assertJsonPath('caso.fecreci', '2026-11-09');

    expect($caso->refresh()->fecreci->format('Y-m-d'))->toBe('2026-11-09');

    // Queda en la bitácora del caso: es lo que alimenta los informes y el
    // modal "Seguimiento Radicados".
    $this->assertDatabaseHas('trazabilidad_caso', [
        'codrad' => $caso->codrad,
        'campo' => 'fecreci',
        'etiqueta' => 'Fecha Recibido Serv',
        'anterior' => '—',
        'nuevo' => '2026-11-09',
    ]);

    // Y la foto del seguimiento guarda la misma fecha que acaba de sellarse,
    // igual que cuando el usuario la digitaba: es la que leen los informes
    // para la fila de ese movimiento.
    $this->assertDatabaseHas('seguimiento_caso', [
        'codrad' => $caso->codrad,
        'fecreci' => '2026-11-09',
        'user_id' => $usuario->id,
    ]);

    Carbon::setTestNow();
});

test('un movimiento que no cambia a Recibido deja la foto del seguimiento sin fecha', function () {
    Carbon::setTestNow('2026-11-09 08:00:00');

    $cotizado = estadoRec('Cotizado para Autorizacion');
    $autorizado = estadoRec('Autorizado');
    rolQueRecibe('Gestor Cotiza', [$cotizado, $autorizado]);
    $usuario = User::factory()->create(['rol' => 'Gestor Cotiza']);

    $caso = RadicarCaso::create(['Ndocumento' => '7711', 'estRad' => (string) $cotizado->id]);

    $this->actingAs($usuario)
        ->postJson("/tools/radicar-solicitud/{$caso->codrad}/seguimiento", [
            'estRad' => (string) $autorizado->id,
        ])
        ->assertOk();

    expect($caso->refresh()->fecreci)->toBeNull()
        ->and(SeguimientoCaso::where('codrad', $caso->codrad)->value('fecreci'))->toBeNull();

    Carbon::setTestNow();
});

test('volver a aplicar el mismo estado Recibido no mueve la fecha ni la foto', function () {
    Carbon::setTestNow('2026-11-09 08:00:00');

    $cotizado = estadoRec('Cotizado para Autorizacion');
    $recibido = estadoRec('Recibido');
    rolQueRecibe('Gestor Repite', [$cotizado, $recibido]);
    $usuario = User::factory()->create(['rol' => 'Gestor Repite']);

    $caso = RadicarCaso::create(['Ndocumento' => '7712', 'estRad' => (string) $cotizado->id]);
    $caso->update(['estRad' => (string) $recibido->id]);
    expect($caso->refresh()->fecreci->format('Y-m-d'))->toBe('2026-11-09');

    // Una semana después se vuelve a aplicar el mismo estado: no es una
    // recepción nueva, así que la fecha de la recepción real no se mueve.
    Carbon::setTestNow('2026-11-16 08:00:00');

    $this->actingAs($usuario)
        ->postJson("/tools/radicar-solicitud/{$caso->codrad}/seguimiento", [
            'estRad' => (string) $recibido->id,
        ])
        ->assertOk();

    expect($caso->refresh()->fecreci->format('Y-m-d'))->toBe('2026-11-09')
        // La foto tampoco se queda con una fecha que el caso no tiene.
        ->and(SeguimientoCaso::where('codrad', $caso->codrad)->value('fecreci'))->toBeNull();

    Carbon::setTestNow();
});

test('el formulario básico del Historial sella la fecha igual', function () {
    Carbon::setTestNow('2026-11-09 08:00:00');

    $cotizado = estadoRec('Cotizado para Autorizacion');
    $recibido = estadoRec('Recibido por el servicio');
    rolQueRecibe('Gestor Basico', [$cotizado, $recibido], ['radicar-solicitud-seguimiento-basico']);
    $usuario = User::factory()->create(['rol' => 'Gestor Basico']);

    $caso = RadicarCaso::create(['Ndocumento' => '7713', 'estRad' => (string) $cotizado->id]);

    // El básico es el formulario de la recepción del servicio: manda solo el
    // estado y la observación, y ya no lleva el campo de la fecha.
    $this->actingAs($usuario)
        ->postJson("/tools/radicar-solicitud/{$caso->codrad}/seguimiento", [
            'estRad' => (string) $recibido->id,
            'ObservacionCCX' => 'Recibido por el servicio',
        ])
        ->assertOk();

    expect($caso->refresh()->fecreci->format('Y-m-d'))->toBe('2026-11-09');

    Carbon::setTestNow();
});

test('cambiar el estado desde Modificar Radicado sella la fecha', function () {
    Carbon::setTestNow('2026-11-09 08:00:00');

    $admin = User::factory()->create();
    $cups = Cups::create(['Nombre' => 'Proc', 'Estado' => true]);
    Especialidad::create(['espcodser' => 'ER2', 'Nombre' => 'Cirugía', 'Estado' => true]);
    $servicio = Serasignado::withoutGlobalScope('sede')
        ->forceCreate(['nombre' => 'Servicio R', 'estado' => true, 'sede' => 'cali']);
    $cotizado = estadoRec('Cotizado para Autorizacion');
    $recibido = estadoRec('RECIBIDO EN EL SERVICIO');

    $caso = RadicarCaso::create(['Ndocumento' => '7714', 'estRad' => (string) $cotizado->id]);

    $this->actingAs($admin)
        ->putJson("/tools/radicar-solicitud/{$caso->codrad}", [
            'codservicio' => $servicio->codigo,
            'Codesp' => 'ER2',
            'codMed' => (string) $admin->id,
            'estRad' => (string) $recibido->id,
            'copago' => false,
            'fecAutorizacion' => '2026-09-01',
            'fechavenautorizacion' => '2026-12-01',
            'procedimientos' => [['cusv_id' => $cups->id, 'N_Autorizacion' => 'A1']],
        ])
        ->assertOk()
        ->assertJsonPath('caso.fecreci', '2026-11-09');

    expect($caso->refresh()->fecreci->format('Y-m-d'))->toBe('2026-11-09');

    Carbon::setTestNow();
});

test('basta con que el estado lleve la palabra recibido, sin importar el resto', function () {
    Carbon::setTestNow('2026-11-09 08:00:00');

    // Mayúsculas, tildes, la palabra al final o en medio: todos sellan.
    $sellan = [
        'Recibido',
        'Recibido por el servicio',
        'RECIBIDO EN PROGRAMACION',
        'Caso recibído en cirugía',
        '  recibido  ',
    ];
    // Ninguno lleva la palabra completa: no sellan.
    $noSellan = ['Entregado a Programacion', 'Recibe el servicio', 'Recibir en programación', 'Autorizado'];

    // Radicar no sella (ver la primera prueba), así que cada caso nace en un
    // estado neutro y lo que se mide es el cambio.
    $neutro = estadoRec('Pendiente Autorización');

    foreach ($sellan as $i => $nombre) {
        $caso = RadicarCaso::create(['Ndocumento' => '772'.$i, 'estRad' => (string) $neutro->id]);
        $caso->update(['estRad' => (string) estadoRec($nombre)->id]);
        expect($caso->refresh()->fecreci?->format('Y-m-d'))
            ->toBe('2026-11-09', "«{$nombre}» debería sellar la fecha");
    }

    foreach ($noSellan as $i => $nombre) {
        $caso = RadicarCaso::create(['Ndocumento' => '773'.$i, 'estRad' => (string) $neutro->id]);
        $caso->update(['estRad' => (string) estadoRec($nombre)->id]);
        expect($caso->refresh()->fecreci)->toBeNull("«{$nombre}» no debería sellar la fecha");
    }

    Carbon::setTestNow();
});

test('guardar sin tocar el estado no mueve la fecha recibido', function () {
    Carbon::setTestNow('2026-11-09 08:00:00');

    $cotizado = estadoRec('Cotizado para Autorizacion');
    $recibido = estadoRec('Recibido');
    $caso = RadicarCaso::create(['Ndocumento' => '7740', 'estRad' => (string) $cotizado->id]);
    $caso->update(['estRad' => (string) $recibido->id]);
    expect($caso->refresh()->fecreci->format('Y-m-d'))->toBe('2026-11-09');

    // Pasa una semana y se guarda otro campo: la recepción sigue siendo la del
    // día en que de verdad se recibió.
    Carbon::setTestNow('2026-11-16 08:00:00');
    $caso->update(['ObservacionCCX' => 'Otra cosa']);

    expect($caso->refresh()->fecreci->format('Y-m-d'))->toBe('2026-11-09');

    Carbon::setTestNow();
});

test('salir y volver a un estado Recibido sella la recepción nueva', function () {
    Carbon::setTestNow('2026-11-09 08:00:00');

    $cotizado = estadoRec('Cotizado para Autorizacion');
    $recibido = estadoRec('Recibido');
    $devuelto = estadoRec('Devuelto');
    $caso = RadicarCaso::create(['Ndocumento' => '7750', 'estRad' => (string) $cotizado->id]);
    $caso->update(['estRad' => (string) $recibido->id]);
    expect($caso->refresh()->fecreci->format('Y-m-d'))->toBe('2026-11-09');

    // Lo devuelven: la fecha de la recepción anterior se conserva.
    Carbon::setTestNow('2026-11-13 08:00:00');
    $caso->update(['estRad' => (string) $devuelto->id]);
    expect($caso->refresh()->fecreci->format('Y-m-d'))->toBe('2026-11-09');

    // Lo vuelven a recibir: manda la recepción vigente, no la primera. El
    // rastro de la primera queda en la bitácora cuando el cambio entra por la
    // aplicación (se comprueba en la prueba de Aplicar Modificaciones; aquí el
    // update es directo contra el modelo y no pasa por registrarCambios).
    Carbon::setTestNow('2026-11-20 08:00:00');
    $caso->update(['estRad' => (string) $recibido->id]);
    expect($caso->refresh()->fecreci->format('Y-m-d'))->toBe('2026-11-20');

    Carbon::setTestNow();
});

test('la columna fecreci no es asignable ni siquiera desde el código', function () {
    Carbon::setTestNow('2026-11-09 08:00:00');

    $cotizado = estadoRec('Cotizado para Autorizacion');

    // Ni al crear...
    $caso = RadicarCaso::create([
        'Ndocumento' => '7760',
        'estRad' => (string) $cotizado->id,
        'fecreci' => '2020-01-01',
    ]);
    expect($caso->fecreci)->toBeNull();

    // ...ni al actualizar: es lo que impide que una regla de validación nueva
    // o un update descuidado la cambien.
    $caso->update(['fecreci' => '2020-01-01']);
    expect($caso->refresh()->fecreci)->toBeNull();

    Carbon::setTestNow();
});

test('la fecha recibido sellada es la de Colombia, no la de UTC', function () {
    // A las 19:30 en Colombia (UTC-5) ya son las 00:30 del día siguiente en
    // UTC. Una implementación que mirara el reloj en UTC sellaría el día 10 y
    // la auditoría diría que el servicio recibió la radicación un día después.
    Carbon::setTestNow(Carbon::parse('2026-11-09 19:30:00', 'America/Bogota'));

    expect(now()->utc()->toDateString())->toBe('2026-11-10');

    $cotizado = estadoRec('Cotizado para Autorizacion');
    $recibido = estadoRec('Recibido');
    $caso = RadicarCaso::create(['Ndocumento' => '7780', 'estRad' => (string) $cotizado->id]);
    $caso->update(['estRad' => (string) $recibido->id]);

    expect($caso->refresh()->fecreci->format('Y-m-d'))->toBe('2026-11-09');

    Carbon::setTestNow();
});

test('un estado puede sellar las dos fechas si lleva las dos palabras', function () {
    // El catálogo lo escriben los usuarios: nada impide un "Recibido y
    // entregado a programación". Las dos reglas son independientes, así que
    // sella las dos fechas y ninguna se come a la otra.
    Carbon::setTestNow('2026-11-09 08:00:00');

    $cotizado = estadoRec('Cotizado para Autorizacion');
    $ambos = estadoRec('Recibido y entregado a programación');
    $caso = RadicarCaso::create(['Ndocumento' => '7790', 'estRad' => (string) $cotizado->id]);
    $caso->update(['estRad' => (string) $ambos->id]);

    expect($caso->refresh()->fecreci->format('Y-m-d'))->toBe('2026-11-09')
        ->and($caso->fentregapro->format('Y-m-d'))->toBe('2026-11-09');

    Carbon::setTestNow();
});
