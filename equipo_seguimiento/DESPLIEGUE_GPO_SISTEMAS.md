# Seguimiento de equipos en Tools — guía para Sistemas

## Objetivo
Que en **Herramientas → Seguimiento**
(`http://tools.huv.gov.co/tools/herramientas-seguimiento`) aparezca el **nombre
del equipo** (por ejemplo `ECOM04151`) en la columna **Equipo** de cada acción, y
que quede **guardado para auditorías futuras**.

## Qué ya está hecho (no hay que tocar Tools)
En Tools ya está todo listo y en producción:

- Columnas `equipo` e `ip_local` en la tabla `auditoria`.
- Tabla `equipos` (equipos que informan su nombre).
- Endpoint `POST /api/equipo` y página `GET /equipo/{token}`.
- La columna **Equipo** en la vista de seguimiento.

**Importante para auditoría:** el nombre se graba en **cada registro** en el
momento en que ocurre la acción (es una “foto”, no se recalcula después). Por eso
las auditorías futuras conservan el nombre real que tenía el equipo ese día,
aunque la IP cambie más adelante.

Falta **una sola cosa**, y la hace Sistemas: que cada equipo informe su nombre.
Hay dos formas; basta con elegir **una**.

## Por qué el navegador no puede hacerlo solo
El nombre (`echo %COMPUTERNAME%`) está en el PC del usuario, pero Tools corre en
el **navegador** (que por seguridad no puede ejecutar comandos de Windows) y en
el **servidor** (hosting externo, que solo ve la IP pública de la institución,
igual para todos). Por eso el nombre tiene que llegar desde el PC o desde la red
interna. Las dos opciones siguientes son las dos maneras de lograrlo, y **ninguna
la hace el usuario**.

---

## Opción C — Hosting interno (recomendada: 100 % invisible, no se toca ningún PC)
Si Tools se publica **dentro de la red del hospital** (en la misma red que los
PC):

- El servidor ve la **IP interna** del PC y resuelve el nombre por **DNS inverso**
  automáticamente (`ECOM04151.huv.gov.co` → `ECOM04151`). Ese código **ya está en
  Tools** y se activa solo al estar en la red interna.
- **No se instala ni ejecuta nada en los PC.** No hay cookie, no hay script, no se
  abre ningún navegador. Totalmente invisible para el usuario.
- Requisitos:
  1. Publicar Tools en un servidor/puerto accesible desde los PC de la red interna.
  2. Que el DNS interno resuelva los nombres de los equipos (ya lo hace: los PC
     tienen nombre `*.huv.gov.co`).

Es la que mejor cumple “el usuario no se entera”.

---

## Opción GPO — Script por directiva de grupo (si se mantiene el hosting externo)
Mientras Tools siga en `tools.huv.gov.co` (hosting externo), cada PC debe informar
su nombre y el navegador debe quedar asociado una vez. Se despliega **de forma
centralizada por GPO**; el usuario no instala nada.

### 1) Dejar el script en un recurso compartido
Copiar `identificar_equipo.ps1` (está en el repositorio, carpeta
`equipo_seguimiento`) a un recurso de **solo lectura** accesible por todos los PC,
por ejemplo:

```
\\SERVIDOR\NETLOGON\ToolsHUV\identificar_equipo.ps1
```

### 2) GPO: script de inicio de sesión (configuración de USUARIO)
`Configuración de usuario → Directivas → Configuración de Windows → Scripts
(inicio/cierre de sesión) → Inicio de sesión` → agregar un script de PowerShell
con este contenido (o guardarlo como `gpo_tools.ps1` en el mismo recurso y
referenciarlo):

```powershell
$fuente   = '\\SERVIDOR\NETLOGON\ToolsHUV\identificar_equipo.ps1'
$servidor = 'http://tools.huv.gov.co'
$marca    = Join-Path $env:LOCALAPPDATA 'ToolsHUV\equipo.txt'

if (Test-Path $marca) {
    # Ya enlazado: solo refresca nombre/IP, en silencio.
    powershell -NoProfile -WindowStyle Hidden -ExecutionPolicy Bypass -File $fuente -Servidor $servidor
} else {
    # Primera vez para este usuario: enlaza el navegador e instala el refresco.
    powershell -NoProfile -WindowStyle Hidden -ExecutionPolicy Bypass -File $fuente -Servidor $servidor -Instalar
}
```

Debe ser script de **usuario** (no de equipo): así `%COMPUTERNAME%` es el nombre
del PC y la cookie queda en el navegador del usuario.

### Qué ocurre con el usuario
- **La primera vez** que el usuario inicia sesión: se abre **brevemente una
  pestaña** del navegador en una página de Tools que dice “Equipo XXXX
  identificado” (así queda la cookie que asocia ese navegador al equipo) y se deja
  un acceso en el **Inicio de Windows** para refrescar la IP. Es el **único momento
  visible, una sola vez** por navegador.
- **Después**: en cada arranque el equipo informa su nombre/IP **en silencio**
  (ventana oculta). La cookie dura ~400 días y se renueva sola.

> Si se quiere evitar **incluso esa pestaña única**, la única forma totalmente
> invisible es la **Opción C** (hosting interno), que no abre nada.

### Varios navegadores
La asociación es por navegador. El script asocia los navegadores instalados
(Chrome / Edge / Firefox) en esa primera ejecución. Si se maneja un navegador
estándar en los PC, no hay inconveniente.

---

## Cómo verificar que quedó
1. Entrar a `http://tools.huv.gov.co/tools/herramientas-seguimiento`: la columna
   **Equipo** debe mostrar el nombre (`ECOM04151`, etc.) en vez de `—`.
2. O en phpMyAdmin (base `uoxclxvl_tools`):

```sql
-- Nombres que ya están quedando en los registros de auditoría
SELECT equipo, ip_local, COUNT(*) AS acciones
FROM auditoria
WHERE equipo IS NOT NULL
GROUP BY equipo, ip_local
ORDER BY acciones DESC;

-- Equipos que han informado su nombre
SELECT nombre, ip_local, updated_at
FROM equipos
ORDER BY updated_at DESC;
```

## Quitarlo de un equipo
```
powershell -NoProfile -ExecutionPolicy Bypass -File identificar_equipo.ps1 -Desinstalar
```

---

**Resumen:** Tools ya guarda el nombre del equipo en cada registro para
auditoría. Solo falta que Sistemas elija una vía: **Opción C** (hosting interno,
totalmente invisible, no se toca ningún PC) o **Opción GPO** (script central, una
sola pestaña visible la primera vez por navegador, luego silencioso).
