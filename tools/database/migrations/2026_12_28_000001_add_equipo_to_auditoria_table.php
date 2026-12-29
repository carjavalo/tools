<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Nombre del equipo desde el que se hizo la acción. Queda vacío si el
     * equipo no respondió o si se entró desde fuera de la red.
     */
    public function up(): void
    {
        Schema::table('auditoria', function (Blueprint $table) {
            $table->string('equipo', 100)->nullable()->after('ip');
        });
    }

    public function down(): void
    {
        Schema::table('auditoria', function (Blueprint $table) {
            $table->dropColumn('equipo');
        });
    }
};
