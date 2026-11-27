import SignaturePad from '@/components/SignaturePad';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Head } from '@inertiajs/react';
import {
    AlertTriangle,
    CheckCircle2,
    FileSignature,
    LoaderCircle,
} from 'lucide-react';
import { useRef, useState } from 'react';

/** Color de la tinta: el mismo azul institucional de la aplicación. */
const TINTA = '#101c5a';

interface FirmarConsentimientoProps {
    /** 'pendiente' es el único que deja firmar. */
    estado: 'pendiente' | 'firmada' | 'vencido' | 'invalido';
    mensaje: string | null;
    token?: string;
    tipo?: 'anestesia' | 'profesional' | 'paciente';
    /** Quién firma, tal como lo dice el consentimiento. */
    rotulo?: string;
    codrad?: number;
    paciente?: string | null;
    documentoPaciente?: string | null;
    /** Datos de la firma ya puesta, cuando el enlace se vuelve a abrir. */
    nombre?: string | null;
    documento?: string | null;
    firmadoAt?: string | null;
}

/** Lee el token XSRF de la cookie para enviarlo en la petición de guardado. */
function getXsrfToken(): string {
    const m = document.cookie.match(/XSRF-TOKEN=([^;]+)/);
    return m ? decodeURIComponent(m[1]) : '';
}

/**
 * Recorta el recuadro de firma a lo que realmente se dibujó.
 *
 * Sin esto se enviaría el recuadro entero —casi todo transparente— y al
 * estamparlo en el PDF el trazo saldría diminuto: el alto disponible en el
 * consentimiento se lo comerían los márgenes vacíos.
 */
function recortarFirma(canvas: HTMLCanvasElement): string | null {
    const ctx = canvas.getContext('2d');
    if (!ctx) return null;

    const { width, height } = canvas;
    const pixeles = ctx.getImageData(0, 0, width, height).data;

    let x1 = width;
    let y1 = height;
    let x2 = -1;
    let y2 = -1;

    for (let y = 0; y < height; y++) {
        for (let x = 0; x < width; x++) {
            // Solo interesa el canal alfa: el trazo es lo único opaco.
            if (pixeles[(y * width + x) * 4 + 3] > 8) {
                if (x < x1) x1 = x;
                if (x > x2) x2 = x;
                if (y < y1) y1 = y;
                if (y > y2) y2 = y;
            }
        }
    }

    if (x2 < 0 || y2 < 0) return null;

    // Un poco de aire alrededor, para que el trazo no quede cortado al ras.
    const aire = Math.round(Math.min(width, height) * 0.04);
    x1 = Math.max(0, x1 - aire);
    y1 = Math.max(0, y1 - aire);
    x2 = Math.min(width - 1, x2 + aire);
    y2 = Math.min(height - 1, y2 + aire);

    const recorte = document.createElement('canvas');
    recorte.width = x2 - x1 + 1;
    recorte.height = y2 - y1 + 1;
    recorte
        .getContext('2d')!
        .drawImage(
            canvas,
            x1,
            y1,
            recorte.width,
            recorte.height,
            0,
            0,
            recorte.width,
            recorte.height,
        );

    return recorte.toDataURL('image/png');
}

/**
 * Página donde se firma el consentimiento informado: es la que abre el QR de
 * las columnas Firma Anestesia, Firma Prof y Firma Paciente de la grilla "Ver
 * programados". La usan el anestesiólogo, el profesional que realiza el
 * procedimiento y el propio paciente.
 *
 * No pide usuario ni contraseña —quien firma no tiene cuenta en la
 * aplicación—: lo que autoriza es el token del enlace, que vence en horas. Por
 * eso se muestra lo mínimo del paciente: el número de caso, su nombre y su
 * documento, que es lo que quien firma necesita para saber qué está firmando.
 *
 * Está pensada para el celular —el recuadro de firma funciona con el dedo— y
 * sirve igual en el computador con el mouse. Mientras no se guarde, la firma se
 * puede borrar y repetir cuantas veces se quiera.
 */
export default function FirmarConsentimiento({
    estado,
    mensaje,
    token,
    tipo,
    rotulo,
    codrad,
    paciente,
    documentoPaciente,
    nombre: nombreFirmado,
    documento: documentoFirmado,
    firmadoAt,
}: FirmarConsentimientoProps) {
    const [nombre, setNombre] = useState('');
    const [documento, setDocumento] = useState('');
    const [guardando, setGuardando] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const [listo, setListo] = useState<{
        nombre: string;
        documento: string;
        firmadoAt: string;
    } | null>(null);
    const [hayTrazo, setHayTrazo] = useState(false);
    const canvasRef = useRef<HTMLCanvasElement | null>(null);

    const guardar = async () => {
        const canvas = canvasRef.current;
        if (!canvas) {
            setError('Dibuje su firma antes de guardar.');
            return;
        }

        const firma = recortarFirma(canvas);
        if (!firma) {
            setError(
                'El recuadro está vacío: dibuje su firma antes de guardar.',
            );
            return;
        }

        setGuardando(true);
        setError(null);

        try {
            const r = await fetch(`/tools/firma-consentimiento/${token}`, {
                method: 'POST',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    'X-XSRF-TOKEN': getXsrfToken(),
                },
                body: JSON.stringify({ nombre, documento, firma }),
            });

            const d = await r.json().catch(() => null);

            if (!r.ok) {
                const primero = Object.values(
                    (d?.errors ?? {}) as Record<string, string[]>,
                )[0]?.[0];
                setError(
                    primero ??
                        d?.message ??
                        'No fue posible guardar la firma. Intente de nuevo.',
                );
                return;
            }

            setListo({
                nombre: d.nombre,
                documento: d.documento,
                firmadoAt: d.firmadoAt,
            });
        } catch {
            setError(
                'No fue posible guardar la firma. Revise su conexión e intente de nuevo.',
            );
        } finally {
            setGuardando(false);
        }
    };

    const yaFirmado =
        listo ??
        (estado === 'firmada' && nombreFirmado
            ? {
                  nombre: nombreFirmado,
                  documento: documentoFirmado ?? '',
                  firmadoAt: firmadoAt ?? '',
              }
            : null);

    return (
        <div className="min-h-screen bg-slate-100 px-4 py-6 dark:bg-slate-900">
            <Head title="Firmar consentimiento informado" />

            <div className="mx-auto w-full max-w-xl space-y-4">
                <header className="flex items-start gap-3 rounded-xl bg-[#2d3e83] px-4 py-4 text-white">
                    <FileSignature className="mt-0.5 size-6 shrink-0" />
                    <div className="min-w-0">
                        <h1 className="text-base leading-tight font-semibold">
                            Consentimiento informado
                        </h1>
                        <p className="text-sm text-white/80">
                            Hospital Universitario del Valle
                        </p>
                    </div>
                </header>

                {(estado === 'invalido' || estado === 'vencido') && (
                    <section className="rounded-xl border border-amber-300 bg-amber-50 p-4 text-amber-900 dark:border-amber-900 dark:bg-amber-950 dark:text-amber-200">
                        <div className="flex items-start gap-2">
                            <AlertTriangle className="mt-0.5 size-5 shrink-0" />
                            <p className="text-sm">
                                {mensaje ??
                                    (estado === 'vencido'
                                        ? 'El enlace de firma venció. Pida uno nuevo a quien le mostró el código QR.'
                                        : 'El enlace de firma no es válido. Pida uno nuevo a quien le mostró el código QR.')}
                            </p>
                        </div>
                    </section>
                )}

                {(estado === 'pendiente' || yaFirmado) && (
                    <section className="rounded-xl border bg-white p-4 shadow-sm dark:border-slate-700 dark:bg-slate-800">
                        <dl className="grid grid-cols-[auto_1fr] gap-x-3 gap-y-1 text-sm">
                            <dt className="text-muted-foreground">Firma:</dt>
                            <dd className="font-medium text-foreground">
                                {rotulo}
                            </dd>
                            <dt className="text-muted-foreground">Caso:</dt>
                            <dd className="font-medium text-foreground">
                                #{codrad}
                            </dd>
                            <dt className="text-muted-foreground">Paciente:</dt>
                            <dd className="font-medium text-foreground">
                                {paciente ?? '—'}
                            </dd>
                            <dt className="text-muted-foreground">
                                Identificación:
                            </dt>
                            <dd className="font-medium text-foreground">
                                {documentoPaciente ?? '—'}
                            </dd>
                        </dl>
                    </section>
                )}

                {yaFirmado ? (
                    <section className="rounded-xl border border-green-300 bg-green-50 p-4 text-green-900 dark:border-green-900 dark:bg-green-950 dark:text-green-200">
                        <div className="flex items-start gap-2">
                            <CheckCircle2 className="mt-0.5 size-5 shrink-0" />
                            <div className="text-sm">
                                <p className="font-semibold">
                                    El consentimiento quedó firmado.
                                </p>
                                <p className="mt-1">
                                    {yaFirmado.nombre}
                                    {yaFirmado.documento
                                        ? ` — C.C. ${yaFirmado.documento}`
                                        : ''}
                                </p>
                                {yaFirmado.firmadoAt && (
                                    <p>El {yaFirmado.firmadoAt}</p>
                                )}
                                <p className="mt-2 text-green-800/80 dark:text-green-300/80">
                                    Ya puede cerrar esta página. Su firma se
                                    está anexando al consentimiento del caso.
                                </p>
                            </div>
                        </div>
                    </section>
                ) : (
                    estado === 'pendiente' && (
                        <section className="space-y-4 rounded-xl border bg-white p-4 shadow-sm dark:border-slate-700 dark:bg-slate-800">
                            <div className="space-y-2">
                                <Label htmlFor="nombre">Nombre completo</Label>
                                <Input
                                    id="nombre"
                                    value={nombre}
                                    onChange={(e) => setNombre(e.target.value)}
                                    autoComplete="name"
                                    autoCapitalize="characters"
                                    // Al paciente no se le puede pedir el
                                    // nombre "como aparece en su registro
                                    // profesional": no tiene.
                                    placeholder={
                                        tipo === 'paciente'
                                            ? 'Como aparece en su documento de identidad'
                                            : 'Como aparece en su registro profesional'
                                    }
                                />
                            </div>

                            <div className="space-y-2">
                                <Label htmlFor="documento">
                                    Documento de identidad
                                </Label>
                                <Input
                                    id="documento"
                                    value={documento}
                                    onChange={(e) =>
                                        setDocumento(e.target.value)
                                    }
                                    // El teclado numérico del celular, sin
                                    // impedir documentos con letras.
                                    inputMode="numeric"
                                    autoComplete="off"
                                    placeholder="Número de documento"
                                />
                            </div>

                            <div className="space-y-2">
                                <Label>Firma</Label>
                                <SignaturePad
                                    color={TINTA}
                                    onChange={(canvas) => {
                                        canvasRef.current = canvas;
                                        setHayTrazo(canvas !== null);
                                        if (canvas) setError(null);
                                    }}
                                />
                                <p className="text-xs text-muted-foreground">
                                    Firme con el dedo si está en el celular, o
                                    con el mouse en el computador. Puede
                                    borrarla y repetirla las veces que quiera
                                    antes de guardar.
                                </p>
                            </div>

                            {error && (
                                <p className="rounded-lg border border-red-200 bg-red-50 px-3 py-2 text-sm text-red-700 dark:border-red-900 dark:bg-red-950 dark:text-red-300">
                                    {error}
                                </p>
                            )}

                            <Button
                                type="button"
                                onClick={guardar}
                                disabled={
                                    guardando ||
                                    !hayTrazo ||
                                    nombre.trim().length < 3 ||
                                    documento.trim().length < 4
                                }
                                className="w-full gap-2 bg-[#2d3e83] py-6 text-base hover:bg-[#24316a]"
                            >
                                {guardando ? (
                                    <LoaderCircle className="size-5 animate-spin" />
                                ) : (
                                    <CheckCircle2 className="size-5" />
                                )}
                                Guardar firma
                            </Button>

                            <p className="text-center text-xs text-muted-foreground">
                                Al guardar, su firma y sus datos se escriben en
                                el consentimiento informado de este caso.
                            </p>
                        </section>
                    )
                )}
            </div>
        </div>
    );
}
