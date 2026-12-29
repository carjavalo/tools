<?php

use App\Models\Convenio;
use App\Models\CotizacionCaso;
use App\Models\Cups;
use App\Models\Eps;
use App\Models\EstRadicado;
use App\Models\Permiso;
use App\Models\ProgramacionCaso;
use App\Models\RadicarCaso;
use App\Models\Role;
use App\Models\Serasignado;
use App\Models\User;
use App\Support\Sede;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;

// Radicaciones por sede. La opción por la que se ingresa (Programación de
// Cirugía Sede Cali o Sede Cartago) define la sede activa de la sesión: lo
// radicado queda en ella y solo se ven sus radicaciones. Qué sedes tiene cada
// rol se configura en el Gestor de Permisos; sin configurar, solo Cali.

/** Radicación puesta directamente en una sede, sin pasar por la sesión. */
function casoEnSede(string $sede, array $datos = []): RadicarCaso
{
    return RadicarCaso::withoutGlobalScope('sede')
        ->forceCreate(array_merge(['estRad' => '1'], $datos, ['sede' => $sede]));
}

/** Usuario de un rol con las sedes dadas guardadas en el Gestor de Permisos. */
function usuarioConSedes(string $rol, array $sedes): User
{
    $role = Role::firstOrCreate(['Nombre' => $rol], ['Estado' => true]);

    foreach ($sedes as $sede) {
        DB::table('role_sedes')->insert([
            'role_id' => $role->id,
            'sede' => $sede,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    return User::factory()->create(['rol' => $rol]);
}

/**
 * Datos válidos de una Nueva Radicación, con sus catálogos creados. El
 * servicio asignado se crea activo en la sede dada, que debe ser la de la
 * sesión para que la radicación lo acepte.
 */
function payloadRadicacion(string $documento, string $sede = Sede::CALI): array
{
    $servicio = Serasignado::withoutGlobalScope('sede')
        ->forceCreate(['nombre' => 'Servicio '.$documento, 'estado' => true, 'sede' => $sede]);
    $medico = User::factory()->create(['rol' => 'Medico']);
    User::factory()->create(['rol' => 'paciente', 'Numero_D' => $documento]);
    Eps::firstOrCreate(['nit_empresa' => '900100'], ['Nombre' => 'EPS Prueba', 'Estado' => true]);
    $convenio = Convenio::firstOrCreate(['nit_Convenio' => 'CONV-1'], [
        'nombre' => 'Convenio Prueba',
        'regimen' => 'Contributivo',
        'tarifa' => 'SOAT',
        'nit_empresa' => '900100',
    ]);
    $cups = Cups::create(['Nombre' => 'Procedimiento Uno', 'Estado' => true]);

    return [
        'codservicio' => $servicio->codigo,
        'Codesp' => '01',
        'codMed' => (string) $medico->id,
        'Ndocumento' => $documento,
        'convenio' => $convenio->nit_Convenio,
        'copago' => false,
        'estRad' => '1',
        'fentregapro' => '2026-09-10',
        'fecAutorizacion' => '2026-09-01',
        'fechavenautorizacion' => '2026-12-01',
        'ObservacionTFX' => 'Observación TFX',
        'ObservacionCCX' => 'Observación CCX',
        'procedimientos' => [
            ['cusv_id' => $cups->id, 'N_Autorizacion' => 'AUT-1'],
        ],
    ];
}

test('lo radicado queda en la sede por la que se ingreso', function () {
    $this->actingAs(User::factory()->create())
        ->withSession(['sede' => Sede::CARTAGO])
        ->post('/tools/radicar-solicitud', payloadRadicacion('7001', Sede::CARTAGO))
        ->assertRedirect(route('tools.radicar-solicitud'))
        ->assertSessionHas('success', fn (string $mensaje) => str_contains($mensaje, 'Sede Cartago'));

    $this->assertDatabaseHas('RadicarCaso', ['Ndocumento' => '7001', 'sede' => Sede::CARTAGO]);
});

test('la sede no se puede escoger desde la peticion', function () {
    // Manda la sede de la sesión: si la petición pudiera escogerla, se
    // radicaría en una sede a la que el rol no entra.
    $this->actingAs(User::factory()->create())
        ->withSession(['sede' => Sede::CALI])
        ->post('/tools/radicar-solicitud', [...payloadRadicacion('7002'), 'sede' => Sede::CARTAGO])
        ->assertRedirect(route('tools.radicar-solicitud'));

    $this->assertDatabaseHas('RadicarCaso', ['Ndocumento' => '7002', 'sede' => Sede::CALI]);
});

test('cada sede solo ve sus radicaciones en la grilla y en la busqueda', function () {
    $admin = User::factory()->create();
    $cali = casoEnSede(Sede::CALI, ['Ndocumento' => '8001']);
    $cartago = casoEnSede(Sede::CARTAGO, ['Ndocumento' => '8002']);

    $this->actingAs($admin)->withSession(['sede' => Sede::CALI])
        ->get('/tools/radicar-solicitud')
        ->assertInertia(fn (Assert $page) => $page
            ->has('casosLista', 1)
            ->where('casosLista.0.codrad', $cali->codrad)
            ->where('auth.sede.clave', Sede::CALI)
        );

    $this->getJson("/tools/radicar-solicitud/buscar-caso?q={$cartago->codrad}")
        ->assertJson(['found' => false]);
    $this->getJson('/tools/radicar-solicitud/buscar-caso?q=8002')
        ->assertJson(['found' => false]);
    $this->getJson("/tools/radicar-solicitud/buscar-caso?q={$cali->codrad}")
        ->assertJson(['found' => true]);

    $this->actingAs($admin)->withSession(['sede' => Sede::CARTAGO])
        ->getJson("/tools/radicar-solicitud/buscar-caso?q={$cali->codrad}")
        ->assertJson(['found' => false]);
    $this->getJson("/tools/radicar-solicitud/buscar-caso?q={$cartago->codrad}")
        ->assertJson(['found' => true]);
});

test('el informe solo trae radicaciones de la sede activa', function () {
    $admin = User::factory()->create();
    $cali = casoEnSede(Sede::CALI, ['Ndocumento' => '8101']);
    casoEnSede(Sede::CARTAGO, ['Ndocumento' => '8102']);

    $rows = $this->actingAs($admin)->withSession(['sede' => Sede::CALI])
        ->getJson('/tools/radicar-solicitud/informe')
        ->assertOk()
        ->json('rows');

    expect(collect($rows)->pluck('codrad')->unique()->values()->all())->toBe([$cali->codrad]);
});

test('una radicacion de la otra sede no se alcanza por su url', function () {
    $admin = User::factory()->create();
    $cartago = casoEnSede(Sede::CARTAGO, ['Ndocumento' => '8201']);

    $this->actingAs($admin)->withSession(['sede' => Sede::CALI]);

    $this->putJson("/tools/radicar-solicitud/{$cartago->codrad}", [])->assertNotFound();
    $this->postJson("/tools/radicar-solicitud/{$cartago->codrad}/seguimiento", [])->assertNotFound();
    $this->deleteJson("/tools/radicar-solicitud/{$cartago->codrad}")->assertNotFound();

    expect(RadicarCaso::withoutGlobalScope('sede')->find($cartago->codrad))->not->toBeNull();

    // Desde su propia sede sí se alcanza. El botón desactiva, no borra, así
    // que exige el motivo.
    $this->actingAs($admin)->withSession(['sede' => Sede::CARTAGO])
        ->deleteJson("/tools/radicar-solicitud/{$cartago->codrad}", [
            'motivo' => 'Prueba de alcance por sede',
        ])
        ->assertOk();
});

test('el modal de desactivadas y el boton Activar tampoco cruzan de sede', function () {
    // Son las dos únicas consultas que quitan el alcance global 'activo', así
    // que son las que más fácil se llevarían por delante el de sede.
    $admin = User::factory()->create();
    $deCartago = casoEnSede(Sede::CARTAGO, ['Ndocumento' => '8301']);
    $deCali = casoEnSede(Sede::CALI, ['Ndocumento' => '8302']);

    foreach ([$deCartago, $deCali] as $caso) {
        $caso->desactivar('Baja de prueba', $admin->id);
    }

    // Desde Cali solo se ve la baja de Cali.
    $filas = $this->actingAs($admin)->withSession(['sede' => Sede::CALI])
        ->getJson('/tools/radicar-solicitud/desactivadas')
        ->assertOk()->json('rows');

    expect(collect($filas)->pluck('codrad')->all())->toBe([$deCali->codrad]);

    // Y no se reactiva la de la otra sede, ni por su URL.
    $this->actingAs($admin)->withSession(['sede' => Sede::CALI])
        ->postJson("/tools/radicar-solicitud/desactivadas/{$deCartago->codrad}/activar")
        ->assertNotFound();

    expect(RadicarCaso::withoutGlobalScope('sede')->withoutGlobalScope('activo')
        ->find($deCartago->codrad)->desactivado_en)->not->toBeNull();

    // Desde Cartago sí.
    $this->actingAs($admin)->withSession(['sede' => Sede::CARTAGO])
        ->postJson("/tools/radicar-solicitud/desactivadas/{$deCartago->codrad}/activar")
        ->assertOk();

    expect(RadicarCaso::withoutGlobalScope('sede')->find($deCartago->codrad)->desactivado_en)
        ->toBeNull();
});

test('ver programados y sus botones solo alcanzan la sede activa', function () {
    $admin = User::factory()->create();
    $progCali = ProgramacionCaso::create(['codrad' => casoEnSede(Sede::CALI)->codrad]);
    $progCartago = ProgramacionCaso::create(['codrad' => casoEnSede(Sede::CARTAGO)->codrad]);

    $rows = $this->actingAs($admin)->withSession(['sede' => Sede::CALI])
        ->getJson('/tools/radicar-solicitud/programados')
        ->assertOk()
        ->json('rows');

    expect(collect($rows)->pluck('id')->all())->toBe([$progCali->id]);

    $this->putJson("/tools/radicar-solicitud/programacion/{$progCartago->id}", [])->assertNotFound();
    $this->deleteJson("/tools/radicar-solicitud/programacion/{$progCartago->id}")->assertNotFound();

    expect(ProgramacionCaso::withoutGlobalScope('sede')->find($progCartago->id))->not->toBeNull();
});

test('el pdf de una cotizacion solo se abre desde la sede de su radicacion', function () {
    Storage::fake(config('filesystems.default'));
    Storage::disk(config('filesystems.default'))->put('cotizaciones/cartago.pdf', '%PDF-1.4');

    $admin = User::factory()->create();
    $cotizacion = CotizacionCaso::create([
        'codrad' => casoEnSede(Sede::CARTAGO)->codrad,
        'tercero' => 'Proveedor',
        'fecha_cotizacion' => '2026-09-01',
        'valor' => 1000,
        'adjunto' => 'cotizaciones/cartago.pdf',
    ]);

    $this->actingAs($admin)->withSession(['sede' => Sede::CALI])
        ->get("/tools/radicar-solicitud/cotizacion/{$cotizacion->id}/adjunto")
        ->assertNotFound();

    $this->actingAs($admin)->withSession(['sede' => Sede::CARTAGO])
        ->get("/tools/radicar-solicitud/cotizacion/{$cotizacion->id}/adjunto")
        ->assertOk();
});

test('con S3 el pdf de una cotizacion se abre en la URL del bucket solo desde su sede', function () {
    config(['filesystems.default' => 's3', 'filesystems.disks.s3.url' => null]);
    Storage::fake('s3');
    config(['filesystems.disks.s3.driver' => 's3']);
    Storage::disk('s3')->buildTemporaryUrlsUsing(
        fn ($ruta) => "https://bucket-prueba.s3.amazonaws.com/{$ruta}?X-Amz-Signature=abc"
    );
    Storage::disk('s3')->put('cotizaciones/cartago.pdf', '%PDF-1.4');

    $admin = User::factory()->create();
    $cotizacion = CotizacionCaso::create([
        'codrad' => casoEnSede(Sede::CARTAGO)->codrad,
        'tercero' => 'Proveedor',
        'fecha_cotizacion' => '2026-09-01',
        'valor' => 1000,
        'adjunto' => 'cotizaciones/cartago.pdf',
    ]);
    $url = "/tools/radicar-solicitud/cotizacion/{$cotizacion->id}/adjunto";

    $this->actingAs($admin)->withSession(['sede' => Sede::CALI])
        ->get($url, ['Accept' => 'text/html'])
        ->assertNotFound();

    $this->actingAs($admin)->withSession(['sede' => Sede::CARTAGO])
        ->get($url, ['Accept' => 'text/html'])
        ->assertRedirect('https://bucket-prueba.s3.amazonaws.com/cotizaciones/cartago.pdf?X-Amz-Signature=abc');

    $this->get($url, ['Accept' => '*/*'])->assertOk();
});

test('cambiar la cedula de un paciente repunta sus radicaciones de las dos sedes', function () {
    // El paciente es de ambas sedes: editarlo desde Cali no puede dejar
    // huérfanas sus radicaciones de Cartago.
    Role::firstOrCreate(['Nombre' => 'paciente'], ['Estado' => true]);
    $admin = User::factory()->create();
    $paciente = User::factory()->create(['rol' => 'paciente', 'Numero_D' => '9001']);
    $cali = casoEnSede(Sede::CALI, ['Ndocumento' => '9001']);
    $cartago = casoEnSede(Sede::CARTAGO, ['Ndocumento' => '9001']);

    $this->actingAs($admin)->withSession(['sede' => Sede::CALI])
        ->putJson("/tools/radicar-solicitud/paciente/{$paciente->id}", [
            'name' => $paciente->name,
            'rol' => 'paciente',
            'email' => $paciente->email,
            'Numero_D' => '9002',
        ])
        ->assertOk();

    expect(RadicarCaso::withoutGlobalScope('sede')->find($cali->codrad)->Ndocumento)->toBe('9002')
        ->and(RadicarCaso::withoutGlobalScope('sede')->find($cartago->codrad)->Ndocumento)->toBe('9002');
});

test('un rol sin configurar solo ingresa por la sede cali', function () {
    $user = usuarioConSedes('Gestor Radicación', []);

    $this->from('/tools/programacion-cirugia-cartago')
        ->post('/tools/programacion-cirugia-cartago', [
            'email' => $user->email,
            'password' => 'password',
        ])
        ->assertRedirect('/tools/programacion-cirugia-cartago')
        ->assertSessionHasErrors(['email' => 'Tu rol no tiene acceso a la Sede Cartago. Ingresa por la opción Programación de Cirugía Sede Cali.']);

    $this->assertGuest();

    $this->post(route('login.store'), [
        'email' => $user->email,
        'password' => 'password',
    ])->assertRedirect(route('dashboard', absolute: false));

    $this->assertAuthenticatedAs($user);
    expect(session('sede'))->toBe(Sede::CALI);
});

test('un rol con cartago habilitada ingresa por cartago y trabaja en esa sede', function () {
    $user = usuarioConSedes('Gestor Cartago', [Sede::CARTAGO]);

    $this->post('/tools/programacion-cirugia-cartago', [
        'email' => $user->email,
        'password' => 'password',
    ])->assertRedirect(route('dashboard', absolute: false));

    $this->assertAuthenticatedAs($user);
    expect(session('sede'))->toBe(Sede::CARTAGO);

    $this->get('/dashboard')
        ->assertInertia(fn (Assert $page) => $page
            ->where('auth.sede.clave', Sede::CARTAGO)
            ->where('auth.sede.nombre', 'Sede Cartago')
        );
});

test('un rol solo de cartago no ingresa por el login de cali', function () {
    $user = usuarioConSedes('Gestor Cartago', [Sede::CARTAGO]);

    $this->from(route('login'))
        ->post(route('login.store'), [
            'email' => $user->email,
            'password' => 'password',
        ])
        ->assertSessionHasErrors(['email' => 'Tu rol no tiene acceso a la Sede Cali. Ingresa por la opción Programación de Cirugía Sede Cartago.']);

    $this->assertGuest();
});

test('con sesion, entrar por la otra opcion cambia de sede si el rol la tiene', function () {
    $user = usuarioConSedes('Gestor Ambas', [Sede::CALI, Sede::CARTAGO]);

    $this->actingAs($user)->withSession(['sede' => Sede::CALI])
        ->get('/tools/programacion-cirugia-cartago')
        ->assertRedirect(route('dashboard'))
        ->assertSessionHas('success', 'Ahora trabajas en la Sede Cartago.');

    expect(session('sede'))->toBe(Sede::CARTAGO);

    $this->get('/tools/programacion-cirugia-cali')->assertRedirect(route('dashboard'));

    expect(session('sede'))->toBe(Sede::CALI);
});

test('con sesion, la opcion de una sede que el rol no tiene no cambia de sede', function () {
    $user = usuarioConSedes('Gestor Radicación', []);

    $this->actingAs($user)->withSession(['sede' => Sede::CALI])
        ->get('/tools/programacion-cirugia-cartago')
        ->assertRedirect(route('dashboard'))
        ->assertSessionHas('error');

    expect(session('sede'))->toBe(Sede::CALI);
});

test('sin sesion, la opcion de cali lleva al login', function () {
    $this->get('/tools/programacion-cirugia-cali')->assertRedirect(route('login'));
});

test('una sesion sin sede toma la primera que el rol tenga', function () {
    // Pasa con las sesiones abiertas antes de existir las sedes o restauradas
    // por "Recordarme": no traen sede.
    $user = usuarioConSedes('Gestor Cartago', [Sede::CARTAGO]);

    $this->actingAs($user)->get('/dashboard')
        ->assertInertia(fn (Assert $page) => $page->where('auth.sede.clave', Sede::CARTAGO));

    expect(session('sede'))->toBe(Sede::CARTAGO);
});

test('pacientes, medicos y el super admin son de las dos sedes', function () {
    $ambas = [Sede::CALI, Sede::CARTAGO];

    expect(Sede::permitidasPara(User::factory()->make(['rol' => 'paciente'])))->toBe($ambas)
        ->and(Sede::permitidasPara(User::factory()->make(['rol' => 'Medico'])))->toBe($ambas)
        ->and(Sede::permitidasPara(User::factory()->make(['rol' => 'Super Admin'])))->toBe($ambas)
        ->and(Sede::permitidasPara(User::factory()->make(['rol' => 'Rol Sin Configurar'])))->toBe([Sede::CALI]);
});

test('el gestor de permisos guarda las sedes del rol', function () {
    $admin = User::factory()->create();
    $role = Role::firstOrCreate(['Nombre' => 'Gestor Radicación'], ['Estado' => true]);
    $permisos = ['programacion-cirugia' => ['ver' => true, 'crear' => false, 'editar' => false, 'borrar' => false]];

    $this->actingAs($admin)
        ->get("/tools/gestor-permisos?role={$role->id}")
        ->assertInertia(fn (Assert $page) => $page
            ->where('sedesRol', [Sede::CALI])
            ->where('sedesFijas', false)
        );

    $this->post("/tools/gestor-permisos/{$role->id}", [
        'permisos' => $permisos,
        'sedes' => [Sede::CALI, Sede::CARTAGO],
    ])->assertRedirect(route('tools.gestor-permisos', ['role' => $role->id]));

    expect(Sede::delRol($role))->toBe([Sede::CALI, Sede::CARTAGO]);

    // Sin ninguna sede el rol no podría ingresar: no se guarda.
    $this->post("/tools/gestor-permisos/{$role->id}", [
        'permisos' => $permisos,
        'sedes' => [],
    ])->assertSessionHasErrors(['sedes']);

    expect(Sede::delRol($role))->toBe([Sede::CALI, Sede::CARTAGO]);
});

test('el gestor de permisos no configura sedes para medicos', function () {
    $admin = User::factory()->create();
    $medico = Role::firstOrCreate(['Nombre' => 'Medico'], ['Estado' => true]);

    $this->actingAs($admin)
        ->get("/tools/gestor-permisos?role={$medico->id}")
        ->assertInertia(fn (Assert $page) => $page
            ->where('sedesRol', [Sede::CALI, Sede::CARTAGO])
            ->where('sedesFijas', true)
        );
});

test('la radicacion guarda el servicio asignado', function () {
    $datos = payloadRadicacion('7101');

    $this->actingAs(User::factory()->create())
        ->withSession(['sede' => Sede::CALI])
        ->post('/tools/radicar-solicitud', $datos)
        ->assertRedirect(route('tools.radicar-solicitud'));

    $this->assertDatabaseHas('RadicarCaso', ['Ndocumento' => '7101', 'codservicio' => $datos['codservicio']]);
});

test('el servicio asignado es obligatorio', function () {
    $datos = payloadRadicacion('7102');
    unset($datos['codservicio']);

    $this->actingAs(User::factory()->create())
        ->withSession(['sede' => Sede::CALI])
        ->from('/tools/radicar-solicitud')
        ->post('/tools/radicar-solicitud', $datos)
        ->assertSessionHasErrors(['codservicio']);

    $this->assertDatabaseMissing('RadicarCaso', ['Ndocumento' => '7102']);
});

test('no se radica con un servicio de la otra sede ni con uno inactivo', function () {
    // Servicio de Cartago, radicando desde Cali.
    $this->actingAs(User::factory()->create())
        ->withSession(['sede' => Sede::CALI])
        ->from('/tools/radicar-solicitud')
        ->post('/tools/radicar-solicitud', payloadRadicacion('7103', Sede::CARTAGO))
        ->assertSessionHasErrors(['codservicio']);

    // Servicio de Cali, pero desactivado.
    $datos = payloadRadicacion('7104');
    Serasignado::withoutGlobalScope('sede')->whereKey($datos['codservicio'])->update(['estado' => false]);

    $this->actingAs(User::factory()->create())
        ->withSession(['sede' => Sede::CALI])
        ->from('/tools/radicar-solicitud')
        ->post('/tools/radicar-solicitud', $datos)
        ->assertSessionHasErrors(['codservicio']);

    $this->assertDatabaseMissing('RadicarCaso', ['Ndocumento' => '7103']);
    $this->assertDatabaseMissing('RadicarCaso', ['Ndocumento' => '7104']);
});

test('nueva radicacion ofrece solo los servicios activos de la sede activa', function () {
    $admin = User::factory()->create();
    Serasignado::withoutGlobalScope('sede')->forceCreate(['nombre' => 'Cali activo', 'estado' => true, 'sede' => Sede::CALI]);
    Serasignado::withoutGlobalScope('sede')->forceCreate(['nombre' => 'Cali inactivo', 'estado' => false, 'sede' => Sede::CALI]);
    Serasignado::withoutGlobalScope('sede')->forceCreate(['nombre' => 'Cartago activo', 'estado' => true, 'sede' => Sede::CARTAGO]);

    $this->actingAs($admin)->withSession(['sede' => Sede::CALI])
        ->get('/tools/radicar-solicitud')
        ->assertInertia(fn (Assert $page) => $page
            ->has('servicios', 1)
            ->where('servicios.0.nombre', 'Cali activo')
        );

    $this->actingAs($admin)->withSession(['sede' => Sede::CARTAGO])
        ->get('/tools/radicar-solicitud')
        ->assertInertia(fn (Assert $page) => $page
            ->has('servicios', 1)
            ->where('servicios.0.nombre', 'Cartago activo')
        );
});

test('la pestaña Radicado Hospitalario va despues de Informes y viene apagada', function () {
    $claves = collect(Permiso::VISTAS)->pluck('key')->values();

    expect($claves->search('radicar-solicitud-hospitalario'))
        ->toBe($claves->search('radicar-solicitud-informes') + 1)
        ->and(Permiso::VISTAS_OPT_IN)->toContain('radicar-solicitud-hospitalario');
});

test('radicar desde Radicado Hospitalario exige que la pestaña este asignada', function () {
    $role = Role::create(['Nombre' => 'Radicador Hosp', 'Estado' => true]);
    $usuario = User::factory()->create(['rol' => 'Radicador Hosp']);
    Permiso::create(['role_id' => $role->id, 'vista' => 'radicar-solicitud', 'ver' => true, 'crear' => true]);

    // Sin asignar: se rechaza, aunque Nueva Radicación sí esté permitida.
    $this->actingAs($usuario)->withSession(['sede' => Sede::CALI])
        ->post('/tools/radicar-solicitud', [...payloadRadicacion('7201'), 'pestana' => 'hospitalario'])
        ->assertRedirect(route('dashboard'));
    $this->assertDatabaseMissing('RadicarCaso', ['Ndocumento' => '7201']);

    // Desde Nueva Radicación el mismo rol sí radica.
    $this->actingAs($usuario)->withSession(['sede' => Sede::CALI])
        ->post('/tools/radicar-solicitud', [...payloadRadicacion('7202'), 'pestana' => 'nueva'])
        ->assertRedirect(route('tools.radicar-solicitud'));
    $this->assertDatabaseHas('RadicarCaso', ['Ndocumento' => '7202']);

    // Asignada: radica igual que Nueva Radicación.
    Permiso::create(['role_id' => $role->id, 'vista' => 'radicar-solicitud-hospitalario', 'ver' => true]);
    $this->actingAs($usuario)->withSession(['sede' => Sede::CALI])
        ->post('/tools/radicar-solicitud', [...payloadRadicacion('7203'), 'pestana' => 'hospitalario'])
        ->assertRedirect(route('tools.radicar-solicitud'));
    $this->assertDatabaseHas('RadicarCaso', ['Ndocumento' => '7203', 'sede' => Sede::CALI]);
});

test('Radicado Hospitalario funciona aunque Nueva Radicacion este apagada', function () {
    $role = Role::create(['Nombre' => 'Solo Hosp', 'Estado' => true]);
    $usuario = User::factory()->create(['rol' => 'Solo Hosp']);
    Permiso::create(['role_id' => $role->id, 'vista' => 'radicar-solicitud', 'ver' => true, 'crear' => true]);
    Permiso::create(['role_id' => $role->id, 'vista' => 'radicar-solicitud-nueva', 'ver' => false]);
    Permiso::create(['role_id' => $role->id, 'vista' => 'radicar-solicitud-hospitalario', 'ver' => true]);

    $this->actingAs($usuario)->withSession(['sede' => Sede::CALI])
        ->post('/tools/radicar-solicitud', [...payloadRadicacion('7204'), 'pestana' => 'hospitalario'])
        ->assertRedirect(route('tools.radicar-solicitud'));

    $this->assertDatabaseHas('RadicarCaso', ['Ndocumento' => '7204']);
});

test('Nueva Radicacion crea ambulatorias y Radicado Hospitalario crea hospitalarias', function () {
    $admin = User::factory()->create();

    $this->actingAs($admin)->withSession(['sede' => Sede::CARTAGO])
        ->post('/tools/radicar-solicitud', [...payloadRadicacion('7301', Sede::CARTAGO), 'pestana' => 'nueva'])
        ->assertRedirect(route('tools.radicar-solicitud'));
    $this->actingAs($admin)->withSession(['sede' => Sede::CARTAGO])
        ->post('/tools/radicar-solicitud', [...payloadRadicacion('7302', Sede::CARTAGO), 'pestana' => 'hospitalario'])
        ->assertRedirect(route('tools.radicar-solicitud'))
        ->assertSessionHas('success', fn (string $m) => str_contains($m, 'ámbito Hospitalario'));
    // El ámbito no se puede mandar directamente en la petición.
    $this->actingAs($admin)->withSession(['sede' => Sede::CARTAGO])
        ->post('/tools/radicar-solicitud', [...payloadRadicacion('7303', Sede::CARTAGO), 'ambito' => 'hospitalario'])
        ->assertRedirect(route('tools.radicar-solicitud'));

    $this->assertDatabaseHas('RadicarCaso', ['Ndocumento' => '7301', 'ambito' => 'ambulatorio', 'sede' => Sede::CARTAGO]);
    $this->assertDatabaseHas('RadicarCaso', ['Ndocumento' => '7302', 'ambito' => 'hospitalario', 'sede' => Sede::CARTAGO]);
    $this->assertDatabaseHas('RadicarCaso', ['Ndocumento' => '7303', 'ambito' => 'ambulatorio']);
});

test('Radicado Hospitalario numera con H y no exige servicio, fechas ni procedimientos', function () {
    // La pestaña hospitalaria ya no pide Servicio Asignado, Fecha Autorización,
    // Fecha Vencimiento Autorización ni el bloque de procedimientos.
    $sinOpcionales = fn (string $doc) => collect(payloadRadicacion($doc, Sede::CALI))
        ->except(['codservicio', 'fecAutorizacion', 'fechavenautorizacion', 'procedimientos'])
        ->merge(['pestana' => 'hospitalario'])
        ->all();

    $this->actingAs(User::factory()->create())->withSession(['sede' => Sede::CALI])
        ->post('/tools/radicar-solicitud', $sinOpcionales('7501'))
        ->assertRedirect(route('tools.radicar-solicitud'))
        ->assertSessionHas('success', fn (string $m) => str_contains($m, 'Caso N° 1H'));

    $caso = RadicarCaso::withoutGlobalScope('sede')->where('Ndocumento', '7501')->firstOrFail();
    expect($caso->ambito)->toBe('hospitalario')
        ->and((int) $caso->consec_hosp)->toBe(1)
        // No hay servicio CONTRATACION en esta sede: queda sin servicio.
        ->and($caso->codservicio)->toBeNull()
        ->and($caso->fecAutorizacion)->toBeNull()
        ->and($caso->fechavenautorizacion)->toBeNull();

    // El consecutivo hospitalario sigue: el segundo es 2H.
    $this->actingAs(User::factory()->create())->withSession(['sede' => Sede::CALI])
        ->post('/tools/radicar-solicitud', $sinOpcionales('7502'))
        ->assertSessionHas('success', fn (string $m) => str_contains($m, 'Caso N° 2H'));

    expect((int) RadicarCaso::withoutGlobalScope('sede')->where('Ndocumento', '7502')->value('consec_hosp'))->toBe(2);
});

test('el consecutivo hospitalario no se reutiliza al desactivar la última', function () {
    $admin = User::factory()->create();
    $hospitalaria = fn (string $doc) => collect(payloadRadicacion($doc, Sede::CALI))
        ->except(['codservicio', 'fecAutorizacion', 'fechavenautorizacion', 'procedimientos'])
        ->merge(['pestana' => 'hospitalario'])
        ->all();
    $radicar = fn (string $doc) => $this->actingAs($admin)->withSession(['sede' => Sede::CALI])
        ->post('/tools/radicar-solicitud', $hospitalaria($doc));
    $consecutivoDe = fn (string $doc) => (int) RadicarCaso::withoutGlobalScope('sede')
        ->withoutGlobalScope('activo')->where('Ndocumento', $doc)->value('consec_hosp');

    $radicar('7601')->assertSessionHas('success', fn (string $m) => str_contains($m, 'Caso N° 1H'));
    $radicar('7602')->assertSessionHas('success', fn (string $m) => str_contains($m, 'Caso N° 2H'));

    $segunda = RadicarCaso::withoutGlobalScope('sede')->where('Ndocumento', '7602')->firstOrFail();

    // Se desactiva justo la del consecutivo más alto.
    $this->actingAs($admin)->withSession(['sede' => Sede::CALI])
        ->deleteJson("/tools/radicar-solicitud/{$segunda->codrad}", ['motivo' => 'Radicada por equivocación'])
        ->assertOk();

    // La siguiente NO reutiliza el 2H: una radicación desactivada conserva su
    // consecutivo y puede volver desde "Ver desactivadas", así que el cálculo
    // del máximo tiene que seguir contándola.
    $radicar('7603')->assertSessionHas('success', fn (string $m) => str_contains($m, 'Caso N° 3H'));
    expect($consecutivoDe('7603'))->toBe(3);

    // Al reactivarla no quedan dos radicaciones activas con el mismo «2H».
    $this->actingAs($admin)->withSession(['sede' => Sede::CALI])
        ->postJson("/tools/radicar-solicitud/desactivadas/{$segunda->codrad}/activar")
        ->assertOk();

    $consecutivos = RadicarCaso::withoutGlobalScope('sede')
        ->where('ambito', RadicarCaso::HOSPITALARIO)
        ->orderBy('consec_hosp')->pluck('consec_hosp')
        ->map(fn ($c) => (int) $c)->all();

    expect($consecutivos)->toBe([1, 2, 3])
        ->and($consecutivos)->toBe(array_values(array_unique($consecutivos)));
});

test('Radicado Hospitalario asigna el servicio CONTRATACION cuando existe en la sede', function () {
    $contratacion = Serasignado::withoutGlobalScope('sede')
        ->forceCreate(['nombre' => 'CONTRATACION', 'estado' => true, 'sede' => Sede::CALI]);

    $payload = collect(payloadRadicacion('7504', Sede::CALI))
        ->except(['codservicio', 'fecAutorizacion', 'fechavenautorizacion', 'procedimientos'])
        ->merge(['pestana' => 'hospitalario'])
        ->all();

    $this->actingAs(User::factory()->create())->withSession(['sede' => Sede::CALI])
        ->post('/tools/radicar-solicitud', $payload)
        ->assertRedirect(route('tools.radicar-solicitud'));

    expect((int) RadicarCaso::withoutGlobalScope('sede')->where('Ndocumento', '7504')->value('codservicio'))
        ->toBe((int) $contratacion->codigo);
});

test('en el historial las hospitalarias en Solicitud Cotizacion van de primeras y marcadas urgentes', function () {
    $admin = User::factory()->create();
    $solicitud = EstRadicado::create(['Nombre' => 'Solicitud Cotización', 'Estado' => true]);
    $otro = EstRadicado::create(['Nombre' => 'Recibido', 'Estado' => true]);

    $urgente = casoEnSede(Sede::CALI, ['Ndocumento' => '7401', 'estRad' => (string) $solicitud->id, 'ambito' => 'hospitalario']);
    $hospOtro = casoEnSede(Sede::CALI, ['Ndocumento' => '7402', 'estRad' => (string) $otro->id, 'ambito' => 'hospitalario']);
    $ambSolicitud = casoEnSede(Sede::CALI, ['Ndocumento' => '7403', 'estRad' => (string) $solicitud->id, 'ambito' => 'ambulatorio']);

    $lista = collect($this->actingAs($admin)->withSession(['sede' => Sede::CALI])
        ->get('/tools/radicar-solicitud')->viewData('page')['props']['casosLista']);

    // La urgente primero aunque sea la más antigua; el resto, más reciente primero.
    expect($lista->pluck('codrad')->all())->toBe([$urgente->codrad, $ambSolicitud->codrad, $hospOtro->codrad])
        ->and($lista->firstWhere('codrad', $urgente->codrad)['urgente'])->toBeTrue()
        ->and($lista->firstWhere('codrad', $hospOtro->codrad)['urgente'])->toBeFalse()
        ->and($lista->firstWhere('codrad', $hospOtro->codrad)['ambito'])->toBe('hospitalario')
        // Una ambulatoria en Solicitud Cotización no es urgente.
        ->and($lista->firstWhere('codrad', $ambSolicitud->codrad)['urgente'])->toBeFalse();
});

test('los filtros del historial y del informe buscan por ambito', function () {
    $admin = User::factory()->create();
    $hosp = casoEnSede(Sede::CALI, ['Ndocumento' => '7501', 'ambito' => 'hospitalario']);
    $amb = casoEnSede(Sede::CALI, ['Ndocumento' => '7502', 'ambito' => 'ambulatorio']);

    $grilla = fn (string $ambito) => collect($this->actingAs($admin)->withSession(['sede' => Sede::CALI])
        ->get('/tools/radicar-solicitud?grid_ambito='.$ambito)->viewData('page')['props']['casosLista'])
        ->pluck('codrad')->all();

    expect($grilla('hospitalario'))->toBe([$hosp->codrad])
        ->and($grilla('ambulatorio'))->toBe([$amb->codrad]);

    $informe = $this->actingAs($admin)->withSession(['sede' => Sede::CALI])
        ->getJson('/tools/radicar-solicitud/informe?ambito=hospitalario')
        ->assertOk()->json('rows');

    expect(collect($informe)->pluck('codrad')->unique()->values()->all())->toBe([$hosp->codrad])
        ->and($informe[0]['ambito'])->toBe('hospitalario');
});

test('ver programados trae el ambito de cada radicacion', function () {
    $admin = User::factory()->create();
    $hosp = casoEnSede(Sede::CALI, ['Ndocumento' => '7601', 'ambito' => 'hospitalario']);
    ProgramacionCaso::create(['codrad' => $hosp->codrad]);

    $rows = $this->actingAs($admin)->withSession(['sede' => Sede::CALI])
        ->getJson('/tools/radicar-solicitud/programados')->assertOk()->json('rows');

    expect(collect($rows)->firstWhere('codrad', $hosp->codrad)['ambito'])->toBe('hospitalario');
});

test('Radicado Hospitalario no exige Convenio ni OB TFX; Nueva Radicacion si', function () {
    $sinConvenioNiTfx = fn (string $doc, string $pestana) => collect(payloadRadicacion($doc, Sede::CALI))
        ->except(['convenio', 'ObservacionTFX'])
        ->merge(['pestana' => $pestana])
        ->all();
    $admin = User::factory()->create();

    $this->actingAs($admin)->withSession(['sede' => Sede::CALI])
        ->post('/tools/radicar-solicitud', $sinConvenioNiTfx('7601', 'hospitalario'))
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('tools.radicar-solicitud'));

    $caso = RadicarCaso::withoutGlobalScope('sede')->where('Ndocumento', '7601')->firstOrFail();
    expect($caso->ambito)->toBe('hospitalario')
        ->and($caso->convenio)->toBeNull()
        ->and((string) $caso->ObservacionTFX)->toBe('');

    // Si se escoge un convenio, debe existir igual que en Nueva Radicación.
    $this->actingAs($admin)->withSession(['sede' => Sede::CALI])
        ->from('/tools/radicar-solicitud')
        ->post('/tools/radicar-solicitud', [...$sinConvenioNiTfx('7602', 'hospitalario'), 'convenio' => 'NO-EXISTE'])
        ->assertSessionHasErrors(['convenio']);

    // En Nueva Radicación siguen siendo obligatorios.
    $this->actingAs($admin)->withSession(['sede' => Sede::CALI])
        ->from('/tools/radicar-solicitud')
        ->post('/tools/radicar-solicitud', $sinConvenioNiTfx('7603', 'nueva'))
        ->assertSessionHasErrors(['convenio', 'ObservacionTFX']);
});
