@echo off
rem Identifica este equipo en Tools HUV - Herramientas de seguimiento.
rem Envia unicamente el nombre del equipo y su IP local. Ejecutar con doble
rem clic, sin "Ejecutar como administrador".
title Identificar equipo - Tools HUV
setlocal
set "ORIGEN=%~f0"
set "GUION=%TEMP%\identificar_equipo_%RANDOM%.ps1"
rem El programa viene al final de este mismo archivo, despues de la marca.
powershell -NoProfile -ExecutionPolicy Bypass -Command "$t = [IO.File]::ReadAllText($env:ORIGEN); $m = '#INICIO' + '-GUION#'; [IO.File]::WriteAllText($env:GUION, $t.Substring($t.IndexOf($m) + $m.Length))"
powershell -NoProfile -ExecutionPolicy Bypass -File "%GUION%" -Instalar -Servidor "{{SERVIDOR}}"
del "%GUION%" 2>nul
echo.
pause
exit /b
#INICIO-GUION#
