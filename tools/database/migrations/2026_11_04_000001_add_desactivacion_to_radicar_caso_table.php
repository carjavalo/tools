<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * Desactivación de una radicación. El botón "Borrar caso" del Historial ya
     * no elimina nada: marca la radicación como desactivada y el sistema deja
     * de contar con ella (un alcance global del modelo la saca de todas las
     * consultas). Lo que se guarda es cuándo se desactivó, quién lo hizo y el
     * motivo que escribió, para poder consultarlas después en el modal
     * "Radicaciones desactivadas".
     *
     * desactivado_en es el interruptor: null = activa. Las radicaciones que ya
     * existen quedan todas en null, es decir activas, sin tocarlas.
     */
    public function up(): void
    {
        Schema::table('RadicarCaso', function (Blueprint $table) {
            $table->timestamp('desactivado_en')->nullable();
            $table->unsignedBigInteger('desactivado_por')->nullable();
            $table->text('desactivado_motivo')->nullable();

            // El alcance global filtra por esta columna en cada consulta de
            // radicaciones: sin índice, cada una recorrería la tabla entera.
            $table->index('desactivado_en');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('RadicarCaso', function (Blueprint $table) {
            $table->dropIndex(['desactivado_en']);
            $table->dropColumn(['desactivado_en', 'desactivado_por', 'desactivado_motivo']);
        });
    }
};
