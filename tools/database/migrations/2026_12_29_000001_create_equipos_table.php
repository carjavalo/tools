<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Equipos que se identifican ante el sistema (carpeta equipo_seguimiento).
     * Entrando por el dominio, el servidor solo ve la IP pública del hospital:
     * el nombre y la IP local los tiene que informar cada equipo.
     */
    public function up(): void
    {
        Schema::create('equipos', function (Blueprint $table) {
            $table->id();
            // Solo la huella: quien lea la tabla no puede hacerse pasar por
            // un equipo.
            $table->char('token_hash', 64)->unique();
            $table->string('nombre', 100);
            $table->string('ip_local', 45);
            $table->timestamps();
        });

        Schema::table('auditoria', function (Blueprint $table) {
            $table->string('ip_local', 45)->nullable()->after('ip');
        });
    }

    public function down(): void
    {
        Schema::table('auditoria', function (Blueprint $table) {
            $table->dropColumn('ip_local');
        });

        Schema::dropIfExists('equipos');
    }
};
