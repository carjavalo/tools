<?php

use App\Models\Eps;
use App\Models\Permiso;
use App\Models\Role;
use App\Models\User;

const URL_USUARIOS = '/tools/gestion-usuarios/importar-usuarios';

function filaUsuario(
    string $nombre,
    string $documento,
    string $tipo = 'CEDULA DE CIUDADANIA',
    string $eps = 'NUEVA EPS',
    string $telefono = '3151234567',
): array {
    return [
        'documento' => $documento,
        'nombre' => $nombre,
        'eps' => $eps,
        'tipoDocumento' => $tipo,
        'telefono' => $telefono,
    ];
}

test('crea pacientes repartiendo el nombre de derecha a izquierda', function () {
    $admin = User::factory()->create();

    $this->actingAs($admin)
        ->postJson(URL_USUARIOS, ['filas' => [
            filaUsuario('JORGE LUIS BASTIDAS BENAVIDES', '1151950143'),
            filaUsuario('  SEBASTIAN   CEBALLOS PAZ ', '13107017', 'TARJETA DE IDENTIDAD', 'SANITAS', '3009998877'),
        ]])
        ->assertOk()
        ->assertJson(['creados' => 2, 'existentes' => 0, 'omitidos' => 0]);

    $jorge = User::where('Numero_D', '1151950143')->first();
    expect($jorge->name)->toBe('JORGE LUIS')
        ->and($jorge->Apellido1)->toBe('BASTIDAS')
        ->and($jorge->apellido2)->toBe('BENAVIDES')
        ->and($jorge->tipo_Docu)->toBe('CEDULA DE CIUDADANIA')
        ->and($jorge->Telefono1)->toBe('3151234567')
        ->and($jorge->Eps)->toBe('NUEVA EPS')
        ->and($jorge->rol)->toBe('paciente')
        ->and($jorge->email)->toBe('1151950143@sincorreo.com');

    $sebastian = User::where('Numero_D', '13107017')->first();
    expect($sebastian->name)->toBe('SEBASTIAN')
        ->and($sebastian->Apellido1)->toBe('CEBALLOS')
        ->and($sebastian->apellido2)->toBe('PAZ')
        ->and($sebastian->tipo_Docu)->toBe('TARJETA DE IDENTIDAD')
        ->and($sebastian->Telefono1)->toBe('3009998877');
});

test('la contraseña queda en blanco y los demás campos vacíos para editarlos después', function () {
    $admin = User::factory()->create();

    $this->actingAs($admin)
        ->postJson(URL_USUARIOS, ['filas' => [filaUsuario('ANA PEREZ GOMEZ', '29535627')]])
        ->assertOk();

    $ana = User::where('Numero_D', '29535627')->first();
    expect($ana->password)->toBeNull()
        ->and($ana->telefono2)->toBeNull()
        ->and($ana->Direccion)->toBeNull()
        ->and($ana->codesp)->toBeNull()
        ->and($ana->email_verified_at)->toBeNull();
});

test('ignora el documento que ya está registrado y sigue con el siguiente', function () {
    $admin = User::factory()->create();
    User::factory()->create(['Numero_D' => '1002855477', 'name' => 'Luis', 'rol' => 'paciente']);
    User::factory()->create(['email' => '31371203@sincorreo.com']);

    $this->actingAs($admin)
        ->postJson(URL_USUARIOS, ['filas' => [
            filaUsuario('LUIS FERNANDO GUTIERREZ GUTIERREZ', '1002855477'),
            filaUsuario('MARIA JOSEFA RENTERIA', '31371203'),
            filaUsuario('MARIA MARTHA BOYA RODRIGUEZ', '37893220'),
            filaUsuario('MARIA MARTHA BOYA RODRIGUEZ', '37893220'),
        ]])
        ->assertOk()
        ->assertJson(['creados' => 1, 'existentes' => 3, 'omitidos' => 0]);

    // Al que ya existía no se le toca nada.
    expect(User::where('Numero_D', '1002855477')->count())->toBe(1)
        ->and(User::where('Numero_D', '1002855477')->first()->name)->toBe('Luis')
        ->and(User::where('Numero_D', '37893220')->count())->toBe(1);

    // Cargar el mismo archivo otra vez no crea nada.
    $this->actingAs($admin)
        ->postJson(URL_USUARIOS, ['filas' => [filaUsuario('MARIA MARTHA BOYA RODRIGUEZ', '37893220')]])
        ->assertJson(['creados' => 0, 'existentes' => 1, 'omitidos' => 0]);
});

test('omite las filas sin documento y sin nombre del paciente', function () {
    $admin = User::factory()->create();

    $this->actingAs($admin)
        ->postJson(URL_USUARIOS, ['filas' => [
            filaUsuario('ANA PEREZ GOMEZ', ''),
            filaUsuario('   ', '555'),
            filaUsuario('EVA DIAZ SOTO', str_repeat('9', 21)),
        ]])
        ->assertOk()
        ->assertJson(['creados' => 0, 'existentes' => 0, 'omitidos' => 3]);

    expect(User::whereIn('Numero_D', ['555', str_repeat('9', 21)])->exists())->toBeFalse();
});

test('un nombre de dos palabras queda como nombre y primer apellido', function () {
    $admin = User::factory()->create();

    $this->actingAs($admin)
        ->postJson(URL_USUARIOS, ['filas' => [
            filaUsuario('AMPARO BONILLA', '29535628'),
            filaUsuario('MADONNA', '29535629'),
        ]])
        ->assertOk()
        ->assertJson(['creados' => 2]);

    $amparo = User::where('Numero_D', '29535628')->first();
    expect($amparo->name)->toBe('AMPARO')
        ->and($amparo->Apellido1)->toBe('BONILLA')
        ->and($amparo->apellido2)->toBeNull();

    $madonna = User::where('Numero_D', '29535629')->first();
    expect($madonna->name)->toBe('MADONNA')
        ->and($madonna->Apellido1)->toBeNull()
        ->and($madonna->apellido2)->toBeNull();
});

test('guarda la EPS de la tabla eps aunque venga escrita distinto', function () {
    $admin = User::factory()->create();
    Eps::create(['Nombre' => 'EMSSANAR', 'Estado' => true]);

    $this->actingAs($admin)
        ->postJson(URL_USUARIOS, ['filas' => [
            filaUsuario('ANA PEREZ GOMEZ', '5001', 'CC', 'EMSSANAR EPS SAS'),
            filaUsuario('LUIS RUIZ MORA', '5002', 'CC', 'ALGO QUE NO ESTA EN LA TABLA'),
        ]])
        ->assertOk()
        ->assertJson(['creados' => 2, 'epsSinVincular' => 1]);

    expect(User::where('Numero_D', '5001')->value('Eps'))->toBe('EMSSANAR')
        ->and(User::where('Numero_D', '5002')->value('Eps'))->toBe('ALGO QUE NO ESTA EN LA TABLA');
});

test('el botón Importar usuarios Nuevos va debajo del del censo y viene apagado', function () {
    $claves = collect(Permiso::VISTAS)->pluck('key')->values();
    $vista = collect(Permiso::VISTAS)->firstWhere('key', 'gestion-usuarios-importar-usuarios');

    expect($vista['titulo'])->toBe('Boton Importar usuarios Nuevos')
        ->and($claves->search('gestion-usuarios-importar-usuarios'))
        ->toBe($claves->search('gestion-usuarios-importar-censo') + 1)
        ->and(Permiso::VISTAS_OPT_IN)->toContain('gestion-usuarios-importar-usuarios');
});

test('importar usuarios nuevos exige tener asignado el botón, incluso al Operador', function () {
    $operador = User::factory()->create(['rol' => 'Operador']);

    $this->actingAs($operador)
        ->postJson(URL_USUARIOS, ['filas' => [filaUsuario('ANA PEREZ GOMEZ', '111')]])
        ->assertForbidden();

    $rol = Role::create(['Nombre' => 'Importador', 'Estado' => true]);
    $usuario = User::factory()->create(['rol' => 'Importador']);
    Permiso::create(['role_id' => $rol->id, 'vista' => 'gestion-usuarios-importar-usuarios', 'ver' => false]);

    $this->actingAs($usuario)
        ->postJson(URL_USUARIOS, ['filas' => [filaUsuario('ANA PEREZ GOMEZ', '111')]])
        ->assertForbidden();

    Permiso::where('role_id', $rol->id)->update(['ver' => true]);

    $this->actingAs($usuario)
        ->postJson(URL_USUARIOS, ['filas' => [filaUsuario('ANA PEREZ GOMEZ', '111')]])
        ->assertOk()
        ->assertJsonPath('creados', 1);
});

test('el permiso del censo no habilita el de usuarios nuevos, ni al contrario', function () {
    $rol = Role::create(['Nombre' => 'SoloCenso', 'Estado' => true]);
    Permiso::create(['role_id' => $rol->id, 'vista' => 'gestion-usuarios-importar-censo', 'ver' => true]);
    $usuario = User::factory()->create(['rol' => 'SoloCenso']);

    $this->actingAs($usuario)
        ->postJson(URL_USUARIOS, ['filas' => [filaUsuario('ANA PEREZ GOMEZ', '111')]])
        ->assertForbidden();

    $otroRol = Role::create(['Nombre' => 'SoloUsuarios', 'Estado' => true]);
    Permiso::create(['role_id' => $otroRol->id, 'vista' => 'gestion-usuarios-importar-usuarios', 'ver' => true]);
    $otro = User::factory()->create(['rol' => 'SoloUsuarios']);

    $this->actingAs($otro)
        ->postJson('/tools/gestion-usuarios/importar-censo', ['filas' => [
            ['nombre' => 'PEREZ GOMEZ ANA', 'identificacion' => 'CC', 'documento' => '222', 'responsable' => ''],
        ]])
        ->assertForbidden();
});

test('el lote de usuarios nuevos tiene tope de filas', function () {
    $admin = User::factory()->create();
    $filas = array_fill(0, 101, filaUsuario('ANA PEREZ GOMEZ', '111'));

    $this->actingAs($admin)
        ->postJson(URL_USUARIOS, ['filas' => $filas])
        ->assertUnprocessable();
});

test('devuelve el resultado de cada fila, en orden, para el resumen del modal', function () {
    $admin = User::factory()->create();
    User::factory()->create([
        'Numero_D' => '1002855477', 'name' => 'Luis', 'Apellido1' => 'Gutierrez', 'apellido2' => null, 'rol' => 'paciente',
    ]);

    $resultados = $this->actingAs($admin)
        ->postJson(URL_USUARIOS, ['filas' => [
            filaUsuario('JORGE LUIS BASTIDAS BENAVIDES', '1151950143'),
            filaUsuario('LUIS FERNANDO GUTIERREZ GUTIERREZ', '1002855477'),
            filaUsuario('ANA PEREZ GOMEZ', ''),
            filaUsuario('JORGE LUIS BASTIDAS BENAVIDES', '1151950143'),
        ]])
        ->assertOk()
        ->json('resultados');

    expect($resultados)->toHaveCount(4)
        ->and($resultados[0]['estado'])->toBe('creado')
        ->and($resultados[0]['usuario'])->toMatchArray([
            'name' => 'JORGE LUIS', 'Apellido1' => 'BASTIDAS', 'apellido2' => 'BENAVIDES',
            'Numero_D' => '1151950143', 'email' => '1151950143@sincorreo.com', 'rol' => 'paciente',
        ])
        ->and($resultados[0]['usuario'])->not->toHaveKey('password')
        ->and($resultados[1])->toBe([
            'estado' => 'existente', 'motivo' => 'Documento ya registrado',
            'registrado' => 'Luis Gutierrez', 'rol' => 'paciente',
        ])
        ->and($resultados[2])->toBe(['estado' => 'omitido', 'motivo' => 'Sin número de documento'])
        ->and($resultados[3])->toBe(['estado' => 'existente', 'motivo' => 'Repetido en el archivo']);
});

test('el resultado no revela a un Super Admin a quien no lo es', function () {
    $rol = Role::create(['Nombre' => 'Importador', 'Estado' => true]);
    Permiso::create(['role_id' => $rol->id, 'vista' => 'gestion-usuarios-importar-usuarios', 'ver' => true]);
    $usuario = User::factory()->create(['rol' => 'Importador']);
    User::factory()->create(['rol' => 'Super Admin', 'Numero_D' => '999', 'name' => 'Root']);

    $this->actingAs($usuario)
        ->postJson(URL_USUARIOS, ['filas' => [filaUsuario('ANA PEREZ GOMEZ', '999')]])
        ->assertOk()
        ->assertJsonPath('resultados.0.registrado', 'Usuario del sistema')
        ->assertJsonPath('resultados.0.rol', null);
});
