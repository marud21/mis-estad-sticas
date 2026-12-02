<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class IncidenciaPartido extends Model
{
    protected $table = 'incidencias_partido';

    public const TIPO_GOL = 'gol';
    public const TIPO_AUTOGOL = 'autogol';
    public const TIPO_AMARILLA = 'tarjeta_amarilla';
    public const TIPO_ROJA = 'tarjeta_roja';

    /** Tipos de incidencia con su etiqueta. */
    public const TIPOS = [
        self::TIPO_GOL => 'Gol',
        self::TIPO_AUTOGOL => 'Autogol',
        self::TIPO_AMARILLA => 'Tarjeta amarilla',
        self::TIPO_ROJA => 'Tarjeta roja',
    ];

    /** Tarjetas y el tipo de cargo con el que se le cobran al socio. */
    public const TARJETAS = [
        self::TIPO_AMARILLA => 'Amarillas',
        self::TIPO_ROJA => 'Rojas',
    ];

    protected $fillable = ['partido_id', 'socio_id', 'equipo_id', 'tipo', 'cargo_id'];

    public function partido(): BelongsTo
    {
        return $this->belongsTo(Partido::class);
    }

    public function socio(): BelongsTo
    {
        return $this->belongsTo(Socio::class);
    }

    public function equipo(): BelongsTo
    {
        return $this->belongsTo(Equipo::class);
    }

    public function cargo(): BelongsTo
    {
        return $this->belongsTo(Cargo::class);
    }

    public function getEsTarjetaAttribute(): bool
    {
        return array_key_exists($this->tipo, self::TARJETAS);
    }

    public function getEtiquetaAttribute(): string
    {
        return self::TIPOS[$this->tipo] ?? $this->tipo;
    }

    /**
     * Arma el marcador a partir de una lista de incidencias: el autogol
     * de un jugador suma para el equipo contrario.
     *
     * Recibe cualquier cosa recorrible cuyos elementos tengan equipo_id
     * y tipo, para que sirva igual con las incidencias ya guardadas
     * (modelos) y con las que vienen del formulario antes de guardarse
     * (arreglos). La regla de los autogoles tiene que estar en un solo
     * lugar: cuando estaba repetida, arreglarla en un sitio y olvidar el
     * otro daba dos marcadores distintos para el mismo partido.
     *
     * @return array{0:int, 1:int}
     */
    public static function marcadorDe(iterable $incidencias, int $equipoLocalId): array
    {
        $local = 0;
        $visitante = 0;

        foreach ($incidencias as $incidencia) {
            $tipo = data_get($incidencia, 'tipo');
            $esDelLocal = (int) data_get($incidencia, 'equipo_id') === $equipoLocalId;

            if ($tipo === self::TIPO_GOL) {
                $esDelLocal ? $local++ : $visitante++;
            } elseif ($tipo === self::TIPO_AUTOGOL) {
                $esDelLocal ? $visitante++ : $local++;
            }
        }

        return [$local, $visitante];
    }
}
