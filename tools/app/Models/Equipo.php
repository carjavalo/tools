<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Equipo identificado con el script de la carpeta equipo_seguimiento.
 */
class Equipo extends Model
{
    protected $table = 'equipos';

    /** @var list<string> */
    protected $fillable = ['token_hash', 'nombre', 'ip_local'];

    public static function huella(string $token): string
    {
        return hash('sha256', $token);
    }

    public static function porToken(string $token): ?self
    {
        return self::where('token_hash', self::huella($token))->first();
    }
}
