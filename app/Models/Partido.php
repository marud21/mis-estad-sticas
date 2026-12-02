<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Partido extends Model
{
    use HasFactory;

    public const ESTADO_PROGRAMADO = 'programado';
    public const ESTADO_JUGADO = 'jugado';
    public const ESTADO_APLAZADO = 'aplazado';
    public const ESTADO_SUSPENDIDO = 'suspendido';
    public const ESTADO_CANCELADO = 'cancelado';

    /** Estados posibles, con la etiqueta que se muestra en pantalla. */
    public const ESTADOS = [
        self::ESTADO_PROGRAMADO => 'Programado',
        self::ESTADO_JUGADO => 'Jugado',
        self::ESTADO_APLAZADO => 'Aplazado',
        self::ESTADO_SUSPENDIDO => 'Suspendido',
        self::ESTADO_CANCELADO => 'Cancelado',
    ];

    /*
     * Las fases de un torneo.
     *
     * "grupos" es el todos contra todos, que es lo unico que cuenta para
     * la tabla de posiciones. Las demas son el mata x mata, donde no se
     * suman puntos: se pasa o no se pasa.
     */
    public const FASE_GRUPOS = 'grupos';
    public const FASE_OCTAVOS = 'octavos';
    public const FASE_CUARTOS = 'cuartos';
    public const FASE_SEMIFINAL = 'semifinal';
    public const FASE_TERCER_PUESTO = 'tercer_puesto';
    public const FASE_FINAL = 'final';

    /** Las fases con su nombre en pantalla, en el orden en que se juegan. */
    public const FASES = [
        self::FASE_GRUPOS => 'Todos contra todos',
        self::FASE_OCTAVOS => 'Octavos de final',
        self::FASE_CUARTOS => 'Cuartos de final',
        self::FASE_SEMIFINAL => 'Semifinal',
        self::FASE_TERCER_PUESTO => 'Tercer puesto',
        self::FASE_FINAL => 'Final',
    ];

    protected $fillable = [
        'torneo_id',
        'equipo_local_id',
        'equipo_visitante_id',
        'goles_local',
        'goles_visitante',
        'penales_local',
        'penales_visitante',
        'fase_tipo',
        'llave_id',
        'fecha_hora',
        'lugar',
        'arbitro',
        'jugador_partido_id',
        'equipo_ausente_id',
        'fase',
        'estado',
        'observaciones',
    ];

    protected $casts = [
        'fecha_hora' => 'datetime',
        'goles_local' => 'integer',
        'goles_visitante' => 'integer',
        'penales_local' => 'integer',
        'penales_visitante' => 'integer',
    ];

    public function torneo(): BelongsTo
    {
        return $this->belongsTo(Torneo::class);
    }

    /** El cruce del cuadro al que pertenece, si es una eliminatoria. */
    public function llave(): BelongsTo
    {
        return $this->belongsTo(Llave::class);
    }

    public function equipoLocal(): BelongsTo
    {
        return $this->belongsTo(Equipo::class, 'equipo_local_id');
    }

    public function equipoVisitante(): BelongsTo
    {
        return $this->belongsTo(Equipo::class, 'equipo_visitante_id');
    }

    public function incidencias(): HasMany
    {
        return $this->hasMany(IncidenciaPartido::class);
    }

    /** La figura del partido, si se eligio alguna. */
    public function jugadorPartido(): BelongsTo
    {
        return $this->belongsTo(Socio::class, 'jugador_partido_id');
    }

    /** El equipo que no se presento, cuando el partido fue walkover. */
    public function equipoAusente(): BelongsTo
    {
        return $this->belongsTo(Equipo::class, 'equipo_ausente_id');
    }

    public function getEsWalkoverAttribute(): bool
    {
        return $this->equipo_ausente_id !== null;
    }

    /** Goles y tarjetas de un equipo en este partido, por socio. */
    public function incidenciasDe(int $equipoId)
    {
        return $this->incidencias->where('equipo_id', $equipoId);
    }

    /**
     * Solo los partidos jugados y con marcador cargado cuentan para la
     * tabla de posiciones: un partido aplazado o sin resultado no suma.
     */
    public function scopeComputables($query)
    {
        return $query->where('estado', self::ESTADO_JUGADO)
            ->whereNotNull('goles_local')
            ->whereNotNull('goles_visitante');
    }

    public function getTieneResultadoAttribute(): bool
    {
        return $this->goles_local !== null && $this->goles_visitante !== null;
    }

    public function getMarcadorAttribute(): string
    {
        return $this->tiene_resultado
            ? "{$this->goles_local} - {$this->goles_visitante}"
            : 'vs';
    }

    public function getEstadoEtiquetaAttribute(): string
    {
        return self::ESTADOS[$this->estado] ?? ucfirst($this->estado);
    }

    // ---------- Fases ----------

    /** Si es del mata x mata y no del todos contra todos. */
    public function getEsEliminatoriaAttribute(): bool
    {
        return $this->fase_tipo !== self::FASE_GRUPOS;
    }

    public function getFaseEtiquetaAttribute(): string
    {
        return self::FASES[$this->fase_tipo] ?? ucfirst((string) $this->fase_tipo);
    }

    /**
     * Solo el todos contra todos.
     *
     * La tabla de posiciones tiene que contar esto y nada mas: en una
     * eliminatoria no se reparten puntos, se pasa o se queda. Sin este
     * filtro, registrar una semifinal le sumaria tres puntos a alguien
     * en una tabla que ya estaba cerrada.
     */
    public function scopeDeGrupos($query)
    {
        return $query->where('fase_tipo', self::FASE_GRUPOS);
    }

    public function scopeEliminatorias($query)
    {
        return $query->where('fase_tipo', '!=', self::FASE_GRUPOS);
    }

    // ---------- Quien paso ----------

    /** Si la llave quedo empatada en los 90 minutos. */
    public function getEmpatadoAttribute(): bool
    {
        return $this->tiene_resultado && $this->goles_local === $this->goles_visitante;
    }

    /** Si hay una definicion por penaltis cargada. */
    public function getHayPenalesAttribute(): bool
    {
        return $this->penales_local !== null && $this->penales_visitante !== null;
    }

    /**
     * Que equipo paso, o null si todavia no se sabe.
     *
     * Devuelve null a proposito cuando la llave quedo empatada y no hay
     * penaltis cargados: no es que hayan empatado y ya, es que falta el
     * dato. Quien llama tiene que poder distinguir "nadie paso todavia"
     * de "paso tal equipo".
     */
    public function getGanadorIdAttribute(): ?int
    {
        if (! $this->tiene_resultado || $this->estado !== self::ESTADO_JUGADO) {
            return null;
        }

        if ($this->goles_local > $this->goles_visitante) {
            return $this->equipo_local_id;
        }

        if ($this->goles_visitante > $this->goles_local) {
            return $this->equipo_visitante_id;
        }

        if (! $this->hay_penales || $this->penales_local === $this->penales_visitante) {
            return null;
        }

        return $this->penales_local > $this->penales_visitante
            ? $this->equipo_local_id
            : $this->equipo_visitante_id;
    }

    /**
     * Una eliminatoria a la que le falta saber quien paso: se jugo,
     * quedo empatada y nadie cargo los penaltis.
     */
    public function getFaltaDefinirAttribute(): bool
    {
        return $this->es_eliminatoria
            && $this->estado === self::ESTADO_JUGADO
            && $this->empatado
            && $this->ganador_id === null;
    }

    /** El marcador con los penaltis entre parentesis, si los hubo. */
    public function getMarcadorConPenalesAttribute(): string
    {
        if (! $this->tiene_resultado) {
            return 'vs';
        }

        return $this->hay_penales
            ? $this->marcador." ({$this->penales_local}-{$this->penales_visitante} pen.)"
            : $this->marcador;
    }
}
