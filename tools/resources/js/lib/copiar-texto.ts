/**
 * Copia un texto al portapapeles, también cuando el sitio se sirve por http.
 *
 * navigator.clipboard solo existe en «contexto seguro» —https o localhost— y
 * tools.huv.gov.co todavía responde por http: ahí la API no está definida, así
 * que llamarla lanza una excepción y la copia nunca ocurre. Comprobado en el
 * propio servidor: isSecureContext false, navigator.clipboard undefined.
 *
 * document.execCommand('copy') está obsoleta, pero es lo único que funciona
 * fuera de https y todos los navegadores la siguen atendiendo mientras se
 * llame desde un clic del usuario. El día que el sitio pase a https el primer
 * camino toma el relevo solo, sin tocar nada.
 */
export async function copiarTexto(
    texto: string,
    campo?: HTMLInputElement | HTMLTextAreaElement | null,
): Promise<boolean> {
    try {
        if (navigator.clipboard?.writeText) {
            await navigator.clipboard.writeText(texto);

            return true;
        }
    } catch {
        // Permiso negado o contexto inseguro: queda el camino de abajo.
    }

    // execCommand copia lo que esté seleccionado, de modo que el texto tiene
    // que vivir en un campo del documento. Se prefiere uno que ya esté en
    // pantalla —el que muestra el enlace— porque dentro de un modal el foco
    // está atrapado: un campo creado al vuelo en el <body> lo pierde de
    // inmediato y la copia saldría vacía.
    const propio = campo == null;
    const destino = campo ?? document.createElement('textarea');

    try {
        if (propio) {
            destino.value = texto;
            destino.setAttribute('readonly', '');
            destino.style.position = 'fixed';
            destino.style.top = '-1000px';
            destino.style.opacity = '0';
            document.body.appendChild(destino);
        }

        destino.focus();
        destino.select();
        destino.setSelectionRange(0, texto.length);

        // Si aun así no copia, el texto queda seleccionado en pantalla: quien
        // esté atendiendo lo copia con Ctrl+C sin tener que buscarlo.
        return document.execCommand('copy');
    } catch {
        return false;
    } finally {
        if (propio) {
            destino.remove();
        }
    }
}
