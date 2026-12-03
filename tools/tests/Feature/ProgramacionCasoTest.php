<?php

use App\Models\EstRadisecundario;
use App\Models\Permiso;
use App\Models\ProgramacionCaso;
use App\Models\QuirofanoQx;
use App\Models\RadicarCaso;
use App\Models\Role;
use App\Models\TrazabilidadCaso;
use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;

// Botones por fila del modal "Radicaciones programadas para cirugía". Se rigen
// por la sub-vista "Grilla ver programados" (radicar-solicitud-programados) del
// Gestor de Permisos, que hay que asignar expresamente: sin ella, solo el Super
// Admin edita o borra una programación.

test('una consulta sin sesion responde 401 y no una pagina de login', function () {
    // La vista distingue "sin sesión" de "no hay datos" por este código. Si
    // estas rutas empezaran a responder una redirección o un 200 con HTML, el
    // aviso de sesión caducada dejaría de aparecer y volverían los mensajes
    // engañosos ("no se encontró el caso", grillas vacías).
    $this->getJson('/tools/radicar-solicitud/programados')->assertStatus(401);
    $this->getJson('/tools/radicar-solicitud/buscar-caso?q=109')->assertStatus(401);
    $this->putJson('/tools/radicar-solicitud/programacion/1', [])->assertStatus(401);
    $this->deleteJson('/tools/radicar-solicitud/programacion/1')->assertStatus(401);
});

test('la grilla de Hemo solo trae lo programado por Hemodinamia y la de cirugía el resto', function () {
    $admin = User::factory()->create();
    $programados = EstRadisecundario::create(['Nombre' => 'Programados', 'Estado' => true]);
    $hemo = EstRadisecundario::create(['Nombre' => 'Programado x Hemodinamia', 'Estado' => true]);

    $casoCx = RadicarCaso::create(['Ndocumento' => '4200', 'estRad' => '1']);
    $casoHemo = RadicarCaso::create(['Ndocumento' => '4201', 'estRad' => '1']);
    $casoViejo = RadicarCaso::create(['Ndocumento' => '4202', 'estRad' => '1']);

    $cx = ProgramacionCaso::create(['codrad' => $casoCx->codrad, 'codestsecundario' => (string) $programados->id]);
    $hm = ProgramacionCaso::create(['codrad' => $casoHemo->codrad, 'codestsecundario' => (string) $hemo->id]);
    // Anterior a que se guardara el Estado QX: cuenta como cirugía.
    $viejo = ProgramacionCaso::create(['codrad' => $casoViejo->codrad]);

    $idsHemo = collect($this->actingAs($admin)
        ->getJson('/tools/radicar-solicitud/programados?tipo=hemo')
        ->assertOk()->json('rows'))->pluck('id')->all();

    $idsCx = collect($this->actingAs($admin)
        ->getJson('/tools/radicar-solicitud/programados')
        ->assertOk()->json('rows'))->pluck('id')->sort()->values()->all();

    expect($idsHemo)->toBe([$hm->id])
        ->and($idsCx)->toBe(collect([$cx->id, $viejo->id])->sort()->values()->all());
});

test('la grilla Cvascular solo trae lo programado para Cirugía Cardio Vascular', function () {
    $admin = User::factory()->create();
    $programados = EstRadisecundario::create(['Nombre' => 'Programados', 'Estado' => true]);
    $hemo = EstRadisecundario::create(['Nombre' => 'Programado x Hemodinamia', 'Estado' => true]);
    $cv = EstRadisecundario::create(['Nombre' => 'Programado Cirugia Cardio Vascular', 'Estado' => true]);

    $cx = ProgramacionCaso::create(['codrad' => RadicarCaso::create(['Ndocumento' => '4300', 'estRad' => '1'])->codrad, 'codestsecundario' => (string) $programados->id]);
    $hm = ProgramacionCaso::create(['codrad' => RadicarCaso::create(['Ndocumento' => '4301', 'estRad' => '1'])->codrad, 'codestsecundario' => (string) $hemo->id]);
    $cvp = ProgramacionCaso::create(['codrad' => RadicarCaso::create(['Ndocumento' => '4302', 'estRad' => '1'])->codrad, 'codestsecundario' => (string) $cv->id]);

    $ids = fn (string $url) => collect($this->actingAs($admin)->getJson($url)->assertOk()->json('rows'))->pluck('id')->all();

    expect($ids('/tools/radicar-solicitud/programados?tipo=cvascular'))->toBe([$cvp->id])
        ->and($ids('/tools/radicar-solicitud/programados?tipo=hemo'))->toBe([$hm->id])
        ->and($ids('/tools/radicar-solicitud/programados'))->toBe([$cx->id]);
});

test('el formulario Cvascular programa y su botón da la grilla sin el formulario', function () {
    $rol = Role::create(['Nombre' => 'Consulta Cvascular', 'Estado' => true]);
    $usuario = User::factory()->create(['rol' => 'Consulta Cvascular']);
    $cv = EstRadisecundario::create(['Nombre' => 'Programado Cirugia Cardio Vascular', 'Estado' => true]);
    $caso = RadicarCaso::create(['Ndocumento' => '4310', 'estRad' => '1']);

    Permiso::create(['role_id' => $rol->id, 'vista' => 'radicar-solicitud', 'ver' => true]);
    Permiso::create(['role_id' => $rol->id, 'vista' => 'radicar-solicitud-seguimiento', 'ver' => false]);

    // Sin el formulario Cvascular ni su botón: no entra ni guarda.
    $this->actingAs($usuario)
        ->getJson('/tools/radicar-solicitud/programados?tipo=cvascular')
        ->assertForbidden();
    $this->actingAs($usuario)
        ->postJson("/tools/radicar-solicitud/{$caso->codrad}/seguimiento", ['codestsecundario' => (string) $cv->id])
        ->assertForbidden();

    // Con el formulario Cvascular: guarda la programación y ve su grilla.
    $form = Permiso::create(['role_id' => $rol->id, 'vista' => 'radicar-solicitud-seguimiento-cvascular', 'ver' => true]);
    $this->actingAs($usuario)
        ->postJson("/tools/radicar-solicitud/{$caso->codrad}/seguimiento", ['codestsecundario' => (string) $cv->id])
        ->assertOk();
    expect(ProgramacionCaso::where('codrad', $caso->codrad)->value('codestsecundario'))->toBe((string) $cv->id);
    $this->actingAs($usuario)
        ->getJson('/tools/radicar-solicitud/programados?tipo=cvascular')
        ->assertOk()
        ->assertJsonCount(1, 'rows');

    // Solo con el botón "Ver prog Cvascular" (p. ej. los médicos): ve la
    // grilla Cvascular, pero no la de Hemo.
    $form->delete();
    Permiso::create(['role_id' => $rol->id, 'vista' => 'radicar-solicitud-ver-programados-cvascular', 'ver' => true]);
    $this->actingAs($usuario)
        ->getJson('/tools/radicar-solicitud/programados?tipo=cvascular')
        ->assertOk();
    $this->actingAs($usuario)
        ->getJson('/tools/radicar-solicitud/programados?tipo=hemo')
        ->assertForbidden();

    expect(Permiso::VISTAS_OPT_IN)->toContain('radicar-solicitud-ver-programados-cvascular')
        ->and(Permiso::VISTAS_OPT_IN)->toContain('radicar-solicitud-seguimiento-cvascular');
});

test('el formulario Espe_Programa solo anexa Observaciones CCX', function () {
    $rol = Role::create(['Nombre' => 'Espe Programa', 'Estado' => true]);
    $usuario = User::factory()->create(['rol' => 'Espe Programa']);
    $cv = EstRadisecundario::create(['Nombre' => 'Programado Cirugia Cardio Vascular', 'Estado' => true]);
    $caso = RadicarCaso::create(['Ndocumento' => '4320', 'estRad' => '1', 'ObservacionCCX' => 'Nota previa']);

    Permiso::create(['role_id' => $rol->id, 'vista' => 'radicar-solicitud', 'ver' => true]);
    Permiso::create(['role_id' => $rol->id, 'vista' => 'radicar-solicitud-seguimiento', 'ver' => false]);

    // Sin asignarlo: no guarda.
    $this->actingAs($usuario)
        ->postJson("/tools/radicar-solicitud/{$caso->codrad}/seguimiento", ['ObservacionCCX' => 'Nueva'])
        ->assertForbidden();

    Permiso::create(['role_id' => $rol->id, 'vista' => 'radicar-solicitud-seguimiento-espe-programa', 'ver' => true]);

    // Anexa la observación y descarta cualquier otro campo de la petición.
    $this->actingAs($usuario)
        ->postJson("/tools/radicar-solicitud/{$caso->codrad}/seguimiento", [
            'ObservacionCCX' => 'Nueva observación',
            'fecreci' => '2026-10-01',
            'codestsecundario' => (string) $cv->id,
        ])
        ->assertOk();

    $caso->refresh();
    expect($caso->ObservacionCCX)->toContain('Nota previa')->toContain('Nueva observación')
        ->and($caso->fecreci)->toBeNull()
        ->and($caso->codestsecundario)->toBeNull()
        ->and(ProgramacionCaso::where('codrad', $caso->codrad)->exists())->toBeFalse();

    // Sin texto no hay nada que anexar.
    $this->actingAs($usuario)
        ->postJson("/tools/radicar-solicitud/{$caso->codrad}/seguimiento", ['ObservacionCCX' => '  '])
        ->assertUnprocessable()->assertJsonValidationErrors(['ObservacionCCX']);

    expect(Permiso::VISTAS_OPT_IN)->toContain('radicar-solicitud-seguimiento-espe-programa');

    // En el Gestor de Permisos queda justo debajo del formulario Endo (que a su
    // vez va justo debajo del Cvascular).
    $keys = Permiso::vistasKeys();
    expect($keys[array_search('radicar-solicitud-seguimiento-endo', $keys, true) + 1])
        ->toBe('radicar-solicitud-seguimiento-espe-programa');
});

test('la grilla Endo solo trae lo programado por Endoscopia y la de cirugía no la incluye', function () {
    $admin = User::factory()->create();
    $programados = EstRadisecundario::create(['Nombre' => 'Programados', 'Estado' => true]);
    $hemo = EstRadisecundario::create(['Nombre' => 'Programado x Hemodinamia', 'Estado' => true]);
    $endo = EstRadisecundario::create(['Nombre' => 'Programado x Endoscopia', 'Estado' => true]);

    $cx = ProgramacionCaso::create(['codrad' => RadicarCaso::create(['Ndocumento' => '4700', 'estRad' => '1'])->codrad, 'codestsecundario' => (string) $programados->id]);
    $hm = ProgramacionCaso::create(['codrad' => RadicarCaso::create(['Ndocumento' => '4701', 'estRad' => '1'])->codrad, 'codestsecundario' => (string) $hemo->id]);
    $en = ProgramacionCaso::create(['codrad' => RadicarCaso::create(['Ndocumento' => '4702', 'estRad' => '1'])->codrad, 'codestsecundario' => (string) $endo->id]);

    $ids = fn (string $url) => collect($this->actingAs($admin)->getJson($url)->assertOk()->json('rows'))->pluck('id')->all();

    expect($ids('/tools/radicar-solicitud/programados?tipo=endo'))->toBe([$en->id])
        ->and($ids('/tools/radicar-solicitud/programados?tipo=hemo'))->toBe([$hm->id])
        ->and($ids('/tools/radicar-solicitud/programados'))->toBe([$cx->id])
        ->and($en->tipoGrilla())->toBe('endo');
});

test('el formulario Endo programa y su botón Ver prog Endoscopia da la grilla sin el formulario', function () {
    $rol = Role::create(['Nombre' => 'Consulta Endo', 'Estado' => true]);
    $usuario = User::factory()->create(['rol' => 'Consulta Endo']);
    $endo = EstRadisecundario::create(['Nombre' => 'Programado x Endoscopia', 'Estado' => true]);
    $caso = RadicarCaso::create(['Ndocumento' => '4710', 'estRad' => '1']);

    Permiso::create(['role_id' => $rol->id, 'vista' => 'radicar-solicitud', 'ver' => true]);
    Permiso::create(['role_id' => $rol->id, 'vista' => 'radicar-solicitud-seguimiento', 'ver' => false]);

    // Sin el formulario Endo ni su botón: no entra ni guarda.
    $this->actingAs($usuario)
        ->getJson('/tools/radicar-solicitud/programados?tipo=endo')
        ->assertForbidden();
    $this->actingAs($usuario)
        ->postJson("/tools/radicar-solicitud/{$caso->codrad}/seguimiento", ['codestsecundario' => (string) $endo->id])
        ->assertForbidden();

    // Con el formulario Endo: guarda la programación (con sus observaciones,
    // que el caso devuelve en su propia grilla) y ve su grilla.
    $form = Permiso::create(['role_id' => $rol->id, 'vista' => 'radicar-solicitud-seguimiento-endo', 'ver' => true]);
    $this->actingAs($usuario)
        ->postJson("/tools/radicar-solicitud/{$caso->codrad}/seguimiento", [
            'codestsecundario' => (string) $endo->id,
            'observaciones_prg' => 'Colonoscopia',
        ])
        ->assertOk()
        ->assertJsonPath('caso.obsPrg.endo', fn ($v) => str_contains($v, 'Colonoscopia'))
        ->assertJsonPath('caso.obsPrg.hemo', null);
    expect(ProgramacionCaso::where('codrad', $caso->codrad)->value('codestsecundario'))->toBe((string) $endo->id);
    $this->actingAs($usuario)
        ->getJson('/tools/radicar-solicitud/programados?tipo=endo')
        ->assertOk()
        ->assertJsonCount(1, 'rows');

    // Solo con el botón "Ver prog Endoscopia": ve la grilla Endo, pero no la
    // de Hemo ni la de Cvascular.
    $form->delete();
    Permiso::create(['role_id' => $rol->id, 'vista' => 'radicar-solicitud-ver-programados-endo', 'ver' => true]);
    $this->actingAs($usuario)
        ->getJson('/tools/radicar-solicitud/programados?tipo=endo')
        ->assertOk();
    $this->actingAs($usuario)
        ->getJson('/tools/radicar-solicitud/programados?tipo=hemo')
        ->assertForbidden();
    $this->actingAs($usuario)
        ->getJson('/tools/radicar-solicitud/programados?tipo=cvascular')
        ->assertForbidden();
});

test('el botón Ver prog Endoscopia con editar y borrar solo manipula las programaciones de Endoscopia', function () {
    $rol = Role::create(['Nombre' => 'Programador Endo', 'Estado' => true]);
    $usuario = User::factory()->create(['rol' => 'Programador Endo']);
    $programados = EstRadisecundario::create(['Nombre' => 'Programados', 'Estado' => true]);
    $endo = EstRadisecundario::create(['Nombre' => 'Programado x Endoscopia', 'Estado' => true]);

    $cx = ProgramacionCaso::create(['codrad' => RadicarCaso::create(['Ndocumento' => '4720', 'estRad' => '1'])->codrad, 'codestsecundario' => (string) $programados->id]);
    $en = ProgramacionCaso::create(['codrad' => RadicarCaso::create(['Ndocumento' => '4721', 'estRad' => '1'])->codrad, 'codestsecundario' => (string) $endo->id]);

    Permiso::create(['role_id' => $rol->id, 'vista' => 'radicar-solicitud', 'ver' => true]);
    Permiso::create(['role_id' => $rol->id, 'vista' => 'radicar-solicitud-ver-programados-endo', 'ver' => true, 'editar' => true, 'borrar' => true]);

    $this->actingAs($usuario)->putJson("/tools/radicar-solicitud/programacion/{$en->id}", ['observaciones_prg' => 'x'])->assertOk();
    $this->actingAs($usuario)->putJson("/tools/radicar-solicitud/programacion/{$cx->id}", ['observaciones_prg' => 'x'])->assertForbidden();
    $this->actingAs($usuario)->deleteJson("/tools/radicar-solicitud/programacion/{$cx->id}")->assertForbidden();
    $this->actingAs($usuario)->deleteJson("/tools/radicar-solicitud/programacion/{$en->id}")->assertOk();

    expect(ProgramacionCaso::find($en->id))->toBeNull();
});

test('el formulario Endo y su botón van en el Gestor debajo de los de Cvascular y vienen apagados', function () {
    $vistas = collect(Permiso::VISTAS);
    $keys = $vistas->pluck('key')->values();
    $posicion = fn (string $key) => $keys->search($key);

    expect($vistas->firstWhere('key', 'radicar-solicitud-seguimiento-endo')['titulo'])
        ->toBe('Formulario Aplicar Modificaciones (Historial) Endo')
        ->and($posicion('radicar-solicitud-seguimiento-endo'))
        ->toBe($posicion('radicar-solicitud-seguimiento-cvascular') + 1)
        ->and($vistas->firstWhere('key', 'radicar-solicitud-ver-programados-endo')['titulo'])
        ->toBe('Botón Ver prog Endoscopia (Formulario Aplicar Modificaciones Endoscopia)')
        ->and($vistas->firstWhere('key', 'radicar-solicitud-ver-programados-endo')['acciones'])
        ->toBe(['ver', 'editar', 'borrar'])
        ->and($posicion('radicar-solicitud-ver-programados-endo'))
        ->toBe($posicion('radicar-solicitud-ver-programados-cvascular') + 1)
        ->and(Permiso::VISTAS_OPT_IN)->toContain('radicar-solicitud-seguimiento-endo')
        ->and(Permiso::VISTAS_OPT_IN)->toContain('radicar-solicitud-ver-programados-endo');
});

test('las observaciones de programación se acumulan firmadas por grilla', function () {
    $ana = User::factory()->create(['name' => 'Ana', 'Apellido1' => 'Ruiz']);
    $luis = User::factory()->create(['name' => 'Luis', 'Apellido1' => 'Mora']);
    $programados = EstRadisecundario::create(['Nombre' => 'Programados', 'Estado' => true]);
    $hemo = EstRadisecundario::create(['Nombre' => 'Programado x Hemodinamia', 'Estado' => true]);
    $caso = RadicarCaso::create(['Ndocumento' => '4330', 'estRad' => '1']);
    $url = "/tools/radicar-solicitud/{$caso->codrad}/seguimiento";

    $this->actingAs($ana)->postJson($url, ['codestsecundario' => (string) $programados->id, 'observaciones_prg' => 'Primera'])->assertOk();
    $this->actingAs($luis)->postJson($url, ['codestsecundario' => (string) $programados->id, 'observaciones_prg' => 'Segunda'])->assertOk();
    // Otra grilla (Hemo): no arrastra las de cirugía.
    $this->actingAs($luis)->postJson($url, ['codestsecundario' => (string) $hemo->id, 'observaciones_prg' => 'De hemo'])->assertOk();

    $ultimaCx = ProgramacionCaso::where('codrad', $caso->codrad)->where('codestsecundario', (string) $programados->id)->latest('id')->first();
    expect($ultimaCx->observaciones_prg)
        ->toContain("Primera\n— Ana Ruiz · ")
        ->toContain("Segunda\n— Luis Mora · ");

    $hemoProg = ProgramacionCaso::where('codrad', $caso->codrad)->where('codestsecundario', (string) $hemo->id)->first();
    expect($hemoProg->observaciones_prg)->toContain('De hemo')->not->toContain('Primera');

    // Editar la programación anexa, no reemplaza; sin texto nuevo no cambia.
    $this->actingAs($ana)->putJson("/tools/radicar-solicitud/programacion/{$ultimaCx->id}", ['observaciones_prg' => 'Tercera'])->assertOk();
    $this->actingAs($ana)->putJson("/tools/radicar-solicitud/programacion/{$ultimaCx->id}", ['observaciones_prg' => ''])->assertOk();
    expect($ultimaCx->refresh()->observaciones_prg)
        ->toContain('Primera')->toContain('Segunda')->toContain("Tercera\n— Ana Ruiz · ");

    // El detalle del caso trae lo registrado por grilla.
    $detalle = $this->actingAs($ana)->getJson('/tools/radicar-solicitud/buscar-caso?q='.$caso->codrad)->json('caso.obsPrg');
    expect($detalle['cirugia'])->toContain('Tercera')
        ->and($detalle['hemo'])->toContain('De hemo')
        ->and($detalle['cvascular'])->toBeNull();
});

test('la programación guarda el quirófano y la grilla lo muestra y lo deja editar', function () {
    $admin = User::factory()->create();
    $programados = EstRadisecundario::create(['Nombre' => 'Programados', 'Estado' => true]);
    $sala1 = QuirofanoQx::create(['nombre' => 'Sala 1', 'estado' => true]);
    $sala2 = QuirofanoQx::create(['nombre' => 'Sala 2', 'estado' => true]);
    $caso = RadicarCaso::create(['Ndocumento' => '4400', 'estRad' => '1']);

    $this->actingAs($admin)
        ->postJson("/tools/radicar-solicitud/{$caso->codrad}/seguimiento", [
            'codestsecundario' => (string) $programados->id,
            'quirofano_id' => $sala1->id,
        ])
        ->assertOk();

    $prog = ProgramacionCaso::where('codrad', $caso->codrad)->firstOrFail();
    expect($prog->quirofano_id)->toBe($sala1->id);

    $this->actingAs($admin)
        ->getJson('/tools/radicar-solicitud/programados')
        ->assertOk()
        ->assertJsonPath('rows.0.quirofano', 'Sala 1')
        ->assertJsonPath('rows.0.quirofanoId', $sala1->id);

    // Un quirófano inexistente se rechaza.
    $this->actingAs($admin)
        ->postJson("/tools/radicar-solicitud/{$caso->codrad}/seguimiento", [
            'codestsecundario' => (string) $programados->id,
            'quirofano_id' => 99999,
        ])
        ->assertUnprocessable();

    // Editar desde la grilla cambia el quirófano y deja rastro.
    $this->actingAs($admin)
        ->putJson("/tools/radicar-solicitud/programacion/{$prog->id}", ['quirofano_id' => $sala2->id])
        ->assertOk();

    expect($prog->refresh()->quirofano_id)->toBe($sala2->id)
        ->and(TrazabilidadCaso::where('codrad', $caso->codrad)->where('etiqueta', 'Quirófano')->where('nuevo', 'Sala 2')->exists())->toBeTrue();
});

test('el botón Ver programados con editar y borrar deja manipular solo las programaciones de su grilla', function () {
    $rol = Role::create(['Nombre' => 'Programador Cx', 'Estado' => true]);
    $usuario = User::factory()->create(['rol' => 'Programador Cx']);
    $programados = EstRadisecundario::create(['Nombre' => 'Programados', 'Estado' => true]);
    $hemo = EstRadisecundario::create(['Nombre' => 'Programado x Hemodinamia', 'Estado' => true]);

    $cx = ProgramacionCaso::create(['codrad' => RadicarCaso::create(['Ndocumento' => '4500', 'estRad' => '1'])->codrad, 'codestsecundario' => (string) $programados->id]);
    $hm = ProgramacionCaso::create(['codrad' => RadicarCaso::create(['Ndocumento' => '4501', 'estRad' => '1'])->codrad, 'codestsecundario' => (string) $hemo->id]);

    Permiso::create(['role_id' => $rol->id, 'vista' => 'radicar-solicitud', 'ver' => true]);
    $boton = Permiso::create(['role_id' => $rol->id, 'vista' => 'radicar-solicitud-ver-programados', 'ver' => true, 'editar' => false, 'borrar' => false]);

    // Solo con "ver": no edita ni borra.
    $this->actingAs($usuario)->putJson("/tools/radicar-solicitud/programacion/{$cx->id}", ['observaciones_prg' => 'x'])->assertForbidden();
    $this->actingAs($usuario)->deleteJson("/tools/radicar-solicitud/programacion/{$cx->id}")->assertForbidden();

    $boton->update(['editar' => true, 'borrar' => true]);

    // Con editar y borrar: manipula las de cirugía, pero no las de Hemo.
    $this->actingAs($usuario)->putJson("/tools/radicar-solicitud/programacion/{$cx->id}", ['observaciones_prg' => 'x'])->assertOk();
    $this->actingAs($usuario)->putJson("/tools/radicar-solicitud/programacion/{$hm->id}", ['observaciones_prg' => 'x'])->assertForbidden();
    $this->actingAs($usuario)->deleteJson("/tools/radicar-solicitud/programacion/{$hm->id}")->assertForbidden();
    $this->actingAs($usuario)->deleteJson("/tools/radicar-solicitud/programacion/{$cx->id}")->assertOk();

    expect(ProgramacionCaso::find($cx->id))->toBeNull()
        ->and(collect(Permiso::VISTAS)->firstWhere('key', 'radicar-solicitud-ver-programados')['acciones'])
        ->toBe(['ver', 'editar', 'borrar']);
});

test('las observaciones de Revisión Clínica Hemodinamia se acumulan solo con ese Estado QX', function () {
    $admin = User::factory()->create(['name' => 'Ana', 'Apellido1' => 'Ruiz']);
    $revision = EstRadisecundario::create(['Nombre' => 'Revisión Clínica Hemodinamia', 'Estado' => true]);
    $otro = EstRadisecundario::create(['Nombre' => 'Programados', 'Estado' => true]);
    $caso = RadicarCaso::create(['Ndocumento' => '4600', 'estRad' => '1']);
    $url = "/tools/radicar-solicitud/{$caso->codrad}/seguimiento";

    $this->actingAs($admin)->postJson($url, ['codestsecundario' => (string) $revision->id, 'obs_revision_hemo' => 'Primera revisión'])->assertOk();
    $this->actingAs($admin)->postJson($url, ['codestsecundario' => (string) $revision->id, 'obs_revision_hemo' => 'Segunda revisión'])
        ->assertOk()
        ->assertJsonPath('caso.obsRevisionHemo', fn ($v) => str_contains($v, 'Primera revisión') && str_contains($v, 'Segunda revisión'));

    $acumulado = $caso->refresh()->obs_revision_hemo;
    expect(strpos($acumulado, 'Primera revisión'))->toBeLessThan(strpos($acumulado, 'Segunda revisión'))
        ->and($acumulado)->toContain('— Ana Ruiz');

    // Con otro Estado QX el texto no se anexa.
    $this->actingAs($admin)->postJson($url, ['codestsecundario' => (string) $otro->id, 'obs_revision_hemo' => 'No va'])->assertOk();
    expect($caso->refresh()->obs_revision_hemo)->toBe($acumulado);
});

test('los botones Ver programados se asignan en el Gestor y vienen apagados', function () {
    $claves = collect(Permiso::VISTAS)->pluck('key');

    expect($claves)->toContain('radicar-solicitud-ver-programados')
        ->and($claves)->toContain('radicar-solicitud-ver-programados-hemo')
        ->and(Permiso::VISTAS_OPT_IN)->toContain('radicar-solicitud-ver-programados')
        ->and(Permiso::VISTAS_OPT_IN)->toContain('radicar-solicitud-ver-programados-hemo');
});

test('el botón Ver programados Hemo da la grilla Hemo sin el formulario Hemo', function () {
    $rol = Role::create(['Nombre' => 'Consulta Hemo', 'Estado' => true]);
    $usuario = User::factory()->create(['rol' => 'Consulta Hemo']);

    Permiso::create(['role_id' => $rol->id, 'vista' => 'radicar-solicitud', 'ver' => true]);
    Permiso::create(['role_id' => $rol->id, 'vista' => 'radicar-solicitud-seguimiento', 'ver' => false]);

    // Sin el formulario Hemo ni el botón: no entra.
    $this->actingAs($usuario)
        ->getJson('/tools/radicar-solicitud/programados?tipo=hemo')
        ->assertForbidden();

    Permiso::create(['role_id' => $rol->id, 'vista' => 'radicar-solicitud-ver-programados-hemo', 'ver' => true]);

    $this->actingAs($usuario)
        ->getJson('/tools/radicar-solicitud/programados?tipo=hemo')
        ->assertOk();

    // El botón Hemo no abre la grilla de cirugía.
    $this->actingAs($usuario)
        ->getJson('/tools/radicar-solicitud/programados')
        ->assertForbidden();
});

test('el botón Ver programados da la grilla de cirugía sin el formulario completo', function () {
    $rol = Role::create(['Nombre' => 'Consulta Cx', 'Estado' => true]);
    $usuario = User::factory()->create(['rol' => 'Consulta Cx']);

    Permiso::create(['role_id' => $rol->id, 'vista' => 'radicar-solicitud', 'ver' => true]);
    Permiso::create(['role_id' => $rol->id, 'vista' => 'radicar-solicitud-seguimiento', 'ver' => false]);
    Permiso::create(['role_id' => $rol->id, 'vista' => 'radicar-solicitud-ver-programados', 'ver' => true]);

    $this->actingAs($usuario)
        ->getJson('/tools/radicar-solicitud/programados')
        ->assertOk();

    $this->actingAs($usuario)
        ->getJson('/tools/radicar-solicitud/programados?tipo=hemo')
        ->assertForbidden();
});

test('el seguimiento guarda en la programación el Estado QX con que se programó', function () {
    $admin = User::factory()->create();
    $hemo = EstRadisecundario::create(['Nombre' => 'Programado x Hemodinamia', 'Estado' => true]);
    $caso = RadicarCaso::create(['Ndocumento' => '4203', 'estRad' => '1']);

    $this->actingAs($admin)
        ->postJson("/tools/radicar-solicitud/{$caso->codrad}/seguimiento", [
            'codestsecundario' => (string) $hemo->id,
            'fecha_programacion' => '2026-09-30T10:00',
        ])
        ->assertOk();

    expect(ProgramacionCaso::where('codrad', $caso->codrad)->value('codestsecundario'))
        ->toBe((string) $hemo->id);
});

test('la grilla de programados entrega los valores crudos para editar la fila', function () {
    $admin = User::factory()->create();
    $especialista = User::factory()->create([
        'rol' => 'Medico',
        'name' => 'Ana',
        'Apellido1' => 'Ruiz',
    ]);
    $caso = RadicarCaso::create(['Ndocumento' => '4100', 'estRad' => '1']);
    $prog = ProgramacionCaso::create([
        'codrad' => $caso->codrad,
        'fecha_programacion' => '2026-09-09T03:41',
        'especialista_medico_id' => $especialista->id,
        'observaciones_prg' => 'Torres laparo',
    ]);

    $rows = $this->actingAs($admin)
        ->getJson('/tools/radicar-solicitud/programados')
        ->assertOk()
        ->json('rows');

    $fila = collect($rows)->firstWhere('id', $prog->id);

    expect($fila)->not->toBeNull()
        ->and($fila['fechaProgramacion'])->toBe('2026-09-09 03:41')
        // El input datetime-local del formulario no entiende el texto que se
        // muestra en la grilla.
        ->and($fila['fechaProgramacionInput'])->toBe('2026-09-09T03:41')
        ->and($fila['especialistaId'])->toBe($especialista->id);
});

test('el super admin edita una programacion y el cambio queda en la bitacora', function () {
    $admin = User::factory()->create();
    $antes = User::factory()->create(['rol' => 'Medico', 'name' => 'Ana', 'Apellido1' => 'Ruiz']);
    $despues = User::factory()->create(['rol' => 'Medico', 'name' => 'Luis', 'Apellido1' => 'Paz']);
    $caso = RadicarCaso::create(['Ndocumento' => '4101', 'estRad' => '1']);
    $prog = ProgramacionCaso::create([
        'codrad' => $caso->codrad,
        'fecha_programacion' => '2026-09-09 03:41',
        'especialista_medico_id' => $antes->id,
        'observaciones_prg' => 'Torres laparo',
    ]);

    $this->actingAs($admin)
        ->putJson("/tools/radicar-solicitud/programacion/{$prog->id}", [
            'fecha_programacion' => '2026-09-10T07:30',
            'especialista_medico_id' => $despues->id,
            'observaciones_prg' => '',
        ])
        ->assertOk();

    $prog->refresh();

    expect($prog->fecha_programacion->format('Y-m-d H:i'))->toBe('2026-09-10 07:30')
        ->and($prog->especialista_medico_id)->toBe($despues->id)
        // Las observaciones son acumulables: dejarlas vacías no borra lo
        // registrado.
        ->and($prog->observaciones_prg)->toBe('Torres laparo');

    $this->assertDatabaseHas('trazabilidad_caso', [
        'codrad' => $caso->codrad,
        'evento' => 'programacion',
        'etiqueta' => 'Especialista Médico',
        'anterior' => 'Ana Ruiz',
        'nuevo' => 'Luis Paz',
    ]);
    $this->assertDatabaseHas('trazabilidad_caso', [
        'codrad' => $caso->codrad,
        'etiqueta' => 'Fecha y Hora de Programación',
        'anterior' => '2026-09-09 03:41',
        'nuevo' => '2026-09-10 07:30',
    ]);
});

test('editar una programacion sin cambiar nada no ensucia la bitacora', function () {
    $admin = User::factory()->create();
    $caso = RadicarCaso::create(['Ndocumento' => '4102', 'estRad' => '1']);
    $prog = ProgramacionCaso::create([
        'codrad' => $caso->codrad,
        'fecha_programacion' => '2026-09-09 03:41',
        'observaciones_prg' => 'Torres laparo',
    ]);

    $this->actingAs($admin)
        ->putJson("/tools/radicar-solicitud/programacion/{$prog->id}", [
            'fecha_programacion' => '2026-09-09T03:41',
            'especialista_medico_id' => null,
            // Sin texto nuevo que anexar.
            'observaciones_prg' => '',
        ])
        ->assertOk();

    expect(TrazabilidadCaso::where('codrad', $caso->codrad)->count())->toBe(0);
});

test('el super admin borra una programacion y el caso queda intacto', function () {
    $admin = User::factory()->create();
    $caso = RadicarCaso::create([
        'Ndocumento' => '4103',
        'estRad' => '1',
        'codestsecundario' => '7',
    ]);
    $prog = ProgramacionCaso::create([
        'codrad' => $caso->codrad,
        'fecha_programacion' => '2026-09-09 03:41',
    ]);

    $this->actingAs($admin)
        ->deleteJson("/tools/radicar-solicitud/programacion/{$prog->id}")
        ->assertOk();

    $this->assertDatabaseMissing('programacion_caso', ['id' => $prog->id]);
    // Lo que se corrige es el registro de la cirugía, no el estado del caso.
    expect($caso->refresh()->codestsecundario)->toBe('7');

    $this->assertDatabaseHas('trazabilidad_caso', [
        'codrad' => $caso->codrad,
        'evento' => 'programacion',
        'etiqueta' => 'Programación de cirugía eliminada',
    ]);
});

test('un rol sin la subvista de programados no puede editar ni borrar una programacion', function () {
    $rol = Role::create(['Nombre' => 'Gestor Prg', 'Estado' => true]);
    $usuario = User::factory()->create(['rol' => 'Gestor Prg']);
    // Tiene todo en Radicar Solicitud, y aun así no alcanza: los botones de la
    // grilla dependen de su propia sub-vista.
    Permiso::create([
        'role_id' => $rol->id,
        'vista' => 'radicar-solicitud',
        'ver' => true,
        'crear' => true,
        'editar' => true,
        'borrar' => true,
    ]);

    $caso = RadicarCaso::create(['Ndocumento' => '4104', 'estRad' => '1']);
    $prog = ProgramacionCaso::create([
        'codrad' => $caso->codrad,
        'fecha_programacion' => '2026-09-09 03:41',
    ]);

    $this->actingAs($usuario)
        ->putJson("/tools/radicar-solicitud/programacion/{$prog->id}", [
            'fecha_programacion' => '2026-09-10T07:30',
        ])
        ->assertForbidden();

    $this->actingAs($usuario)
        ->deleteJson("/tools/radicar-solicitud/programacion/{$prog->id}")
        ->assertForbidden();

    expect($prog->refresh()->fecha_programacion->format('Y-m-d H:i'))->toBe('2026-09-09 03:41');
});

test('cada boton de la grilla de programados responde a su propia accion', function () {
    $rol = Role::create(['Nombre' => 'Gestor Prg2', 'Estado' => true]);
    $usuario = User::factory()->create(['rol' => 'Gestor Prg2']);
    Permiso::create([
        'role_id' => $rol->id,
        'vista' => 'radicar-solicitud',
        'ver' => true,
        'crear' => true,
        'editar' => true,
        'borrar' => true,
    ]);
    // Puede ver el radicado y editar la programación, pero no borrarla.
    Permiso::create([
        'role_id' => $rol->id,
        'vista' => 'radicar-solicitud-programados',
        'ver' => true,
        'crear' => false,
        'editar' => true,
        'borrar' => false,
    ]);

    $caso = RadicarCaso::create(['Ndocumento' => '4105', 'estRad' => '1']);
    $prog = ProgramacionCaso::create([
        'codrad' => $caso->codrad,
        'fecha_programacion' => '2026-09-09 03:41',
    ]);

    $this->actingAs($usuario)
        ->putJson("/tools/radicar-solicitud/programacion/{$prog->id}", [
            'fecha_programacion' => '2026-09-10T07:30',
        ])
        ->assertOk();

    expect($prog->refresh()->fecha_programacion->format('Y-m-d H:i'))->toBe('2026-09-10 07:30');

    $this->actingAs($usuario)
        ->deleteJson("/tools/radicar-solicitud/programacion/{$prog->id}")
        ->assertForbidden();

    $this->assertDatabaseHas('programacion_caso', ['id' => $prog->id]);
});

test('editar una programacion rechaza un especialista que no es medico', function () {
    $admin = User::factory()->create();
    $noMedico = User::factory()->create(['rol' => 'Operador']);
    $caso = RadicarCaso::create(['Ndocumento' => '4106', 'estRad' => '1']);
    $prog = ProgramacionCaso::create(['codrad' => $caso->codrad]);

    $this->actingAs($admin)
        ->putJson("/tools/radicar-solicitud/programacion/{$prog->id}", [
            'especialista_medico_id' => $noMedico->id,
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['especialista_medico_id']);
});

test('la subvista de programados llega apagada al gestor de permisos', function () {
    $admin = User::factory()->create();
    $rol = Role::create(['Nombre' => 'Gestor Prg3', 'Estado' => true]);

    $this->actingAs($admin)
        ->get('/tools/gestor-permisos?role='.$rol->id)
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            // Sin fila guardada se muestra negada, que es como la trata el
            // servidor; el resto de vistas conserva el permitido por defecto.
            ->where('permisos.radicar-solicitud-programados.ver', false)
            ->where('permisos.radicar-solicitud-programados.editar', false)
            ->where('permisos.radicar-solicitud-programados.borrar', false)
            ->where('permisos.radicar-solicitud-grilla.ver', true)
        );
});

// Filtros "Fecha Inicial Programados" / "Fecha Final Programados" de la
// pestaña Informes: dejan solo las radicaciones con alguna cirugía programada
// (Fecha y Hora Prog.) dentro del período.

test('el informe filtra las radicaciones por el periodo de programacion', function () {
    $admin = User::factory()->create();
    $septiembre = RadicarCaso::create(['Ndocumento' => '4201', 'estRad' => '1']);
    $finDeMes = RadicarCaso::create(['Ndocumento' => '4202', 'estRad' => '1']);
    $octubre = RadicarCaso::create(['Ndocumento' => '4203', 'estRad' => '1']);
    RadicarCaso::create(['Ndocumento' => '4204', 'estRad' => '1']);
    ProgramacionCaso::create(['codrad' => $septiembre->codrad, 'fecha_programacion' => '2026-09-05 07:00']);
    // La fecha final cuenta completa, aunque la cirugía sea tarde en la noche.
    ProgramacionCaso::create(['codrad' => $finDeMes->codrad, 'fecha_programacion' => '2026-09-30 23:30']);
    ProgramacionCaso::create(['codrad' => $octubre->codrad, 'fecha_programacion' => '2026-10-10 08:00']);

    $rows = $this->actingAs($admin)
        ->getJson('/tools/radicar-solicitud/informe?programadoInicial=2026-09-01&programadoFinal=2026-09-30')
        ->assertOk()
        ->json('rows');

    expect(collect($rows)->pluck('codrad')->unique()->sort()->values()->all())
        ->toBe([$septiembre->codrad, $finDeMes->codrad]);

    // Solo con la fecha inicial queda abierto hacia adelante.
    $rows = $this->getJson('/tools/radicar-solicitud/informe?programadoInicial=2026-10-01')
        ->assertOk()
        ->json('rows');

    expect(collect($rows)->pluck('codrad')->unique()->values()->all())->toBe([$octubre->codrad]);
});

test('el informe muestra todas las fechas de programacion del caso', function () {
    // Un caso reprogramado entra por la programación que cae en el período,
    // y la columna muestra también la posterior: la reprogramación es justo
    // lo que interesa ver.
    $admin = User::factory()->create();
    $caso = RadicarCaso::create(['Ndocumento' => '4211', 'estRad' => '1']);
    ProgramacionCaso::create(['codrad' => $caso->codrad, 'fecha_programacion' => '2026-09-20 09:00']);
    ProgramacionCaso::create(['codrad' => $caso->codrad, 'fecha_programacion' => '2026-11-02 08:00']);

    $rows = $this->actingAs($admin)
        ->getJson('/tools/radicar-solicitud/informe?programadoInicial=2026-09-01&programadoFinal=2026-09-30')
        ->assertOk()
        ->json('rows');

    expect($rows)->toHaveCount(1)
        ->and($rows[0]['fechasProgramacion'])->toBe(['2026-11-02 08:00', '2026-09-20 09:00']);

    // Sin período, el informe sigue trayendo todo y la columna llega igual.
    $sinProgramar = RadicarCaso::create(['Ndocumento' => '4212', 'estRad' => '1']);
    $rows = $this->getJson('/tools/radicar-solicitud/informe')->assertOk()->json('rows');

    expect(collect($rows)->firstWhere('codrad', $sinProgramar->codrad)['fechasProgramacion'])->toBe([]);
});

test('el informe rechaza una fecha de programacion invalida', function () {
    $this->actingAs(User::factory()->create())
        ->getJson('/tools/radicar-solicitud/informe?programadoInicial=no-es-fecha')
        ->assertStatus(422)
        ->assertJsonValidationErrors(['programadoInicial']);
});

// Una programación con los mismos datos de otra —la fecha sin la hora— se
// rechaza con la alerta, para que los programadores no la repitan.
dataset('grillas de programados', [
    'cirugía' => ['Programados', ''],
    'hemodinamia' => ['Programado x Hemodinamia', '?tipo=hemo'],
    'cardio vascular' => ['Programado Cirugia Cardio Vascular', '?tipo=cvascular'],
    'endoscopia' => ['Programado x Endoscopia', '?tipo=endo'],
]);

test('la misma programación con otra hora se rechaza en cada grilla', function (string $estado, string $grilla) {
    $admin = User::factory()->create();
    $especialista = User::factory()->create(['rol' => 'Medico']);
    $quirofano = QuirofanoQx::create(['nombre' => 'Sala 1', 'estado' => true]);
    $qx = EstRadisecundario::create(['Nombre' => $estado, 'Estado' => true]);
    $caso = RadicarCaso::create(['Ndocumento' => '4400', 'estRad' => '1']);

    $datos = [
        'codestsecundario' => (string) $qx->id,
        'fecha_programacion' => '2026-11-05T08:00',
        'especialista_medico_id' => $especialista->id,
        'quirofano_id' => $quirofano->id,
    ];
    $url = "/tools/radicar-solicitud/{$caso->codrad}/seguimiento";

    $this->actingAs($admin)->postJson($url, $datos)->assertOk();

    $this->actingAs($admin)
        ->postJson($url, [...$datos, 'fecha_programacion' => '2026-11-05T15:30', 'fecreci' => '2026-10-01'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['programacion_existente'])
        ->assertJsonPath('errors.programacion_existente.0', fn (string $m) => str_starts_with($m, 'Radicación existente o programada') && str_contains($m, "#{$caso->codrad}"));

    // Se rechaza todo el movimiento: ni otra fila ni los demás campos.
    expect($caso->refresh()->fecreci)->toBeNull();
    $this->actingAs($admin)->getJson('/tools/radicar-solicitud/programados'.$grilla)->assertJsonCount(1, 'rows');
})->with('grillas de programados');

test('la programación con cualquier dato distinto sí se registra', function () {
    $admin = User::factory()->create();
    $especialista = User::factory()->create(['rol' => 'Medico']);
    $otroEspecialista = User::factory()->create(['rol' => 'Medico']);
    $quirofano = QuirofanoQx::create(['nombre' => 'Sala 1', 'estado' => true]);
    $otroQuirofano = QuirofanoQx::create(['nombre' => 'Sala 2', 'estado' => true]);
    $programados = EstRadisecundario::create(['Nombre' => 'Programados', 'Estado' => true]);
    $hemo = EstRadisecundario::create(['Nombre' => 'Programado x Hemodinamia', 'Estado' => true]);
    $caso = RadicarCaso::create(['Ndocumento' => '4401', 'estRad' => '1']);

    $datos = [
        'codestsecundario' => (string) $programados->id,
        'fecha_programacion' => '2026-11-05T08:00',
        'especialista_medico_id' => $especialista->id,
        'quirofano_id' => $quirofano->id,
        'observaciones_prg' => 'Traer exámenes',
    ];
    $url = "/tools/radicar-solicitud/{$caso->codrad}/seguimiento";

    $this->actingAs($admin)->postJson($url, $datos)->assertOk();

    foreach ([
        ['fecha_programacion' => '2026-11-06T08:00'],
        ['especialista_medico_id' => $otroEspecialista->id],
        ['quirofano_id' => $otroQuirofano->id],
        ['observaciones_prg' => 'Requiere sangre'],
        ['codestsecundario' => (string) $hemo->id],
    ] as $cambio) {
        $this->actingAs($admin)->postJson($url, [...$datos, ...$cambio])->assertOk();
    }

    expect(ProgramacionCaso::where('codrad', $caso->codrad)->count())->toBe(6);

    // Repetir el texto ya registrado, o no escribir nada, no lo hace distinto.
    $this->actingAs($admin)
        ->postJson($url, [...$datos, 'observaciones_prg' => '  traer   EXÁMENES '])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['programacion_existente']);
    $this->actingAs($admin)
        ->postJson($url, [...$datos, 'observaciones_prg' => ''])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['programacion_existente']);
});

test('el mismo paciente radicado dos veces no se programa dos veces igual', function () {
    $admin = User::factory()->create();
    $programados = EstRadisecundario::create(['Nombre' => 'Programados', 'Estado' => true]);
    $primero = RadicarCaso::create(['Ndocumento' => '4402', 'Codesp' => '10', 'estRad' => '1']);
    $repetido = RadicarCaso::create(['Ndocumento' => '4402', 'Codesp' => '10', 'estRad' => '1']);
    $otraEspecialidad = RadicarCaso::create(['Ndocumento' => '4402', 'Codesp' => '20', 'estRad' => '1']);

    $datos = ['codestsecundario' => (string) $programados->id, 'fecha_programacion' => '2026-11-05T08:00'];

    $this->actingAs($admin)->postJson("/tools/radicar-solicitud/{$primero->codrad}/seguimiento", $datos)->assertOk();

    $this->actingAs($admin)
        ->postJson("/tools/radicar-solicitud/{$repetido->codrad}/seguimiento", $datos)
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['programacion_existente']);

    $this->actingAs($admin)->postJson("/tools/radicar-solicitud/{$otraEspecialidad->codrad}/seguimiento", $datos)->assertOk();
});

test('editar una programación no puede dejarla igual a otra', function () {
    $admin = User::factory()->create();
    $programados = EstRadisecundario::create(['Nombre' => 'Programados', 'Estado' => true]);
    $caso = RadicarCaso::create(['Ndocumento' => '4403', 'estRad' => '1']);

    $base = ['codrad' => $caso->codrad, 'codestsecundario' => (string) $programados->id];
    ProgramacionCaso::create([...$base, 'fecha_programacion' => '2026-11-05 08:00']);
    $otra = ProgramacionCaso::create([...$base, 'fecha_programacion' => '2026-11-06 08:00']);

    $url = "/tools/radicar-solicitud/programacion/{$otra->id}";

    $this->actingAs($admin)
        ->putJson($url, ['fecha_programacion' => '2026-11-05T14:00'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['programacion_existente']);
    expect($otra->refresh()->fecha_programacion->format('Y-m-d H:i'))->toBe('2026-11-06 08:00');

    // Cambiarle solo la hora no la compara contra sí misma.
    $this->actingAs($admin)->putJson($url, ['fecha_programacion' => '2026-11-06T14:00'])->assertOk();
    expect($otra->refresh()->fecha_programacion->format('Y-m-d H:i'))->toBe('2026-11-06 14:00');
});

test('desactivar la radicacion saca su programacion de Ver programados', function () {
    $admin = User::factory()->create();
    $activa = RadicarCaso::create(['Ndocumento' => '4290', 'estRad' => '1']);
    $baja = RadicarCaso::create(['Ndocumento' => '4291', 'estRad' => '1']);

    $deLaActiva = ProgramacionCaso::create(['codrad' => $activa->codrad]);
    $deLaBaja = ProgramacionCaso::create(['codrad' => $baja->codrad]);

    $this->actingAs($admin)
        ->deleteJson("/tools/radicar-solicitud/{$baja->codrad}", [
            'motivo' => 'La cirugía se canceló y la radicación se rehizo',
        ])
        ->assertOk();

    // El sistema deja de contar con la radicación: su cirugía programada ya no
    // sale en la grilla.
    $ids = collect($this->actingAs($admin)
        ->getJson('/tools/radicar-solicitud/programados')
        ->assertOk()->json('rows'))->pluck('id')->all();

    expect($ids)->toBe([$deLaActiva->id]);

    // Ni se puede editar o borrar por su id, que es por donde entran los
    // botones de cada fila.
    $this->actingAs($admin)
        ->putJson("/tools/radicar-solicitud/programacion/{$deLaBaja->id}", [])
        ->assertNotFound();
    $this->actingAs($admin)
        ->deleteJson("/tools/radicar-solicitud/programacion/{$deLaBaja->id}")
        ->assertNotFound();

    // Pero la fila sigue en la base: nada se borró.
    $this->assertDatabaseHas('programacion_caso', ['id' => $deLaBaja->id]);
});

test('la grilla de programados trae OB TFX y Observaciones CCX de la radicación', function () {
    // Al Excel de la grilla bajan las observaciones DEL CASO, aparte de las de
    // la programación ('observaciones'): son dos cosas distintas y la auditoría
    // las lee juntas.
    $admin = User::factory()->create();
    $programados = EstRadisecundario::create(['Nombre' => 'Programados', 'Estado' => true]);

    $caso = RadicarCaso::create([
        'Ndocumento' => '4801',
        'estRad' => '1',
        'ObservacionTFX' => 'Se confirmó con el paciente',
        'ObservacionCCX' => 'Autorización al día',
    ]);
    ProgramacionCaso::create([
        'codrad' => $caso->codrad,
        'codestsecundario' => (string) $programados->id,
        'observaciones_prg' => 'Llega en ayunas',
    ]);

    $fila = collect(
        $this->actingAs($admin)
            ->getJson('/tools/radicar-solicitud/programados')
            ->assertOk()
            ->json('rows')
    )->firstWhere('codrad', $caso->codrad);

    expect($fila['observaciones'])->toBe('Llega en ayunas')
        ->and($fila['observacionTfx'])->toBe('Se confirmó con el paciente')
        ->and($fila['observacionCcxCaso'])->toBe('Autorización al día');
});

test('una programación sin observaciones del caso las trae vacías', function () {
    $admin = User::factory()->create();
    $programados = EstRadisecundario::create(['Nombre' => 'Programados', 'Estado' => true]);

    $caso = RadicarCaso::create(['Ndocumento' => '4802', 'estRad' => '1']);
    ProgramacionCaso::create([
        'codrad' => $caso->codrad,
        'codestsecundario' => (string) $programados->id,
    ]);

    $fila = collect(
        $this->actingAs($admin)
            ->getJson('/tools/radicar-solicitud/programados')
            ->assertOk()
            ->json('rows')
    )->firstWhere('codrad', $caso->codrad);

    expect($fila)->toHaveKeys(['observacionTfx', 'observacionCcxCaso'])
        ->and($fila['observacionTfx'])->toBeNull()
        ->and($fila['observacionCcxCaso'])->toBeNull();
});
