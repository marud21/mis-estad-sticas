<?php

namespace App\Services;

use App\Models\Equipo;
use App\Models\Llave;
use App\Models\Partido;
use App\Models\Torneo;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * El cuadro del mata x mata: armarlo y hacerlo avanzar.
 *
 * Los formatos de aqui abajo son recetas, no reglas: dicen que rondas
 * tiene el cuadro y como se cruzan los clasificados por posicion. Lo
 * que el sistema propone con una receta es una PROPUESTA, y quien
 * administra puede cambiar los cruces antes de confirmar. Por eso la
 * receta no tiene que contemplar todas las costumbres posibles: cubre
 * la habitual y lo demas se ajusta a mano.
 */
class LlaveService
{
    /**
     * Los formatos que ofrece el sistema.
     *
     * Cada ronda nombra sus cruces. En la primera, los numeros son
     * posiciones de la tabla ("1" es el primero). En las siguientes,
     * "G:cuartos:1" significa "el que gane el cruce 1 de cuartos" y
     * "P:semifinal:1" significa "el que pierda".
     */
    public const FORMATOS = [
        2 => [
            'nombre' => '2 clasifican: final directa',
            'rondas' => [
                Partido::FASE_FINAL => [[1, 2]],
            ],
        ],
        4 => [
            'nombre' => '4 clasifican: semifinales y final',
            'rondas' => [
                Partido::FASE_SEMIFINAL => [[1, 4], [2, 3]],
                Partido::FASE_TERCER_PUESTO => [['P:semifinal:1', 'P:semifinal:2']],
                Partido::FASE_FINAL => [['G:semifinal:1', 'G:semifinal:2']],
            ],
        ],
        6 => [
            'nombre' => '6 clasifican: el 1 y el 2 esperan en semifinales',
            'rondas' => [
                Partido::FASE_CUARTOS => [[3, 6], [4, 5]],
                Partido::FASE_SEMIFINAL => [[1, 'G:cuartos:2'], [2, 'G:cuartos:1']],
                Partido::FASE_TERCER_PUESTO => [['P:semifinal:1', 'P:semifinal:2']],
                Partido::FASE_FINAL => [['G:semifinal:1', 'G:semifinal:2']],
            ],
        ],
        8 => [
            'nombre' => '8 clasifican: cuartos, semifinales y final',
            'rondas' => [
                Partido::FASE_CUARTOS => [[1, 8], [2, 7], [3, 6], [4, 5]],
                Partido::FASE_SEMIFINAL => [['G:cuartos:1', 'G:cuartos:4'], ['G:cuartos:2', 'G:cuartos:3']],
                Partido::FASE_TERCER_PUESTO => [['P:semifinal:1', 'P:semifinal:2']],
                Partido::FASE_FINAL => [['G:semifinal:1', 'G:semifinal:2']],
            ],
        ],
    ];

    public function __construct(private readonly TablaPosicionesService $tabla) {}

    /** Cuantos equipos activos tiene el torneo, para saber que formatos caben. */
    public function formatosPosibles(Torneo $torneo): array
    {
        $equipos = Equipo::where('torneo_id', $torneo->id)
            ->where('estado', Equipo::ESTADO_ACTIVO)
            ->count();

        return collect(self::FORMATOS)
            ->filter(fn ($formato, $clasifican) => $clasifican <= $equipos)
            ->map(fn ($formato) => $formato['nombre'])
            ->all();
    }

    /**
     * Los equipos de la tabla, en orden, listos para elegir en cada
     * puesto del cuadro.
     *
     * @return Collection<int, array{posicion:int, equipo_id:int, nombre:string, pts:int}>
     */
    public function clasificados(Torneo $torneo): Collection
    {
        return $this->tabla->calcular($torneo)->values()->map(fn (array $fila, int $i) => [
            'posicion' => $i + 1,
            'equipo_id' => (int) $fila['equipo_id'],
            'nombre' => $fila['equipo'],
            'pts' => (int) $fila['pts'],
        ]);
    }

    /**
     * La propuesta de cuadro para un formato, sin guardar nada.
     *
     * Devuelve, por ronda, los cruces con el equipo que le tocaria a
     * cada puesto segun la tabla. Los puestos que dependen de una ronda
     * anterior vienen vacios, con la explicacion de quien los va a
     * llenar.
     *
     * @return array<string, array<int, array{orden:int, a:?int, b:?int, a_texto:string, b_texto:string}>>
     */
    public function proponer(Torneo $torneo, int $clasifican): array
    {
        $formato = self::FORMATOS[$clasifican] ?? throw new RuntimeException(
            "No existe un formato para {$clasifican} clasificados."
        );

        $porPosicion = $this->clasificados($torneo)->keyBy('posicion');
        $propuesta = [];

        foreach ($formato['rondas'] as $fase => $cruces) {
            foreach ($cruces as $i => [$a, $b]) {
                $propuesta[$fase][] = [
                    'orden' => $i + 1,
                    'a' => $this->equipoDe($a, $porPosicion),
                    'b' => $this->equipoDe($b, $porPosicion),
                    'a_texto' => $this->textoDe($a, $porPosicion),
                    'b_texto' => $this->textoDe($b, $porPosicion),
                ];
            }
        }

        return $propuesta;
    }

    /**
     * Guarda el cuadro.
     *
     * $equipos trae, por fase y orden, los equipos que quien administra
     * dejo en cada puesto; puede no coincidir con la propuesta, que es
     * justamente la idea. Solo se aceptan equipos activos del torneo:
     * lo que llega del formulario son identificadores y no hay que
     * creerles.
     *
     * @param  array<string, array<int, array{a:?int, b:?int}>>  $equipos
     */
    public function crear(Torneo $torneo, int $clasifican, array $equipos, bool $idaYVuelta = false): Collection
    {
        $formato = self::FORMATOS[$clasifican] ?? throw new RuntimeException(
            "No existe un formato para {$clasifican} clasificados."
        );

        $permitidos = Equipo::where('torneo_id', $torneo->id)
            ->where('estado', Equipo::ESTADO_ACTIVO)
            ->pluck('id')
            ->all();

        return DB::transaction(function () use ($torneo, $formato, $equipos, $idaYVuelta, $permitidos) {
            $this->eliminar($torneo);

            // Primero se crean todas las llaves y despues se enlazan:
            // una semifinal tiene que existir antes de que cuartos pueda
            // apuntar a ella.
            $creadas = [];
            foreach ($formato['rondas'] as $fase => $cruces) {
                foreach ($cruces as $i => [$a, $b]) {
                    $orden = $i + 1;
                    $elegidos = $equipos[$fase][$orden] ?? [];

                    $creadas[$fase][$orden] = Llave::create([
                        'torneo_id' => $torneo->id,
                        'fase_tipo' => $fase,
                        'orden' => $orden,
                        // El tercer puesto no se juega a ida y vuelta
                        // aunque el resto del cuadro si: es un partido.
                        'ida_y_vuelta' => $idaYVuelta && $fase !== Partido::FASE_TERCER_PUESTO,
                        'equipo_a_id' => $this->soloSiEsDelTorneo($elegidos['a'] ?? null, $permitidos),
                        'equipo_b_id' => $this->soloSiEsDelTorneo($elegidos['b'] ?? null, $permitidos),
                    ]);
                }
            }

            $this->enlazar($formato, $creadas);

            return collect($creadas)->flatMap(fn ($ronda) => array_values($ronda))->values();
        });
    }

    /** Borra el cuadro del torneo y los partidos que colgaban de el. */
    public function eliminar(Torneo $torneo): void
    {
        DB::transaction(function () use ($torneo) {
            $llaves = Llave::where('torneo_id', $torneo->id)->pluck('id');

            if ($llaves->isEmpty()) {
                return;
            }

            // Los partidos del cuadro se borran con el: dejarlos sueltos
            // los convertiria en eliminatorias sin cruce, que no se
            // pueden ni mostrar ni hacer avanzar.
            Partido::whereIn('llave_id', $llaves)->delete();

            // Se sueltan los enlaces antes de borrar para que ninguna
            // llave quede apuntando a otra que ya no existe.
            Llave::whereIn('id', $llaves)->update([
                'ganador_va_a_id' => null,
                'perdedor_va_a_id' => null,
            ]);

            Llave::whereIn('id', $llaves)->delete();
        });
    }

    /**
     * Lleva al ganador (y al perdedor, si corresponde) a la llave que
     * sigue. Se llama despues de registrar un resultado.
     *
     * Si el cruce todavia no esta decidido, limpia el puesto de destino
     * en vez de dejarlo como estaba: al corregir un resultado, el equipo
     * que habia pasado por error no puede quedarse en la ronda
     * siguiente.
     */
    public function propagar(Llave $llave): void
    {
        $llave->load('partidos');

        $this->colocar($llave->ganador_va_a_id, $llave->ganador_va_a_puesto, $llave->ganador_id);
        $this->colocar($llave->perdedor_va_a_id, $llave->perdedor_va_a_puesto, $llave->perdedor_id);
    }

    /** El cuadro completo del torneo, por ronda y en orden. */
    public function cuadro(Torneo $torneo): Collection
    {
        return Llave::where('torneo_id', $torneo->id)
            ->with(['equipoA', 'equipoB', 'partidos'])
            ->get()
            /*
             * Se ordena con UNA clave que junta la ronda y el puesto, no
             * con dos funciones: pasarle un arreglo de funciones a
             * sortBy no ordena por ellas en cascada, y el cuadro salia
             * con la final primero y los cuartos al reves.
             */
            ->sortBy(fn (Llave $l) => sprintf(
                '%02d-%02d',
                array_search($l->fase_tipo, array_keys(Partido::FASES), true),
                $l->orden,
            ))
            ->groupBy('fase_tipo');
    }

    /**
     * El cuadro listo para dibujarlo como cuadro y no como lista.
     *
     * Hace dos cosas que cuadro() a proposito no hace, porque son de
     * como se ve y no de como esta guardado:
     *
     * 1. Ordena cada ronda segun a donde va su ganador. En el formato
     *    de ocho, la semifinal 1 la juegan los ganadores de cuartos 1 y
     *    4, no de cuartos 1 y 2; dibujados en orden numerico los hilos
     *    se cruzarian. Acomodados asi, cada cruce queda pegado a los
     *    dos que lo alimentan.
     * 2. Dice cuantas llaves alimentan a cada cruce de la ronda
     *    siguiente, que es lo que decide si entre dos columnas va una
     *    linea recta o una que junta dos en una.
     *
     * @return array{rondas: list<array{fase:string, etiqueta:string, llaves: list<Llave>, une:int}>, tercerPuesto: ?Llave, final: ?Llave}
     */
    public function cuadroAlineado(Torneo $torneo): array
    {
        $cuadro = $this->cuadro($torneo);

        /*
         * El tercer puesto sale del camino a la final: no es una ronda
         * mas, cuelga de las semifinales y se dibuja aparte.
         */
        $porFase = collect($cuadro->all())
            ->except(Partido::FASE_TERCER_PUESTO)
            ->map(fn ($llaves) => $llaves->values()->all())
            ->all();

        $fases = array_keys($porFase);

        // Se acomoda de derecha a izquierda: cada ronda se ordena segun
        // el orden que ya quedo fijo en la siguiente.
        for ($i = count($fases) - 2; $i >= 0; $i--) {
            $lugar = [];
            foreach ($porFase[$fases[$i + 1]] as $puesto => $destino) {
                $lugar[$destino->id] = $puesto;
            }

            usort(
                $porFase[$fases[$i]],
                fn (Llave $a, Llave $b) => $this->claveDeOrden($a, $lugar) <=> $this->claveDeOrden($b, $lugar),
            );
        }

        $rondas = [];
        foreach ($fases as $i => $fase) {
            $siguiente = $fases[$i + 1] ?? null;

            $rondas[] = [
                'fase' => $fase,
                'etiqueta' => Partido::FASES[$fase] ?? $fase,
                'llaves' => $porFase[$fase],
                'une' => $siguiente === null
                    ? 0
                    : $this->cuantasAlimentan($porFase[$fase], $porFase[$siguiente]),
            ];
        }

        return [
            'rondas' => $rondas,
            'tercerPuesto' => $cuadro->get(Partido::FASE_TERCER_PUESTO)?->first(),
            'final' => $cuadro->get(Partido::FASE_FINAL)?->first(),
        ];
    }

    // ---------- Por dentro ----------

    /**
     * Por donde va una llave al ordenar su ronda: primero el cruce al
     * que alimenta, despues si entra arriba o abajo de el.
     *
     * Las que no alimentan a nadie se van al final en vez de romper el
     * orden; eso solo puede pasar con un cuadro a medio enlazar.
     *
     * @param  array<int, int>  $lugar  id de la llave de destino => su puesto en la ronda siguiente
     * @return array{0:int, 1:string, 2:int}
     */
    private function claveDeOrden(Llave $llave, array $lugar): array
    {
        return [
            $lugar[$llave->ganador_va_a_id] ?? PHP_INT_MAX,
            (string) $llave->ganador_va_a_puesto,
            (int) $llave->orden,
        ];
    }

    /**
     * Cuantas llaves de una ronda alimentan a cada cruce de la
     * siguiente: 2 cuando dos se juntan en uno, 1 cuando va derecho.
     *
     * Devuelve 0 si no todos reciben lo mismo. Ahi no hay una sola
     * forma de dibujar las lineas, y una linea que no corresponde
     * miente mas de lo que ayuda: mejor ninguna.
     *
     * @param  list<Llave>  $llaves
     * @param  list<Llave>  $siguiente
     */
    private function cuantasAlimentan(array $llaves, array $siguiente): int
    {
        $cuenta = [];
        foreach ($siguiente as $destino) {
            $cuenta[$destino->id] = 0;
        }

        foreach ($llaves as $llave) {
            if (array_key_exists((int) $llave->ganador_va_a_id, $cuenta)) {
                $cuenta[(int) $llave->ganador_va_a_id]++;
            }
        }

        $distintos = array_values(array_unique(array_values($cuenta)));

        return count($distintos) === 1 && in_array($distintos[0], [1, 2], true) ? $distintos[0] : 0;
    }


    private function colocar(?int $llaveId, ?string $puesto, ?int $equipoId): void
    {
        if ($llaveId === null || $puesto === null) {
            return;
        }

        Llave::where('id', $llaveId)->update([
            'equipo_'.$puesto.'_id' => $equipoId,
        ]);
    }

    /** @param  array<string, array<int, Llave>>  $creadas */
    private function enlazar(array $formato, array $creadas): void
    {
        foreach ($formato['rondas'] as $fase => $cruces) {
            foreach ($cruces as $i => $lados) {
                $destino = $creadas[$fase][$i + 1];

                foreach ([self::PUESTO_A_INDICE => Llave::PUESTO_A, self::PUESTO_B_INDICE => Llave::PUESTO_B] as $indice => $puesto) {
                    $origen = $this->referencia($lados[$indice], $creadas);

                    if ($origen === null) {
                        continue;
                    }

                    [$llave, $queGana] = $origen;

                    $llave->update($queGana
                        ? ['ganador_va_a_id' => $destino->id, 'ganador_va_a_puesto' => $puesto]
                        : ['perdedor_va_a_id' => $destino->id, 'perdedor_va_a_puesto' => $puesto]);
                }
            }
        }
    }

    private const PUESTO_A_INDICE = 0;
    private const PUESTO_B_INDICE = 1;

    /**
     * Interpreta "G:cuartos:1" o "P:semifinal:2".
     *
     * @return array{0:Llave, 1:bool}|null  la llave de origen y si es el ganador
     */
    private function referencia(mixed $lado, array $creadas): ?array
    {
        if (! is_string($lado) || ! str_contains($lado, ':')) {
            return null;
        }

        [$quien, $fase, $orden] = explode(':', $lado);

        $llave = $creadas[$fase][(int) $orden] ?? null;

        return $llave ? [$llave, $quien === 'G'] : null;
    }

    private function equipoDe(mixed $lado, Collection $porPosicion): ?int
    {
        return is_int($lado) ? ($porPosicion[$lado]['equipo_id'] ?? null) : null;
    }

    private function textoDe(mixed $lado, Collection $porPosicion): string
    {
        if (is_int($lado)) {
            $equipo = $porPosicion[$lado] ?? null;

            return $equipo
                ? $lado.'. '.$equipo['nombre']
                : 'Puesto '.$lado.' (no hay equipo en esa posicion)';
        }

        [$quien, $fase, $orden] = explode(':', $lado);
        $etiqueta = Partido::FASES[$fase] ?? $fase;

        return ($quien === 'G' ? 'Gana' : 'Pierde')." {$etiqueta} {$orden}";
    }

    private function soloSiEsDelTorneo(mixed $equipoId, array $permitidos): ?int
    {
        $id = is_numeric($equipoId) ? (int) $equipoId : null;

        return $id !== null && in_array($id, $permitidos, true) ? $id : null;
    }
}
