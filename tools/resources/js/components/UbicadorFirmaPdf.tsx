import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import {
    ChevronLeft,
    ChevronRight,
    LoaderCircle,
    Undo2,
    ZoomIn,
    ZoomOut,
} from 'lucide-react';
import type { PDFDocumentProxy } from 'pdfjs-dist';
import * as pdfjsLib from 'pdfjs-dist';
import pdfWorkerUrl from 'pdfjs-dist/build/pdf.worker.min.mjs?worker&url';
import { useCallback, useEffect, useRef, useState } from 'react';

/** Un punto del PDF: x e y en puntos, con el origen abajo a la izquierda. */
export type PuntoPdf = [number, number];

export interface UbicacionFirma {
    pagina: number;
    nombre: PuntoPdf;
    documento: PuntoPdf;
    firma: PuntoPdf;
}

/** Los tres puntos que hay que señalar, en orden, con su instrucción. */
const PASOS = [
    {
        clave: 'nombre' as const,
        titulo: 'Nombre',
        pista: 'Haga clic justo después de «Nombre :», donde debe quedar escrito.',
    },
    {
        clave: 'documento' as const,
        titulo: 'Documento de identidad',
        pista: 'Haga clic justo después de «Documento de Identidad:».',
    },
    {
        clave: 'firma' as const,
        titulo: 'Firma',
        pista: 'Haga clic sobre la línea donde debe apoyarse la firma, en su extremo izquierdo.',
    },
];

// El worker va empaquetado con la aplicación y no desde un CDN: la red del
// hospital puede bloquear sitios externos.
pdfjsLib.GlobalWorkerOptions.workerSrc = pdfWorkerUrl;

/**
 * Muestra el paquete PDF para que quien atiende la grilla señale, sobre la
 * imagen de la página, dónde van el nombre, el documento y la firma.
 *
 * Existe porque muchos paquetes llegan escaneados: son imágenes sin texto, de
 * modo que el bloque del consentimiento no se puede encontrar leyendo el PDF.
 * Señalarlo a mano es lo único que deja poner la firma en el sitio exacto del
 * formato en lugar de en un recuadro añadido al pie.
 *
 * Las coordenadas se entregan en puntos del PDF, que es lo que entiende el
 * servidor al estampar, y no en píxeles de pantalla: así el zoom o el tamaño
 * de la ventana no cambian dónde queda la firma.
 */
export default function UbicadorFirmaPdf({
    url,
    paginaInicial = 1,
    onListo,
}: {
    /** Ruta del PDF del paquete (la misma del enlace "Ver PDF"). */
    url: string;
    paginaInicial?: number;
    onListo: (ubicacion: UbicacionFirma) => void;
}) {
    const canvasRef = useRef<HTMLCanvasElement>(null);
    const docRef = useRef<PDFDocumentProxy | null>(null);
    // La vista con la que se pintó, para traducir el clic a puntos del PDF.
    const vistaRef = useRef<{
        convertToPdfPoint: (x: number, y: number) => number[];
    } | null>(null);

    const [cargando, setCargando] = useState(true);
    const [error, setError] = useState<string | null>(null);
    const [paginas, setPaginas] = useState(0);
    const [pagina, setPagina] = useState(paginaInicial);
    const [escala, setEscala] = useState(1.2);
    // Lo marcado hasta ahora, en píxeles del canvas (para pintar la señal) y
    // en puntos del PDF (que es lo que se manda).
    const [marcas, setMarcas] = useState<
        { clave: string; vista: [number, number]; pdf: PuntoPdf }[]
    >([]);

    const paso = PASOS[marcas.length] ?? null;

    useEffect(() => {
        let vivo = true;
        const tarea = pdfjsLib.getDocument(url);

        tarea.promise
            .then((doc) => {
                if (!vivo) {
                    doc.destroy();
                    return;
                }
                docRef.current = doc;
                setPaginas(doc.numPages);
                setPagina((p) => Math.min(Math.max(p, 1), doc.numPages));
            })
            .catch(() => {
                if (vivo) {
                    setError('No fue posible abrir el PDF del paquete.');
                    setCargando(false);
                }
            });

        return () => {
            vivo = false;
            tarea.destroy();
            docRef.current = null;
        };
    }, [url]);

    const pintar = useCallback(async () => {
        const doc = docRef.current;
        const canvas = canvasRef.current;
        if (!doc || !canvas) return;

        setCargando(true);
        try {
            const page = await doc.getPage(pagina);
            const viewport = page.getViewport({ scale: escala });

            canvas.width = Math.floor(viewport.width);
            canvas.height = Math.floor(viewport.height);
            await page.render({
                canvasContext: canvas.getContext('2d')!,
                viewport,
                canvas,
            }).promise;

            vistaRef.current = viewport;
            page.cleanup();
        } catch {
            setError('No fue posible mostrar esta página.');
        } finally {
            setCargando(false);
        }
    }, [pagina, escala]);

    useEffect(() => {
        if (paginas > 0) void pintar();
    }, [paginas, pintar]);

    // Cambiar de página descarta lo marcado: los tres puntos tienen que estar
    // en la misma hoja del consentimiento.
    const irA = (n: number) => {
        if (n < 1 || n > paginas || n === pagina) return;
        setMarcas([]);
        setPagina(n);
    };

    const marcar = (e: React.MouseEvent<HTMLCanvasElement>) => {
        const vista = vistaRef.current;
        const canvas = canvasRef.current;
        if (!vista || !canvas || !paso || cargando) return;

        const rect = canvas.getBoundingClientRect();
        // Dónde se hizo clic dentro del canvas, en píxeles de pantalla: es lo
        // que sirve para pintar la señal encima.
        const enPantalla: [number, number] = [
            e.clientX - rect.left,
            e.clientY - rect.top,
        ];
        // El canvas puede estar escalado por CSS, así que el clic se lleva
        // primero a píxeles propios del canvas y de ahí a puntos del PDF.
        const [px, py] = vista.convertToPdfPoint(
            (enPantalla[0] * canvas.width) / rect.width,
            (enPantalla[1] * canvas.height) / rect.height,
        );

        const marcadas = [
            ...marcas,
            {
                clave: paso.clave,
                vista: enPantalla,
                pdf: [px, py] as PuntoPdf,
            },
        ];
        setMarcas(marcadas);

        if (marcadas.length === PASOS.length) {
            onListo({
                pagina,
                nombre: marcadas[0].pdf,
                documento: marcadas[1].pdf,
                firma: marcadas[2].pdf,
            });
        }
    };

    if (error) {
        return (
            <p className="rounded-lg border border-red-200 bg-red-50 px-3 py-2 text-sm text-red-700 dark:border-red-900 dark:bg-red-950 dark:text-red-300">
                {error}
            </p>
        );
    }

    return (
        <div className="space-y-2">
            <div className="flex flex-wrap items-center gap-2">
                <Button
                    type="button"
                    variant="outline"
                    size="sm"
                    onClick={() => irA(pagina - 1)}
                    disabled={pagina <= 1}
                    title="Página anterior"
                >
                    <ChevronLeft className="size-4" />
                </Button>
                <Input
                    type="number"
                    min={1}
                    max={paginas || undefined}
                    value={pagina}
                    onChange={(e) => irA(Number(e.target.value))}
                    className="w-20"
                    title="Ir a una página"
                />
                <span className="text-xs text-muted-foreground">
                    de {paginas || '—'}
                </span>
                <Button
                    type="button"
                    variant="outline"
                    size="sm"
                    onClick={() => irA(pagina + 1)}
                    disabled={paginas === 0 || pagina >= paginas}
                    title="Página siguiente"
                >
                    <ChevronRight className="size-4" />
                </Button>

                <span className="ml-auto flex items-center gap-1">
                    <Button
                        type="button"
                        variant="outline"
                        size="sm"
                        onClick={() =>
                            setEscala((s) => Math.max(0.6, s - 0.25))
                        }
                        disabled={escala <= 0.6}
                        title="Alejar"
                    >
                        <ZoomOut className="size-4" />
                    </Button>
                    <Button
                        type="button"
                        variant="outline"
                        size="sm"
                        onClick={() => setEscala((s) => Math.min(3, s + 0.25))}
                        disabled={escala >= 3}
                        title="Acercar"
                    >
                        <ZoomIn className="size-4" />
                    </Button>
                    <Button
                        type="button"
                        variant="outline"
                        size="sm"
                        onClick={() => setMarcas([])}
                        disabled={marcas.length === 0}
                        title="Volver a señalar los tres puntos"
                        className="gap-1"
                    >
                        <Undo2 className="size-4" />
                        Repetir
                    </Button>
                </span>
            </div>

            <p className="rounded-lg border border-[#2d3e83]/30 bg-[#2d3e83]/5 px-3 py-2 text-sm dark:border-white/20 dark:bg-white/5">
                {paso ? (
                    <>
                        <span className="font-semibold">
                            {marcas.length + 1} de {PASOS.length} —{' '}
                            {paso.titulo}:
                        </span>{' '}
                        {paso.pista}
                    </>
                ) : (
                    <span className="font-semibold text-green-700 dark:text-green-400">
                        Listo: los tres puntos quedaron señalados.
                    </span>
                )}
            </p>

            <div className="relative max-h-[50vh] overflow-auto rounded-lg border bg-muted/30">
                <div className="relative inline-block">
                    <canvas
                        ref={canvasRef}
                        onClick={marcar}
                        className={`block ${paso && !cargando ? 'cursor-crosshair' : 'cursor-default'}`}
                    />
                    {marcas.map((m, i) => (
                        <span
                            key={m.clave}
                            style={{ left: m.vista[0], top: m.vista[1] }}
                            className="pointer-events-none absolute -translate-x-1/2 -translate-y-1/2 rounded-full bg-red-600 px-1.5 text-[10px] leading-4 font-bold text-white ring-2 ring-white"
                        >
                            {i + 1}
                        </span>
                    ))}
                    {cargando && (
                        <div className="absolute inset-0 flex items-center justify-center bg-background/60">
                            <LoaderCircle className="size-6 animate-spin text-muted-foreground" />
                        </div>
                    )}
                </div>
            </div>
        </div>
    );
}
