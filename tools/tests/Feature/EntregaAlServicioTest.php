<?php

use App\Models\Convenio;
use App\Models\Cups;
use App\Models\Eps;
use App\Models\Especialidad;
use App\Models\EstRadicado;
use App\Models\Permiso;
use App\Models\RadicarCaso;
use App\Models\Role;
use App\Models\Serasignado;
use App\Models\User;
use Illuminate\Support\Carbon;

// "Entrega al Servicio" (RadicarCaso.fentregapro) la pone sola la radicación,
// con la fecha del día, cuando su Estado Actual pasa a uno que lleve la
// palabra "Entregado". Ningún usuario puede diligenciarla ni cambiarla: la
// columna no es asignable y ningún endpoint la valida.

/** Estado del catálogo, por nombre. */
function estado(string $nombre): EstRadicado
{
    return EstRadicado::create(['Nombre' => $nombre, 'Estado' => true]);
}

/** Payload completo de Nueva Radicación; no incluye la entrega al servicio. */
function payloadNuevaRadicacion(string $documento, EstRadicado $estRad): array
{
    $servicio = Serasignado::withoutGlobalScope('sede')
        ->forceCreate(['nombre' => 'Servicio '.$documento, 'estado' => true, 'sede' => 'cali']);
    $medico = User::factory()->create(['rol' => 'Medico']);
    User::factory()->create(['rol' => 'paciente', 'Numero_D' => $documento]);
    Eps::firstOrCreate(['nit_empresa' => '900100'], ['Nombre' => 'EPS Prueba', 'Estado' => true]);
    $convenio = Convenio::firstOrCreate(['nit_Convenio' => 'CONV-E'], [
        'nombre' => 'Convenio Prueba',
        'regimen' => 'Contributivo',
        'tarifa' => 'SOAT',
        'nit_empresa' => '900100',
    ]);
    Especialidad::firstOrCreate(['espcodser' => 'EE1'], ['Nombre' => 'Cirugía', 'Estado' => true]);
    $cups = Cups::create(['Nombre' => 'Procedimiento '.$documento, 'Estado' => true]);

    return [
        'codservicio' => $servicio->codigo,
        'Codesp' => 'EE1',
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
function rolQueGestiona(string $nombre, array $estados): Role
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
    $rol->estadosRadicado()->sync(collect($estados)->pluck('id')->all());

    return $rol;
}

test('radicar con un estado Entregado sella la fecha del día', function () {
    Carbon::setTestNow('2026-11-06 10:30:00');

    $admin = User::factory()->create();
    $entregado = estado('Entregado a Programacion');

    $this->actingAs($admin)
        ->post('/tools/radicar-solicitud', payloadNuevaRadicacion('8801', $entregado))
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    $caso = RadicarCaso::where('Ndocumento', '8801')->firstOrFail();
    expect($caso->fentregapro->format('Y-m-d'))->toBe('2026-11-06');

    Carbon::setTestNow();
});

test('radicar con un estado que no es Entregado deja la fecha vacía y no la exige', function () {
    $admin = User::factory()->create();
    $recibido = estado('Recibido');

    // El campo salió del formulario: no mandarlo ya no es un error.
    $this->actingAs($admin)
        ->post('/tools/radicar-solicitud', payloadNuevaRadicacion('8802', $recibido))
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    expect(RadicarCaso::where('Ndocumento', '8802')->firstOrFail()->fentregapro)->toBeNull();
});

test('la fecha que mande la petición se ignora, venga como venga', function () {
    Carbon::setTestNow('2026-11-06 10:30:00');

    $admin = User::factory()->create();
    $entregado = estado('Entregado');
    $recibido = estado('Recibido');

    // Con un estado Entregado: manda una fecha vieja y se sella con hoy.
    $this->actingAs($admin)
        ->post('/tools/radicar-solicitud', [
            ...payloadNuevaRadicacion('8803', $entregado),
            'fentregapro' => '2020-01-01',
        ])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    expect(RadicarCaso::where('Ndocumento', '8803')->firstOrFail()->fentregapro->format('Y-m-d'))
        ->toBe('2026-11-06');

    // Sin un estado Entregado: queda vacía, no la que mandaron.
    $this->actingAs($admin)
        ->post('/tools/radicar-solicitud', [
            ...payloadNuevaRadicacion('8804', $recibido),
            'fentregapro' => '2020-01-01',
        ])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    expect(RadicarCaso::where('Ndocumento', '8804')->firstOrFail()->fentregapro)->toBeNull();

    Carbon::setTestNow();
});

test('Radicado Hospitalario sella la fecha igual y tampoco la exige', function () {
    Carbon::setTestNow('2026-11-06 10:30:00');

    $admin = User::factory()->create();
    $entregado = estado('Entregado a Programacion');
    $recibido = estado('Recibido');

    // La pestaña hospitalaria comparte el formulario y el endpoint, pero es
    // otra pestaña del Gestor de Permisos: conviene fijar que se comporta
    // igual y no quedarse solo con Nueva Radicación.
    $hospitalaria = fn (string $doc, EstRadicado $est) => collect(payloadNuevaRadicacion($doc, $est))
        ->except(['codservicio', 'fecAutorizacion', 'fechavenautorizacion', 'procedimientos'])
        ->merge(['pestana' => 'hospitalario'])
        ->all();

    $this->actingAs($admin)
        ->post('/tools/radicar-solicitud', $hospitalaria('8870', $entregado))
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    $this->actingAs($admin)
        ->post('/tools/radicar-solicitud', $hospitalaria('8871', $recibido))
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    expect(RadicarCaso::where('Ndocumento', '8870')->firstOrFail()->fentregapro->format('Y-m-d'))
        ->toBe('2026-11-06')
        ->and(RadicarCaso::where('Ndocumento', '8871')->firstOrFail()->fentregapro)->toBeNull();

    Carbon::setTestNow();
});

test('la fecha sellada es la de Colombia, no la de UTC', function () {
    // A las 19:30 en Colombia (UTC-5) ya son las 00:30 del día siguiente en
    // UTC. Una implementación que mirara el reloj en UTC sellaría el día 7 y
    // la auditoría diría que la radicación se entregó un día después.
    Carbon::setTestNow(Carbon::parse('2026-11-06 19:30:00', 'America/Bogota'));

    expect(now()->utc()->toDateString())->toBe('2026-11-07');

    $entregado = estado('Entregado a Programacion');
    $caso = RadicarCaso::create(['Ndocumento' => '8880', 'estRad' => (string) $entregado->id]);

    expect($caso->fentregapro->format('Y-m-d'))->toBe('2026-11-06');

    Carbon::setTestNow();
});

test('cambiar el estado desde Aplicar Modificaciones sella la fecha', function () {
    Carbon::setTestNow('2026-11-06 08:00:00');

    $recibido = estado('Recibido');
    $entregado = estado('Entregado a Programacion');
    rolQueGestiona('Gestor Entrega', [$recibido, $entregado]);
    $usuario = User::factory()->create(['rol' => 'Gestor Entrega']);

    $caso = RadicarCaso::create(['Ndocumento' => '8810', 'estRad' => (string) $recibido->id]);
    expect($caso->fentregapro)->toBeNull();

    $this->actingAs($usuario)
        ->postJson("/tools/radicar-solicitud/{$caso->codrad}/seguimiento", [
            'estRad' => (string) $entregado->id,
        ])
        ->assertOk();

    expect($caso->refresh()->fentregapro->format('Y-m-d'))->toBe('2026-11-06');

    // Queda en la bitácora del caso, como cualquier otro cambio.
    $this->assertDatabaseHas('trazabilidad_caso', [
        'codrad' => $caso->codrad,
        'campo' => 'fentregapro',
        'etiqueta' => 'Entrega al Serv',
        'anterior' => '—',
        'nuevo' => '2026-11-06',
    ]);

    Carbon::setTestNow();
});

test('cambiar el estado desde Modificar Radicado sella la fecha', function () {
    Carbon::setTestNow('2026-11-06 08:00:00');

    $admin = User::factory()->create();
    $cups = Cups::create(['Nombre' => 'Proc', 'Estado' => true]);
    Especialidad::create(['espcodser' => 'EE2', 'Nombre' => 'Cirugía', 'Estado' => true]);
    $servicio = Serasignado::withoutGlobalScope('sede')
        ->forceCreate(['nombre' => 'Servicio M', 'estado' => true, 'sede' => 'cali']);
    $recibido = estado('Recibido');
    $entregado = estado('ENTREGADO AL SERVICIO');

    $caso = RadicarCaso::create(['Ndocumento' => '8811', 'estRad' => (string) $recibido->id]);

    $this->actingAs($admin)
        ->putJson("/tools/radicar-solicitud/{$caso->codrad}", [
            'codservicio' => $servicio->codigo,
            'Codesp' => 'EE2',
            'codMed' => (string) $admin->id,
            'estRad' => (string) $entregado->id,
            'copago' => false,
            'fecAutorizacion' => '2026-09-01',
            'fechavenautorizacion' => '2026-12-01',
            'procedimientos' => [['cusv_id' => $cups->id, 'N_Autorizacion' => 'A1']],
        ])
        ->assertOk()
        ->assertJsonPath('caso.entregaProg', '2026-11-06');

    expect($caso->refresh()->fentregapro->format('Y-m-d'))->toBe('2026-11-06');

    Carbon::setTestNow();
});

test('basta con que el estado lleve la palabra, sin importar el resto', function () {
    Carbon::setTestNow('2026-11-06 08:00:00');

    // Mayúsculas, tildes, la palabra al final o en medio: todos sellan.
    $sellan = [
        'Entregado',
        'Entregado a Programacion',
        'ENTREGADO AL SERVICIO',
        'Caso entregado a cirugía',
        '  entregado  ',
    ];
    // Ninguno lleva la palabra completa: no sellan.
    $noSellan = ['Recibido', 'Entrega al servicio', 'Entregar a programación', 'Autorizado'];

    foreach ($sellan as $i => $nombre) {
        $caso = RadicarCaso::create([
            'Ndocumento' => '882'.$i,
            'estRad' => (string) estado($nombre)->id,
        ]);
        expect($caso->fentregapro?->format('Y-m-d'))
            ->toBe('2026-11-06', "«{$nombre}» debería sellar la fecha");
    }

    foreach ($noSellan as $i => $nombre) {
        $caso = RadicarCaso::create([
            'Ndocumento' => '883'.$i,
            'estRad' => (string) estado($nombre)->id,
        ]);
        expect($caso->fentregapro)->toBeNull("«{$nombre}» no debería sellar la fecha");
    }

    Carbon::setTestNow();
});

test('guardar sin tocar el estado no mueve la fecha', function () {
    Carbon::setTestNow('2026-11-06 08:00:00');

    $entregado = estado('Entregado a Programacion');
    $caso = RadicarCaso::create(['Ndocumento' => '8840', 'estRad' => (string) $entregado->id]);
    expect($caso->fentregapro->format('Y-m-d'))->toBe('2026-11-06');

    // Pasa una semana y se guarda otro campo: la entrega sigue siendo la del día
    // en que de verdad se entregó.
    Carbon::setTestNow('2026-11-13 08:00:00');
    $caso->update(['ObservacionCCX' => 'Otra cosa']);

    expect($caso->refresh()->fentregapro->format('Y-m-d'))->toBe('2026-11-06');

    Carbon::setTestNow();
});

test('salir y volver a un estado Entregado sella la entrega nueva', function () {
    Carbon::setTestNow('2026-11-06 08:00:00');

    $entregado = estado('Entregado a Programacion');
    $devuelto = estado('Devuelto');
    $caso = RadicarCaso::create(['Ndocumento' => '8850', 'estRad' => (string) $entregado->id]);
    expect($caso->fentregapro->format('Y-m-d'))->toBe('2026-11-06');

    // Lo devuelven: la fecha de la entrega anterior se conserva.
    Carbon::setTestNow('2026-11-10 08:00:00');
    $caso->update(['estRad' => (string) $devuelto->id]);
    expect($caso->refresh()->fentregapro->format('Y-m-d'))->toBe('2026-11-06');

    // Lo vuelven a entregar: manda la entrega vigente, no la primera.
    Carbon::setTestNow('2026-11-20 08:00:00');
    $caso->update(['estRad' => (string) $entregado->id]);
    expect($caso->refresh()->fentregapro->format('Y-m-d'))->toBe('2026-11-20');

    // El rastro de la primera entrega no se pierde: cada sello queda en la
    // bitácora del caso cuando el cambio entra por la aplicación (se
    // comprueba en la prueba de Aplicar Modificaciones; aquí el update es
    // directo contra el modelo y no pasa por registrarCambios).
    Carbon::setTestNow();
});

test('la columna no es asignable ni siquiera desde el código', function () {
    Carbon::setTestNow('2026-11-06 08:00:00');

    $recibido = estado('Recibido');

    // Ni al crear...
    $caso = RadicarCaso::create([
        'Ndocumento' => '8860',
        'estRad' => (string) $recibido->id,
        'fentregapro' => '2020-01-01',
    ]);
    expect($caso->fentregapro)->toBeNull();

    // ...ni al actualizar: es lo que impide que una regla de validación nueva
    // o un update descuidado la cambien.
    $caso->update(['fentregapro' => '2020-01-01']);
    expect($caso->refresh()->fentregapro)->toBeNull();

    Carbon::setTestNow();
});
