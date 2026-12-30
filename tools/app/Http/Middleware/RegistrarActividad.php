<?php

namespace App\Http\Middleware;

use App\Models\Permiso;
use App\Support\RegistroAuditoria;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * Deja en la bitácora los pasos que no guardan nada en la base: a qué vista
 * entró el usuario, qué consultó, qué exportó y qué documento abrió.
 *
 * Lo que sí guarda lo registra AuditoriaObserver con su detalle; aquí solo se
 * anota si la petición terminó sin dejar ningún registro (por ejemplo, la
 * asignación de estados o convertir un documento).
 */
class RegistrarActividad
{
    private const ULTIMO_PASO = 'auditoria_ultimo_paso';

    /**
     * Consultas y descargas: ruta => [evento, módulo, descripción]. {x} se
     * reemplaza por el parámetro de la ruta.
     */
    private const PASOS = [
        'tools.radicar-solicitud.buscar-caso' => ['consulta', 'Radicaciones', 'Buscó una radicación'],
        'tools.radicar-solicitud.buscar-paciente' => ['consulta', 'Radicaciones', 'Buscó un paciente'],
        'tools.radicar-solicitud.editar-paciente' => ['consulta', 'Radicaciones', 'Abrió los datos de un paciente para editar'],
        'tools.radicar-solicitud.consulta' => ['consulta', 'Radicaciones', 'Hizo una consulta en Consultas'],
        'tools.radicar-solicitud.consulta-general' => ['consulta', 'Radicaciones', 'Hizo una consulta en Consulta General'],
        'tools.radicar-solicitud.informe' => ['consulta', 'Radicaciones', 'Generó un informe'],
        'tools.radicar-solicitud.programados' => ['consulta', 'Radicaciones', 'Consultó los programados'],
        'tools.radicar-solicitud.sin-paquete' => ['consulta', 'Radicaciones', 'Consultó las radicaciones sin paquete'],
        'tools.radicar-solicitud.desactivadas' => ['consulta', 'Radicaciones', 'Consultó las radicaciones desactivadas'],
        'tools.radicar-solicitud.seguimiento-radicados' => ['exportacion', 'Radicaciones', 'Generó el Seguimiento Radicados'],
        'tools.radicar-solicitud.grilla-exportar' => ['exportacion', 'Radicaciones', 'Exportó la grilla de radicaciones'],
        'tools.gestion-usuarios.exportar' => ['exportacion', 'Usuarios', 'Exportó el listado de usuarios'],
        'equipo.instalador' => ['exportacion', 'Herramientas', 'Descargó el instalador para identificar su equipo'],
        'tools.radicar-solicitud.paquete' => ['consulta', 'Radicaciones', 'Abrió el paquete (PDF) de la radicación #{caso}'],
        'tools.radicar-solicitud.cotizacion-adjunto' => ['consulta', 'Radicaciones', 'Abrió el adjunto de la cotización #{cotizacion}'],
        'api.transfer.download' => ['proceso', 'Herramientas', 'Descargó un archivo de Evarisdrop'],
    ];

    /** Procesos que no guardan datos auditados. */
    private const PROCESOS = [
        'tools.asignacion-estados.store' => ['Roles y permisos', 'Asignó estados a un rol'],
        'tools.asignacion-estados.update' => ['Roles y permisos', 'Modificó los estados asignados a un rol'],
        'tools.asignacion-estados.destroy' => ['Roles y permisos', 'Quitó los estados asignados a un rol'],
        'tools.word-to-pdf.convert' => ['Herramientas', 'Convirtió un Word a PDF'],
        'tools.excel-to-pdf.convert' => ['Herramientas', 'Convirtió un Excel a PDF'],
        'tools.powerpoint-to-pdf.convert' => ['Herramientas', 'Convirtió un PowerPoint a PDF'],
        'tools.ocr-extract.extract' => ['Herramientas', 'Extrajo texto de una imagen (OCR)'],
        'tools.resume-document.generate' => ['Herramientas', 'Generó el resumen de un documento'],
        'tools.sign-pdf.certificate' => ['Herramientas', 'Generó un certificado para firmar PDF'],
        'tools.sign-pdf.sign' => ['Herramientas', 'Firmó un PDF'],
        'tools.gestion-usuarios.importar-censo' => ['Usuarios', 'Usó Importar Censo Hospitalario'],
        'tools.gestion-usuarios.importar-usuarios' => ['Usuarios', 'Usó Importar usuarios Nuevos'],
        'tools.radicar-solicitud.firma-recibir' => ['Radicaciones', 'Guardó el paquete firmado de la programación #{programacion}'],
        'api.transfer.request' => ['Herramientas', 'Envió un archivo por Evarisdrop'],
    ];

    /** Filtros que se anotan junto a la consulta, con su nombre legible. */
    private const FILTROS = [
        'q' => 'búsqueda',
        'documento' => 'documento',
        'consecutivo' => 'consecutivo',
        'medico' => 'médico',
        'especialidad' => 'especialidad',
        'subespecialidad' => 'subespecialidad',
        'estado' => 'estado',
        'ambito' => 'ámbito',
        'eps' => 'EPS',
        'tipo' => 'tipo',
        'desde' => 'desde',
        'hasta' => 'hasta',
        'fechaInicial' => 'fecha inicial',
        'fechaFinal' => 'fecha final',
        'programadoInicial' => 'programado desde',
        'programadoFinal' => 'programado hasta',
        'vencimientoInicial' => 'vencimiento desde',
        'vencimientoFinal' => 'vencimiento hasta',
    ];

    /** Nombre de las vistas que no están en el Gestor de Permisos. */
    private const VISTAS = [
        'home' => 'Inicio',
        'dashboard' => 'Panel principal',
        'profile.edit' => 'Perfil',
        'password.edit' => 'Cambiar contraseña',
        'appearance.edit' => 'Apariencia',
        'two-factor.show' => 'Autenticación en dos pasos',
        'tools.gestor-permisos' => 'Gestor de Permisos',
        'tools.qr-generator' => 'Generador de QR',
        'tools.pdf-compress' => 'Comprimir PDF',
        'tools.ocr-extract' => 'Extraer texto (OCR)',
        'tools.merge-pdfs' => 'Unir PDF',
        'tools.split-pdf' => 'Dividir PDF',
        'tools.sort-pdf' => 'Ordenar PDF',
        'tools.crop-pdf' => 'Recortar PDF',
        'tools.rotate-pdf' => 'Rotar PDF',
        'tools.protect-pdf' => 'Proteger PDF',
        'tools.sign-pdf' => 'Firmar PDF',
        'tools.watermark-pdf' => 'Marca de agua en PDF',
        'tools.page-numbers' => 'Numerar páginas de PDF',
        'tools.pdf-to-images' => 'PDF a imágenes',
        'tools.images-to-pdf' => 'Imágenes a PDF',
        'tools.images-to-word' => 'Imágenes a Word',
        'tools.word-to-pdf' => 'Word a PDF',
        'tools.excel-to-pdf' => 'Excel a PDF',
        'tools.powerpoint-to-pdf' => 'PowerPoint a PDF',
        'tools.resume-document' => 'Resumir documento',
        'tools.cups' => 'CUPS',
        'tools.evarisdrop' => 'Evarisdrop',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $antes = RegistroAuditoria::registrados();
        $response = $next($request);

        try {
            $this->registrar($request, $response, RegistroAuditoria::registrados() > $antes);
        } catch (\Throwable $e) {
            Log::warning('No se pudo registrar la actividad: '.$e->getMessage());
        }

        return $response;
    }

    private function registrar(Request $request, Response $response, bool $yaRegistrado): void
    {
        $ruta = (string) $request->route()?->getName();

        if (! $request->user() || $ruta === '' || $response->getStatusCode() >= 400) {
            return;
        }

        if ($request->isMethod('GET')) {
            isset(self::PASOS[$ruta])
                ? $this->registrarPaso($request, $response, $ruta)
                : $this->registrarVista($request, $response, $ruta);

            return;
        }

        if ($yaRegistrado || ! isset(self::PROCESOS[$ruta]) || $this->fueRechazado($request)) {
            return;
        }

        [$modulo, $descripcion] = self::PROCESOS[$ruta];
        $this->anotar($request, 'proceso', $modulo, $this->completar($request, $descripcion));
    }

    private function registrarPaso(Request $request, Response $response, string $ruta): void
    {
        // Sin permiso se devuelve a otra página del sitio: no consultó nada. Un
        // PDF guardado en S3 también redirige, pero hacia afuera.
        if ($response->isRedirection()
            && in_array(parse_url((string) $response->headers->get('Location'), PHP_URL_HOST), [null, $request->getHost()], true)) {
            return;
        }

        // Mientras se escribe el documento se consulta varias veces: solo
        // interesa la búsqueda que encontró algo.
        if ($response instanceof JsonResponse && (($response->getData(true)['found'] ?? null) === false)) {
            return;
        }

        [$evento, $modulo, $descripcion] = self::PASOS[$ruta];
        $descripcion = $this->completar($request, $descripcion).$this->filtros($request);

        // El visor de PDF y los refrescos repiten la misma petición. Una
        // exportación sí se anota cada vez.
        if ($evento === 'exportacion' || $this->esPasoNuevo($request, $descripcion)) {
            $this->anotar($request, $evento, $modulo, $descripcion);
        }
    }

    private function registrarVista(Request $request, Response $response, string $ruta): void
    {
        // Redirecciones, datos sueltos y recargas parciales no son entrar a
        // una vista.
        if ($response->getStatusCode() !== 200
            || $request->headers->has('X-Inertia-Partial-Data')
            || ($response instanceof JsonResponse && ! $request->headers->has('X-Inertia'))) {
            return;
        }

        $vista = self::VISTAS[$ruta]
            ?? collect(Permiso::VISTAS)->firstWhere('key', str_replace('tools.', '', $ruta))['titulo']
            ?? null;

        // Buscar, filtrar o pasar de página dentro de la misma vista no cuenta
        // como entrar otra vez.
        if ($vista !== null && $this->esPasoNuevo($request, 'vista:'.$ruta)) {
            $this->anotar($request, 'navegacion', 'Navegación', 'Ingresó a '.$vista);
        }
    }

    /** ¿Es distinto del último paso que dio en esta sesión? */
    private function esPasoNuevo(Request $request, string $paso): bool
    {
        if (! $request->hasSession()) {
            return true;
        }

        $clave = hash('sha256', $paso);
        if ($request->session()->get(self::ULTIMO_PASO) === $clave) {
            return false;
        }

        $request->session()->put(self::ULTIMO_PASO, $clave);

        return true;
    }

    /** La validación o el controlador devolvieron un error. */
    private function fueRechazado(Request $request): bool
    {
        return $request->hasSession()
            && ($request->session()->has('errors') || $request->session()->has('error'));
    }

    private function filtros(Request $request): string
    {
        $usados = [];

        foreach (self::FILTROS as $clave => $nombre) {
            $valor = $request->query($clave);
            if (is_string($valor) && trim($valor) !== '') {
                $usados[] = $nombre.': '.mb_substr(trim($valor), 0, 60);
            }
        }

        return $usados === [] ? '' : ' ('.implode(', ', $usados).')';
    }

    private function completar(Request $request, string $descripcion): string
    {
        return (string) preg_replace_callback(
            '/\{(\w+)\}/',
            fn (array $m) => (string) $request->route()?->originalParameter($m[1]),
            $descripcion,
        );
    }

    private function anotar(Request $request, string $evento, string $modulo, string $descripcion): void
    {
        RegistroAuditoria::registrar($evento, $descripcion, $modulo, null, null, $request->user());
    }
}
