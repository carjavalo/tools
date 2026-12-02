import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { router } from '@inertiajs/react';
import {
    CheckCircle2,
    FileSpreadsheet,
    LoaderCircle,
    TriangleAlert,
    Upload,
    XCircle,
} from 'lucide-react';
import { useState } from 'react';

/** Filas por petición; debe coincidir con UserManagementController::LOTE_USUARIOS. */
const LOTE = 100;

/** Una fila del archivo, ya con las columnas que se envían al servidor. */
interface FilaUsuario {
    documento: string;
    nombre: string;
    eps: string;
    tipoDocumento: string;
    telefono: string;
}

/** Fila del archivo con la hoja de la que salió. */
interface FilaLeida {
    hoja: string;
    datos: FilaUsuario;
}

/** Fila cuyo documento ya había salido antes en el archivo. */
interface FilaRepetida extends FilaLeida {
    primeraHoja: string;
}

/** Lo que el servidor respondió para cada fila enviada. */
type ResultadoFila =
    | {
          estado: 'creado';
          usuario: {
              name: string;
              Apellido1: string | null;
              apellido2: string | null;
              tipo_Docu: string | null;
              Numero_D: string;
              Telefono1: string | null;
              Eps: string | null;
              email: string;
              rol: string;
          };
          // EPS tal como venía en el archivo y si se encontró su equivalente
          // en la tabla eps (si no, Eps guarda ese mismo texto).
          epsArchivo?: string;
          epsVinculada?: boolean;
      }
    | {
          estado: 'existente';
          motivo: string;
          registrado?: string;
          rol?: string | null;
      }
    | { estado: 'omitido'; motivo: string };

type FilaResultado = FilaLeida & { resultado: ResultadoFila };

interface Resumen {
    hojas: { nombre: string; filas: number }[];
    // Columnas opcionales que el archivo no traía.
    avisos: string[];
    repetidos: FilaRepetida[];
    resultados: FilaResultado[];
}

/**
 * Sin tildes, en minúsculas, sin signos y sin espacios de más, para comparar
 * encabezados: "NÚMERO DE DOCUMENTO" = "numero de documento".
 */
function normalizar(texto: unknown): string {
    return String(texto ?? '')
        .normalize('NFD')
        .replace(/\p{M}/gu, '')
        .replace(/[^\p{L}\p{N}\s]/gu, ' ')
        .replace(/\s+/g, ' ')
        .trim()
        .toLowerCase();
}

/** Valor de una celda como texto; los números (documentos) sin decimales. */
function celda(valor: unknown): string {
    if (typeof valor === 'number') return String(Math.trunc(valor));
    return String(valor ?? '').trim();
}

function getXsrfToken(): string {
    const m = document.cookie.match(/XSRF-TOKEN=([^;]+)/);
    return m ? decodeURIComponent(m[1]) : '';
}

/**
 * Columnas que se buscan por encabezado. El primer título es el que pide el
 * formato; los demás son variantes que se han visto en los archivos.
 */
const COLUMNAS = {
    documento: {
        etiqueta: 'NUMERO DE DOCUMENTO',
        titulos: ['numero de documento', 'no de documento', 'nro de documento'],
        obligatoria: true,
    },
    nombre: {
        etiqueta: 'NOMBRE DEL PACIENTE',
        titulos: ['nombre del paciente', 'nombres del paciente'],
        obligatoria: true,
    },
    eps: { etiqueta: 'EPS', titulos: ['eps'], obligatoria: false },
    tipoDocumento: {
        etiqueta: 'TIPO DE DOCUMENTO',
        titulos: ['tipo de documento'],
        obligatoria: false,
    },
    telefono: {
        etiqueta: 'NUMERO TELEFONICO',
        titulos: [
            'numero telefonico',
            'numero de telefono',
            'telefono',
            'celular',
        ],
        obligatoria: false,
    },
} as const;

type Columna = keyof typeof COLUMNAS;

/** Posición de cada columna en el encabezado; -1 si no está. */
function ubicarColumnas(encabezado: string[]): Record<Columna, number> {
    const ubicadas = {} as Record<Columna, number>;
    for (const clave of Object.keys(COLUMNAS) as Columna[]) {
        ubicadas[clave] = encabezado.findIndex((h) =>
            (COLUMNAS[clave].titulos as readonly string[]).includes(h),
        );
    }

    return ubicadas;
}

/**
 * Lee el archivo y devuelve, de todas las hojas que traigan las columnas
 * obligatorias, las columnas de COLUMNAS ubicadas por su encabezado. Los
 * documentos repetidos se apartan: solo se envía la primera aparición.
 */
async function leerArchivo(archivo: File) {
    const XLSX = await import('xlsx');
    const libro = XLSX.read(await archivo.arrayBuffer(), { type: 'array' });

    const filas: FilaLeida[] = [];
    const repetidos: FilaRepetida[] = [];
    const hojas: Resumen['hojas'] = [];
    const avisos: string[] = [];
    // Documento → hoja en la que salió por primera vez.
    const vistos = new Map<string, string>();
    // Encabezados de las hojas que se descartaron, para el mensaje de error.
    const descartadas: string[] = [];

    for (const nombreHoja of libro.SheetNames) {
        const datos = XLSX.utils.sheet_to_json<unknown[]>(
            libro.Sheets[nombreHoja],
            { header: 1, raw: true, defval: null, blankrows: false },
        );

        // El encabezado suele ser la primera fila; se busca en las primeras por
        // si el archivo trae un título encima. Se reconoce por la columna del
        // número de documento, que es la que manda.
        const iEncabezado = datos
            .slice(0, 15)
            .findIndex((r) =>
                r.some((c) =>
                    (COLUMNAS.documento.titulos as readonly string[]).includes(
                        normalizar(c),
                    ),
                ),
            );

        if (iEncabezado < 0) {
            const titulos = (datos[0] ?? [])
                .filter((c) => celda(c) !== '')
                .map(celda)
                .join(', ');
            descartadas.push(
                `"${nombreHoja}"${titulos ? ` (${titulos})` : ''}`,
            );
            continue;
        }

        const encabezado = datos[iEncabezado].map(normalizar);
        const col = ubicarColumnas(encabezado);

        if (col.nombre < 0) {
            throw new Error(
                `La hoja "${nombreHoja}" tiene la columna ${COLUMNAS.documento.etiqueta} pero no ${COLUMNAS.nombre.etiqueta}. Encabezados: ${datos[
                    iEncabezado
                ]
                    .filter((c) => celda(c) !== '')
                    .map(celda)
                    .join(', ')}.`,
            );
        }

        for (const clave of ['eps', 'tipoDocumento', 'telefono'] as Columna[]) {
            if (col[clave] < 0) {
                avisos.push(
                    `La hoja "${nombreHoja}" no trae la columna ${COLUMNAS[clave].etiqueta}; ese campo queda vacío.`,
                );
            }
        }

        const valor = (r: unknown[], clave: Columna) =>
            col[clave] >= 0 ? celda(r[col[clave]]) : '';

        let n = 0;
        for (const r of datos.slice(iEncabezado + 1)) {
            const fila: FilaUsuario = {
                documento: valor(r, 'documento'),
                nombre: valor(r, 'nombre'),
                eps: valor(r, 'eps'),
                tipoDocumento: valor(r, 'tipoDocumento'),
                telefono: valor(r, 'telefono'),
            };
            if (!fila.documento && !fila.nombre) continue;
            n++;

            // Un documento que ya salió antes solo se envía la primera vez.
            if (fila.documento) {
                const primeraHoja = vistos.get(fila.documento);
                if (primeraHoja !== undefined) {
                    repetidos.push({
                        hoja: nombreHoja,
                        datos: fila,
                        primeraHoja,
                    });
                    continue;
                }
                vistos.set(fila.documento, nombreHoja);
            }
            filas.push({ hoja: nombreHoja, datos: fila });
        }
        hojas.push({ nombre: nombreHoja, filas: n });
    }

    if (hojas.length === 0) {
        throw new Error(
            `Ninguna hoja del archivo tiene la columna ${COLUMNAS.documento.etiqueta}. Hojas revisadas: ${descartadas.join('; ') || '(ninguna)'}.`,
        );
    }

    return { filas, repetidos, hojas, avisos };
}

/** Columnas comunes: la fila tal como venía en el archivo. */
function columnasArchivo(f: FilaLeida) {
    return {
        Hoja: f.hoja,
        'Número de documento': f.datos.documento,
        'Nombre del paciente': f.datos.nombre,
        'Tipo de documento': f.datos.tipoDocumento,
        EPS: f.datos.eps,
        'Número telefónico': f.datos.telefono,
    };
}

function filasCreados(r: Resumen) {
    return r.resultados.flatMap((f) =>
        f.resultado.estado === 'creado'
            ? [
                  {
                      Hoja: f.hoja,
                      Nombres: f.resultado.usuario.name,
                      Apellido1: f.resultado.usuario.Apellido1 ?? '',
                      Apellido2: f.resultado.usuario.apellido2 ?? '',
                      'Tipo documento': f.resultado.usuario.tipo_Docu ?? '',
                      Documento: f.resultado.usuario.Numero_D,
                      Teléfono: f.resultado.usuario.Telefono1 ?? '',
                      'EPS (archivo)': f.resultado.epsArchivo ?? '',
                      // La EPS que quedó guardada: la de la tabla eps o, si no
                      // hubo coincidencia, el texto del archivo.
                      'EPS guardada': f.resultado.usuario.Eps ?? '',
                      'EPS vinculada a la tabla':
                          f.resultado.epsVinculada === false ? 'No' : 'Sí',
                      Correo: f.resultado.usuario.email,
                      Rol: f.resultado.usuario.rol,
                  },
              ]
            : [],
    );
}

function filasExistentes(r: Resumen) {
    return r.resultados.flatMap((f) =>
        f.resultado.estado === 'existente'
            ? [
                  {
                      ...columnasArchivo(f),
                      Motivo: f.resultado.motivo,
                      'Registrado como': f.resultado.registrado ?? '',
                      'Rol registrado': f.resultado.rol ?? '',
                  },
              ]
            : [],
    );
}

function filasRepetidos(r: Resumen) {
    return r.repetidos.map((f) => ({
        ...columnasArchivo(f),
        'Primera aparición (hoja)': f.primeraHoja,
    }));
}

function filasOmitidos(r: Resumen) {
    return r.resultados.flatMap((f) =>
        f.resultado.estado === 'omitido'
            ? [{ ...columnasArchivo(f), Motivo: f.resultado.motivo }]
            : [],
    );
}

/** Creados cuya EPS no tiene equivalente en la tabla eps. */
function filasEpsSinVincular(r: Resumen) {
    return r.resultados.flatMap((f) =>
        f.resultado.estado === 'creado' && f.resultado.epsVinculada === false
            ? [
                  {
                      ...columnasArchivo(f),
                      'EPS guardada (texto del archivo)':
                          f.resultado.usuario.Eps ?? '',
                  },
              ]
            : [],
    );
}

const GRUPOS = [
    {
        clave: 'importados',
        titulo: 'Personas importadas',
        hoja: 'Importados',
        filas: filasCreados,
    },
    {
        clave: 'existentes',
        titulo: 'Ya existían (no se importaron)',
        hoja: 'Ya existían',
        filas: filasExistentes,
    },
    {
        clave: 'repetidos',
        titulo: 'Repetidas en el archivo',
        hoja: 'Repetidos',
        filas: filasRepetidos,
    },
    {
        clave: 'omitidos',
        titulo: 'No importadas por datos incompletos',
        hoja: 'Omitidos',
        filas: filasOmitidos,
    },
    {
        clave: 'eps-sin-vincular',
        titulo: 'Importadas con EPS sin equivalente en la tabla',
        hoja: 'EPS sin vincular',
        filas: filasEpsSinVincular,
    },
] as const;

type Grupo = (typeof GRUPOS)[number];

/** Ancho de columna aproximado a su contenido más largo, con tope. */
function anchos(filas: Record<string, string>[]) {
    return Object.keys(filas[0]).map((clave) => {
        let max = clave.length + 2;
        for (const f of filas)
            max = Math.max(max, String(f[clave] ?? '').length);
        return { wch: Math.min(50, max) };
    });
}

/** Descarga un libro con una hoja por grupo (los que tengan filas). */
async function exportar(
    resumen: Resumen,
    grupos: readonly Grupo[],
    nombre: string,
) {
    const XLSX = await import('xlsx');
    const libro = XLSX.utils.book_new();
    for (const g of grupos) {
        const filas: Record<string, string>[] = g.filas(resumen);
        if (filas.length === 0) continue;
        const hoja = XLSX.utils.json_to_sheet(filas);
        hoja['!cols'] = anchos(filas);
        XLSX.utils.book_append_sheet(libro, hoja, g.hoja);
    }
    if (libro.SheetNames.length === 0) return;
    const hoy = new Date().toISOString().slice(0, 10);
    XLSX.writeFile(libro, `usuarios-nuevos-${nombre}-${hoy}.xlsx`);
}

export default function ImportarUsuariosDialog({
    open,
    onOpenChange,
}: {
    open: boolean;
    onOpenChange: (open: boolean) => void;
}) {
    const [archivo, setArchivo] = useState<File | null>(null);
    const [importando, setImportando] = useState(false);
    const [progreso, setProgreso] = useState<{
        hechas: number;
        total: number;
    } | null>(null);
    const [resumen, setResumen] = useState<Resumen | null>(null);
    const [error, setError] = useState<string | null>(null);

    const reiniciar = () => {
        setArchivo(null);
        setProgreso(null);
        setResumen(null);
        setError(null);
    };

    const importar = async () => {
        if (!archivo) return;
        setImportando(true);
        setError(null);
        setResumen(null);

        let parcial: Resumen | null = null;
        try {
            const leido = await leerArchivo(archivo);

            const acumulado: Resumen = {
                hojas: leido.hojas,
                avisos: leido.avisos,
                repetidos: leido.repetidos,
                resultados: [],
            };
            parcial = acumulado;
            setProgreso({ hechas: 0, total: leido.filas.length });

            for (let i = 0; i < leido.filas.length; i += LOTE) {
                const lote = leido.filas.slice(i, i + LOTE);
                const r = await fetch(
                    '/tools/gestion-usuarios/importar-usuarios',
                    {
                        method: 'POST',
                        headers: {
                            'Content-Type': 'application/json',
                            Accept: 'application/json',
                            'X-XSRF-TOKEN': getXsrfToken(),
                        },
                        body: JSON.stringify({
                            filas: lote.map((f) => f.datos),
                        }),
                    },
                );
                if (r.status === 401 || r.status === 419) {
                    throw new Error(
                        'La sesión expiró. Recargue la página e inicie sesión de nuevo.',
                    );
                }
                if (r.status === 403) {
                    throw new Error(
                        'No tiene permiso para importar usuarios nuevos.',
                    );
                }
                if (!r.ok) {
                    throw new Error(
                        `El servidor respondió con error (${r.status}).`,
                    );
                }
                const d: { resultados: ResultadoFila[] } = await r.json();
                // El servidor responde en el mismo orden del lote.
                lote.forEach((f, j) => {
                    acumulado.resultados.push({
                        ...f,
                        resultado: d.resultados[j],
                    });
                });
                setProgreso({
                    hechas: Math.min(i + LOTE, leido.filas.length),
                    total: leido.filas.length,
                });
            }
            setResumen(acumulado);
        } catch (e) {
            const msg =
                e instanceof Error ? e.message : 'No se pudo leer el archivo.';
            // Lo ya importado queda guardado (y se puede exportar); al volver a
            // cargar el archivo se omite por documento existente.
            const creados = parcial ? filasCreados(parcial).length : 0;
            setError(
                creados > 0
                    ? `${msg} Alcanzaron a crearse ${creados} usuarios; puede volver a cargar el archivo y los ya creados se omitirán.`
                    : msg,
            );
            if (parcial && parcial.resultados.length > 0) setResumen(parcial);
        } finally {
            setImportando(false);
            router.reload({ only: ['users'] });
        }
    };

    const porcentaje =
        progreso && progreso.total > 0
            ? Math.round((progreso.hechas / progreso.total) * 100)
            : 0;

    return (
        <Dialog
            open={open}
            onOpenChange={(o) => {
                if (importando) return;
                onOpenChange(o);
                if (!o) reiniciar();
            }}
        >
            <DialogContent className="sm:max-w-xl">
                <DialogHeader>
                    <DialogTitle>Importar usuarios Nuevos</DialogTitle>
                    <DialogDescription>
                        Carga como pacientes las filas del archivo. Se ubican
                        por su encabezado las columnas NUMERO DE DOCUMENTO,
                        NOMBRE DEL PACIENTE, TIPO DE DOCUMENTO, EPS y NUMERO
                        TELEFONICO. El nombre se reparte de derecha a izquierda:
                        la última palabra es el segundo apellido, la penúltima
                        el primero y lo demás los nombres. Quien ya esté
                        registrado con ese número de documento se ignora. El
                        correo queda como «documento@sincorreo.com», la
                        contraseña en blanco y el rol paciente; los demás campos
                        quedan vacíos para editarlos después.
                    </DialogDescription>
                </DialogHeader>

                <div className="grid gap-4">
                    <div className="grid gap-2">
                        <Label htmlFor="archivo-usuarios">
                            Archivo de Excel o CSV
                        </Label>
                        <Input
                            id="archivo-usuarios"
                            type="file"
                            accept=".xlsx,.xls,.csv"
                            disabled={importando}
                            onChange={(e) => {
                                setArchivo(e.target.files?.[0] ?? null);
                                setResumen(null);
                                setError(null);
                                setProgreso(null);
                            }}
                        />
                    </div>

                    {progreso && importando && (
                        <div className="grid gap-1.5">
                            <div className="h-2 overflow-hidden rounded-full bg-muted">
                                <div
                                    className="h-full bg-[#2d3e83] transition-all dark:bg-white"
                                    style={{ width: `${porcentaje}%` }}
                                />
                            </div>
                            <span className="text-xs text-muted-foreground">
                                Procesando {progreso.hechas} de {progreso.total}{' '}
                                personas ({porcentaje}%)…
                            </span>
                        </div>
                    )}

                    {error && (
                        <div className="flex items-start gap-2 rounded-lg border border-red-200 bg-red-50 px-3 py-2 text-sm text-red-800 dark:border-red-900 dark:bg-red-950 dark:text-red-200">
                            <XCircle className="mt-0.5 size-4 shrink-0" />
                            {error}
                        </div>
                    )}

                    {resumen && (
                        <div
                            className={`grid gap-2 rounded-lg border px-3 py-3 text-sm ${
                                error
                                    ? 'border-amber-200 bg-amber-50 text-amber-900 dark:border-amber-900 dark:bg-amber-950 dark:text-amber-100'
                                    : 'border-green-200 bg-green-50 text-green-900 dark:border-green-900 dark:bg-green-950 dark:text-green-100'
                            }`}
                        >
                            <div className="flex items-center gap-2 font-semibold">
                                {error ? (
                                    <TriangleAlert className="size-4" />
                                ) : (
                                    <CheckCircle2 className="size-4" />
                                )}
                                {error
                                    ? 'Importación incompleta'
                                    : 'Importación terminada'}
                            </div>
                            <ul className="grid gap-1">
                                {GRUPOS.map((g) => {
                                    const total = g.filas(resumen).length;
                                    return (
                                        <li
                                            key={g.clave}
                                            className="flex items-center justify-between gap-3"
                                        >
                                            <span>
                                                {g.titulo}:{' '}
                                                <strong>{total}</strong>
                                            </span>
                                            <Button
                                                type="button"
                                                variant="outline"
                                                size="sm"
                                                className="h-7 gap-1.5 bg-background px-2 text-xs text-foreground"
                                                disabled={total === 0}
                                                title={`Exportar a Excel: ${g.titulo.toLowerCase()}`}
                                                onClick={() =>
                                                    exportar(
                                                        resumen,
                                                        [g],
                                                        g.clave,
                                                    )
                                                }
                                            >
                                                <FileSpreadsheet className="size-3.5 text-green-700 dark:text-green-400" />
                                                Exportar
                                            </Button>
                                        </li>
                                    );
                                })}
                            </ul>
                            {resumen.avisos.length > 0 && (
                                <ul className="grid gap-1 rounded-md border border-amber-200 bg-amber-50 px-2 py-1.5 text-xs text-amber-900 dark:border-amber-900 dark:bg-amber-950 dark:text-amber-200">
                                    {resumen.avisos.map((a) => (
                                        <li
                                            key={a}
                                            className="flex items-start gap-1.5"
                                        >
                                            <TriangleAlert className="mt-0.5 size-3.5 shrink-0" />
                                            {a}
                                        </li>
                                    ))}
                                </ul>
                            )}
                            <div className="flex flex-wrap items-center justify-between gap-2 border-t border-black/10 pt-2 dark:border-white/15">
                                <p className="text-xs opacity-80">
                                    Hojas leídas:{' '}
                                    {resumen.hojas
                                        .map((h) => `${h.nombre} (${h.filas})`)
                                        .join(', ')}
                                    .
                                </p>
                                <Button
                                    type="button"
                                    variant="outline"
                                    size="sm"
                                    className="h-7 gap-1.5 bg-background px-2 text-xs text-foreground"
                                    onClick={() =>
                                        exportar(resumen, GRUPOS, 'resultado')
                                    }
                                >
                                    <FileSpreadsheet className="size-3.5 text-green-700 dark:text-green-400" />
                                    Exportar todo
                                </Button>
                            </div>
                        </div>
                    )}
                </div>

                <DialogFooter>
                    <Button
                        variant="outline"
                        disabled={importando}
                        onClick={() => {
                            onOpenChange(false);
                            reiniciar();
                        }}
                    >
                        Cerrar
                    </Button>
                    <Button
                        className="gap-2"
                        disabled={!archivo || importando}
                        onClick={importar}
                    >
                        {importando ? (
                            <LoaderCircle className="size-4 animate-spin" />
                        ) : (
                            <Upload className="size-4" />
                        )}
                        Importar
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
