<?php

namespace App\Http\Requests;

use App\Models\IncidenciaPartido;
use App\Models\Socio;
use Illuminate\Foundation\Http\FormRequest;

class RegistroPartidoRequest extends FormRequest
{
    /** Cuantas veces como maximo puede repetirse lo mismo en un jugador. */
    private const TOPE_POR_JUGADOR = 20;

    public function authorize(): bool
    {
        return true;
    }

    /**
     * El formulario llega como jugadores[socio_id][tipo] = cantidad, con el
     * equipo al que pertenece cada jugador.
     */
    public function rules(): array
    {
        $tipos = implode(',', array_keys(IncidenciaPartido::TIPOS));

        return [
            'jugadores' => ['sometimes', 'array'],
            'jugadores.*.equipo_id' => ['required', 'exists:equipos,id'],
            'jugadores.*.cantidades' => ['sometimes', 'array'],
            'jugadores.*.cantidades.*' => ['nullable', 'integer', 'min:0', 'max:'.self::TOPE_POR_JUGADOR],

            // Numero de camiseta y carnet se pueden poner desde la misma
            // planilla, que es cuando se tiene al jugador enfrente. El
            // tope de 99 es el de una camiseta; dejarlo abierto solo deja
            // pasar errores de digitacion.
            'jugadores.*.numero' => ['nullable', 'integer', 'min:1', 'max:99'],
            'jugadores.*.carnet' => ['sometimes', 'boolean'],
            // La figura es opcional, pero si se elige tiene que ser de uno
            // de los dos equipos que jugaron: no vale cualquier socio.
            'jugador_partido_id' => ['nullable', 'integer', $this->deAlgunoDeLosDosEquipos()],
            'confirmado' => ['sometimes', 'boolean'],

            // Walkover: si se marca, hay que decir quien falto y con que
            // marcador queda, porque no hay goles de donde deducirlo.
            // Definicion por penaltis. Que sean obligatorios depende del
            // marcador que salga de los goles cargados, asi que esa parte
            // se revisa en withValidator.
            'penales_local' => ['nullable', 'integer', 'min:0', 'max:99'],
            'penales_visitante' => ['nullable', 'integer', 'min:0', 'max:99'],

            'walkover' => ['sometimes', 'boolean'],
            'equipo_ausente_id' => ['required_if:walkover,1', 'nullable', 'integer', $this->unoDeLosDosEquipos()],
            'goles_local' => ['required_if:walkover,1', 'nullable', 'integer', 'min:0', 'max:99'],
            'goles_visitante' => ['required_if:walkover,1', 'nullable', 'integer', 'min:0', 'max:99'],
        ];
    }

    public function esWalkover(): bool
    {
        return $this->boolean('walkover');
    }

    /**
     * El marcador que va a quedar, calculado con los goles cargados.
     *
     * Hace falta aqui, antes de guardar nada, para saber si la llave
     * quedo empatada y hay que exigir los penaltis. Usa la misma regla
     * que el servicio, que vive en el modelo de incidencias.
     *
     * @return array{0:int, 1:int}
     */
    public function marcadorPrevisto(): array
    {
        $partido = $this->route('partido');

        return IncidenciaPartido::marcadorDe(
            $this->incidencias(),
            (int) ($partido?->equipo_local_id ?? 0),
        );
    }

    /**
     * Los penaltis, o null si no se cargaron.
     *
     * @return array{0:int, 1:int}|null
     */
    public function penales(): ?array
    {
        $local = $this->input('penales_local');
        $visitante = $this->input('penales_visitante');

        if ($local === null || $local === '' || $visitante === null || $visitante === '') {
            return null;
        }

        return [(int) $local, (int) $visitante];
    }

    /**
     * En una eliminatoria empatada hay que decir quien paso.
     *
     * No se revisa en las reglas normales porque depende del marcador,
     * que no viene en el formulario: sale de contar los goles cargados.
     */
    public function withValidator($validator): void
    {
        $validator->after(function ($validator) {
            $partido = $this->route('partido');

            // El walkover va por otro camino: nadie jugo, no hay penaltis.
            if (! $partido || $this->esWalkover()) {
                return;
            }

            $penales = $this->penales();

            if (! $partido->es_eliminatoria) {
                if ($penales !== null) {
                    $validator->errors()->add(
                        'penales_local',
                        'Este partido es del todos contra todos: ahi un empate vale un punto para cada equipo y no se va a penaltis.',
                    );
                }

                return;
            }

            [$local, $visitante] = $this->marcadorPrevisto();
            $empatado = $local === $visitante;

            if ($empatado && $penales === null) {
                $validator->errors()->add(
                    'penales_local',
                    "La llave queda {$local}-{$visitante}: carga los penaltis para saber que equipo paso.",
                );

                return;
            }

            if ($penales !== null && ! $empatado) {
                $validator->errors()->add(
                    'penales_local',
                    "La llave queda {$local}-{$visitante} y ya tiene ganador: solo se van a penaltis las que terminan empatadas.",
                );

                return;
            }

            if ($penales !== null && $penales[0] === $penales[1]) {
                $validator->errors()->add(
                    'penales_local',
                    'Los penaltis no pueden quedar empatados: alguno de los dos equipos tiene que pasar.',
                );
            }
        });
    }

    /** El ausente tiene que ser el local o el visitante de este partido. */
    private function unoDeLosDosEquipos(): callable
    {
        return function (string $atributo, mixed $valor, callable $fallar) {
            $partido = $this->route('partido');

            if (! $partido || blank($valor)) {
                return;
            }

            if (! in_array((int) $valor, [$partido->equipo_local_id, $partido->equipo_visitante_id], true)) {
                $fallar('El equipo ausente debe ser uno de los dos que iban a jugar.');
            }
        };
    }

    private function deAlgunoDeLosDosEquipos(): callable
    {
        return function (string $atributo, mixed $valor, callable $fallar) {
            $partido = $this->route('partido');

            if (! $partido) {
                return;
            }

            $juega = Socio::whereKey($valor)
                ->whereHas('equipos', fn ($q) => $q->whereIn(
                    'equipos.id',
                    [$partido->equipo_local_id, $partido->equipo_visitante_id],
                ))
                ->exists();

            if (! $juega) {
                $fallar('El jugador del partido debe pertenecer a uno de los dos equipos.');
            }
        };
    }

    public function messages(): array
    {
        return [
            'jugadores.*.cantidades.*.max' => 'Un jugador no puede tener mas de '.self::TOPE_POR_JUGADOR.' veces la misma incidencia.',
            'jugadores.*.cantidades.*.min' => 'Las cantidades no pueden ser negativas.',
            'jugadores.*.numero.integer' => 'El numero de camiseta tiene que ser un numero entero.',
            'jugadores.*.numero.min' => 'El numero de camiseta va del 1 al 99.',
            'jugadores.*.numero.max' => 'El numero de camiseta va del 1 al 99.',
            'equipo_ausente_id.required_if' => 'Indica cual de los dos equipos no se presento.',
            'goles_local.required_if' => 'Escribe el marcador con el que queda el partido.',
            'goles_visitante.required_if' => 'Escribe el marcador con el que queda el partido.',
        ];
    }

    /**
     * Convierte las cantidades del formulario en una incidencia por cada
     * gol o tarjeta: 2 amarillas de un jugador son dos incidencias, y por
     * lo tanto dos cargos.
     *
     * @return array<int, array{socio_id:int, equipo_id:int, tipo:string}>
     */
    public function incidencias(): array
    {
        $incidencias = [];

        foreach ($this->input('jugadores', []) as $socioId => $datos) {
            $equipoId = (int) ($datos['equipo_id'] ?? 0);

            foreach ($datos['cantidades'] ?? [] as $tipo => $cantidad) {
                if (! array_key_exists($tipo, IncidenciaPartido::TIPOS)) {
                    continue;
                }

                $cantidad = (int) $cantidad;

                for ($i = 0; $i < $cantidad; $i++) {
                    $incidencias[] = [
                        'socio_id' => (int) $socioId,
                        'equipo_id' => $equipoId,
                        'tipo' => $tipo,
                    ];
                }
            }
        }

        return $incidencias;
    }

    /**
     * Lo que se marco en la planilla para cada jugador, aparte de goles y
     * tarjetas: su numero de camiseta y si mostro el carnet.
     *
     * La casilla del carnet no viaja cuando esta sin marcar, que es como
     * funcionan las casillas en un formulario. Por eso no se puede mirar
     * si la clave existe: su ausencia ES el "no". Lo que si asegura que
     * la fila venia en el envio es el equipo_id, que va siempre.
     *
     * @return array<int, array{numero: int|null, tiene_carnet: bool}>
     */
    public function datosDeJugadores(): array
    {
        $datos = [];

        foreach ($this->input('jugadores', []) as $socioId => $fila) {
            if (! is_array($fila)) {
                continue;
            }

            $numero = $fila['numero'] ?? null;

            $datos[(int) $socioId] = [
                'numero' => ($numero === null || $numero === '') ? null : (int) $numero,
                'tiene_carnet' => filter_var($fila['carnet'] ?? false, FILTER_VALIDATE_BOOLEAN),
            ];
        }

        return $datos;
    }
}
