<?php

use App\Models\EstRadicado;
use App\Models\Permiso;
use App\Models\RadicarCaso;
use App\Models\Role;
use App\Models\TrazabilidadCaso;
use App\Models\User;
use App\Support\Sede;
use Illuminate\Support\Carbon;

// Botón "Seguimiento Radicados": auditoría del tiempo que pasa cada radicación
// en cada estado. No lee ninguna tabla nueva: reconstruye los tramos con los
// cambios de Estado Actual que ya quedaban en la bitácora del caso
// (trazabilidad_caso, campo estRad).

const URL_SEGUIMIENTO = '/tools/radicar-solicitud/seguimiento-radicados';

/** Cambio de Estado Actual en la bitácora, con su fecha y hora exactas. */
function cambioDeEstado(
    RadicarCaso $caso,
    User $autor,
    string $de,
    string $a,
    string $cuando,
): TrazabilidadCaso {
    $traza = TrazabilidadCaso::create([
        'codrad' => $caso->codrad,
        'user_id' => $autor->id,
        'evento' => 'seguimiento',
        'campo' => 'estRad',
        'etiqueta' => 'Estado Actual',
        'anterior' => $de,
        'nuevo' => $a,
    ]);

    $traza->created_at = $cuando;
    $traza->save();

    return $traza;
}

/** Radicación con su fecha de creación fijada, para medir tiempos. */
function casoRadicadoEn(string $documento, int $estadoId, string $cuando): RadicarCaso
{
    $caso = RadicarCaso::create(['Ndocumento' => $documento, 'estRad' => (string) $estadoId]);
    $caso->created_at = $cuando;
    $caso->save();

    return $caso->refresh();
}

/** Rol con la vista principal abierta y el botón de seguimiento asignado. */
function rolConSeguimiento(string $nombre, bool $conBoton = true): Role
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

    if ($conBoton) {
        Permiso::create([
            'role_id' => $rol->id,
            'vista' => 'radicar-solicitud-seguimiento-radicados',
            'ver' => true,
            'crear' => false,
            'editar' => false,
            'borrar' => false,
        ]);
    }

    return $rol;
}

test('la sub-vista va justo debajo de Botón Borrar caso y viene apagada', function () {
    $claves = collect(Permiso::VISTAS)->pluck('key')->values();
    $vista = collect(Permiso::VISTAS)->firstWhere('key', 'radicar-solicitud-seguimiento-radicados');

    expect($claves->search('radicar-solicitud-seguimiento-radicados'))
        ->toBe($claves->search('radicar-solicitud-borrar-caso') + 1)
        ->and($vista['titulo'])->toBe('Botón Seguimiento Radicados')
        ->and($vista['grupo'])->toBe('Radicar Solicitud — Pestañas')
        ->and($vista['acciones'])->toBe(['ver'])
        ->and(Permiso::VISTAS_OPT_IN)->toContain('radicar-solicitud-seguimiento-radicados');
});

test('el botón hay que asignarlo: sin él se niega, incluso al Operador', function () {
    $admin = User::factory()->create();
    $rol = rolConSeguimiento('Auditor Tiempos', conBoton: false);
    $usuario = User::factory()->create(['rol' => 'Auditor Tiempos']);
    $operador = User::factory()->create(['rol' => 'Operador']);

    $this->actingAs($usuario)->getJson(URL_SEGUIMIENTO)->assertForbidden();
    $this->actingAs($operador)->getJson(URL_SEGUIMIENTO)->assertForbidden();

    Permiso::create([
        'role_id' => $rol->id,
        'vista' => 'radicar-solicitud-seguimiento-radicados',
        'ver' => true,
        'crear' => false,
        'editar' => false,
        'borrar' => false,
    ]);

    $this->actingAs($usuario)->getJson(URL_SEGUIMIENTO)->assertOk();

    // El Super Admin no se configura: lo tiene sin fila guardada.
    $this->actingAs($admin)->getJson(URL_SEGUIMIENTO)->assertOk();
});

test('el seguimiento del Gestor de Permisos se guarda y habilita el botón', function () {
    $admin = User::factory()->create();
    $rol = Role::create(['Nombre' => 'Auditor Tiempos', 'Estado' => true]);

    $matriz = collect(Permiso::VISTAS)
        ->mapWithKeys(fn ($v) => [$v['key'] => ['ver' => false, 'crear' => false, 'editar' => false, 'borrar' => false]])
        ->all();
    $matriz['radicar-solicitud'] = ['ver' => true, 'crear' => false, 'editar' => false, 'borrar' => false];
    $matriz['radicar-solicitud-seguimiento-radicados'] = ['ver' => true, 'crear' => false, 'editar' => false, 'borrar' => false];

    $this->actingAs($admin)
        ->post("/tools/gestor-permisos/{$rol->id}", ['permisos' => $matriz])
        ->assertRedirect();

    $this->assertDatabaseHas('permisos', [
        'role_id' => $rol->id,
        'vista' => 'radicar-solicitud-seguimiento-radicados',
        'ver' => true,
    ]);

    $this->actingAs(User::factory()->create(['rol' => 'Auditor Tiempos']))
        ->getJson(URL_SEGUIMIENTO)
        ->assertOk();
});

test('cada cambio de estado trae de dónde venía, a dónde fue, quién y cuánto duró', function () {
    Carbon::setTestNow('2026-03-10 09:00:00');

    $admin = User::factory()->create();
    $operador = User::factory()->create(['rol' => 'Operador', 'name' => 'Ana', 'Apellido1' => 'Gestora', 'apellido2' => null]);
    User::factory()->create(['rol' => 'paciente', 'Numero_D' => '9101', 'name' => 'Pedro', 'Apellido1' => 'Paciente', 'apellido2' => null]);

    $entregado = EstRadicado::create(['Nombre' => 'Entregado a Programacion', 'Estado' => true]);

    // Radicado el 1 a las 08:00, pasó a Cotizado el 2 a las 08:00 (1 día en
    // Recibido) y a Entregado el 4 a las 12:30 (2 días 4 h 30 m en Cotizado).
    $caso = casoRadicadoEn('9101', $entregado->id, '2026-03-01 08:00:00');
    cambioDeEstado($caso, $operador, 'Recibido', 'Cotizado para Autorizacion', '2026-03-02 08:00:00');
    cambioDeEstado($caso, $operador, 'Cotizado para Autorizacion', 'Entregado a Programacion', '2026-03-04 12:30:00');

    $rows = collect($this->actingAs($admin)->getJson(URL_SEGUIMIENTO)->assertOk()->json('rows'));

    // Dos cambios cerrados y el tramo abierto del estado en que está ahora.
    expect($rows)->toHaveCount(3);

    $primero = $rows[0];
    expect($primero['radicado'])->toBe((string) $caso->codrad)
        ->and($primero['paciente'])->toBe('Pedro Paciente')
        ->and($primero['documento'])->toBe('9101')
        ->and($primero['estadoAnterior'])->toBe('Recibido')
        ->and($primero['estadoNuevo'])->toBe('Cotizado para Autorizacion')
        ->and($primero['inicio'])->toBe('2026-03-01 08:00')
        ->and($primero['fechaCambio'])->toBe('2026-03-02 08:00')
        ->and($primero['usuario'])->toBe('Ana Gestora')
        // 24 h en Recibido, contadas desde que se radicó.
        ->and($primero['duracionMinutos'])->toBe(1440)
        ->and($primero['duracion'])->toBe('1 d')
        ->and($primero['enCurso'])->toBeFalse();

    $segundo = $rows[1];
    expect($segundo['estadoAnterior'])->toBe('Cotizado para Autorizacion')
        ->and($segundo['estadoNuevo'])->toBe('Entregado a Programacion')
        ->and($segundo['inicio'])->toBe('2026-03-02 08:00')
        ->and($segundo['fechaCambio'])->toBe('2026-03-04 12:30')
        // 2 d 4 h 30 m = 3150 minutos.
        ->and($segundo['duracionMinutos'])->toBe(3150)
        ->and($segundo['duracion'])->toBe('2 d 4 h');

    // Tramo abierto: desde el último cambio hasta ahora (5 d 20 h 30 m).
    $abierto = $rows[2];
    expect($abierto['enCurso'])->toBeTrue()
        ->and($abierto['estadoAnterior'])->toBe('Entregado a Programacion')
        ->and($abierto['estadoNuevo'])->toBe('—')
        ->and($abierto['fechaCambio'])->toBeNull()
        ->and($abierto['usuario'])->toBe('—')
        ->and($abierto['duracionMinutos'])->toBe(8430);

    Carbon::setTestNow();
});

test('una radicación sin cambios de estado trae su tramo abierto desde que se radicó', function () {
    Carbon::setTestNow('2026-03-03 08:00:00');

    $admin = User::factory()->create();
    $recibido = EstRadicado::create(['Nombre' => 'Recibido', 'Estado' => true]);
    casoRadicadoEn('9111', $recibido->id, '2026-03-01 08:00:00');

    $rows = collect($this->actingAs($admin)->getJson(URL_SEGUIMIENTO)->assertOk()->json('rows'));

    // Son justo las que la auditoría busca: llevan días sin que nadie las mueva.
    expect($rows)->toHaveCount(1);
    expect($rows[0]['enCurso'])->toBeTrue()
        ->and($rows[0]['estadoAnterior'])->toBe('Recibido')
        ->and($rows[0]['duracionMinutos'])->toBe(2880)
        ->and($rows[0]['duracion'])->toBe('2 d');

    Carbon::setTestNow();
});

test('el conteo se detiene en los estados que empiezan por Operado o llevan fallecido', function () {
    Carbon::setTestNow('2026-03-10 09:00:00');

    $admin = User::factory()->create();

    // Tres estados finales y uno que no lo es, para contrastar.
    $operado = EstRadicado::create(['Nombre' => 'Operado Ambulatorio', 'Estado' => true]);
    $operadoQx = EstRadicado::create(['Nombre' => 'OPERADO QX', 'Estado' => true]);
    $fallecido = EstRadicado::create(['Nombre' => 'Paciente Fallecido', 'Estado' => true]);
    $programado = EstRadicado::create(['Nombre' => 'Programado', 'Estado' => true]);

    $terminados = [
        casoRadicadoEn('9121', $operado->id, '2026-03-01 08:00:00'),
        casoRadicadoEn('9122', $operadoQx->id, '2026-03-01 08:00:00'),
        casoRadicadoEn('9123', $fallecido->id, '2026-03-01 08:00:00'),
    ];
    foreach ($terminados as $i => $caso) {
        cambioDeEstado($caso, $admin, 'Programado', $caso->estRad === (string) $fallecido->id
            ? 'Paciente Fallecido'
            : 'Operado', '2026-03-02 08:00:00');
    }

    $enCurso = casoRadicadoEn('9124', $programado->id, '2026-03-01 08:00:00');
    cambioDeEstado($enCurso, $admin, 'Recibido', 'Programado', '2026-03-02 08:00:00');

    $rows = collect($this->actingAs($admin)->getJson(URL_SEGUIMIENTO)->assertOk()->json('rows'));

    // Las tres terminadas traen solo su cambio cerrado: el tiempo que ya pasó
    // sí se cuenta, pero no se sigue acumulando desde el estado final.
    foreach ($terminados as $caso) {
        $suyas = $rows->where('codrad', $caso->codrad);
        expect($suyas)->toHaveCount(1)
            ->and($suyas->first()['enCurso'])->toBeFalse()
            // El tramo cerrado hacia el estado final sí se midió.
            ->and($suyas->first()['duracionMinutos'])->toBe(1440);
    }

    // La que no terminó sí sigue contando.
    $abiertas = $rows->where('codrad', $enCurso->codrad)->where('enCurso', true);
    expect($abiertas)->toHaveCount(1)
        ->and($abiertas->first()['duracionMinutos'])->toBe(11580);

    Carbon::setTestNow();
});

test('un estado que ya no está en el catálogo sale como guion y sigue contando', function () {
    Carbon::setTestNow('2026-03-03 08:00:00');

    $admin = User::factory()->create();
    $borrado = EstRadicado::create(['Nombre' => 'Estado que se borró', 'Estado' => true]);
    $caso = casoRadicadoEn('9171', $borrado->id, '2026-03-01 08:00:00');
    $borrado->delete();

    $rows = collect($this->actingAs($admin)->getJson(URL_SEGUIMIENTO)->assertOk()->json('rows'));

    // No se muestra el número crudo del estado: '—', igual que en la grilla
    // del Historial y en los informes. Y como no tiene nombre no puede ser un
    // estado final, así que el tiempo sigue contando (el proceso no terminó).
    expect($rows)->toHaveCount(1);
    expect($rows[0]['codrad'])->toBe($caso->codrad)
        ->and($rows[0]['estadoAnterior'])->toBe('—')
        ->and($rows[0]['enCurso'])->toBeTrue()
        ->and($rows[0]['duracionMinutos'])->toBe(2880);

    Carbon::setTestNow();
});

test('las radicaciones desactivadas no se auditan', function () {
    $admin = User::factory()->create();
    $recibido = EstRadicado::create(['Nombre' => 'Recibido', 'Estado' => true]);
    $activa = casoRadicadoEn('9131', $recibido->id, '2026-03-01 08:00:00');
    $baja = casoRadicadoEn('9132', $recibido->id, '2026-03-01 08:00:00');

    $baja->desactivar('Radicación repetida', $admin->id);

    $codrads = collect($this->actingAs($admin)->getJson(URL_SEGUIMIENTO)->assertOk()->json('rows'))
        ->pluck('codrad')->unique()->values()->all();

    expect($codrads)->toBe([$activa->codrad]);
});

test('el seguimiento no cruza de sede', function () {
    $admin = User::factory()->create();
    $recibido = EstRadicado::create(['Nombre' => 'Recibido', 'Estado' => true]);

    $deCali = casoRadicadoEn('9141', $recibido->id, '2026-03-01 08:00:00');
    $deCartago = RadicarCaso::withoutGlobalScope('sede')->create([
        'Ndocumento' => '9142',
        'estRad' => (string) $recibido->id,
    ]);
    $deCartago->forceFill(['sede' => Sede::CARTAGO])->save();

    $codrads = collect($this->actingAs($admin)->withSession(['sede' => Sede::CALI])
        ->getJson(URL_SEGUIMIENTO)->assertOk()->json('rows'))
        ->pluck('codrad')->unique()->values()->all();

    expect($codrads)->toBe([$deCali->codrad]);
});

test('a otros roles no se les muestra que un Super Admin cambió el estado', function () {
    $admin = User::factory()->create(['name' => 'Admin', 'Apellido1' => 'Total']);
    rolConSeguimiento('Auditor Tiempos');
    $usuario = User::factory()->create(['rol' => 'Auditor Tiempos']);
    $recibido = EstRadicado::create(['Nombre' => 'Recibido', 'Estado' => true]);

    $caso = casoRadicadoEn('9151', $recibido->id, '2026-03-01 08:00:00');
    cambioDeEstado($caso, $admin, 'Cotizado para Autorizacion', 'Recibido', '2026-03-02 08:00:00');

    $cerrada = fn (User $quien) => collect($this->actingAs($quien)
        ->getJson(URL_SEGUIMIENTO)->assertOk()->json('rows'))
        ->firstWhere('enCurso', false);

    expect($cerrada($usuario)['usuario'])->toBe('—')
        ->and($cerrada($admin)['usuario'])->toBe('Admin Total');
});

test('el período filtra por la fecha en que se radicó, y una fecha mal formada se rechaza', function () {
    $admin = User::factory()->create();
    $recibido = EstRadicado::create(['Nombre' => 'Recibido', 'Estado' => true]);
    $dentro = casoRadicadoEn('9161', $recibido->id, '2026-03-15 08:00:00');
    casoRadicadoEn('9162', $recibido->id, '2026-01-10 08:00:00');

    $codrads = collect($this->actingAs($admin)
        ->getJson(URL_SEGUIMIENTO.'?desde=2026-03-01&hasta=2026-03-31')
        ->assertOk()->json('rows'))->pluck('codrad')->unique()->values()->all();

    expect($codrads)->toBe([$dentro->codrad]);

    $this->actingAs($admin)
        ->getJson(URL_SEGUIMIENTO.'?desde=15-03-2026')
        ->assertUnprocessable()
        ->assertJsonValidationErrors('desde');
});

test('una consulta del seguimiento sin sesion responde 401 y no una pagina de login', function () {
    // La vista distingue "sin sesión" de "no hay datos" por este código.
    $this->getJson(URL_SEGUIMIENTO)->assertStatus(401);
});
