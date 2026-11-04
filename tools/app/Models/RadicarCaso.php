<?php

namespace App\Models;

use App\Support\Sede;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RadicarCaso extends Model
{
    /** Ámbito de las radicaciones de Nueva Radicación. */
    public const AMBULATORIO = 'ambulatorio';

    /** Ámbito de las radicaciones de Radicado Hospitalario: extrema prioridad. */
    public const HOSPITALARIO = 'hospitalario';

    /** Ámbitos con su nombre para la interfaz. */
    public const AMBITOS = [
        self::AMBULATORIO => 'Ambulatorio',
        self::HOSPITALARIO => 'Hospitalario',
    ];

    /**
     * The table associated with the model.
     *
     * @var string
     */
    protected $table = 'RadicarCaso';

    /**
     * The primary key for the model.
     *
     * @var string
     */
    protected $primaryKey = 'codrad';

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        // Servicio asignado (Gestión Servicios, serasignado.codigo).
        'codservicio',
        // 'ambulatorio' u 'hospitalario': lo fija el servidor según la
        // pestaña desde la que se radica, nunca la petición directamente.
        'ambito',
        // Consecutivo propio de los hospitalarios (1, 2, 3…); se muestra como
        // «1H». Lo asigna el servidor solo al radicar desde Radicado Hospitalario.
        'consec_hosp',
        'Codesp',
        'codsubesp',
        'codMed',
        'Ndocumento',
        'convenio',
        'copago',
        'valor_copago',
        'paquete',
        'maos',
        'estRad',
        'fentregapro',
        'codestsecundario',
        'fecreci',
        'estcod',
        'fecAutorizacion',
        'fechavenautorizacion',
        'ObservacionTFX',
        'ObservacionCCX',
        // Acumulado de observaciones de la Revisión Clínica Hemodinamia.
        'obs_revision_hemo',
        'venc_anestesia',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'copago' => 'boolean',
            'maos' => 'boolean',
            'valor_copago' => 'decimal:2',
            'fentregapro' => 'date:Y-m-d',
            'fecreci' => 'date:Y-m-d',
            'fecAutorizacion' => 'date:Y-m-d',
            'fechavenautorizacion' => 'date:Y-m-d',
            'venc_anestesia' => 'date:Y-m-d',
            'desactivado_en' => 'datetime',
        ];
    }

    /**
     * Quién desactivó la radicación (null si está activa).
     */
    public function desactivadoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'desactivado_por');
    }

    /**
     * ¿Está desactivada? Solo se puede preguntar sobre una radicación traída
     * con withoutGlobalScope('activo'): las demás nunca lo están.
     */
    public function estaDesactivado(): bool
    {
        return $this->desactivado_en !== null;
    }

    /**
     * Marca la radicación como desactivada con el motivo que escribió el
     * usuario. No borra nada: la fila y todo lo que cuelga de ella (CUPS,
     * seguimientos, bitácora, cotizaciones, el PDF del paquete) quedan como
     * están, pero el alcance global 'activo' las saca del sistema.
     */
    public function desactivar(string $motivo, ?int $userId): void
    {
        $this->desactivado_en = now();
        $this->desactivado_por = $userId;
        $this->desactivado_motivo = $motivo;
        $this->save();
    }

    /**
     * Devuelve la radicación al sistema: limpia las tres columnas de la baja y
     * con ellas el alcance global 'activo' deja de excluirla. Como nada se
     * había borrado, queda exactamente igual que antes de desactivarla.
     *
     * El rastro de la baja no se pierde al limpiarlas: queda el evento de la
     * bitácora del caso, que es donde se audita.
     */
    public function reactivar(): void
    {
        $this->desactivado_en = null;
        $this->desactivado_por = null;
        $this->desactivado_motivo = null;
        $this->save();
    }

    /**
     * Cada radicación es de una sede y solo se ve desde ella (ver App\Support\Sede).
     *
     * El filtro va como alcance global y no consulta por consulta: así cubre
     * también la búsqueda por URL de un caso ({caso} en las rutas), y una
     * consulta nueva no puede olvidarlo y mostrar radicaciones de la otra
     * sede. Sin usuario con sesión (consola, colas) no filtra. Lo que debe
     * cruzar sedes —un paciente es de ambas— lo quita expresamente con
     * withoutGlobalScope('sede').
     *
     * La sede no es asignable desde la petición: la radicación nace en la sede
     * activa de quien la crea.
     *
     * El alcance 'activo' deja fuera las radicaciones desactivadas desde el
     * botón "Borrar caso" del Historial. Va como alcance global por lo mismo
     * que el de sede: así el sistema deja de contar con ellas en todas partes
     * (grilla del Historial, INFORMES, CONSULTAS, Ver programados, búsqueda
     * por cédula o consecutivo, informes exportados) sin que ninguna consulta
     * tenga que acordarse de excluirlas. Lo único que las ve es el modal
     * "Radicaciones desactivadas", que lo quita con
     * withoutGlobalScope('activo').
     */
    protected static function booted(): void
    {
        static::addGlobalScope('sede', function (Builder $query) {
            if ($sede = Sede::activa()) {
                $query->where($query->qualifyColumn('sede'), $sede);
            }
        });

        static::addGlobalScope('activo', function (Builder $query) {
            $query->whereNull($query->qualifyColumn('desactivado_en'));
        });

        static::creating(function (RadicarCaso $caso) {
            $caso->sede ??= Sede::activa() ?? Sede::CALI;
        });
    }
}
