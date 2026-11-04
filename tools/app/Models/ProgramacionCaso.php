<?php

namespace App\Models;

use App\Support\Sede;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class ProgramacionCaso extends Model
{
    /**
     * The table associated with the model.
     *
     * @var string
     */
    protected $table = 'programacion_caso';

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'codrad',
        // Estado QX con el que se programó: distingue cirugía de Hemodinamia.
        'codestsecundario',
        'fecha_programacion',
        'especialista_medico_id',
        // Quirófano donde se atenderá (catálogo quirofanoQx).
        'quirofano_id',
        'observaciones_prg',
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
            // Lleva hora además de la fecha (input datetime-local del formulario).
            'fecha_programacion' => 'datetime:Y-m-d H:i',
        ];
    }

    /**
     * Una programación es de la sede de su radicación. Se filtra igual que
     * RadicarCaso para que la grilla "Ver programados" y los botones que la
     * editan o borran por id no alcancen las cirugías de la otra sede.
     */
    protected static function booted(): void
    {
        static::addGlobalScope('sede', function (Builder $query) {
            if ($sede = Sede::activa()) {
                $query->whereIn(
                    $query->qualifyColumn('codrad'),
                    RadicarCaso::withoutGlobalScope('sede')->where('sede', $sede)->select('codrad'),
                );
            }
        });

        // Una programación de una radicación desactivada no cuenta: desaparece
        // de "Ver programados" y de los botones que la editan o la borran por
        // id. Va aparte del filtro de sede —y no colgada de él— para que
        // valga también sin sede activa (consola, colas).
        static::addGlobalScope('casoActivo', function (Builder $query) {
            $query->whereIn(
                $query->qualifyColumn('codrad'),
                RadicarCaso::withoutGlobalScope('sede')->select('codrad'),
            );
        });
    }

    /**
     * Usuario que registró la programación.
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /**
     * Especialista (médico) que realizará la cirugía programada.
     */
    public function especialista(): BelongsTo
    {
        return $this->belongsTo(User::class, 'especialista_medico_id');
    }

    /**
     * Grilla "Ver programados" a la que pertenece según su Estado QX:
     * 'cvascular' (Cirugía Cardio Vascular), 'hemo' (Hemodinamia), 'endo'
     * (Endoscopia) o 'cirugia' (el resto, incluidas las anteriores a que se
     * guardara el Estado QX). Se
     * resuelve por el nombre, igual que el filtro de la grilla.
     */
    public function tipoGrilla(): string
    {
        return self::tipoDeEstadoQx($this->codestsecundario);
    }

    /**
     * Grilla que corresponde a un Estado QX (id del catálogo), con la misma
     * regla de tipoGrilla(). Sirve antes de crear la programación.
     */
    public static function tipoDeEstadoQx(?string $codestsecundario): string
    {
        $nombre = $codestsecundario
            ? EstRadisecundario::find($codestsecundario)?->Nombre
            : null;

        return self::tipoDeNombreEstadoQx($nombre);
    }

    /**
     * Grilla que corresponde al nombre de un Estado QX. Sirve cuando el
     * catálogo ya está cargado y no se quiere una consulta por programación.
     */
    public static function tipoDeNombreEstadoQx(?string $nombre): string
    {
        $normalizado = str_replace(' ', '', strtolower(Str::ascii((string) $nombre)));

        return match (true) {
            str_contains($normalizado, 'cardiovascular') => 'cvascular',
            str_contains($normalizado, 'hemodinamia') => 'hemo',
            str_contains($normalizado, 'endoscopia') => 'endo',
            default => 'cirugia',
        };
    }

    /**
     * Quirófano donde se atenderá la cirugía programada.
     */
    public function quirofano(): BelongsTo
    {
        return $this->belongsTo(QuirofanoQx::class, 'quirofano_id');
    }
}
