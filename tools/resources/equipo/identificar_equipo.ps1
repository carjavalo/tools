<#
  Informa a Tools el nombre y la IP local de este equipo, para que aparezcan en
  Herramientas - Seguimiento. No envia ningun otro dato.

  -Instalar     Copia el script al perfil del usuario, lo deja en el Inicio de
                Windows (la IP puede cambiar de un dia a otro) y abre los
                navegadores una vez para asociarlos al equipo.
  -Desinstalar  Quita el acceso del Inicio y los archivos copiados.

  Si algun dia el sitio obliga a usar https, cambie $Servidor y reinstale.
  (Texto sin tildes a proposito: PowerShell 5.1 no las lee bien sin BOM.)
#>
param(
    [string]$Servidor = 'http://tools.huv.gov.co',
    [string]$Carpeta = (Join-Path $env:LOCALAPPDATA 'ToolsHUV'),
    [switch]$Instalar,
    [switch]$Desinstalar,
    [switch]$SinNavegador
)

$ErrorActionPreference = 'Stop'
[Net.ServicePointManager]::SecurityProtocol = [Net.ServicePointManager]::SecurityProtocol -bor [Net.SecurityProtocolType]::Tls12

$archivoToken = Join-Path $Carpeta 'equipo.txt'
$acceso = Join-Path ([Environment]::GetFolderPath('Startup')) 'Tools HUV - Identificar equipo.lnk'

function Get-IpLocal {
    # La IP de la tarjeta por la que se llega al servidor, no la de una virtual.
    # Conectar un socket UDP no envia nada.
    $uri = [Uri]$Servidor
    $socket = New-Object Net.Sockets.Socket('InterNetwork', 'Dgram', 'Udp')
    try {
        try { $socket.Connect($uri.Host, $uri.Port) } catch { $socket.Connect('8.8.8.8', 53) }
        return $socket.LocalEndPoint.Address.ToString()
    } finally { $socket.Close() }
}

function Get-Token {
    if (Test-Path $archivoToken) {
        $guardado = (Get-Content $archivoToken -Raw).Trim()
        if ($guardado -match '^[a-f0-9]{64}$') { return $guardado }
    }
    $bytes = New-Object byte[] 32
    $azar = [Security.Cryptography.RandomNumberGenerator]::Create()
    $azar.GetBytes($bytes)
    $nuevo = -join ($bytes | ForEach-Object { $_.ToString('x2') })
    New-Item -ItemType Directory -Force $Carpeta | Out-Null
    Set-Content $archivoToken $nuevo -Encoding ascii
    return $nuevo
}

function Send-Equipo([string]$token) {
    $datos = @{ token = $token; nombre = $env:COMPUTERNAME; ip = (Get-IpLocal) }
    Invoke-RestMethod -Method Post -Uri "$Servidor/api/equipo" -Body $datos `
        -Headers @{ Accept = 'application/json' } -TimeoutSec 20 | Out-Null
    return $datos
}

if ($Desinstalar) {
    foreach ($ruta in @($acceso, $archivoToken, (Join-Path $Carpeta 'identificar_equipo.ps1'))) {
        if (Test-Path $ruta) { Remove-Item $ruta -Force -Confirm:$false }
    }
    Write-Host 'Identificacion del equipo desinstalada.'
    exit 0
}

if (-not $Instalar) {
    # Arranque de Windows: la red puede tardar en estar lista.
    foreach ($intento in 1..5) {
        try { Send-Equipo (Get-Token) | Out-Null; exit 0 } catch { Start-Sleep -Seconds 60 }
    }
    exit 1
}

try {
    $token = Get-Token
    $datos = Send-Equipo $token
} catch {
    Write-Host "No se pudo identificar el equipo en $Servidor : $($_.Exception.Message)" -ForegroundColor Red
    exit 1
}

$destino = Join-Path $Carpeta 'identificar_equipo.ps1'
if ($PSCommandPath -ne $destino) { Copy-Item $PSCommandPath $destino -Force }

$enlace = (New-Object -ComObject WScript.Shell).CreateShortcut($acceso)
$enlace.TargetPath = Join-Path $PSHOME 'powershell.exe'
$enlace.Arguments = "-NoProfile -WindowStyle Hidden -ExecutionPolicy Bypass -File `"$destino`" -Servidor `"$Servidor`" -Carpeta `"$Carpeta`""
$enlace.WindowStyle = 7
$enlace.Save()

if (-not $SinNavegador) {
    # Cada navegador guarda su propia asociacion.
    $abiertos = 0
    foreach ($exe in 'chrome.exe', 'msedge.exe', 'firefox.exe') {
        foreach ($raiz in 'HKCU:', 'HKLM:') {
            $clave = "$raiz\SOFTWARE\Microsoft\Windows\CurrentVersion\App Paths\$exe"
            $ruta = if (Test-Path $clave) { (Get-Item $clave).GetValue('') } else { $null }
            if ($ruta -and (Test-Path $ruta.Trim('"'))) {
                Start-Process $ruta.Trim('"') "$Servidor/equipo/$token"
                $abiertos++
                break
            }
        }
    }
    if ($abiertos -eq 0) { Start-Process "$Servidor/equipo/$token" }
}

Write-Host "Equipo $($datos.nombre) identificado con la IP $($datos.ip)." -ForegroundColor Green
