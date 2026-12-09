import {
    PDFDocument,
    PDFFont,
    PDFPage,
    PDFRef,
    StandardFonts,
    concatTransformationMatrix,
    drawObject,
    popGraphicsState,
    pushGraphicsState,
    rgb,
    setFillingRgbColor,
} from '@cantoo/pdf-lib';

/**
 * Escribe las firmas del consentimiento informado dentro del paquete PDF de
 * una radicación.
 *
 * El dibujo se hace aquí, en el navegador, y no en el servidor, por la misma
 * razón por la que ya se unen aquí los paquetes: la librería de PHP que
 * reescribe PDF (FPDI, versión libre) no abre los PDF 1.5+ con tablas de
 * referencias comprimidas, y así viene buena parte de los escaneos del
 * hospital. pdf-lib sí los abre.
 *
 * El servidor dice dónde va cada cosa —en qué página y en qué punto— y aquí
 * solo se pinta. Las coordenadas van en puntos del PDF con el origen abajo a
 * la izquierda, que es el sistema de pdf-lib, así que entran tal cual.
 *
 * El paquete se rehace siempre desde el original y se vuelven a poner TODAS
 * las firmas vigentes. Es lo que permite repetir una firma: tapar la anterior
 * con un rectángulo la escondería, pero su texto seguiría dentro del PDF y
 * cualquiera lo leería al copiar el documento.
 */

/** Un punto del PDF: x e y en puntos, con el origen abajo a la izquierda. */
export type PuntoPdf = [number, number];

/** Dónde va un bloque de firma dentro del paquete. */
export interface UbicacionBloque {
    pagina: number;
    /**
     * Posición de cada etiqueta impresa ("Nombre :", "Documento de
     * Identidad:", "Firma del …"), o null si no se encontró.
     */
    nombre?: PuntoPdf | null;
    documento?: PuntoPdf | null;
    firma?: PuntoPdf | null;
    /** Línea base del texto que sigue debajo de la firma, si se conoce. */
    piso?: number | null;
    /** Línea base del texto que va encima de la firma, si se conoce. */
    techo?: number | null;
    /**
     * true cuando se firma ENCIMA de la etiqueta y no debajo: es la hoja
     * donde autoriza el paciente, que lleva el recuadro de la firma sobre el
     * renglón "Firma del paciente:".
     */
    sobre?: boolean;
    /**
     * true cuando alguien señaló los puntos sobre la imagen de la página: son
     * el sitio exacto donde escribir y no el comienzo de una etiqueta impresa.
     */
    manual?: boolean;
}

export interface FirmaParaEstampar {
    tipo: 'anestesia' | 'profesional' | 'paciente';
    /** Quién firma, tal como lo dice el consentimiento. */
    rotulo: string;
    nombre: string;
    documento: string;
    /** 'dd/mm/aaaa hh:mm'. */
    fecha: string;
    /** PNG del trazo, tal como lo dibujó quien firmó. */
    imagen: ArrayBuffer;
    ubicacion: UbicacionBloque;
}

/** Separación entre el inicio de la etiqueta y el valor que se escribe (pt). */
const SANGRIA_VALOR = 135;

/** Alto máximo, mínimo y ancho máximo de la firma dibujada (pt). */
const ALTO_FIRMA = 40;
const ALTO_FIRMA_MINIMO = 16;
const ANCHO_FIRMA = 170;

/**
 * Alto máximo cuando el punto lo señaló alguien sobre la imagen de la página.
 *
 * Es menor que el de un bloque encontrado por texto: allí se sabe dónde empieza
 * el párrafo de abajo y la firma puede crecer hasta él, mientras que el clic
 * solo dice dónde se apoya. Con los 40 pt del otro caso la firma subía dos
 * renglones del formato y se montaba sobre la etiqueta impresa encima.
 */
const ALTO_FIRMA_MANUAL = 24;

/**
 * Aire que se deja sobre la línea base del texto que va debajo de la firma: de
 * esa línea solo se conoce dónde se apoya, y sus mayúsculas y tildes suben por
 * encima.
 */
const HOLGURA_LINEA = 10;

/**
 * Aire que se deja sobre el renglón de la etiqueta cuando se firma encima de
 * ella: de ese renglón se conoce su línea base, y sus mayúsculas y tildes
 * suben por encima.
 */
const HOLGURA_ETIQUETA = 8;

const TAM_TEXTO = 9;
const TAM_LEYENDA = 6;

/**
 * Deja el texto en lo que sabe escribir la fuente estándar (WinAnsi). Un
 * carácter fuera de esa tabla hace fallar a pdf-lib, y un nombre propio no
 * puede tumbar la firma de un consentimiento.
 */
function soloWinAnsi(texto: string): string {
    return texto
        .normalize('NFC')
        .replace(/[‘’]/g, "'")
        .replace(/[“”]/g, '"')
        .replace(/[–—]/g, '-')
        .split('')
        .filter((c) => {
            const n = c.charCodeAt(0);
            return n >= 32 && n <= 255 && n !== 127;
        })
        .join('');
}

/**
 * El trazo de una firma, listo para pintarse en el PDF.
 *
 * NO va como PNG con transparencia (canal alfa / SMask): en pantalla se veía
 * bien, pero los controladores de impresora del hospital (Ricoh PCL 6, entre
 * otros) descartan las imágenes transparentes al imprimir y el consentimiento
 * salía con el nombre y el documento pero sin la firma. Va como máscara de
 * esténcil (/ImageMask): una imagen de 1 bit que dice dónde hay tinta y que
 * se pinta con el color del trazo. Es lo más básico que sabe pintar un PDF —
 * no hay transparencia que aplanar— y lo imprime cualquier impresora; además
 * no tapa el formato que queda debajo, como lo haría una imagen con fondo
 * blanco.
 */
interface Trazo {
    ref: PDFRef;
    width: number;
    height: number;
    color: [number, number, number];
}

/** Opacidad a partir de la cual un píxel del PNG cuenta como tinta. */
const UMBRAL_TINTA = 110;

/** Convierte el PNG de la firma en una máscara de esténcil dentro del PDF. */
async function trazoDeFirma(
    pdf: PDFDocument,
    png: ArrayBuffer,
): Promise<Trazo> {
    let bitmap: ImageBitmap;
    try {
        bitmap = await createImageBitmap(
            new Blob([png], { type: 'image/png' }),
        );
    } catch {
        throw new ErrorEstampado(
            'No se pudo leer la imagen de la firma. Pida que la firmen de nuevo.',
        );
    }

    const { width, height } = bitmap;
    const lienzo = document.createElement('canvas');
    lienzo.width = width;
    lienzo.height = height;
    const ctx = lienzo.getContext('2d', { willReadFrequently: true });
    if (!ctx) {
        bitmap.close();
        throw new ErrorEstampado(
            'El navegador no permitió preparar la imagen de la firma.',
        );
    }
    ctx.drawImage(bitmap, 0, 0);
    bitmap.close();
    const px = ctx.getImageData(0, 0, width, height).data;

    // Un bit por píxel, cada fila completa hasta el byte. Con /Decode [1 0]
    // el 1 es donde se pinta.
    const porFila = Math.ceil(width / 8);
    const bits = new Uint8Array(porFila * height);
    let r = 0;
    let g = 0;
    let b = 0;
    let peso = 0;

    for (let y = 0; y < height; y++) {
        for (let x = 0; x < width; x++) {
            const i = (y * width + x) * 4;
            const alfa = px[i + 3];
            if (alfa >= UMBRAL_TINTA) {
                bits[y * porFila + (x >> 3)] |= 0x80 >> (x & 7);
            }
            // El color del trazo es el promedio de la tinta, pesado por su
            // opacidad: los bordes suavizados casi no cuentan.
            if (alfa > 0) {
                r += px[i] * alfa;
                g += px[i + 1] * alfa;
                b += px[i + 2] * alfa;
                peso += alfa;
            }
        }
    }

    if (peso === 0) {
        throw new ErrorEstampado(
            'La imagen de la firma está vacía. Pida que la firmen de nuevo.',
        );
    }

    const stream = pdf.context.flateStream(bits, {
        Type: 'XObject',
        Subtype: 'Image',
        Width: width,
        Height: height,
        ImageMask: true,
        BitsPerComponent: 1,
        Decode: [1, 0],
    });

    return {
        ref: pdf.context.register(stream),
        width,
        height,
        color: [r / peso / 255, g / peso / 255, b / peso / 255],
    };
}

/** Pinta el trazo en la página, en el rectángulo dado (puntos de pdf-lib). */
function pintarTrazo(
    pagina: PDFPage,
    trazo: Trazo,
    x: number,
    y: number,
    ancho: number,
    alto: number,
): void {
    const nombre = pagina.node.newXObject('Firma', trazo.ref);
    pagina.pushOperators(
        pushGraphicsState(),
        setFillingRgbColor(...trazo.color),
        concatTransformationMatrix(ancho, 0, 0, alto, x, y),
        drawObject(nombre),
        popGraphicsState(),
    );
}

/** Medidas con que se dibuja la firma, conservando la proporción del trazo. */
function escalar(
    png: { width: number; height: number },
    anchoMaximo: number,
    altoMaximo: number,
): { ancho: number; alto: number } {
    const escala = Math.min(
        anchoMaximo / Math.max(png.width, 1),
        altoMaximo / Math.max(png.height, 1),
    );

    return { ancho: png.width * escala, alto: png.height * escala };
}

/**
 * Recuadro de firma completo, con sus rótulos, al pie de la página. Es la
 * salida cuando no se sabe dónde encajan los datos: el consentimiento vino
 * escaneado y nadie señaló los puntos.
 */
function dibujarRecuadro(
    pagina: PDFPage,
    firma: FirmaParaEstampar,
    png: Trazo,
    fuente: PDFFont,
    negrita: PDFFont,
): void {
    const { width: ancho, height: alto } = pagina.getSize();
    const anchoCaja = Math.min(470, ancho - 60);
    const altoCaja = 104;
    const x = (ancho - anchoCaja) / 2;
    // En pdf-lib la Y crece hacia arriba, así que esta es la base del recuadro:
    // 46 puntos sobre el borde inferior, o lo que quepa en una página pequeña.
    const y = Math.max(10, Math.min(46, alto - altoCaja - 10));

    pagina.drawRectangle({
        x,
        y,
        width: anchoCaja,
        height: altoCaja,
        color: rgb(1, 1, 1),
        borderColor: rgb(0.23, 0.23, 0.23),
        borderWidth: 0.7,
    });

    // Las líneas se sitúan por su distancia al borde superior del recuadro,
    // que es como se lee el bloque, y de ahí se pasa a la Y de pdf-lib.
    const escribir = (
        texto: string,
        desdeArriba: number,
        tipografia = fuente,
        tam = TAM_TEXTO,
    ) =>
        pagina.drawText(soloWinAnsi(texto), {
            x: x + 8,
            y: y + altoCaja - desdeArriba,
            size: tam,
            font: tipografia,
            color: rgb(0, 0, 0),
        });

    escribir(firma.rotulo.toUpperCase(), 14, negrita, 8);
    escribir(`Nombre: ${firma.nombre}`, 31);
    escribir(`Documento de Identidad: ${firma.documento}`, 45);
    escribir('Firma:', 59);

    // La firma va debajo de la línea "Firma:" y por encima de la leyenda del
    // pie, que queda a 99 puntos del borde superior del recuadro.
    const medidas = escalar(png, anchoCaja - 70, 33);
    pintarTrazo(
        pagina,
        png,
        x + 50,
        y + altoCaja - 59 - medidas.alto,
        medidas.ancho,
        medidas.alto,
    );

    pagina.drawText(soloWinAnsi(`Firmado digitalmente el ${firma.fecha}`), {
        x: x + 8,
        y: y + 5,
        size: TAM_LEYENDA,
        font: fuente,
        color: rgb(0.43, 0.43, 0.43),
    });
}

/** Escribe una firma en la página que le corresponde. */
function dibujar(
    pagina: PDFPage,
    firma: FirmaParaEstampar,
    png: Trazo,
    fuente: PDFFont,
    negrita: PDFFont,
): void {
    const {
        nombre,
        documento,
        firma: puntoFirma,
        manual,
        sobre,
        piso,
        techo,
    } = firma.ubicacion;

    // Sin ninguna coordenada no hay bloque que llenar: recuadro completo.
    if (!nombre && !documento && !puntoFirma) {
        dibujarRecuadro(pagina, firma, png, fuente, negrita);
        return;
    }

    const { width: ancho } = pagina.getSize();
    // Señalados a mano, los puntos son el sitio exacto donde escribir; leídos
    // del texto, son el comienzo de una etiqueta impresa y hay que correrse a
    // su derecha para no escribir encima.
    const sangria = (x: number) =>
        manual ? x : Math.min(x + SANGRIA_VALOR, Math.max(x + 40, ancho - 170));

    for (const [punto, valor] of [
        [nombre, firma.nombre],
        [documento, firma.documento],
    ] as const) {
        if (!punto || !valor) continue;
        pagina.drawText(soloWinAnsi(valor), {
            x: sangria(punto[0]),
            y: punto[1],
            size: TAM_TEXTO,
            font: fuente,
            color: rgb(0, 0, 0),
        });
    }

    if (!puntoFirma) return;

    const [xFirma, yEtiqueta] = puntoFirma;
    const alto = manual ? ALTO_FIRMA_MANUAL : ALTO_FIRMA;

    // En la hoja del paciente se firma en el recuadro que queda ENCIMA del
    // renglón "Firma del paciente:"; en los demás bloques, debajo de la
    // etiqueta. Señalada a mano no aplica: ahí el clic dice dónde apoyarla.
    const encima = sobre === true && !manual;

    let abajo: number;
    let altoFirma: number;

    if (encima) {
        // La firma se apoya justo sobre el renglón de la etiqueta y crece
        // hacia arriba hasta la línea que tenga encima.
        const apoyo = yEtiqueta + HOLGURA_ETIQUETA;
        const libre =
            techo != null ? Math.max(0, techo - apoyo - HOLGURA_LINEA) : alto;
        altoFirma = Math.max(ALTO_FIRMA_MINIMO, Math.min(alto, libre));
        abajo = apoyo;
    } else {
        // Señalada a mano, la marca es donde se apoya la firma; leída del
        // texto, es la línea base de su etiqueta y la firma va debajo.
        const cima = manual ? yEtiqueta + alto : yEtiqueta - 4;
        const libre =
            piso != null ? Math.max(0, cima - piso - HOLGURA_LINEA) : alto;
        altoFirma = Math.max(ALTO_FIRMA_MINIMO, Math.min(alto, libre));
        abajo = cima - altoFirma;
    }

    const medidas = escalar(png, ANCHO_FIRMA, altoFirma);

    pintarTrazo(pagina, png, xFirma, abajo, medidas.ancho, medidas.alto);

    // La leyenda va pegada a la firma, a su derecha. Señalado a mano, el punto
    // es la línea sobre la que se firma y la leyenda se apoya en ella como lo
    // haría una anotación a mano; encontrado por texto, se centra en la banda
    // de la firma, que es espacio libre del formato.
    pagina.drawText(soloWinAnsi(`Firmado digitalmente el ${firma.fecha}`), {
        x: xFirma + medidas.ancho + 10,
        y: manual ? abajo + 1 : abajo + altoFirma / 2 - 2,
        size: TAM_LEYENDA,
        font: fuente,
        color: rgb(0.43, 0.43, 0.43),
    });
}

/** Error con un mensaje que se le puede mostrar al usuario tal cual. */
export class ErrorEstampado extends Error {}

/**
 * Devuelve el paquete con todas las firmas puestas.
 *
 * Lo normal es devolver solo una ACTUALIZACIÓN INCREMENTAL: los pocos KB que
 * se agregan al final del original —las firmas y las páginas que las
 * llevan— sin tocar un byte de lo que ya estaba. El paquete pesa del orden de
 * 11 MB y casi todo son las hojas escaneadas; subirlo entero en cada firma
 * (del navegador al servidor y del servidor a S3) era lo que hacía eterno el
 * "Guardando el paquete firmado…". Con el incremento, el servidor arma el
 * archivo en S3 copiando allá mismo el original y pegándole estos bytes.
 *
 * Si el incremento no se puede producir o no pasa la verificación, se vuelve
 * a lo de siempre: el PDF completo reescrito.
 *
 * @param base    Bytes del paquete ORIGINAL, sin ninguna firma encima.
 * @param firmas  Todas las firmas vigentes, cada una con su ubicación.
 */
export async function estamparConsentimientos(
    base: ArrayBuffer,
    firmas: FirmaParaEstampar[],
): Promise<PaqueteFirmado> {
    try {
        const incremento = await estampar(base, firmas, true);
        if (await incrementoValido(base, incremento)) {
            return { incremental: true, bytes: incremento };
        }
    } catch (e) {
        // Un problema de los datos (página que no existe, firma ilegible)
        // sale igual por los dos caminos: no tiene caso repetirlo.
        if (e instanceof ErrorEstampado) throw e;
    }

    return { incremental: false, bytes: await estampar(base, firmas, false) };
}

/** Lo que devuelve el estampado. */
export interface PaqueteFirmado {
    /**
     * true: `bytes` es solo la actualización incremental, que va pegada al
     * final del paquete base. false: `bytes` es el PDF completo.
     */
    incremental: boolean;
    bytes: Uint8Array;
}

/**
 * Comprueba que el original con el incremento pegado abre y conserva todas
 * sus páginas. Es la garantía de que el archivo que arme el servidor será un
 * PDF sano antes de dar por buena la vía rápida.
 */
async function incrementoValido(
    base: ArrayBuffer,
    incremento: Uint8Array,
): Promise<boolean> {
    try {
        const original = new Uint8Array(base);
        const unido = new Uint8Array(original.length + incremento.length);
        unido.set(original);
        unido.set(incremento, original.length);

        const [antes, despues] = await Promise.all([
            PDFDocument.load(original, {
                ignoreEncryption: true,
                updateMetadata: false,
            }),
            PDFDocument.load(unido, {
                ignoreEncryption: true,
                updateMetadata: false,
                throwOnInvalidObject: true,
            }),
        ]);

        return (
            despues.getPageCount() === antes.getPageCount() &&
            despues.getPageCount() > 0
        );
    } catch {
        return false;
    }
}

async function estampar(
    base: ArrayBuffer,
    firmas: FirmaParaEstampar[],
    incremental: boolean,
): Promise<Uint8Array> {
    let pdf: PDFDocument;
    try {
        pdf = await PDFDocument.load(base, {
            ignoreEncryption: true,
            forIncrementalUpdate: incremental,
            updateMetadata: false,
        });
    } catch {
        throw new ErrorEstampado(
            'No se pudo abrir el PDF del paquete: puede estar dañado.',
        );
    }

    if (pdf.isEncrypted) {
        throw new ErrorEstampado(
            'El paquete está protegido con contraseña. Quítele la protección para poder firmarlo.',
        );
    }

    const fuente = await pdf.embedFont(StandardFonts.Helvetica);
    const negrita = await pdf.embedFont(StandardFonts.HelveticaBold);
    const paginas = pdf.getPages();

    for (const firma of firmas) {
        const indice = firma.ubicacion.pagina - 1;
        if (indice < 0 || indice >= paginas.length) {
            throw new ErrorEstampado(
                `El paquete ya no tiene la página ${firma.ubicacion.pagina}, donde iba la firma de ${firma.rotulo.toLowerCase()}.`,
            );
        }

        const png = await trazoDeFirma(pdf, firma.imagen);

        dibujar(paginas[indice], firma, png, fuente, negrita);
    }

    if (!incremental) return pdf.save();

    const snapshot = pdf.context.snapshot;
    if (!snapshot) throw new Error('El PDF no quedó listo para un incremento.');

    return pdf.saveIncremental(snapshot);
}
