<?php

use App\Models\Auditoria;
use App\Models\Equipo;
use App\Models\Especialidad;
use App\Models\EstRadicado;
use App\Models\Permiso;
use App\Models\ProgramacionCaso;
use App\Models\RadicarCaso;
use App\Models\Role;
use App\Models\User;
use App\Support\EquipoCliente;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

function usuarioAuditable(string $rol = 'Operador'): User
{
    Role::firstOrCreate(['Nombre' => $rol], ['Estado' => true]);

    return User::factory()->create([
        'rol' => $rol,
        'name' => 'Ana',
        'Apellido1' => 'López',
        'Numero_D' => '555111',
        'tipo_Docu' => 'CC',
    ]);
}

test('crear un registro queda en la bitacora con una descripcion legible', function () {
    $user = usuarioAuditable();
    Auth::login($user);

    $estado = EstRadicado::create(['Nombre' => 'Recibido', 'Estado' => true]);
    $caso = RadicarCaso::create([
        'Ndocumento' => '1112223',
        'estRad' => (string) $estado->id,
    ]);

    $registro = Auditoria::where('registro_tipo', 'RadicarCaso')
        ->where('registro_id', (string) $caso->codrad)
        ->where('evento', 'creacion')
        ->firstOrFail();

    expect($registro->descripcion)->toContain('Creó la radicación #'.$caso->codrad)
        ->and($registro->descripcion)->toContain('1112223')
        ->and($registro->modulo)->toBe('Radicaciones')
        ->and($registro->usuario)->toBe('Ana López')
        ->and($registro->rol)->toBe('Operador');
});

test('modificar un registro describe el antes y el despues con nombres', function () {
    $user = usuarioAuditable();
    Auth::login($user);

    $recibido = EstRadicado::create(['Nombre' => 'Recibido', 'Estado' => true]);
    $autorizado = EstRadicado::create(['Nombre' => 'Autorizado', 'Estado' => true]);

    $caso = RadicarCaso::create([
        'Ndocumento' => '1112224',
        'estRad' => (string) $recibido->id,
    ]);
    $caso->update(['estRad' => (string) $autorizado->id]);

    $registro = Auditoria::where('evento', 'modificacion')
        ->where('registro_id', (string) $caso->codrad)
        ->firstOrFail();

    // El auditor debe leer nombres, no códigos.
    expect($registro->descripcion)
        ->toContain('Estado Actual de Recibido a Autorizado');
    expect($registro->cambios['estRad']['antes'])->toBe('Recibido');
    expect($registro->cambios['estRad']['despues'])->toBe('Autorizado');
});

test('la actividad del Super Admin no se registra', function () {
    $admin = User::factory()->create(); // Super Admin por defecto
    Auth::login($admin);

    $antes = Auditoria::count();

    Especialidad::create([
        'Nombre' => 'Especialidad Oculta',
        'espcodser' => 'ZZ9',
        'Estado' => true,
    ]);
    RadicarCaso::create(['Ndocumento' => '6006']);

    // Nada de lo que hizo quedó registrado, ni con su rol ni con su id.
    expect(Auditoria::count())->toBe($antes);
    expect(Auditoria::where('rol', 'Super Admin')->count())->toBe(0);
    expect(Auditoria::where('user_id', $admin->id)->count())->toBe(0);
});

test('la contrasena nunca queda escrita en la bitacora', function () {
    $user = usuarioAuditable();
    Auth::login($user);

    User::create([
        'name' => 'Pedro',
        'Apellido1' => 'Gómez',
        'rol' => 'Operador',
        'email' => 'pedro@test.local',
        'password' => bcrypt('SecretoQueNoDebeQuedar'),
    ]);

    $registro = Auditoria::where('registro_tipo', 'User')
        ->where('evento', 'creacion')
        ->latest('id')
        ->firstOrFail();

    expect($registro->cambios)->not->toHaveKey('password');
    expect(json_encode($registro->cambios))->not->toContain('SecretoQueNoDebeQuedar');
    expect(Auditoria::where('cambios', 'like', '%password%')->count())->toBe(0);
});

test('el inicio y el cierre de sesion quedan registrados', function () {
    $user = usuarioAuditable();

    $this->actingAs($user)->post('/logout');

    expect(Auditoria::where('evento', 'sesion_fin')->where('user_id', $user->id)->exists())
        ->toBeTrue();
});

test('un save que no cambia nada no genera registro de modificacion', function () {
    $user = usuarioAuditable();
    Auth::login($user);

    $caso = RadicarCaso::create(['Ndocumento' => '1112225']);
    $antes = Auditoria::where('evento', 'modificacion')->count();

    // Guardar el mismo valor no es una modificación.
    $caso->update(['Ndocumento' => '1112225']);

    expect(Auditoria::where('evento', 'modificacion')->count())->toBe($antes);
});

test('la vista respeta los roles configurados en el Gestor de Permisos', function () {
    $rolA = Role::firstOrCreate(['Nombre' => 'Rol Aud A'], ['Estado' => true]);
    $rolB = Role::firstOrCreate(['Nombre' => 'Rol Aud B'], ['Estado' => true]);
    Permiso::create([
        'role_id' => $rolA->id,
        'vista' => 'herramientas-seguimiento',
        'ver' => true,
        'crear' => false,
        'editar' => false,
        'borrar' => false,
    ]);

    $uA = User::factory()->create(['rol' => 'Rol Aud A']);
    $uB = User::factory()->create(['rol' => 'Rol Aud B']);

    Auth::login($uB);
    RadicarCaso::create(['Ndocumento' => '4004']);
    Auth::login($uA);
    RadicarCaso::create(['Ndocumento' => '4005']);

    // Sin configuración ve toda la actividad.
    $total = Auditoria::count();
    $this->actingAs($uA)
        ->get('/tools/herramientas-seguimiento')
        ->assertOk();

    // Limitado a la actividad del rol B.
    $rolA->auditoriaRoles()->sync([$rolB->id]);

    $props = $this->actingAs($uA)
        ->get('/tools/herramientas-seguimiento')
        ->assertOk()
        ->viewData('page')['props'];

    expect($props['registros']['total'])->toBeLessThan($total);
    expect(collect($props['registros']['data'])->pluck('rol')->unique()->all())
        ->toBe(['Rol Aud B']);
});

test('la vista filtra por texto y por evento', function () {
    $user = usuarioAuditable();
    Auth::login($user);
    RadicarCaso::create(['Ndocumento' => '7007']);

    $props = $this->actingAs($user)
        ->get('/tools/herramientas-seguimiento?search=7007')
        ->assertOk()
        ->viewData('page')['props'];

    expect($props['registros']['total'])->toBeGreaterThan(0);
    expect($props['registros']['data'][0]['descripcion'])->toContain('7007');

    $props = $this->actingAs($user)
        ->get('/tools/herramientas-seguimiento?evento=eliminacion')
        ->assertOk()
        ->viewData('page')['props'];

    expect($props['registros']['total'])->toBe(0);
});

test('la bitacora no se audita a si misma', function () {
    $user = usuarioAuditable();
    Auth::login($user);

    RadicarCaso::create(['Ndocumento' => '8008']);

    // Ninguna fila puede referirse a la propia tabla de auditoría: sería un
    // ciclo y llenaría la tabla sin control.
    expect(Auditoria::where('registro_tipo', 'Auditoria')->count())->toBe(0);
});

test('un fallo al auditar no tumba la operacion del usuario', function () {
    $user = usuarioAuditable();
    Auth::login($user);

    // Se renombra la tabla para forzar el fallo del registro.
    DB::statement('ALTER TABLE auditoria RENAME TO auditoria_tmp');

    try {
        $caso = RadicarCaso::create(['Ndocumento' => '9009']);
        expect($caso->exists)->toBeTrue();
    } finally {
        DB::statement('ALTER TABLE auditoria_tmp RENAME TO auditoria');
    }
});

test('el seguimiento guarda la IP local y el nombre del equipo', function () {
    $user = usuarioAuditable();
    Cache::put('equipo-cliente:192.168.2.101', 'ECOM04465', 60);

    $this->actingAs($user)
        ->withServerVariables(['REMOTE_ADDR' => '192.168.2.101'])
        ->post('/logout');

    $registro = Auditoria::where('evento', 'sesion_fin')->firstOrFail();
    expect($registro->ip)->toBe('192.168.2.101')
        ->and($registro->equipo)->toBe('ECOM04465');

    $props = $this->actingAs($user)
        ->get('/tools/herramientas-seguimiento?search=ECOM04465')
        ->assertOk()
        ->viewData('page')['props'];

    expect($props['registros']['total'])->toBe(1)
        ->and($props['registros']['data'][0]['equipo'])->toBe('ECOM04465');
});

test('desde el propio servidor el nombre se completa al terminar la peticion', function () {
    $user = usuarioAuditable();

    $this->actingAs($user)->post('/logout');

    $registro = Auditoria::where('evento', 'sesion_fin')->firstOrFail();
    expect($registro->equipo)->toBe(EquipoCliente::nombreCorto(gethostname()));
});

test('una IP publica no se consulta ni inventa un nombre de equipo', function () {
    expect(EquipoCliente::nombreConocido('8.8.8.8'))->toBe('')
        ->and(EquipoCliente::nombreConocido('192.168.2.101'))->toBeNull()
        ->and(EquipoCliente::nombreCorto('ecom04151.huv.gov.co'))->toBe('ECOM04151');
});

test('entrando por el dominio se guarda el equipo y la IP local que informo el script', function () {
    $user = usuarioAuditable();
    $token = str_repeat('ab', 32);

    $this->postJson('/api/equipo', ['token' => $token, 'nombre' => 'ecom04465', 'ip' => '192.168.2.101'])->assertOk();
    // Al otro día el equipo tiene otra IP: se actualiza, no se duplica.
    $this->postJson('/api/equipo', ['token' => $token, 'nombre' => 'ecom04465', 'ip' => '192.168.2.150'])->assertOk();
    expect(Equipo::count())->toBe(1)
        ->and(Equipo::first()->token_hash)->not->toBe($token);

    $this->get('/equipo/'.$token)
        ->assertOk()
        ->assertSee('ECOM04465')
        ->assertCookie(EquipoCliente::COOKIE, $token);

    $this->actingAs($user)
        ->withCookie(EquipoCliente::COOKIE, $token)
        ->withServerVariables(['REMOTE_ADDR' => '186.1.2.3'])
        ->post('/logout');

    $registro = Auditoria::where('evento', 'sesion_fin')->firstOrFail();
    expect($registro->equipo)->toBe('ECOM04465')
        ->and($registro->ip_local)->toBe('192.168.2.150')
        ->and($registro->ip)->toBe('186.1.2.3');

    $fila = $this->actingAs($user)
        ->get('/tools/herramientas-seguimiento?search=192.168.2.150')
        ->viewData('page')['props']['registros']['data'][0];
    expect($fila['ip'])->toBe('192.168.2.150')
        ->and($fila['ipPublica'])->toBeFalse()
        ->and($fila['ipConexion'])->toBe('186.1.2.3');
});

test('el registro de equipos rechaza datos invalidos y tokens desconocidos', function () {
    $token = str_repeat('ab', 32);

    $this->postJson('/api/equipo', ['token' => 'corto', 'nombre' => 'PC 1<b>', 'ip' => '8.8.8.8'])
        ->assertJsonValidationErrors(['token', 'nombre', 'ip']);
    $this->get('/equipo/'.$token)->assertNotFound();
    expect(Equipo::count())->toBe(0);
});

test('se pide identificar el equipo solo a quien hace falta', function () {
    $windows = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) Chrome/140.0';
    $pedir = function (User $user, string $ip, string $agente, array $cookies = []) {
        return $this->actingAs($user)
            ->withCookies($cookies)
            ->withServerVariables(['REMOTE_ADDR' => $ip])
            ->get('/dashboard', ['User-Agent' => $agente])
            ->assertOk()
            ->viewData('page')['props']['identificarEquipo'];
    };
    $operador = usuarioAuditable();

    expect($pedir($operador, '186.1.2.3', $windows))->toBeTrue()
        ->and($pedir($operador, '192.168.2.101', $windows))->toBeFalse()
        ->and($pedir($operador, '186.1.2.3', 'Mozilla/5.0 (Linux; Android 15)'))->toBeFalse()
        ->and($pedir(User::factory()->create(), '186.1.2.3', $windows))->toBeFalse();

    $token = str_repeat('ab', 32);
    $this->postJson('/api/equipo', ['token' => $token, 'nombre' => 'ecom04465', 'ip' => '192.168.2.101'])->assertOk();
    expect($pedir($operador, '186.1.2.3', $windows, [EquipoCliente::COOKIE => $token]))->toBeFalse();
});

test('el instalador se descarga en un solo archivo con la direccion del sitio', function () {
    $this->get('/equipo/instalador')->assertRedirect(route('login'));

    $res = $this->actingAs(usuarioAuditable())->get('http://tools.huv.gov.co/equipo/instalador')->assertOk();
    $guion = file_get_contents(resource_path('equipo/identificar_equipo.ps1'));

    expect($res->headers->get('Content-Disposition'))->toContain('Identificar-equipo.bat')
        ->and($res->getContent())->toContain('-Servidor "http://tools.huv.gov.co"')
        ->and($res->getContent())->not->toContain('{{SERVIDOR}}')
        ->and(preg_match('/(?<!\r)\n/', $res->getContent()))->toBe(0)
        ->and(str_replace("\r", '', $res->getContent()))->toEndWith(str_replace("\r", '', $guion))
        ->and(Auditoria::where('descripcion', 'like', 'Descargó el instalador%')->count())->toBe(1);

    // La carpeta que se reparte a mano lleva el mismo programa.
    $copia = base_path('../equipo_seguimiento/identificar_equipo.ps1');
    if (is_file($copia)) {
        expect(str_replace("\r", '', file_get_contents($copia)))->toBe(str_replace("\r", '', $guion));
    }
});

test('una cookie de equipo desconocida no impide guardar el seguimiento', function () {
    $this->actingAs(usuarioAuditable())
        ->withCookie(EquipoCliente::COOKIE, 'no-existe')
        ->withServerVariables(['REMOTE_ADDR' => '186.1.2.3'])
        ->post('/logout');

    $registro = Auditoria::where('evento', 'sesion_fin')->firstOrFail();
    expect($registro->equipo)->toBeNull()->and($registro->ip_local)->toBeNull();
});

test('entrar a una vista queda registrado una sola vez aunque se filtre o pagine', function () {
    $user = usuarioAuditable();

    $this->actingAs($user)->get('/dashboard')->assertOk();
    $this->get('/tools/herramientas-seguimiento')->assertOk();
    $this->get('/tools/herramientas-seguimiento?search=x&page=2')->assertOk();

    expect(Auditoria::where('evento', 'navegacion')->orderBy('id')->pluck('descripcion')->all())
        ->toBe(['Ingresó a Panel principal', 'Ingresó a Herramientas - Seguimiento']);
    expect(Auditoria::where('evento', 'navegacion')->first()->user_id)->toBe($user->id);
});

test('las consultas y exportaciones quedan registradas con sus filtros', function () {
    $user = usuarioAuditable();
    $paciente = User::factory()->create(['rol' => 'Paciente', 'Numero_D' => '99887766']);

    $this->actingAs($user)->getJson('/tools/radicar-solicitud/buscar-paciente?documento='.$paciente->Numero_D)->assertOk();
    // Una búsqueda sin resultado (se está escribiendo) no se anota.
    $this->getJson('/tools/radicar-solicitud/buscar-paciente?documento=998')->assertOk();

    expect(Auditoria::where('evento', 'consulta')->pluck('descripcion')->all())
        ->toBe(['Buscó un paciente (documento: 99887766)']);
});

test('ni el Super Admin ni los visitantes dejan registros de navegacion', function () {
    $this->get('/')->assertOk();
    $this->actingAs(User::factory()->create())->get('/dashboard')->assertOk();

    expect(Auditoria::whereIn('evento', ['navegacion', 'consulta'])->count())->toBe(0);
});

test('un proceso que no guarda datos auditados tambien queda registrado', function () {
    $user = usuarioAuditable();
    $rol = Role::firstOrCreate(['Nombre' => 'Rol Estados'], ['Estado' => true]);

    $this->actingAs($user)->delete('/tools/asignacion-estados/'.$rol->id)->assertRedirect();

    expect(Auditoria::where('evento', 'proceso')->value('descripcion'))
        ->toBe('Quitó los estados asignados a un rol');
});

test('programar una cirugia queda registrado con fecha y hora', function () {
    Auth::login(usuarioAuditable());
    $caso = RadicarCaso::create(['Ndocumento' => '1112226']);

    $prog = ProgramacionCaso::create(['codrad' => $caso->codrad, 'codestsecundario' => '', 'fecha_programacion' => '2026-12-30 08:30']);
    $prog->update(['fecha_programacion' => '2026-12-31 14:00']);

    expect(Auditoria::where('registro_tipo', 'ProgramacionCaso')->where('evento', 'creacion')->exists())->toBeTrue();
    expect(Auditoria::where('registro_tipo', 'ProgramacionCaso')->where('evento', 'modificacion')->value('descripcion'))
        ->toContain('Fecha de programación de 2026-12-30 08:30 a 2026-12-31 14:00');
});

test('sin ejecutar el SQL del equipo el seguimiento se sigue guardando', function () {
    $user = usuarioAuditable();
    Schema::table('auditoria', fn ($t) => $t->dropColumn('equipo'));
    Schema::table('auditoria', fn ($t) => $t->dropColumn('ip_local'));
    Schema::drop('equipos');

    $this->actingAs($user)
        ->withCookie(EquipoCliente::COOKIE, str_repeat('ab', 32))
        ->post('/logout');

    expect(Auditoria::where('evento', 'sesion_fin')->where('user_id', $user->id)->count())->toBe(1);
});

test('una consulta negada por permisos no se anota como hecha', function () {
    $user = usuarioAuditable();

    // Viene apagada: hay que asignarla al rol.
    $this->actingAs($user)->get('/tools/radicar-solicitud/desactivadas')->assertStatus(302);

    expect(Auditoria::where('evento', 'consulta')->count())->toBe(0);
});
