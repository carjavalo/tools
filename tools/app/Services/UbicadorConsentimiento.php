<?php

namespace App\Services;

use App\Models\FirmaConsentimiento;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Smalot\PdfParser\Parser;
use Smalot\PdfParser\XObject\Form;

/**
 * Encuentra, dentro del paquete PDF de una radicación, dónde van las firmas
 * del consentimiento informado: en qué página está cada bloque y en qué punto
 * exacto de esa página se escriben el nombre, el documento y la firma.
 *
 * Aquí solo se busca. El dibujo sobre el PDF se hace en el navegador, con
 * pdf-lib (resources/js/lib/estampar-consentimiento.ts), por la misma razón
 * por la que ya se unen allí los paquetes: la librería de PHP que reescribe
 * PDF (FPDI, versión libre) no abre los PDF 1.5+ con tablas de referencias
 * comprimidas, y así vienen buena parte de los escaneos del hospital.
 * Localizar sí se puede hacer aquí, porque para leer el texto se usa
 * smalot/pdfparser, que esos PDF sí los abre.
 *
 * El orden de los documentos escaneados dentro del paquete cambia de un caso a
 * otro, así que la página no se busca por su número sino por el texto del
 * bloque que debe firmarse:
 *
 *   - anestesia:   «ANESTESIÓLOGO RESPONSABLE DEL PROCEDIMIENTO ANESTÉSICO
 *                   (EN CASO DE SER DIFERENTE AL QUE SOLICITA EL CONSENTIMIENTO)»
 *   - profesional: «PERSONAL DE SALUD QUIEN REALIZA EL PROCEDIMIENTO
 *                   (EN CASO DE SER DIFERENTE AL QUE SOLICITA EL CONSENTIMIENTO)»
 *
 * Dentro de esa página se buscan las etiquetas "Nombre", "Documento de
 * Identidad" y "Firma del …" que van DEBAJO del encabezado del bloque —no las
 * del bloque de quien solicita el consentimiento, que están arriba—.
 *
 * Cuando la página viene escaneada como imagen no hay texto que buscar: ahí el
 * usuario señala los tres puntos sobre la imagen de la página desde el modal
 * del QR, y esas coordenadas se guardan como si se hubieran encontrado.
 *
 * Todas las coordenadas van en puntos del PDF, con el origen abajo a la
 * izquierda, que es el sistema que usan tanto el PDF como pdf-lib.
 */
class UbicadorConsentimiento
{
    /**
     * Qué texto identifica la página de cada tipo de firma. Se compara contra
     * el texto de la página normalizado (sin tildes, en mayúsculas y con los
     * espacios colapsados), por lo que el patrón también va sin tildes.
     *
     * 'PROCEDIM\w*' cubre la errata «PROCEDIMEINTO», que aparece en algunos de
     * los formatos impresos del consentimiento.
     */
    private const MARCADORES = [
        FirmaConsentimiento::ANESTESIA => '/ANESTESIOLOGO\s+RESPONSABLE\s+DEL\s+PROCEDIM\w*\s+ANESTESIC/u',
        FirmaConsentimiento::PROFESIONAL => '/PERSONAL\s+DE\s+SALUD\s+QUIEN\s+REALIZA\s+EL\s+PROCEDIM/u',
    ];

    /** Hasta dónde, por debajo del encabezado, se aceptan sus etiquetas (pt). */
    private const ALCANCE_BLOQUE = 260.0;

    /**
     * Busca en el paquete la página que lleva el bloque de firma del tipo
     * pedido y, dentro de ella, dónde escribir.
     *
     * Devuelve null cuando el paquete no trae ese bloque como texto: o no está
     * el consentimiento, o la página vino escaneada como imagen. Quien llama
     * decide qué hacer (pedir la página a mano).
     *
     * @return array{pagina: int, nombre: ?array{float, float}, documento: ?array{float, float}, firma: ?array{float, float}, piso: ?float, encabezado: float}|null
     */
    public function ubicar(string $pdf, string $tipo): ?array
    {
        $patron = self::MARCADORES[$tipo] ?? null;
        if ($patron === null) {
            return null;
        }

        try {
            $documento = (new Parser)->parseContent($pdf);
            $paginas = $documento->getPages();
        } catch (\Throwable $e) {
            Log::warning('No se pudo leer el texto del paquete para ubicar el consentimiento', [
                'tipo' => $tipo,
                'error' => $e->getMessage(),
            ]);

            return null;
        }

        foreach ($paginas as $indice => $pagina) {
            try {
                $texto = $this->normalizar($pagina->getText());
            } catch (\Throwable) {
                continue;
            }

            if (! preg_match($patron, $texto)) {
                continue;
            }

            $sitio = $this->ubicarEnPagina($pagina, $patron);
            $sitio['pagina'] = $indice + 1;

            return $sitio;
        }

        return null;
    }

    /**
     * Dentro de la página ya identificada, posición de cada etiqueta del
     * bloque. Si no se logran leer las coordenadas se devuelven nulas y el
     * estampado se hace con el recuadro completo.
     *
     * Se intenta primero con el contenido propio de la página y, si de ahí no
     * sale el bloque, con el de cada XObject de formulario que tenga dentro:
     * un paquete que ya se firmó una vez quedó reescrito por FPDI y entonces
     * todo su contenido vive dentro de uno de esos XObject, no en la página.
     *
     * @return array{nombre: ?array{float, float}, documento: ?array{float, float}, firma: ?array{float, float}, piso: ?float, encabezado: float}
     */
    private function ubicarEnPagina(mixed $pagina, string $patron): array
    {
        foreach ($this->contenidos($pagina, 0) as $textos) {
            $sitio = $this->ubicarEnTextos($textos, $patron);
            if ($sitio !== null) {
                return $sitio;
            }
        }

        return ['nombre' => null, 'documento' => null, 'firma' => null, 'piso' => null, 'encabezado' => 0.0];
    }

    /**
     * Los juegos de texto con coordenadas donde puede estar el bloque: el de la
     * página y los de sus XObject de formulario, de afuera hacia adentro.
     *
     * FPDI coloca cada página importada a escala 1 y en el origen, así que las
     * coordenadas del XObject son las mismas de la página y no hay que
     * transformarlas.
     *
     * @return iterable<int, array<int, array{x: float, y: float, texto: string}>>
     */
    private function contenidos(mixed $contenedor, int $nivel): iterable
    {
        yield $this->textosConCoordenadas($contenedor);

        // Un paquete firmado dos veces queda con una plantilla dentro de otra;
        // más de tres niveles ya no es un paquete sino un PDF enrevesado.
        if ($nivel >= 3) {
            return;
        }

        try {
            $xobjects = $contenedor->getXObjects();
        } catch (\Throwable) {
            return;
        }

        foreach ($xobjects as $xobject) {
            if ($xobject instanceof Form) {
                yield from $this->contenidos($xobject, $nivel + 1);
            }
        }
    }

    /**
     * Texto con su posición. Cada item de getDataTm() es [matriz de texto,
     * texto]; las dos últimas posiciones de la matriz son las coordenadas X e Y
     * en el espacio del PDF (origen abajo a la izquierda).
     *
     * @return array<int, array{x: float, y: float, texto: string}>
     */
    private function textosConCoordenadas(mixed $contenedor): array
    {
        try {
            $items = $contenedor->getDataTm();
        } catch (\Throwable) {
            return [];
        }

        $textos = [];
        foreach ($items as $item) {
            $matriz = $item[0] ?? null;
            $texto = $this->normalizar((string) ($item[1] ?? ''));
            if (! is_array($matriz) || count($matriz) < 6 || $texto === '') {
                continue;
            }
            $textos[] = ['x' => (float) $matriz[4], 'y' => (float) $matriz[5], 'texto' => $texto];
        }

        return $textos;
    }

    /**
     * Posición de las etiquetas del bloque dentro de un juego de textos, o null
     * si ese juego no lo contiene.
     *
     * @param  array<int, array{x: float, y: float, texto: string}>  $textos
     * @return array{nombre: ?array{float, float}, documento: ?array{float, float}, firma: ?array{float, float}, piso: ?float, encabezado: float}|null
     */
    private function ubicarEnTextos(array $textos, string $patron): ?array
    {
        if ($textos === []) {
            return null;
        }

        // El encabezado del bloque puede venir partido en varios trozos; sirve
        // el primero, que es donde empieza. El tope de largo descarta el item
        // artificial en que algunos PDF devuelven la página entera como un solo
        // texto: ahí la coordenada no corresponde a ninguna línea.
        $encabezado = null;
        foreach ($textos as $t) {
            if (mb_strlen($t['texto']) > 200) {
                continue;
            }
            if (preg_match($patron, $t['texto'])
                || preg_match('/^(ANESTESIOLOGO\s+RESPONSABLE|PERSONAL\s+DE\s+SALUD\s+QUIEN\s+REALIZA)/u', $t['texto'])) {
                $encabezado = $t;
                break;
            }
        }

        if ($encabezado === null) {
            return null;
        }

        // Lo que queda por debajo del encabezado, de arriba hacia abajo: así el
        // primer "Nombre" que aparezca es el del bloque y no el del bloque de
        // quien solicita el consentimiento, que está más arriba.
        $debajo = array_values(array_filter(
            $textos,
            fn (array $t) => $t['y'] < $encabezado['y'] - 1
                && $t['y'] > $encabezado['y'] - self::ALCANCE_BLOQUE,
        ));
        usort($debajo, fn (array $a, array $b) => $b['y'] <=> $a['y']);

        $buscar = function (string $expresion) use ($debajo): ?array {
            foreach ($debajo as $t) {
                if (preg_match($expresion, $t['texto'])) {
                    return [$t['x'], $t['y']];
                }
            }

            return null;
        };

        $firma = $buscar('/^FIRMA\s+DE[LS]?\b/u');
        $nombre = $buscar('/^NOMBRE\b/u');
        $documento = $buscar('/^DOCUMENTO\s+DE\s+IDENTIDAD/u');

        // El encabezado sin ninguna de sus etiquetas debajo no es el bloque que
        // se busca: puede ser el índice del documento o un texto suelto. Quien
        // llama sigue probando con el resto del contenido de la página.
        if ($firma === null && $nombre === null && $documento === null) {
            return null;
        }

        // Hasta dónde puede crecer la firma hacia abajo: la primera línea de
        // texto que haya después de su etiqueta. Sin eso, una firma alta se
        // montaría sobre el párrafo siguiente.
        $piso = null;
        if ($firma !== null) {
            foreach ($debajo as $t) {
                if ($t['y'] < $firma[1] - 2) {
                    $piso = $t['y'];
                    break;
                }
            }
        }

        return [
            'nombre' => $nombre,
            'documento' => $documento,
            'firma' => $firma,
            'piso' => $piso,
            'encabezado' => $encabezado['y'],
        ];
    }

    /**
     * Dónde están los dos bloques de firma del paquete, para guardarlos junto
     * con la firma.
     *
     * Se leen los dos de una vez —aunque solo se vaya a firmar uno— porque el
     * paquete original es la única oportunidad de leerlos: al estampar la
     * primera firma, FPDI lo reescribe y el texto queda dentro de un XObject,
     * donde las coordenadas ya no se pueden recuperar.
     *
     * @return array<string, array<string, mixed>> por tipo de firma
     */
    public function ubicarTodo(string $pdf): array
    {
        $mapa = [];

        foreach (array_keys(self::MARCADORES) as $tipo) {
            $sitio = $this->ubicar($pdf, $tipo);
            if ($sitio !== null) {
                $mapa[$tipo] = $sitio;
            }
        }

        return $mapa;
    }

    /**
     * Combina lo que se acaba de leer del paquete con lo guardado de una firma
     * anterior del mismo caso, y se queda con lo mejor de cada tipo.
     *
     * Lo guardado solo se hereda cuando sigue cuadrando: o la búsqueda de hoy
     * no encontró la página (paquete ya reescrito) o la encontró en la misma
     * página de entonces. Si el bloque aparece hoy en otra página, el paquete
     * cambió y lo viejo no sirve.
     *
     * @param  array<string, array<string, mixed>>  $recien
     * @param  array<string, mixed>|null  $guardado
     * @return array<string, array<string, mixed>>
     */
    public function combinarUbicaciones(array $recien, ?array $guardado): array
    {
        $mapa = $recien;

        foreach ((array) $guardado as $tipo => $anterior) {
            if (! is_array($anterior) || ! isset($anterior['pagina'])) {
                continue;
            }

            $hoy = $mapa[$tipo] ?? null;

            // Lo que alguien señaló a mano sobre la página manda siempre: lo
            // marcó mirando el documento.
            if ($anterior['manual'] ?? false) {
                $mapa[$tipo] = $anterior;

                continue;
            }

            // Lo de hoy manda si trae coordenadas; lo guardado solo entra
            // cuando hoy no hay nada o cuando hoy solo se consiguió la página
            // —sin coordenadas— y coincide con la de entonces.
            if ($hoy !== null && $this->tieneCoordenadas($hoy)) {
                continue;
            }

            if ($hoy !== null && (int) $hoy['pagina'] !== (int) $anterior['pagina']) {
                continue;
            }

            $mapa[$tipo] = $anterior;
        }

        return $mapa;
    }

    /** ¿La ubicación trae al menos una etiqueta con coordenadas? */
    public function tieneCoordenadas(?array $sitio): bool
    {
        return is_array($sitio)
            && (is_array($sitio['nombre'] ?? null)
                || is_array($sitio['documento'] ?? null)
                || is_array($sitio['firma'] ?? null));
    }

    /**
     * Cuántas páginas tiene el paquete. Lo usa el modal del QR para acotar la
     * página que el usuario indica a mano.
     */
    public function paginas(string $pdf): int
    {
        try {
            return count((new Parser)->parseContent($pdf)->getPages());
        } catch (\Throwable) {
            return 0;
        }
    }

    /**
     * Devuelve el paquete con la firma ya puesta.
     *
     * @param  array{pagina: int, nombre?: ?array{float, float}, documento?: ?array{float, float}, firma?: ?array{float, float}, piso?: ?float, encabezado?: float}  $sitio
     * @param  array{tipo: string, nombre: string, documento: string, firma: string, fecha: string}  $datos  firma: PNG en binario
     *
     * @throws \RuntimeException cuando el PDF no se puede reescribir
     */
    /** Texto comparable: sin tildes, en mayúsculas y con un solo espacio. */
    private function normalizar(string $texto): string
    {
        $limpio = preg_replace('/\s+/u', ' ', Str::ascii($texto));

        return trim(Str::upper((string) $limpio));
    }
}
