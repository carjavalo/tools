<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * Firmas del consentimiento informado que el anestesiólogo y el
     * profesional que realiza el procedimiento ponen desde las grillas
     * "Ver programados" (cirugía, Hemodinamia, Cardio Vascular y Endoscopia).
     *
     * Cada fila es un turno de firma: nace "pendiente" con un token —el que
     * viaja en el QR— y pasa a "firmada" cuando el profesional diligencia sus
     * datos y dibuja la firma desde el celular o el computador. Ahí mismo se
     * estampa en la página del paquete PDF que lleva el bloque
     * correspondiente, de modo que el consentimiento quede firmado sin
     * imprimir papel.
     *
     * Se guarda la imagen de la firma y el paquete anterior y resultante
     * porque la firma es un acto con valor legal: hay que poder reconstruir
     * qué se estampó, sobre qué documento y cuándo.
     */
    public function up(): void
    {
        Schema::create('firma_consentimiento', function (Blueprint $table) {
            $table->id();
            // Radicación a la que pertenece el paquete que se firma. Sin llave
            // foránea, igual que programacion_caso: se relaciona por `codrad`.
            $table->unsignedBigInteger('codrad');
            // Programación (fila de la grilla) desde la que se pidió la firma.
            $table->unsignedBigInteger('programacion_id')->nullable();
            // 'anestesia' (anestesiólogo responsable del procedimiento
            // anestésico) o 'profesional' (personal de salud que realiza el
            // procedimiento).
            $table->string('tipo', 20);
            // Secreto del enlace que abre el QR. Es la única llave de la
            // página pública de firma, así que va único e indexado.
            $table->string('token', 64)->unique();
            $table->dateTime('expira_at')->nullable();
            // 'pendiente', 'firmada' o 'reemplazada' (la dejó atrás una firma
            // posterior del mismo tipo).
            $table->string('estado', 20)->default('pendiente');
            // Datos que digita quien firma.
            $table->string('nombre', 160)->nullable();
            $table->string('documento', 40)->nullable();
            // PNG de la firma manuscrita, en el disco de la aplicación.
            $table->string('firma_imagen', 255)->nullable();
            // Página del paquete donde quedó estampada y cómo se ubicó:
            // 'texto' (se encontró el bloque en el PDF) o 'manual' (la indicó
            // el usuario porque el documento venía escaneado).
            $table->unsignedSmallInteger('pagina')->nullable();
            $table->string('origen_pagina', 10)->nullable();
            // Página que el usuario fijó a mano antes de generar el QR.
            $table->unsignedSmallInteger('pagina_manual')->nullable();
            // Dónde quedan, dentro del paquete, los dos bloques de firma
            // (página y coordenadas de "Nombre", "Documento de Identidad" y
            // "Firma del …"). Se guarda porque solo se puede leer del PDF
            // original: al estampar la primera firma el paquete se reescribe y
            // su texto pasa a vivir dentro de un XObject, donde ya no se
            // pueden releer las coordenadas. Así la segunda firma cae en su
            // sitio y no en un recuadro al pie.
            $table->json('ubicaciones')->nullable();
            // Paquete sobre el que se estampó y el que resultó: la trazabilidad
            // del documento firmado.
            $table->string('paquete_anterior', 255)->nullable();
            $table->string('paquete_resultante', 255)->nullable();
            $table->dateTime('firmado_at')->nullable();
            $table->string('firmado_ip', 45)->nullable();
            $table->string('firmado_agente', 255)->nullable();
            // Cuándo se escribió la firma dentro del paquete. Va aparte de
            // firmado_at porque son dos momentos: el profesional firma desde su
            // celular —ahí se llena firmado_at— y el PDF se rehace enseguida
            // desde la pantalla de quien mostró el QR. Entre lo uno y lo otro
            // la firma está dada pero todavía no está en el documento.
            $table->dateTime('estampada_at')->nullable();
            // Usuario de la aplicación que generó el QR.
            $table->unsignedBigInteger('user_id')->nullable();
            $table->timestamps();

            $table->index(['codrad', 'tipo']);
            $table->index('programacion_id');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('firma_consentimiento');
    }
};
