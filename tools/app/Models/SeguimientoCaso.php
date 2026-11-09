<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SeguimientoCaso extends Model
{
    /**
     * The table associated with the model.
     *
     * @var string
     */
    protected $table = 'seguimiento_caso';

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'codrad',
        'codestsecundario',
        'codsubesp',
        // Copia de la Fecha Recibido Serv que estaba vigente en este
        // movimiento. Sigue siendo asignable —a diferencia de la del caso—
        // porque esta foto la escribe el controlador con el valor que acaba de
        // sellar el cambio de estado, no con lo que mande la petición: el
        // formulario ya no tiene ese campo (ver RadicarCaso::$fillable).
        'fecreci',
        'estcod',
        'venc_anestesia',
        'ObservacionCCX',
        'user_id',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'fecreci' => 'date:Y-m-d',
            'venc_anestesia' => 'date:Y-m-d',
        ];
    }

    /**
     * Usuario que realizó la modificación.
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
