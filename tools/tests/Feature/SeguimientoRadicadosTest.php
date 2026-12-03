<?php

use App\Http\Controllers\RadicarCasoController;
use App\Models\EstRadicado;
use App\Models\Permiso;
use App\Models\RadicarCaso;
use App\Models\Role;
use App\Models\TrazabilidadCaso;
use App\Models\User;
use App\Support\Sede;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia as Assert;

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

test('la vista recibe el permiso con la misma clave que lee el botón', function () {
    // El botón de las seis pestañas se muestra leyendo
    // auth.permisos['radicar-solicitud-seguimiento-radicados'].ver en el TSX.
    // Si esa clave se desalineara del catálogo, el botón desaparecería de
    // todas sin que ninguna prueba de endpoint fallara.
    rolConSeguimiento('Auditor Tiempos');
    $usuario = User::factory()->create(['rol' => 'Auditor Tiempos']);

    $this->actingAs($usuario)
        ->get('/tools/radicar-solicitud')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('auth.permisos.radicar-solicitud-seguimiento-radicados.ver', true)
        );

    // Un rol sin la sub-vista no recibe la fila, así que el botón no se pinta.
    rolConSeguimiento('Sin Tiempos', conBoton: false);

    $this->actingAs(User::factory()->create(['rol' => 'Sin Tiempos']))
        ->get('/tools/radicar-solicitud')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->missing('auth.permisos.radicar-solicitud-seguimiento-radicados')
        );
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

    // Los cambios los hace un Operador: los del Super Admin no se listan.
    $operador = User::factory()->create(['rol' => 'Operador']);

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
        cambioDeEstado($caso, $operador, 'Programado', $caso->estRad === (string) $fallecido->id
            ? 'Paciente Fallecido'
            : 'Operado', '2026-03-02 08:00:00');
    }

    $enCurso = casoRadicadoEn('9124', $programado->id, '2026-03-01 08:00:00');
    cambioDeEstado($enCurso, $operador, 'Recibido', 'Programado', '2026-03-02 08:00:00');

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

test('sacar una radicación de un estado final no vuelve a contabilizar tiempo', function () {
    Carbon::setTestNow('2026-03-10 09:00:00');

    $admin = User::factory()->create();
    // Los cambios los hace un Operador: los del Super Admin no se listan.
    $operador = User::factory()->create(['rol' => 'Operador']);
    $facturado = EstRadicado::create(['Nombre' => 'Facturado', 'Estado' => true]);
    $caso = casoRadicadoEn('9181', $facturado->id, '2026-03-01 08:00:00');

    // Se operó el 2 y alguien lo movió a Facturado el 9: esos 7 días en
    // "Operado" no son espera de ningún área, el proceso ya había terminado.
    cambioDeEstado($caso, $operador, 'Programado', 'Operado Ambulatorio', '2026-03-02 08:00:00');
    cambioDeEstado($caso, $operador, 'Operado Ambulatorio', 'Facturado', '2026-03-09 08:00:00');

    $rows = collect($this->actingAs($admin)->getJson(URL_SEGUIMIENTO)->assertOk()->json('rows'));

    // La espera previa a operarse sí se midió: fue real.
    $hastaOperado = $rows->firstWhere('estadoNuevo', 'Operado Ambulatorio');
    expect($hastaOperado['duracionMinutos'])->toBe(1440);

    // El tramo que ARRANCA en el estado final se ve, pero sin tiempo: el
    // cambio existió y hay que poder auditarlo, pero no infla los promedios.
    $desdeOperado = $rows->firstWhere('estadoAnterior', 'Operado Ambulatorio');
    expect($desdeOperado)->not->toBeNull()
        ->and($desdeOperado['duracionMinutos'])->toBeNull()
        ->and($desdeOperado['duracion'])->toBe('—');

    // Y como ya no está en un estado final, el tramo abierto vuelve a contar
    // desde el último cambio (no desde que se operó).
    $abierto = $rows->firstWhere('enCurso', true);
    expect($abierto['estadoAnterior'])->toBe('Facturado')
        ->and($abierto['duracionMinutos'])->toBe(1500);

    Carbon::setTestNow();
});

test('la regla de cierre no se dispara con un estado que solo contiene Operado', function () {
    Carbon::setTestNow('2026-03-03 08:00:00');

    $admin = User::factory()->create();

    // "No Operado" y "Reoperado" llevan la palabra pero no empiezan por ella:
    // el proceso no terminó, así que el tiempo tiene que seguir contando.
    $noOperado = EstRadicado::create(['Nombre' => 'No Operado', 'Estado' => true]);
    $reoperado = EstRadicado::create(['Nombre' => 'Reoperado', 'Estado' => true]);
    // Con tildes, mayúsculas raras y espacios al principio sí se cierra.
    $conEspacios = EstRadicado::create(['Nombre' => '  OPERADO Cardiovascular', 'Estado' => true]);
    $fallecida = EstRadicado::create(['Nombre' => 'Paciente falleciDA en casa', 'Estado' => true]);

    $sigueContando = [
        casoRadicadoEn('9191', $noOperado->id, '2026-03-01 08:00:00'),
        casoRadicadoEn('9192', $reoperado->id, '2026-03-01 08:00:00'),
    ];
    $cerrados = [
        casoRadicadoEn('9193', $conEspacios->id, '2026-03-01 08:00:00'),
        casoRadicadoEn('9194', $fallecida->id, '2026-03-01 08:00:00'),
    ];

    $rows = collect($this->actingAs($admin)->getJson(URL_SEGUIMIENTO)->assertOk()->json('rows'));

    foreach ($sigueContando as $caso) {
        expect($rows->where('codrad', $caso->codrad)->where('enCurso', true))
            ->toHaveCount(1);
    }

    foreach ($cerrados as $caso) {
        expect($rows->where('codrad', $caso->codrad))->toHaveCount(0);
    }

    Carbon::setTestNow();
});

test('el tiempo se lee en palabras en todas sus formas', function () {
    $metodo = new ReflectionMethod(RadicarCasoController::class, 'duracionLegible');
    $controlador = app(RadicarCasoController::class);
    $texto = fn (?int $m) => $metodo->invoke($controlador, $m);

    // Es el texto que de verdad lee el auditor: ninguna forma puede salir
    // vacía ni perder la unidad.
    expect($texto(null))->toBe('—')
        ->and($texto(0))->toBe('menos de 1 m')
        ->and($texto(1))->toBe('1 m')
        ->and($texto(45))->toBe('45 m')
        ->and($texto(59))->toBe('59 m')
        ->and($texto(60))->toBe('1 h')
        ->and($texto(90))->toBe('1 h 30 m')
        ->and($texto(1439))->toBe('23 h 59 m')
        ->and($texto(1440))->toBe('1 d')
        // Pasado el día los minutos se omiten a propósito: en varios días no
        // aportan y alargan la columna.
        ->and($texto(1441))->toBe('1 d')
        ->and($texto(1500))->toBe('1 d 1 h')
        ->and($texto(2880))->toBe('2 d')
        ->and($texto(10000))->toBe('6 d 22 h');

    // Ninguna sale vacía, que es lo que haría ilegible la auditoría.
    foreach ([0, 1, 59, 60, 61, 1439, 1440, 1441, 1500, 2880, 10000, 100000] as $m) {
        expect(trim($texto($m)))->not->toBe('');
    }
});

test('el servicio y el estado nunca llegan como número a la vista', function () {
    $admin = User::factory()->create();
    $recibido = EstRadicado::create(['Nombre' => 'Recibido', 'Estado' => true]);

    // Servicio que se usó y luego se borró de Gestión Servicios: el código es
    // un entero, así que devolverlo crudo mandaría un número donde la vista
    // espera texto y la rompería al filtrar o al ordenar.
    $caso = RadicarCaso::create([
        'Ndocumento' => '9201',
        'estRad' => (string) $recibido->id,
        'codservicio' => 99999,
    ]);

    $fila = collect($this->actingAs($admin)->getJson(URL_SEGUIMIENTO)->assertOk()->json('rows'))
        ->firstWhere('codrad', $caso->codrad);

    expect($fila['servicio'])->toBe('—')
        ->and($fila['servicio'])->toBeString()
        ->and($fila['estadoAnterior'])->toBeString()
        ->and($fila['especialidad'])->toBeString()
        ->and($fila['documento'])->toBeString()
        ->and($fila['paciente'])->toBeString();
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

test('los cambios de un Super Admin no se listan, para ningún rol', function () {
    Carbon::setTestNow('2026-03-05 08:00:00');

    $admin = User::factory()->create(['name' => 'Admin', 'Apellido1' => 'Total']);
    rolConSeguimiento('Auditor Tiempos');
    $usuario = User::factory()->create(['rol' => 'Auditor Tiempos']);
    $operador = User::factory()->create(['rol' => 'Operador', 'name' => 'Ana', 'Apellido1' => 'Gestora', 'apellido2' => null]);
    $programado = EstRadicado::create(['Nombre' => 'Programado', 'Estado' => true]);

    $caso = casoRadicadoEn('9151', $programado->id, '2026-03-01 08:00:00');
    cambioDeEstado($caso, $operador, 'Recibido', 'Cotizado para Autorizacion', '2026-03-02 08:00:00');
    // El Super Admin lo movió el 3: es un movimiento administrativo.
    cambioDeEstado($caso, $admin, 'Cotizado para Autorizacion', 'Entregado a Programacion', '2026-03-03 08:00:00');
    cambioDeEstado($caso, $operador, 'Entregado a Programacion', 'Programado', '2026-03-04 08:00:00');

    $filas = fn (User $quien) => collect($this->actingAs($quien)
        ->getJson(URL_SEGUIMIENTO)->assertOk()->json('rows'));

    // La regla vale para todos, también para otro Super Admin: la grilla es
    // la misma para cualquier rol.
    foreach ([$usuario, $admin] as $quien) {
        $suyas = $filas($quien);

        // Ninguna fila lleva el nombre del Super Admin ni su cambio.
        $usuarios = $suyas->pluck('usuario')->unique()->values()->all();
        expect($usuarios)->not->toContain('Admin Total')
            ->and($usuarios)->toContain('Ana Gestora')
            ->and($suyas->where('estadoNuevo', 'Entregado a Programacion'))->toHaveCount(0);

        $cerradas = $suyas->where('enCurso', false)->values();
        expect($cerradas)->toHaveCount(2);

        // Primer tramo: Recibido, desde que se radicó hasta el cambio del
        // operador. Un día.
        expect($cerradas[0]['estadoAnterior'])->toBe('Recibido')
            ->and($cerradas[0]['duracionMinutos'])->toBe(1440);

        // El tramo del operador arranca donde lo dejó el Super Admin (el 3), no
        // donde estaba antes (el 2): su fecha se conserva como frontera. Si no,
        // este tramo diría 2 días en vez de 1 y el informe mentiría.
        expect($cerradas[1]['estadoAnterior'])->toBe('Entregado a Programacion')
            ->and($cerradas[1]['inicio'])->toBe('2026-03-03 08:00')
            ->and($cerradas[1]['duracionMinutos'])->toBe(1440);
    }

    Carbon::setTestNow();
});

test('una radicación movida solo por el Super Admin queda sin cambios que mostrar', function () {
    Carbon::setTestNow('2026-03-04 08:00:00');

    $admin = User::factory()->create();
    $entregado = EstRadicado::create(['Nombre' => 'Entregado a Programacion', 'Estado' => true]);
    $caso = casoRadicadoEn('9161', $entregado->id, '2026-03-01 08:00:00');
    cambioDeEstado($caso, $admin, 'Recibido', 'Entregado a Programacion', '2026-03-02 08:00:00');

    $rows = collect($this->actingAs($admin)->getJson(URL_SEGUIMIENTO)->assertOk()->json('rows'));

    // Solo queda el tramo abierto, contado desde el cambio del Super Admin: el
    // tiempo que lleva esperando sí es gestión de un área y se audita.
    expect($rows)->toHaveCount(1);
    expect($rows[0]['enCurso'])->toBeTrue()
        ->and($rows[0]['estadoAnterior'])->toBe('Entregado a Programacion')
        ->and($rows[0]['inicio'])->toBe('2026-03-02 08:00')
        ->and($rows[0]['duracionMinutos'])->toBe(2880);

    Carbon::setTestNow();
});

test('un cambio sin autor no se confunde con uno del Super Admin', function () {
    $admin = User::factory()->create();
    $recibido = EstRadicado::create(['Nombre' => 'Recibido', 'Estado' => true]);
    $caso = casoRadicadoEn('9171', $recibido->id, '2026-03-01 08:00:00');

    // Radicaciones anteriores a la bitácora de usuarios: no se sabe quién las
    // movió, y no saberlo no es lo mismo que haberlo hecho un Super Admin.
    $traza = TrazabilidadCaso::create([
        'codrad' => $caso->codrad,
        'user_id' => null,
        'evento' => 'seguimiento',
        'campo' => 'estRad',
        'etiqueta' => 'Estado Actual',
        'anterior' => 'Cotizado para Autorizacion',
        'nuevo' => 'Recibido',
    ]);
    $traza->created_at = '2026-03-02 08:00:00';
    $traza->save();

    $cerradas = collect($this->actingAs($admin)->getJson(URL_SEGUIMIENTO)->assertOk()->json('rows'))
        ->where('enCurso', false)->values();

    expect($cerradas)->toHaveCount(1)
        ->and($cerradas[0]['usuario'])->toBe('—')
        ->and($cerradas[0]['estadoAnterior'])->toBe('Cotizado para Autorizacion');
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

test('la columna Entrega / Recibido nombra los dos hitos del traslado al servicio', function () {
    // Es lo que permite auditar entregas y recibidas en este modal: la fila
    // del cambio dice qué fue el movimiento, y su fecha, su hora y su autor
    // son los de la misma fila.
    $admin = User::factory()->create();
    $recibido = EstRadicado::create(['Nombre' => 'Recibido', 'Estado' => true]);
    rolConSeguimiento('Gestor Hitos');
    $gestor = User::factory()->create(['rol' => 'Gestor Hitos']);

    $caso = casoRadicadoEn('9170', $recibido->id, '2026-03-01 08:00:00');
    cambioDeEstado($caso, $gestor, 'Cotizado para Autorizacion', 'ENTREGADO AL SERVICIO', '2026-03-02 09:00:00');
    cambioDeEstado($caso, $gestor, 'ENTREGADO AL SERVICIO', 'Recibido por el servicio', '2026-03-03 10:30:00');
    cambioDeEstado($caso, $gestor, 'Recibido por el servicio', 'Autorizado', '2026-03-04 11:00:00');

    $cerradas = collect($this->actingAs($admin)->getJson(URL_SEGUIMIENTO)->assertOk()->json('rows'))
        ->where('enCurso', false)->values();

    expect($cerradas->pluck('hito')->all())->toBe([
        'Entregado al servicio',
        'Recibido por el servicio',
        '—',
    ])
        // El hito va con la fecha y la hora exactas del movimiento que lo hizo
        // y con el usuario que lo hizo.
        ->and($cerradas[1]['fechaCambio'])->toBe('2026-03-03 10:30')
        ->and($cerradas[1]['usuario'])->toContain($gestor->name);
});

test('el tramo abierto no marca hito', function () {
    // El tramo abierto no es un movimiento: nadie ha cambiado nada todavía, así
    // que no sella ninguna fecha. El hito del estado en que está ya salió en la
    // fila del cambio que lo puso ahí.
    $admin = User::factory()->create();
    $recibido = EstRadicado::create(['Nombre' => 'Recibido', 'Estado' => true]);
    rolConSeguimiento('Gestor Abierto');
    $gestor = User::factory()->create(['rol' => 'Gestor Abierto']);

    $caso = casoRadicadoEn('9171', $recibido->id, '2026-03-01 08:00:00');
    cambioDeEstado($caso, $gestor, 'Cotizado para Autorizacion', 'Recibido', '2026-03-02 09:00:00');

    $filas = collect($this->actingAs($admin)->getJson(URL_SEGUIMIENTO)->assertOk()->json('rows'));
    $abierta = $filas->firstWhere('enCurso', true);

    expect($abierta['estadoAnterior'])->toBe('Recibido')
        ->and($abierta['hito'])->toBe('—')
        ->and($filas->firstWhere('enCurso', false)['hito'])->toBe('Recibido por el servicio');
});

test('un estado que no es ni entrega ni recepción no marca hito', function () {
    $admin = User::factory()->create();
    $recibido = EstRadicado::create(['Nombre' => 'Recibido', 'Estado' => true]);
    rolConSeguimiento('Gestor Neutro');
    $gestor = User::factory()->create(['rol' => 'Gestor Neutro']);

    $caso = casoRadicadoEn('9172', $recibido->id, '2026-03-01 08:00:00');
    // "Recibe el servicio" y "Entrega al servicio" no llevan la palabra
    // completa: no sellan fecha, así que tampoco son hitos.
    cambioDeEstado($caso, $gestor, 'Recibe el servicio', 'Entrega al servicio', '2026-03-02 09:00:00');

    $cerradas = collect($this->actingAs($admin)->getJson(URL_SEGUIMIENTO)->assertOk()->json('rows'))
        ->where('enCurso', false)->values();

    expect($cerradas)->toHaveCount(1)
        ->and($cerradas[0]['hito'])->toBe('—');
});

test('cada tramo lleva OB TFX y Observaciones CCX de la radicación, para el Excel', function () {
    // El Excel de esta grilla se audita junto al de CONSULTAS: lleva las dos
    // observaciones acumuladas del caso. Son del caso y no del tramo, así que
    // se repiten en todos los tramos de la misma radicación.
    $admin = User::factory()->create();
    $recibido = EstRadicado::create(['Nombre' => 'Recibido', 'Estado' => true]);
    $entregado = EstRadicado::create(['Nombre' => 'Entregado al servicio', 'Estado' => true]);
    rolConSeguimiento('Gestor Observaciones');
    $gestor = User::factory()->create(['rol' => 'Gestor Observaciones']);

    $caso = casoRadicadoEn('9181', $recibido->id, '2026-03-01 08:00:00');
    $caso->update([
        'ObservacionTFX' => 'Paciente llamado dos veces',
        'ObservacionCCX' => 'Contratación autorizó el paquete',
    ]);
    cambioDeEstado($caso, $gestor, 'Recibido', 'Entregado al servicio', '2026-03-02 09:00:00');

    $filas = collect($this->actingAs($admin)->getJson(URL_SEGUIMIENTO)->assertOk()->json('rows'))
        ->where('codrad', $caso->codrad);

    expect($filas)->toHaveCount(2);
    $filas->each(function ($fila) {
        expect($fila['observacionTfx'])->toBe('Paciente llamado dos veces')
            ->and($fila['observacionCcxCaso'])->toBe('Contratación autorizó el paquete');
    });
});

test('una radicación sin observaciones las trae vacías y no rompe el Excel', function () {
    $admin = User::factory()->create();
    $recibido = EstRadicado::create(['Nombre' => 'Recibido', 'Estado' => true]);
    $caso = casoRadicadoEn('9182', $recibido->id, '2026-03-01 08:00:00');

    $fila = collect($this->actingAs($admin)->getJson(URL_SEGUIMIENTO)->assertOk()->json('rows'))
        ->firstWhere('codrad', $caso->codrad);

    expect($fila)->toHaveKeys(['observacionTfx', 'observacionCcxCaso'])
        ->and($fila['observacionTfx'])->toBeNull()
        ->and($fila['observacionCcxCaso'])->toBeNull();
});
