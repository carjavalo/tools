<?php

use App\Http\Controllers\RadicarCasoController;
use App\Models\EstRadicado;
use App\Models\Permiso;
use App\Models\RadicarCaso;
use App\Models\Role;
use App\Models\TrazabilidadCaso;
use App\Models\User;

// Botón "Borrar caso" del Historial —que desactiva la radicación en vez de
// borrarla—, botón "Ver desactivadas" y botón "Activar" de cada fila de su
// modal. Los tres se reparten por rol desde el Gestor de Permisos y hay que
// asignarlos expresamente: sin fila guardada, solo el Super Admin los tiene.

const URL_DESACTIVADAS = '/tools/radicar-solicitud/desactivadas';

/**
 * Rol con la vista Radicar Solicitud abierta y las sub-vistas que se indiquen.
 * Los flags van completos a propósito: la columna editar de permisos tiene
 * default true, así que omitirla daría por asignado lo que no se pidió.
 *
 * @param  array<string, array<string, bool>>  $subVistas
 */
function rolDePruebaConBotones(string $nombre, array $subVistas = []): Role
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

    foreach ($subVistas as $vista => $flags) {
        Permiso::create([
            'role_id' => $rol->id,
            'vista' => $vista,
            'ver' => $flags['ver'] ?? false,
            'crear' => $flags['crear'] ?? false,
            'editar' => $flags['editar'] ?? false,
            'borrar' => $flags['borrar'] ?? false,
        ]);
    }

    return $rol;
}

/** Radicación ya desactivada, sin pasar por el endpoint. */
function casoDesactivado(string $documento, User $autor, string $motivo = 'Motivo de la baja'): RadicarCaso
{
    $caso = RadicarCaso::create(['Ndocumento' => $documento, 'estRad' => '1']);
    $caso->desactivar($motivo, $autor->id);

    return $caso;
}

test('las dos sub-vistas nuevas van justo debajo de Rad sin Paquetes y vienen apagadas', function () {
    $claves = collect(Permiso::VISTAS)->pluck('key')->values();
    $base = $claves->search('radicar-solicitud-sin-paquete');

    $desactivadas = collect(Permiso::VISTAS)->firstWhere('key', 'radicar-solicitud-desactivadas');
    $borrar = collect(Permiso::VISTAS)->firstWhere('key', 'radicar-solicitud-borrar-caso');

    expect($claves->search('radicar-solicitud-desactivadas'))->toBe($base + 1)
        ->and($claves->search('radicar-solicitud-borrar-caso'))->toBe($base + 2)
        ->and($desactivadas['titulo'])->toBe('Botón Ver desactivadas (Historial)')
        ->and($borrar['titulo'])->toBe('Botón Borrar caso (Historial)')
        // "Ver" abre el modal y "Editar" habilita el botón Activar.
        ->and($desactivadas['acciones'])->toBe(['ver', 'editar'])
        ->and($borrar['acciones'])->toBe(['ver'])
        ->and($desactivadas['grupo'])->toBe('Radicar Solicitud — Pestañas')
        ->and($borrar['grupo'])->toBe('Radicar Solicitud — Pestañas')
        // Apagadas hasta asignarlas: no se reparten solas entre los roles.
        ->and(Permiso::VISTAS_OPT_IN)->toContain('radicar-solicitud-desactivadas')
        ->and(Permiso::VISTAS_OPT_IN)->toContain('radicar-solicitud-borrar-caso');
});

test('el Gestor de Permisos guarda las dos sub-vistas nuevas', function () {
    $admin = User::factory()->create();
    $rol = Role::create(['Nombre' => 'Coordinador Bajas', 'Estado' => true]);

    $matriz = collect(Permiso::VISTAS)
        ->mapWithKeys(fn ($v) => [$v['key'] => ['ver' => false, 'crear' => false, 'editar' => false, 'borrar' => false]])
        ->all();
    $matriz['radicar-solicitud-desactivadas'] = ['ver' => true, 'crear' => false, 'editar' => true, 'borrar' => false];
    $matriz['radicar-solicitud-borrar-caso'] = ['ver' => true, 'crear' => false, 'editar' => false, 'borrar' => false];

    $this->actingAs($admin)
        ->post("/tools/gestor-permisos/{$rol->id}", ['permisos' => $matriz])
        ->assertRedirect();

    $this->assertDatabaseHas('permisos', [
        'role_id' => $rol->id,
        'vista' => 'radicar-solicitud-desactivadas',
        'ver' => true,
        'editar' => true,
    ]);
    $this->assertDatabaseHas('permisos', [
        'role_id' => $rol->id,
        'vista' => 'radicar-solicitud-borrar-caso',
        'ver' => true,
    ]);
});

test('sin el botón Borrar caso asignado no se desactiva, y asignado sí', function () {
    $rol = rolDePruebaConBotones('Auditor Bajas');
    $usuario = User::factory()->create(['rol' => 'Auditor Bajas']);
    $caso = RadicarCaso::create(['Ndocumento' => '7701', 'estRad' => '1']);

    // El Operador tampoco: la regla histórica de "sin configurar se permite"
    // no alcanza a las sub-vistas que se asignan expresamente.
    $operador = User::factory()->create(['rol' => 'Operador']);
    $this->actingAs($operador)
        ->deleteJson("/tools/radicar-solicitud/{$caso->codrad}", ['motivo' => 'Prueba sin permiso'])
        ->assertForbidden();

    $this->actingAs($usuario)
        ->deleteJson("/tools/radicar-solicitud/{$caso->codrad}", ['motivo' => 'Prueba sin permiso'])
        ->assertForbidden();

    expect($caso->refresh()->desactivado_en)->toBeNull();

    Permiso::create([
        'role_id' => $rol->id,
        'vista' => 'radicar-solicitud-borrar-caso',
        'ver' => true,
        'crear' => false,
        'editar' => false,
        'borrar' => false,
    ]);

    $this->actingAs($usuario)
        ->deleteJson("/tools/radicar-solicitud/{$caso->codrad}", ['motivo' => 'Radicación repetida'])
        ->assertOk();

    expect(RadicarCaso::withoutGlobalScope('activo')->find($caso->codrad)->desactivado_motivo)
        ->toBe('Radicación repetida');

    // Apagar "ver" vuelve a cerrarlo, aunque la fila exista.
    $otro = RadicarCaso::create(['Ndocumento' => '7702', 'estRad' => '1']);
    Permiso::where('role_id', $rol->id)
        ->where('vista', 'radicar-solicitud-borrar-caso')
        ->update(['ver' => false]);

    $this->actingAs($usuario)
        ->deleteJson("/tools/radicar-solicitud/{$otro->codrad}", ['motivo' => 'Ya no tiene el botón'])
        ->assertForbidden();
});

test('sin el botón Ver desactivadas asignado no se consulta la grilla, y asignado sí', function () {
    $admin = User::factory()->create();
    $rol = rolDePruebaConBotones('Consultor Bajas');
    $usuario = User::factory()->create(['rol' => 'Consultor Bajas']);
    $operador = User::factory()->create(['rol' => 'Operador']);
    casoDesactivado('7711', $admin);

    $this->actingAs($usuario)->getJson(URL_DESACTIVADAS)->assertForbidden();
    $this->actingAs($operador)->getJson(URL_DESACTIVADAS)->assertForbidden();

    Permiso::create([
        'role_id' => $rol->id,
        'vista' => 'radicar-solicitud-desactivadas',
        'ver' => true,
        'crear' => false,
        'editar' => false,
        'borrar' => false,
    ]);

    expect($this->actingAs($usuario)->getJson(URL_DESACTIVADAS)->assertOk()->json('rows'))
        ->toHaveCount(1);

    // El Super Admin no se configura: la tiene sin fila guardada.
    $this->actingAs($admin)->getJson(URL_DESACTIVADAS)->assertOk();
});

test('los dos botones son independientes: tener uno no da el otro', function () {
    $admin = User::factory()->create();

    // Solo puede desactivar: no lista las bajas ni las reactiva.
    rolDePruebaConBotones('Solo Borra', [
        'radicar-solicitud-borrar-caso' => ['ver' => true],
    ]);
    $soloBorra = User::factory()->create(['rol' => 'Solo Borra']);
    $delSoloBorra = RadicarCaso::create(['Ndocumento' => '7811', 'estRad' => '1']);
    $yaDeBaja = casoDesactivado('7812', $admin);

    $this->actingAs($soloBorra)
        ->deleteJson("/tools/radicar-solicitud/{$delSoloBorra->codrad}", ['motivo' => 'Radicación repetida'])
        ->assertOk();
    $this->actingAs($soloBorra)->getJson(URL_DESACTIVADAS)->assertForbidden();
    $this->actingAs($soloBorra)
        ->postJson("/tools/radicar-solicitud/desactivadas/{$yaDeBaja->codrad}/activar")
        ->assertForbidden();

    // Solo consulta y reactiva: no puede desactivar.
    rolDePruebaConBotones('Solo Consulta', [
        'radicar-solicitud-desactivadas' => ['ver' => true, 'editar' => true],
    ]);
    $soloConsulta = User::factory()->create(['rol' => 'Solo Consulta']);
    $intacto = RadicarCaso::create(['Ndocumento' => '7813', 'estRad' => '1']);

    $this->actingAs($soloConsulta)->getJson(URL_DESACTIVADAS)->assertOk();
    $this->actingAs($soloConsulta)
        ->postJson("/tools/radicar-solicitud/desactivadas/{$yaDeBaja->codrad}/activar")
        ->assertOk();
    $this->actingAs($soloConsulta)
        ->deleteJson("/tools/radicar-solicitud/{$intacto->codrad}", ['motivo' => 'No debería poder'])
        ->assertForbidden();

    expect($intacto->refresh()->desactivado_en)->toBeNull();
});

test('activar exige la acción Editar de la sub-vista, no solo Ver', function () {
    $admin = User::factory()->create();
    $rol = rolDePruebaConBotones('Consultor Bajas', [
        // Puede abrir el modal, pero no reactivar.
        'radicar-solicitud-desactivadas' => ['ver' => true, 'editar' => false],
    ]);
    $usuario = User::factory()->create(['rol' => 'Consultor Bajas']);
    $caso = casoDesactivado('7721', $admin);
    $url = "/tools/radicar-solicitud/desactivadas/{$caso->codrad}/activar";

    $this->actingAs($usuario)->postJson($url)->assertForbidden();
    expect(RadicarCaso::find($caso->codrad))->toBeNull();

    Permiso::where('role_id', $rol->id)
        ->where('vista', 'radicar-solicitud-desactivadas')
        ->update(['editar' => true]);

    $this->actingAs($usuario)->postJson($url)->assertOk();
    expect(RadicarCaso::find($caso->codrad))->not->toBeNull();
});

test('apagar Ver deja sin efecto a Editar: tampoco se activa', function () {
    $admin = User::factory()->create();
    rolDePruebaConBotones('Consultor Bajas', [
        'radicar-solicitud-desactivadas' => ['ver' => false, 'editar' => true],
    ]);
    $usuario = User::factory()->create(['rol' => 'Consultor Bajas']);
    $caso = casoDesactivado('7731', $admin);

    $this->actingAs($usuario)
        ->postJson("/tools/radicar-solicitud/desactivadas/{$caso->codrad}/activar")
        ->assertForbidden();

    expect(RadicarCaso::find($caso->codrad))->toBeNull();
});

test('activar devuelve la radicación al sistema sin tocar nada más', function () {
    $admin = User::factory()->create(['name' => 'Ana', 'Apellido1' => 'Gómez']);
    EstRadicado::create(['Nombre' => 'Recibido', 'Estado' => true]);
    $caso = casoDesactivado('7741', $admin, 'Se radicó por error');

    // Desactivada: no está en el Historial ni en el informe.
    expect(RadicarCaso::find($caso->codrad))->toBeNull();

    $this->actingAs($admin)
        ->postJson("/tools/radicar-solicitud/desactivadas/{$caso->codrad}/activar", [
            'motivo' => 'La EPS confirmó que la solicitud sigue vigente',
        ])
        ->assertOk()
        ->assertJsonPath('ok', true)
        ->assertJsonPath('caso.codrad', $caso->codrad);

    // Las tres columnas de la baja quedan limpias y el alcance global la
    // vuelve a dejar pasar.
    $vuelta = RadicarCaso::find($caso->codrad);
    expect($vuelta)->not->toBeNull()
        ->and($vuelta->desactivado_en)->toBeNull()
        ->and($vuelta->desactivado_por)->toBeNull()
        ->and($vuelta->desactivado_motivo)->toBeNull();

    // Y sale de la grilla de desactivadas.
    expect($this->actingAs($admin)->getJson(URL_DESACTIVADAS)->assertOk()->json('rows'))
        ->toBe([]);

    // Vuelve a la búsqueda del Historial y al informe.
    $this->actingAs($admin)
        ->getJson('/tools/radicar-solicitud/buscar-caso?q='.$caso->codrad)
        ->assertOk()
        ->assertJsonPath('found', true);

    $codrads = collect($this->actingAs($admin)
        ->getJson('/tools/radicar-solicitud/informe')
        ->assertOk()->json('rows'))->pluck('codrad')->unique()->values()->all();

    expect($codrads)->toContain($caso->codrad);
});

test('la activación queda en la bitácora con el motivo de la baja que revierte', function () {
    $admin = User::factory()->create();
    $caso = casoDesactivado('7751', $admin, 'Duplicado del radicado 500');

    $this->actingAs($admin)
        ->postJson("/tools/radicar-solicitud/desactivadas/{$caso->codrad}/activar", [
            'motivo' => 'No era duplicado',
        ])
        ->assertOk();

    // 'anterior' guarda el motivo de la desactivación que se deshace, porque
    // al reactivar la columna se limpia y ese rastro se perdería.
    $this->assertDatabaseHas('trazabilidad_caso', [
        'codrad' => $caso->codrad,
        'evento' => 'activacion',
        'etiqueta' => 'Radicación activada nuevamente',
        'anterior' => 'Duplicado del radicado 500',
        'nuevo' => 'No era duplicado',
        'user_id' => $admin->id,
    ]);
});

test('activar sin motivo también se registra', function () {
    $admin = User::factory()->create();
    $caso = casoDesactivado('7761', $admin);

    $this->actingAs($admin)
        ->postJson("/tools/radicar-solicitud/desactivadas/{$caso->codrad}/activar")
        ->assertOk();

    expect(RadicarCaso::find($caso->codrad))->not->toBeNull();

    $evento = TrazabilidadCaso::where('codrad', $caso->codrad)
        ->where('evento', 'activacion')
        ->first();

    expect($evento)->not->toBeNull()
        ->and($evento->nuevo)->toBeNull();
});

test('no se activa una radicación que ya está activa ni una inexistente', function () {
    $admin = User::factory()->create();
    $activa = RadicarCaso::create(['Ndocumento' => '7771', 'estRad' => '1']);

    $this->actingAs($admin)
        ->postJson("/tools/radicar-solicitud/desactivadas/{$activa->codrad}/activar")
        ->assertNotFound();

    $this->actingAs($admin)
        ->postJson('/tools/radicar-solicitud/desactivadas/999999/activar')
        ->assertNotFound();
});

test('el motivo no pasa del largo que la bitácora guarda sin recortar', function () {
    $admin = User::factory()->create();
    $tope = RadicarCasoController::MOTIVO_MAX;

    // Las columnas anterior/nuevo de trazabilidad_caso son varchar(500) y
    // registrarEvento recorta a ese largo. Como al reactivar se limpia
    // desactivado_motivo, la bitácora es el único rastro que queda: si el
    // motivo admitiera más, se perdería la cola. Por eso el tope es el mismo.
    expect($tope)->toBe(500);

    // Desactivar: justo en el tope entra, uno más se rechaza.
    $largo = RadicarCaso::create(['Ndocumento' => '7781', 'estRad' => '1']);
    $this->actingAs($admin)
        ->deleteJson("/tools/radicar-solicitud/{$largo->codrad}", ['motivo' => str_repeat('x', $tope + 1)])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('motivo');
    expect($largo->refresh()->desactivado_en)->toBeNull();

    $this->actingAs($admin)
        ->deleteJson("/tools/radicar-solicitud/{$largo->codrad}", ['motivo' => str_repeat('x', $tope)])
        ->assertOk();

    // El motivo cabe completo en la bitácora, sin recortar.
    expect(TrazabilidadCaso::where('codrad', $largo->codrad)->where('evento', 'desactivacion')->value('nuevo'))
        ->toBe(str_repeat('x', $tope));

    // Activar: mismo tope.
    $caso = casoDesactivado('7782', $admin);
    $this->actingAs($admin)
        ->postJson("/tools/radicar-solicitud/desactivadas/{$caso->codrad}/activar", [
            'motivo' => str_repeat('x', $tope + 1),
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('motivo');

    expect(RadicarCaso::find($caso->codrad))->toBeNull();
});

test('a otros roles no se les muestra que un Super Admin desactivó la radicación', function () {
    $admin = User::factory()->create(['name' => 'Admin', 'Apellido1' => 'Total']);
    rolDePruebaConBotones('Consultor Bajas', [
        'radicar-solicitud-desactivadas' => ['ver' => true, 'editar' => false],
    ]);
    $usuario = User::factory()->create(['rol' => 'Consultor Bajas']);
    $caso = casoDesactivado('7801', $admin, 'Baja hecha por el Super Admin');

    // Lo que hace un Super Admin es invisible para los demás roles, igual que
    // en la grilla "Rad sin Paquetes" y en los informes.
    expect($this->actingAs($usuario)->getJson(URL_DESACTIVADAS)->assertOk()->json('rows.0.desactivadoPor'))
        ->toBe('—');
    expect($this->actingAs($admin)->getJson(URL_DESACTIVADAS)->assertOk()->json('rows.0.desactivadoPor'))
        ->toBe('Admin Total');

    // El aviso de la búsqueda del Historial sigue la misma regla.
    expect($this->actingAs($usuario)
        ->getJson('/tools/radicar-solicitud/buscar-caso?q='.$caso->codrad)
        ->assertOk()->json('desactivado.desactivadoPor'))->toBe('—');

    // Un autor que no es Super Admin sí se nombra.
    $operador = User::factory()->create(['rol' => 'Operador', 'name' => 'Ana', 'Apellido1' => 'Operadora']);
    $otro = casoDesactivado('7802', $operador);

    expect($this->actingAs($usuario)
        ->getJson('/tools/radicar-solicitud/buscar-caso?q='.$otro->codrad)
        ->assertOk()->json('desactivado.desactivadoPor'))->toBe('Ana Operadora');
});

test('una consulta de desactivadas sin sesion responde 401 y no una pagina de login', function () {
    // La vista distingue "sin sesión" de "no hay datos" por este código.
    $this->getJson(URL_DESACTIVADAS)->assertStatus(401);
    $this->postJson('/tools/radicar-solicitud/desactivadas/1/activar')->assertStatus(401);
});
