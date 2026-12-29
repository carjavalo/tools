@echo off
rem Identifica este equipo en Herramientas - Seguimiento.
rem Ejecutar con doble clic, en la sesion de Windows de cada usuario (sin
rem "Ejecutar como administrador").
powershell -NoProfile -ExecutionPolicy Bypass -File "%~dp0identificar_equipo.ps1" -Instalar
pause
