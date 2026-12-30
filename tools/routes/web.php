<?php

use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

Route::get('/', function () {
    return Inertia::render('evaristools');
})->name('home');

// Asocia el navegador al equipo que se identificó con el script de seguimiento.
Route::get('equipo/{token}', [App\Http\Controllers\EquipoController::class, 'vincular'])
    ->where('token', '[a-f0-9]{64}')
    ->middleware('throttle:300,1')
    ->name('equipo.vincular');

// Instalador que ofrece el aviso "Este equipo no está identificado".
Route::get('equipo/instalador', [App\Http\Controllers\EquipoController::class, 'instalador'])
    ->middleware('auth')
    ->name('equipo.instalador');

// Tools Routes
Route::prefix('tools')->name('tools.')->group(function () {
    Route::get('qr-generator', function () {
        return Inertia::render('tools/qr-generator');
    })->name('qr-generator');

    Route::get('pdf-compress', function () {
        return Inertia::render('tools/pdf-compress');
    })->name('pdf-compress');

    Route::get('ocr-extract', function () {
        return Inertia::render('tools/ocr-extract');
    })->name('ocr-extract');

    Route::get('merge-pdfs', function () {
        return Inertia::render('tools/merge-pdfs');
    })->name('merge-pdfs');

    Route::get('split-pdf', function () {
        return Inertia::render('tools/split-pdf');
    })->name('split-pdf');

    Route::get('images-to-pdf', function () {
        return Inertia::render('tools/images-to-pdf');
    })->name('images-to-pdf');

    Route::get('images-to-word', function () {
        return Inertia::render('tools/images-to-word');
    })->name('images-to-word');

    Route::get('pdf-to-images', function () {
        return Inertia::render('tools/pdf-to-images');
    })->name('pdf-to-images');

    Route::get('word-to-pdf', function () {
        return Inertia::render('tools/word-to-pdf');
    })->name('word-to-pdf');

    Route::get('rotate-pdf', function () {
        return Inertia::render('tools/rotate-pdf');
    })->name('rotate-pdf');

    // Entradas del módulo por sede (opciones del inicio). La opción por la que
    // se entra define la sede activa: lo que se radique queda en esa sede y
    // solo se ven sus radicaciones. Cali usa el login general; Cartago tiene
    // el suyo. Con sesión abierta, entrar por la otra opción cambia de sede si
    // el rol la tiene habilitada en el Gestor de Permisos.
    Route::get('programacion-cirugia-cali', [App\Http\Controllers\Auth\AuthenticatedSessionController::class, 'ingresarCali'])
        ->name('programacion-cirugia-cali');
    Route::get('programacion-cirugia-cartago', [App\Http\Controllers\Auth\AuthenticatedSessionController::class, 'createCartago'])
        ->name('programacion-cirugia-cartago');
    Route::post('programacion-cirugia-cartago', [App\Http\Controllers\Auth\AuthenticatedSessionController::class, 'storeCartago'])
        ->middleware('guest')
        ->name('programacion-cirugia-cartago.store');

    // El acceso por rol a cada opción lo gobierna el Gestor de Permisos
    // (middleware permiso.auto): Operador y Super Admin pasan por defecto;
    // los demás roles requieren permiso explícito.
    Route::middleware(['auth', 'permiso.auto'])->group(function () {
        Route::get('programacion-cirugia', function () {
            return Inertia::render('tools/programacion-cirugia');
        })->name('programacion-cirugia');

        // Radicar Solicitud (radicación de casos Multi-CUPS / Multi-Autorización)
        Route::get('radicar-solicitud', [App\Http\Controllers\RadicarCasoController::class, 'index'])->name('radicar-solicitud');
        Route::get('radicar-solicitud/buscar-paciente', [App\Http\Controllers\RadicarCasoController::class, 'buscarPaciente'])->name('radicar-solicitud.buscar-paciente');
        Route::get('radicar-solicitud/buscar-cups', [App\Http\Controllers\RadicarCasoController::class, 'buscarCups'])->name('radicar-solicitud.buscar-cups');
        Route::post('radicar-solicitud/crear-paciente', [App\Http\Controllers\RadicarCasoController::class, 'crearPaciente'])->name('radicar-solicitud.crear-paciente');
        Route::post('radicar-solicitud/crear-especialidad', [App\Http\Controllers\RadicarCasoController::class, 'crearEspecialidad'])->name('radicar-solicitud.crear-especialidad');
        Route::get('radicar-solicitud/editar-paciente', [App\Http\Controllers\RadicarCasoController::class, 'editarPaciente'])->name('radicar-solicitud.editar-paciente');
        Route::put('radicar-solicitud/paciente/{user}', [App\Http\Controllers\RadicarCasoController::class, 'actualizarPaciente'])->name('radicar-solicitud.actualizar-paciente');
        Route::get('radicar-solicitud/buscar-caso', [App\Http\Controllers\RadicarCasoController::class, 'buscarCaso'])->name('radicar-solicitud.buscar-caso');
        Route::get('radicar-solicitud/{caso}/convenios', [App\Http\Controllers\RadicarCasoController::class, 'conveniosModificar'])->name('radicar-solicitud.convenios-modificar');
        Route::get('radicar-solicitud/{caso}/paquete', [App\Http\Controllers\RadicarCasoController::class, 'verPaquete'])->name('radicar-solicitud.paquete');
        Route::post('radicar-solicitud/{caso}/paquete', [App\Http\Controllers\RadicarCasoController::class, 'subirPaquete'])->name('radicar-solicitud.subir-paquete');
        // El adjunto de la cotización se entrega por una ruta con permisos,
        // no por la URL del disco: en S3 el bucket es privado.
        Route::get('radicar-solicitud/cotizacion/{cotizacion}/adjunto', [App\Http\Controllers\RadicarCasoController::class, 'verAdjuntoCotizacion'])->name('radicar-solicitud.cotizacion-adjunto');
        Route::get('radicar-solicitud/informe', [App\Http\Controllers\RadicarCasoController::class, 'informe'])->name('radicar-solicitud.informe');
        Route::get('radicar-solicitud/grilla-exportar', [App\Http\Controllers\RadicarCasoController::class, 'grillaExportar'])->name('radicar-solicitud.grilla-exportar');
        Route::get('radicar-solicitud/consulta', [App\Http\Controllers\RadicarCasoController::class, 'consulta'])->name('radicar-solicitud.consulta');
        Route::get('radicar-solicitud/consulta-general', [App\Http\Controllers\RadicarCasoController::class, 'consultaGeneral'])->name('radicar-solicitud.consulta-general');
        Route::get('radicar-solicitud/programados', [App\Http\Controllers\RadicarCasoController::class, 'programados'])->name('radicar-solicitud.programados');
        Route::get('radicar-solicitud/sin-paquete', [App\Http\Controllers\RadicarCasoController::class, 'sinPaquete'])->name('radicar-solicitud.sin-paquete');
        Route::get('radicar-solicitud/desactivadas', [App\Http\Controllers\RadicarCasoController::class, 'desactivadas'])->name('radicar-solicitud.desactivadas');
        Route::get('radicar-solicitud/seguimiento-radicados', [App\Http\Controllers\RadicarCasoController::class, 'seguimientoRadicados'])->name('radicar-solicitud.seguimiento-radicados');
        // Botón Activar de cada fila del modal de desactivadas. Va bajo
        // /desactivadas/{codrad} —y no bajo /{caso}— porque el parámetro no se
        // puede resolver por la ruta: el alcance global del modelo esconde las
        // radicaciones desactivadas, que son justo las que aquí se buscan.
        Route::post('radicar-solicitud/desactivadas/{codrad}/activar', [App\Http\Controllers\RadicarCasoController::class, 'activarCaso'])
            ->whereNumber('codrad')
            ->name('radicar-solicitud.activar-caso');
        // Botones de cada fila de la grilla "Ver programados". Van bajo
        // /programacion/{id} —y no bajo /{caso}— porque editan la programación
        // de cirugía, no la radicación: así el middleware los distingue y los
        // rige por la sub-vista "Grilla ver programados".
        Route::put('radicar-solicitud/programacion/{programacion}', [App\Http\Controllers\RadicarCasoController::class, 'actualizarProgramacion'])->name('radicar-solicitud.actualizar-programacion');
        Route::delete('radicar-solicitud/programacion/{programacion}', [App\Http\Controllers\RadicarCasoController::class, 'destroyProgramacion'])->name('radicar-solicitud.destroy-programacion');
        // Columnas Firma Anestesia y Firma Prof de la grilla "Ver programados":
        // abren el turno de firma (POST) y preguntan si ya firmaron (GET). Van
        // bajo /firma/{id}/{tipo} —y no bajo /{caso}— por lo mismo que las dos
        // anteriores: así el middleware las rige por la grilla de programados y
        // no por los permisos de la radicación.
        Route::post('radicar-solicitud/firma/{programacion}/{tipo}', [App\Http\Controllers\FirmaConsentimientoController::class, 'abrir'])->name('radicar-solicitud.firma-abrir');
        Route::get('radicar-solicitud/firma/{programacion}/{tipo}', [App\Http\Controllers\FirmaConsentimientoController::class, 'estado'])->name('radicar-solicitud.firma-estado');
        Route::get('radicar-solicitud/firma/{programacion}/{tipo}/imagen', [App\Http\Controllers\FirmaConsentimientoController::class, 'imagen'])->name('radicar-solicitud.firma-imagen');
        // Poner las firmas dentro del PDF. Lo hace el navegador con pdf-lib,
        // porque la librería de PHP no abre los PDF 1.5+ comprimidos en que
        // vienen buena parte de los escaneos: aquí se le dice de qué paquete
        // partir y qué firmas poner (GET), se le entrega ese PDF
        // (/paquete-firma) y se recibe el resultado (POST).
        Route::get('radicar-solicitud/firma/{programacion}', [App\Http\Controllers\FirmaConsentimientoController::class, 'estampado'])->name('radicar-solicitud.firma-estampado');
        Route::post('radicar-solicitud/firma/{programacion}', [App\Http\Controllers\FirmaConsentimientoController::class, 'recibirEstampado'])->name('radicar-solicitud.firma-recibir');
        Route::get('radicar-solicitud/paquete-firma/{programacion}', [App\Http\Controllers\FirmaConsentimientoController::class, 'paqueteBase'])->name('radicar-solicitud.paquete-firma');
        Route::post('radicar-solicitud/{caso}/seguimiento', [App\Http\Controllers\RadicarCasoController::class, 'aplicarModificacion'])->name('radicar-solicitud.seguimiento');
        Route::put('radicar-solicitud/{caso}', [App\Http\Controllers\RadicarCasoController::class, 'actualizarCaso'])->name('radicar-solicitud.actualizar-caso');
        Route::post('radicar-solicitud/{caso}/cotizaciones', [App\Http\Controllers\RadicarCasoController::class, 'guardarCotizaciones'])->name('radicar-solicitud.cotizaciones');
        Route::delete('radicar-solicitud/{caso}', [App\Http\Controllers\RadicarCasoController::class, 'destroyCaso'])->name('radicar-solicitud.destroy-caso');
        Route::post('radicar-solicitud', [App\Http\Controllers\RadicarCasoController::class, 'store'])->name('radicar-solicitud.store');

        // Gestión de Usuarios (CRUD)
        Route::get('gestion-usuarios', [App\Http\Controllers\UserManagementController::class, 'index'])->name('gestion-usuarios');
        Route::get('gestion-usuarios/exportar', [App\Http\Controllers\UserManagementController::class, 'exportar'])->name('gestion-usuarios.exportar');
        Route::post('gestion-usuarios', [App\Http\Controllers\UserManagementController::class, 'store'])->name('gestion-usuarios.store');
        Route::post('gestion-usuarios/importar-censo', [App\Http\Controllers\UserManagementController::class, 'importarCenso'])->name('gestion-usuarios.importar-censo');
        Route::post('gestion-usuarios/importar-usuarios', [App\Http\Controllers\UserManagementController::class, 'importarUsuarios'])->name('gestion-usuarios.importar-usuarios');
        Route::put('gestion-usuarios/{user}', [App\Http\Controllers\UserManagementController::class, 'update'])->name('gestion-usuarios.update');
        Route::delete('gestion-usuarios/{user}', [App\Http\Controllers\UserManagementController::class, 'destroy'])->name('gestion-usuarios.destroy');

        // Gestión Servicios (CRUD de la tabla serasignado)
        Route::get('gestion-servicios', [App\Http\Controllers\ServicioManagementController::class, 'index'])->name('gestion-servicios');
        Route::post('gestion-servicios', [App\Http\Controllers\ServicioManagementController::class, 'store'])->name('gestion-servicios.store');
        Route::put('gestion-servicios/{servicio}', [App\Http\Controllers\ServicioManagementController::class, 'update'])->whereNumber('servicio')->name('gestion-servicios.update');
        Route::delete('gestion-servicios/{servicio}', [App\Http\Controllers\ServicioManagementController::class, 'destroy'])->whereNumber('servicio')->name('gestion-servicios.destroy');
        Route::get('gestion-quirofano-qx', [App\Http\Controllers\QuirofanoQxController::class, 'index'])->name('gestion-quirofano-qx');
        Route::post('gestion-quirofano-qx', [App\Http\Controllers\QuirofanoQxController::class, 'store'])->name('gestion-quirofano-qx.store');
        Route::put('gestion-quirofano-qx/{quirofano}', [App\Http\Controllers\QuirofanoQxController::class, 'update'])->whereNumber('quirofano')->name('gestion-quirofano-qx.update');
        Route::delete('gestion-quirofano-qx/{quirofano}', [App\Http\Controllers\QuirofanoQxController::class, 'destroy'])->whereNumber('quirofano')->name('gestion-quirofano-qx.destroy');

        // Gestión de Roles (CRUD)
        Route::get('gestion-roles', [App\Http\Controllers\RoleManagementController::class, 'index'])->name('gestion-roles');
        Route::post('gestion-roles', [App\Http\Controllers\RoleManagementController::class, 'store'])->name('gestion-roles.store');
        Route::put('gestion-roles/{role}', [App\Http\Controllers\RoleManagementController::class, 'update'])->name('gestion-roles.update');
        Route::delete('gestion-roles/{role}', [App\Http\Controllers\RoleManagementController::class, 'destroy'])->name('gestion-roles.destroy');

        // Asignación de Estados a Roles (CRUD)
        Route::get('asignacion-estados', [App\Http\Controllers\AsignacionEstadosController::class, 'index'])->name('asignacion-estados');
        Route::post('asignacion-estados', [App\Http\Controllers\AsignacionEstadosController::class, 'store'])->name('asignacion-estados.store');
        Route::put('asignacion-estados/{role}', [App\Http\Controllers\AsignacionEstadosController::class, 'update'])->name('asignacion-estados.update');
        Route::delete('asignacion-estados/{role}', [App\Http\Controllers\AsignacionEstadosController::class, 'destroy'])->name('asignacion-estados.destroy');

        // Gestor de Permisos (solo Super Admin; validado en el controlador)
        Route::get('gestor-permisos', [App\Http\Controllers\GestorPermisosController::class, 'index'])->name('gestor-permisos');
        Route::post('gestor-permisos/{role}', [App\Http\Controllers\GestorPermisosController::class, 'guardar'])->name('gestor-permisos.guardar');

        // Herramientas - Seguimiento: bitácora de actividad (solo consulta)
        Route::get('herramientas-seguimiento', [App\Http\Controllers\AuditoriaController::class, 'index'])->name('herramientas-seguimiento');

        // Gestión de EPS (CRUD)
        Route::get('gestion-eps', [App\Http\Controllers\EpsController::class, 'index'])->name('gestion-eps');
        Route::post('gestion-eps', [App\Http\Controllers\EpsController::class, 'store'])->name('gestion-eps.store');
        Route::put('gestion-eps/{eps}', [App\Http\Controllers\EpsController::class, 'update'])->name('gestion-eps.update');
        Route::delete('gestion-eps/{eps}', [App\Http\Controllers\EpsController::class, 'destroy'])->name('gestion-eps.destroy');

        // Gestión Convenios (CRUD)
        Route::get('gestion-convenios', [App\Http\Controllers\ConvenioController::class, 'index'])->name('gestion-convenios');
        Route::post('gestion-convenios', [App\Http\Controllers\ConvenioController::class, 'store'])->name('gestion-convenios.store');
        Route::put('gestion-convenios/{convenio}', [App\Http\Controllers\ConvenioController::class, 'update'])->name('gestion-convenios.update');
        Route::delete('gestion-convenios/{convenio}', [App\Http\Controllers\ConvenioController::class, 'destroy'])->name('gestion-convenios.destroy');

        // Gestión de Régimen (mini CRUD embebido en Gestión Convenios)
        Route::post('gestion-regimen', [App\Http\Controllers\RegimenController::class, 'store'])->name('gestion-regimen.store');
        Route::put('gestion-regimen/{regimen}', [App\Http\Controllers\RegimenController::class, 'update'])->name('gestion-regimen.update');
        Route::delete('gestion-regimen/{regimen}', [App\Http\Controllers\RegimenController::class, 'destroy'])->name('gestion-regimen.destroy');

        // Gestión de Especialidades (CRUD)
        Route::get('gestion-especialidades', [App\Http\Controllers\EspecialidadController::class, 'index'])->name('gestion-especialidades');
        Route::post('gestion-especialidades', [App\Http\Controllers\EspecialidadController::class, 'store'])->name('gestion-especialidades.store');
        Route::put('gestion-especialidades/{especialidad}', [App\Http\Controllers\EspecialidadController::class, 'update'])->name('gestion-especialidades.update');
        Route::delete('gestion-especialidades/{especialidad}', [App\Http\Controllers\EspecialidadController::class, 'destroy'])->name('gestion-especialidades.destroy');

        // Gestión de Sub Especialidades (CRUD)
        Route::get('gestion-subespecialidades', [App\Http\Controllers\SubEspecialidadController::class, 'index'])->name('gestion-subespecialidades');
        Route::post('gestion-subespecialidades', [App\Http\Controllers\SubEspecialidadController::class, 'store'])->name('gestion-subespecialidades.store');
        Route::put('gestion-subespecialidades/{subespecialidad}', [App\Http\Controllers\SubEspecialidadController::class, 'update'])->name('gestion-subespecialidades.update');
        Route::delete('gestion-subespecialidades/{subespecialidad}', [App\Http\Controllers\SubEspecialidadController::class, 'destroy'])->name('gestion-subespecialidades.destroy');

        // Gestión de Tipo de Documento (CRUD)
        Route::get('gestion-tipo-documento', [App\Http\Controllers\TipoDocumentoController::class, 'index'])->name('gestion-tipo-documento');
        Route::post('gestion-tipo-documento', [App\Http\Controllers\TipoDocumentoController::class, 'store'])->name('gestion-tipo-documento.store');
        Route::put('gestion-tipo-documento/{tipoDocumento}', [App\Http\Controllers\TipoDocumentoController::class, 'update'])->name('gestion-tipo-documento.update');
        Route::delete('gestion-tipo-documento/{tipoDocumento}', [App\Http\Controllers\TipoDocumentoController::class, 'destroy'])->name('gestion-tipo-documento.destroy');

        // Gestión de CUPS (CRUD)
        Route::get('gestion-cups', [App\Http\Controllers\CupsManagementController::class, 'index'])->name('gestion-cups');
        Route::post('gestion-cups', [App\Http\Controllers\CupsManagementController::class, 'store'])->name('gestion-cups.store');
        Route::put('gestion-cups/{cups}', [App\Http\Controllers\CupsManagementController::class, 'update'])->name('gestion-cups.update');
        Route::delete('gestion-cups/{cups}', [App\Http\Controllers\CupsManagementController::class, 'destroy'])->name('gestion-cups.destroy');

        // Gestión CUPS / EPS (asociación EPS ↔ CUPS)
        Route::get('gestion-cups-eps', [App\Http\Controllers\CupsEpsController::class, 'index'])->name('gestion-cups-eps');
        Route::get('gestion-cups-eps/buscar-cups', [App\Http\Controllers\CupsEpsController::class, 'buscarCups'])->name('gestion-cups-eps.buscar-cups');
        Route::post('gestion-cups-eps', [App\Http\Controllers\CupsEpsController::class, 'store'])->name('gestion-cups-eps.store');
        Route::put('gestion-cups-eps/{cupsEps}', [App\Http\Controllers\CupsEpsController::class, 'update'])->name('gestion-cups-eps.update');
        Route::delete('gestion-cups-eps/{cupsEps}', [App\Http\Controllers\CupsEpsController::class, 'destroy'])->name('gestion-cups-eps.destroy');

        // Gestión de Motivo (CRUD)
        Route::get('gestion-motivo', [App\Http\Controllers\MotivoManagementController::class, 'index'])->name('gestion-motivo');
        Route::post('gestion-motivo', [App\Http\Controllers\MotivoManagementController::class, 'store'])->name('gestion-motivo.store');
        Route::put('gestion-motivo/{motivo}', [App\Http\Controllers\MotivoManagementController::class, 'update'])->name('gestion-motivo.update');
        Route::delete('gestion-motivo/{motivo}', [App\Http\Controllers\MotivoManagementController::class, 'destroy'])->name('gestion-motivo.destroy');

        // Gestión Estado (CRUD)
        Route::get('gestion-estado', [App\Http\Controllers\EstRadicadoController::class, 'index'])->name('gestion-estado');
        Route::post('gestion-estado', [App\Http\Controllers\EstRadicadoController::class, 'store'])->name('gestion-estado.store');
        Route::put('gestion-estado/{estado}', [App\Http\Controllers\EstRadicadoController::class, 'update'])->name('gestion-estado.update');
        Route::delete('gestion-estado/{estado}', [App\Http\Controllers\EstRadicadoController::class, 'destroy'])->name('gestion-estado.destroy');

        // Gestión Estado Secundario (CRUD)
        Route::get('gestion-estado-secundario', [App\Http\Controllers\EstRadisecundarioController::class, 'index'])->name('gestion-estado-secundario');
        Route::post('gestion-estado-secundario', [App\Http\Controllers\EstRadisecundarioController::class, 'store'])->name('gestion-estado-secundario.store');
        Route::put('gestion-estado-secundario/{estado}', [App\Http\Controllers\EstRadisecundarioController::class, 'update'])->name('gestion-estado-secundario.update');
        Route::delete('gestion-estado-secundario/{estado}', [App\Http\Controllers\EstRadisecundarioController::class, 'destroy'])->name('gestion-estado-secundario.destroy');
    });

    Route::get('page-numbers', function () {
        return Inertia::render('tools/page-numbers');
    })->name('page-numbers');

    Route::get('watermark-pdf', function () {
        return Inertia::render('tools/watermark-pdf');
    })->name('watermark-pdf');

    Route::get('sort-pdf', function () {
        return Inertia::render('tools/sort-pdf');
    })->name('sort-pdf');

    Route::get('crop-pdf', function () {
        return Inertia::render('tools/crop-pdf');
    })->name('crop-pdf');

    Route::get('powerpoint-to-pdf', function () {
        return Inertia::render('tools/powerpoint-to-pdf');
    })->name('powerpoint-to-pdf');

    Route::get('excel-to-pdf', function () {
        return Inertia::render('tools/excel-to-pdf');
    })->name('excel-to-pdf');

    Route::get('resume-document', function () {
        return Inertia::render('tools/resume-document');
    })->name('resume-document');

    Route::get('sign-pdf', function () {
        return Inertia::render('tools/sign-pdf');
    })->name('sign-pdf');

    Route::get('protect-pdf', function () {
        return Inertia::render('tools/protect-pdf');
    })->name('protect-pdf');

    Route::get('cups', function () {
        return Inertia::render('tools/cups');
    })->name('cups');

    Route::get('evarisdrop', function () {
        return Inertia::render('tools/evarisdrop');
    })->name('evarisdrop');

    // API endpoints for tools
    Route::post('word-to-pdf/convert', [App\Http\Controllers\WordToPDFController::class, 'convert'])->name('word-to-pdf.convert');
    Route::post('powerpoint-to-pdf/convert', [App\Http\Controllers\PowerPointToPDFController::class, 'convert'])->name('powerpoint-to-pdf.convert');
    Route::post('excel-to-pdf/convert', [App\Http\Controllers\ExcelToPDFController::class, 'convert'])->name('excel-to-pdf.convert');
    // Ruta pública que consume el cupo de Groq: se limita por IP.
    Route::post('resume-document/generate', [App\Http\Controllers\ResumeDocumentController::class, 'generate'])
        ->middleware('throttle:6,1')
        ->name('resume-document.generate');
    // Proteger PDF cifra en el navegador; aquí solo llega la firma con certificado.
    Route::post('sign-pdf/certificate', [App\Http\Controllers\SignPDFController::class, 'certificate'])
        ->middleware('throttle:20,1')
        ->name('sign-pdf.certificate');
    Route::post('sign-pdf/sign', [App\Http\Controllers\SignPDFController::class, 'sign'])
        ->middleware('throttle:20,1')
        ->name('sign-pdf.sign');
    // Cada página o imagen es una petición a OCR.space: se limita por IP.
    Route::post('ocr-extract/extract', [App\Http\Controllers\OCRController::class, 'extract'])
        ->middleware('throttle:30,1')
        ->name('ocr-extract.extract');

    // Firma del consentimiento informado: lo que abre el QR que se muestra en
    // las columnas Firma Anestesia y Firma Prof de "Ver programados".
    //
    // Va fuera del grupo con sesión a propósito: quien firma es el
    // anestesiólogo o el profesional desde su celular, y no tiene usuario en la
    // aplicación. Lo único que autoriza es el token de 64 caracteres del
    // enlace, que es de un solo uso y vence en horas. El límite por IP está
    // para que ese token no se pueda adivinar a fuerza de intentos.
    Route::get('firma-consentimiento/{token}', [App\Http\Controllers\FirmaConsentimientoController::class, 'formulario'])
        ->where('token', '[A-Za-z0-9]{64}')
        ->middleware('throttle:30,1')
        ->name('firma-consentimiento.formulario');
    Route::post('firma-consentimiento/{token}', [App\Http\Controllers\FirmaConsentimientoController::class, 'guardar'])
        ->where('token', '[A-Za-z0-9]{64}')
        ->middleware('throttle:20,1')
        ->name('firma-consentimiento.guardar');

});

// API Routes for Tool Popularity System
Route::prefix('api/tools')->name('api.tools.')->group(function () {
    Route::post('click', [App\Http\Controllers\ToolPopularityController::class, 'recordClick'])->name('click');
    Route::get('popular', [App\Http\Controllers\ToolPopularityController::class, 'getPopularTools'])->name('popular');
    Route::get('{toolId}/stats', [App\Http\Controllers\ToolPopularityController::class, 'getToolStats'])->name('stats');
});

Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('dashboard', function () {
        return Inertia::render('dashboard');
    })->name('dashboard');
});

require __DIR__.'/settings.php';
require __DIR__.'/auth.php';
