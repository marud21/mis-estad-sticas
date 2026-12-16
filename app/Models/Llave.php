<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Un cruce del mata x mata.
 *
 * Guarda la estructura del cuadro: que ronda, que puesto, quienes se
 * enfrentan y a donde van el que pasa y el que queda. Los resultados no
 * estan aqui: viven en los partidos, y quien gano se calcula desde
 * ellos cada vez que se pregunta.
 */
class Llave extends Model
{
    public const PUESTO_A = 'a';
    public const PUESTO_B = 'b';

    protected $fillable = [
        'torneo_id',
        'fase_tipo',
        'orden',
        'equipo_a_id',
        'equipo_b_id',
        'ida_y_vuelta',
        'creada_por_partido',
        'ganador_va_a_id',
        'ganador_va_a_puesto',
        'perdedor_va_a_id',
        'perdedor_va_a_puesto',
    ];

    protected $casts = [
        'orden' => 'integer',
        'ida_y_vuelta' => 'boolean',
        'creada_por_partido' => 'boolean',
    ];

    public function torneo(): BelongsTo
    {
        return $this->belongsTo(Torneo::class);
    }

    public function equipoA(): BelongsTo
    {
        return $this->belongsTo(Equipo::class, 'equipo_a_id');
    }

    public function equipoB(): BelongsTo
    {
        return $this->belongsTo(Equipo::class, 'equipo_b_id');
    }

    /** Los partidos del cruce: uno, o dos si es ida y vuelta. */
    public function partidos(): HasMany
    {
        return $this->hasMany(Partido::class)->orderBy('fecha_hora')->orderBy('id');
    }

    public function ganadorVaA(): BelongsTo
    {
        return $this->belongsTo(self::class, 'ganador_va_a_id');
    }

    public function perdedorVaA(): BelongsTo
    {
        return $this->belongsTo(self::class, 'perdedor_va_a_id');
    }

    public function getFaseEtiquetaAttribute(): string
    {
        return Partido::FASES[$this->fase_tipo] ?? ucfirst((string) $this->fase_tipo);
    }

    /** Si ya se sabe quienes se enfrentan. */
    public function getTieneLosDosAttribute(): bool
    {
        return $this->equipo_a_id !== null && $this->equipo_b_id !== null;
    }

    /**
     * Cuantos partidos hacen falta para decidir el cruce.
     * A ida y vuelta son dos; si no, uno.
     */
    public function getPartidosNecesariosAttribute(): int
    {
        return $this->ida_y_vuelta ? 2 : 1;
    }

    /**
     * El global del cruce: los goles de cada lado sumando sus partidos.
     *
     * Se devuelve desde la perspectiva de A y B, no de local y
     * visitante, porque a ida y vuelta cada equipo es local una vez y
     * sumarlos por localia daria cualquier cosa.
     *
     * @return array{0:int, 1:int}
     */
    public function getGlobalAttribute(): array
    {
        $a = 0;
        $b = 0;

        foreach ($this->partidos as $partido) {
            if (! $partido->tiene_resultado) {
                continue;
            }

            if ((int) $partido->equipo_local_id === (int) $this->equipo_a_id) {
                $a += (int) $partido->goles_local;
                $b += (int) $partido->goles_visitante;
            } else {
                $a += (int) $partido->goles_visitante;
                $b += (int) $partido->goles_local;
            }
        }

        return [$a, $b];
    }

    /** Si ya se jugaron todos los partidos que el cruce necesita. */
    public function getEstaJugadaAttribute(): bool
    {
        $jugados = $this->partidos
            ->filter(fn (Partido $p) => $p->estado === Partido::ESTADO_JUGADO && $p->tiene_resultado)
            ->count();

        return $jugados >= $this->partidos_necesarios;
    }

    /**
     * Que equipo paso, o null si todavia no se sabe.
     *
     * A un partido, manda ese partido. A ida y vuelta, manda el global;
     * y si el global queda empatado, los penaltis del ultimo partido,
     * que es donde se definen.
     *
     * Devuelve null tanto si falta jugar como si falta cargar los
     * penaltis: quien llama necesita distinguir "todavia no" de "paso
     * tal equipo", y en los dos casos la respuesta es que aun no se
     * sabe.
     */
    public function getGanadorIdAttribute(): ?int
    {
        if (! $this->tiene_los_dos || ! $this->esta_jugada) {
            return null;
        }

        [$a, $b] = $this->global;

        if ($a !== $b) {
            return $a > $b ? $this->equipo_a_id : $this->equipo_b_id;
        }

        // Global empatado: lo definen los penaltis del ultimo partido.
        $ultimo = $this->partidos->last();

        if (! $ultimo || ! $ultimo->hay_penales || $ultimo->penales_local === $ultimo->penales_visitante) {
            return null;
        }

        $ganoElLocal = $ultimo->penales_local > $ultimo->penales_visitante;
        $localEsA = (int) $ultimo->equipo_local_id === (int) $this->equipo_a_id;

        return $ganoElLocal === $localEsA ? $this->equipo_a_id : $this->equipo_b_id;
    }

    public function getPerdedorIdAttribute(): ?int
    {
        $ganador = $this->ganador_id;

        if ($ganador === null) {
            return null;
        }

        return $ganador === $this->equipo_a_id ? $this->equipo_b_id : $this->equipo_a_id;
    }

    /**
     * Se jugo todo y aun asi no hay ganador: el global quedo empatado y
     * nadie cargo los penaltis.
     */
    public function getFaltaDefinirAttribute(): bool
    {
        return $this->tiene_los_dos && $this->esta_jugada && $this->ganador_id === null;
    }

    /**
     * Si el cruce ya tiene algun marcador que mostrar.
     *
     * Sin esto se pinta "0" en una llave que no se ha jugado, y eso
     * parece un empate cuando lo que pasa es que todavia no hay nada.
     */
    public function getTieneMarcadorAttribute(): bool
    {
        return $this->tiene_los_dos
            && $this->partidos->contains(fn (Partido $p) => $p->tiene_resultado);
    }

    /** Los goles de un lado ('a' o 'b'), o cadena vacia si no se ha jugado. */
    public function golesDe(string $puesto): string
    {
        if (! $this->tiene_marcador) {
            return '';
        }

        [$a, $b] = $this->global;

        return (string) ($puesto === self::PUESTO_A ? $a : $b);
    }

    /**
     * Si al cruce lo decidieron los penaltis y no los goles.
     *
     * La vista preguntaba esto buscando el texto "pen." dentro de la
     * etiqueta del global. Funcionaba, pero ataba como se ve el cuadro
     * a como esta redactada una cadena: cambiar la etiqueta apagaba la
     * nota sin que nadie se diera cuenta.
     */
    public function getSeDefinioPorPenalesAttribute(): bool
    {
        if (! $this->tiene_marcador) {
            return false;
        }

        [$a, $b] = $this->global;

        return $a === $b && (bool) $this->partidos->last()?->hay_penales;
    }

    public function getGlobalEtiquetaAttribute(): string
    {
        if (! $this->tiene_marcador) {
            return 'vs';
        }

        [$a, $b] = $this->global;
        $texto = "{$a} - {$b}";

        $ultimo = $this->partidos->last();
        if ($this->se_definio_por_penales) {
            $local = (int) $ultimo->equipo_local_id === (int) $this->equipo_a_id;
            $penA = $local ? $ultimo->penales_local : $ultimo->penales_visitante;
            $penB = $local ? $ultimo->penales_visitante : $ultimo->penales_local;
            $texto .= " ({$penA}-{$penB} pen.)";
        }

        return $texto;
    }
}
