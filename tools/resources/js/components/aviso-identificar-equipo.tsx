import { type SharedData } from '@/types';
import { usePage } from '@inertiajs/react';
import { Download, MonitorCheck, X } from 'lucide-react';
import { useState } from 'react';

const CLAVE = 'aviso-identificar-equipo-cerrado';

/**
 * Pide identificar el equipo a quien entra desde uno que aún no aparece en
 * Herramientas - Seguimiento. El navegador no puede leer el nombre del equipo:
 * lo informa el instalador que se descarga aquí. No bloquea el trabajo; al
 * cerrarlo vuelve a salir en la siguiente sesión del navegador.
 */
export function AvisoIdentificarEquipo() {
    const { identificarEquipo } = usePage<SharedData>().props;
    const [cerrado, setCerrado] = useState(
        () =>
            typeof window !== 'undefined' &&
            window.sessionStorage.getItem(CLAVE) === '1',
    );
    const [descargado, setDescargado] = useState(false);

    if (!identificarEquipo || cerrado) {
        return null;
    }

    const cerrar = () => {
        window.sessionStorage.setItem(CLAVE, '1');
        setCerrado(true);
    };

    return (
        <div
            role="status"
            className="mx-4 mt-4 flex flex-wrap items-center gap-3 rounded-xl border border-[#2d3e83]/30 bg-white/95 px-4 py-3 text-sm shadow-sm dark:bg-neutral-900/95"
        >
            <MonitorCheck className="size-5 shrink-0 text-[#2d3e83] dark:text-white" />
            <div className="min-w-60 flex-1">
                <p className="font-semibold">
                    Este equipo no está identificado
                </p>
                <p className="text-muted-foreground">
                    {descargado
                        ? 'Abra el archivo Identificar-equipo.bat que se descargó. Si el navegador o Windows muestran una advertencia, elija conservarlo y «Más información» → «Ejecutar de todas formas». Este aviso desaparece al cambiar de página.'
                        : 'Descargue y abra el instalador una sola vez. Envía únicamente el nombre del equipo y su IP local.'}
                </p>
            </div>
            <a
                href="/equipo/instalador"
                onClick={() => setDescargado(true)}
                className="inline-flex items-center gap-1.5 rounded-md bg-[#2d3e83] px-3 py-1.5 font-medium text-white transition-colors hover:bg-[#2d3e83]/90"
            >
                <Download className="size-4" />
                {descargado ? 'Descargar de nuevo' : 'Descargar'}
            </a>
            <button
                type="button"
                onClick={cerrar}
                aria-label="Cerrar el aviso por ahora"
                title="Ahora no"
                className="rounded-md p-1.5 text-muted-foreground transition-colors hover:bg-black/5 dark:hover:bg-white/10"
            >
                <X className="size-4" />
            </button>
        </div>
    );
}
