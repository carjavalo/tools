<?php

namespace App\Models;

use App\Support\Sede;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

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
        // 'fentregapro' (Entrega al Servicio) NO es asignable: la pone sola
        // esta clase cuando el Estado Actual pasa a uno que lleve la palabra
        // "Entregado" (ver booted()). Dejarla fuera de aquí es lo que impide
        // que una petición, una regla de validación nueva o un update
        // descuidado la cambien: ningún usuario puede alterarla.
        'codestsecundario',
        // 'fecreci' (Fecha Recibido Serv) tampoco es asignable, por lo mismo
        // que 'fentregapro': la pone sola esta clase cuando el Estado Actual
        // pasa a uno que lleve la palabra "Recibido" (ver booted()). Ningún
        // usuario la diligencia ni la puede corregir.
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
     * ¿El nombre de un estado dice que la radicación se entregó al servicio?
     *
     * Basta con que lleve la palabra "entregado" en cualquier posición, sin
     * importar el resto del texto: "Entregado", "Entregado a Programacion",
     * "Caso entregado a cirugía"… Se compara sin tildes, sin mayúsculas y sin
     * espacios de sobra, porque el catálogo (Gestión Estado) lo escriben los
     * usuarios y no se puede depender de cómo lo teclearon.
     */
    public static function esEstadoEntregado(?string $nombre): bool
    {
        $normalizado = strtolower(trim(Str::ascii((string) $nombre)));

        return $normalizado !== '' && str_contains($normalizado, 'entregado');
    }

    /**
     * ¿El nombre de un estado dice que el servicio recibió la radicación?
     *
     * Misma regla que esEstadoEntregado() pero con la palabra "recibido":
     * basta con que la lleve en cualquier posición, sin importar el resto del
     * texto ("Recibido", "Recibido por el servicio", "Caso recibído"…), y se
     * compara sin tildes, sin mayúsculas y sin espacios de sobra.
     */
    public static function esEstadoRecibido(?string $nombre): bool
    {
        $normalizado = strtolower(trim(Str::ascii((string) $nombre)));

        return $normalizado !== '' && str_contains($normalizado, 'recibido');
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

        /*
         * Las dos fechas del traslado al servicio se diligencian solas:
         * "Entrega al Servicio" (fentregapro) es el día en que la radicación
         * salió hacia el servicio y "Fecha Recibido Serv" (fecreci) el día en
         * que el servicio la recibió. Cada una se sella cuando el Estado
         * Actual pasa a uno que lleve su palabra: "Entregado" la primera,
         * "Recibido" la segunda.
         *
         * Van aquí y no en un controlador por dos razones. La primera es que
         * así valen por igual en los cuatro sitios donde el estado puede
         * cambiar —Nueva Radicación, Radicado Hospitalario, Modificar Radicado
         * y Aplicar Modificaciones— y ninguna ruta nueva puede olvidarlas. La
         * segunda es que ningún usuario puede alterarlas: las columnas no son
         * asignables (ver $fillable), así que el único camino para escribirlas
         * es este, y este solo escribe la fecha de hoy.
         *
         * Solo actúan cuando el estado cambia: guardar cualquier otro campo de
         * una radicación ya entregada o ya recibida no mueve sus fechas. Si el
         * caso sale de uno de esos estados y vuelve a entrar, se vuelve a
         * sellar con el día del nuevo movimiento, que es el vigente; el
         * anterior queda en la bitácora del caso.
         *
         * La hora exacta no cabe en estas columnas —son DATE— y tampoco hace
         * falta guardarla aquí: el cambio de estado que las sella queda en la
         * bitácora con fecha, hora y autor, y es eso lo que audita el modal
         * "Seguimiento Radicados".
         *
         * Las dos se diferencian en una cosa, y es a propósito: al RADICAR,
         * "Entregado" sella y "Recibido" no.
         *
         * El motivo es que "Recibido" es el estado por omisión de Nueva
         * Radicación —index() lo escoge por nombre—, así que radicar no es que
         * el servicio haya recibido nada: es la radicación entrando al
         * sistema, y esa fecha ya la lleva created_at (la "Fecha Recibido" de
         * la vista, que es otra). Si se sellara ahí, toda radicación nueva
         * nacería "recibida por el servicio" y el aviso "Sin recibir por el
         * servicio" del Historial no volvería a salir nunca. "Entregado", en
         * cambio, nunca es el estado por omisión: escogerlo al radicar es un
         * acto deliberado y sí es una entrega.
         */
        static::saving(function (RadicarCaso $caso) {
            if (! $caso->isDirty('estRad')) {
                return;
            }

            $nombre = EstRadicado::find($caso->estRad)?->Nombre;

            if (self::esEstadoEntregado($nombre)) {
                $caso->fentregapro = now()->toDateString();
            }

            // $caso->exists es false mientras se inserta: así la recepción
            // solo la sella un cambio de estado de una radicación que ya
            // existe, que es lo que de verdad es una recepción.
            if ($caso->exists && self::esEstadoRecibido($nombre)) {
                $caso->fecreci = now()->toDateString();
            }
        });
    }
}
