<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * Turno de firma del consentimiento informado.
 *
 * Nace pendiente cuando alguien pulsa "Firmar" en las columnas Firma
 * Anestesia / Firma Prof / Firma Paciente de la grilla "Ver programados", y
 * se cierra cuando quien firma lo hace desde el enlace del QR. Al firmar, la
 * firma se estampa en el paquete PDF de la radicación.
 */
class FirmaConsentimiento extends Model
{
    protected $table = 'firma_consentimiento';

    /** Anestesiólogo responsable del procedimiento anestésico. */
    public const ANESTESIA = 'anestesia';

    /** Personal de salud que realiza el procedimiento. */
    public const PROFESIONAL = 'profesional';

    /**
     * El propio paciente, en la hoja donde autoriza el procedimiento y el
     * uso de fotografías, videos o registros gráficos.
     *
     * Su bloque no tiene la forma de los otros dos: no lleva etiqueta
     * "Nombre", y la firma va en el recuadro que queda ENCIMA de "Firma del
     * paciente:", no debajo. UbicadorConsentimiento lo describe aparte.
     */
    public const PACIENTE = 'paciente';

    /** Los tres tipos de firma, con el nombre que ve el usuario. */
    public const TIPOS = [
        self::ANESTESIA => 'Firma Anestesia',
        self::PROFESIONAL => 'Firma Prof',
        self::PACIENTE => 'Firma Paciente',
    ];

    /** Quién firma, en la página pública y en el PDF. */
    public const ROTULOS = [
        self::ANESTESIA => 'Anestesiólogo responsable del procedimiento anestésico',
        self::PROFESIONAL => 'Profesional que realiza el procedimiento',
        self::PACIENTE => 'Paciente que autoriza el procedimiento',
    ];

    /**
     * Página por la que conviene abrir el visor cuando el paquete vino
     * escaneado y no hay texto que buscar.
     *
     * No es una regla —el orden de los documentos escaneados varía— sino el
     * sitio por donde suele caer el bloque en los paquetes del hospital: es
     * mejor punto de partida que la primera hoja.
     */
    public const PAGINA_APROXIMADA = [
        self::ANESTESIA => 15,
        self::PROFESIONAL => 8,
        // La hoja donde autoriza el paciente es la 3 de las 5 del
        // consentimiento anestésico, un par de hojas antes de aquella en
        // que firma el anestesiólogo.
        self::PACIENTE => 14,
    ];

    /**
     * Cómo se nombra la hoja que hay que buscar cuando el paquete vino
     * escaneado y el sitio se señala a mano. Casi todos los paquetes del
     * hospital llegan así, de modo que este texto es lo que de verdad guía
     * a quien atiende la grilla: tiene que reconocer la hoja de un vistazo.
     */
    public const HOJAS = [
        self::ANESTESIA => 'la hoja donde firma el anestesiólogo responsable del procedimiento anestésico',
        self::PROFESIONAL => 'la hoja donde firma el profesional que realiza el procedimiento',
        self::PACIENTE => 'la hoja donde el paciente autoriza el procedimiento y el uso de fotografías, videos o registros gráficos',
    ];

    public const PENDIENTE = 'pendiente';

    public const FIRMADA = 'firmada';

    /** La dejó atrás una firma posterior del mismo tipo. */
    public const REEMPLAZADA = 'reemplazada';

    /**
     * Vigencia del enlace del QR. Es corta a propósito: el enlace no pide
     * sesión, así que no debe quedar sirviendo de llave más allá del rato en
     * que el profesional está frente al equipo.
     */
    public const HORAS_VIGENCIA = 12;

    protected $fillable = [
        'codrad',
        'programacion_id',
        'tipo',
        'token',
        'expira_at',
        'estado',
        'nombre',
        'documento',
        'firma_imagen',
        'pagina',
        'origen_pagina',
        'pagina_manual',
        'ubicaciones',
        'paquete_anterior',
        'paquete_resultante',
        'firmado_at',
        'firmado_ip',
        'firmado_agente',
        'estampada_at',
        'user_id',
    ];

    protected function casts(): array
    {
        return [
            'expira_at' => 'datetime',
            'firmado_at' => 'datetime',
            'estampada_at' => 'datetime',
            'ubicaciones' => 'array',
        ];
    }

    /**
     * Secreto del enlace del QR. Son 64 caracteres al azar: la página pública
     * de firma no tiene otra protección.
     */
    public static function nuevoToken(): string
    {
        return Str::random(64);
    }

    public function usuario(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /** Firmas que todavía valen: la pendiente vigente y la ya firmada. */
    public function scopeVigentes(Builder $query): Builder
    {
        return $query->whereIn('estado', [self::PENDIENTE, self::FIRMADA]);
    }

    public function expirada(): bool
    {
        return $this->estado === self::PENDIENTE
            && $this->expira_at !== null
            && $this->expira_at->isPast();
    }

    /** ¿El enlace del QR todavía sirve para firmar? */
    public function abierta(): bool
    {
        return $this->estado === self::PENDIENTE && ! $this->expirada();
    }
}
