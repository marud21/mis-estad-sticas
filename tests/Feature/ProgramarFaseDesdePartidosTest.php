<?php

namespace Tests\Feature;

use App\Models\Equipo;
use App\Models\Llave;
use App\Models\Partido;
use App\Models\Torneo;
use App\Models\User;
use App\Services\LlaveService;
use App\Services\PartidoService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Programar una fase final desde Partidos.
 *
 * Antes, elegir "Semifinal" al programar un partido guardaba la fase
 * pero no creaba el cruce. Como el cuadro publico se dibuja desde los
 * cruces, el partido existia, se jugaba y se le cargaba el resultado,
 * pero no aparecia en la portada. Para que apareciera habia que entrar
 * a Torneos > Cuadro y armar el cuadro otra vez, y armarlo otra vez
 * borra los partidos que colgaban del cuadro anterior: asi se perdian
 * resultados ya cargados.
 *
 * Lo segundo que se cuida aqui es de quien cuelga cada cruce. Un
 * formato trae una plantilla ("la semifinal 1 la juegan los ganadores
 * de cuartos 1 y 4"), pero quien organiza puede haber programado otra
 * cosa. Manda lo que se programo, no la plantilla.
 */
class ProgramarFaseDesdePartidosTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        DB::beginTransaction();
        Queue::fake();
    }

    protected function tearDown(): void
    {
        DB::rollBack();
        parent::tearDown();
    }

    private function admin(): User
    {
        return User::where('role', User::ROLE_ADMIN)->firstOrFail();
    }

    private function llaves(): LlaveService
    {
        return app(LlaveService::class);
    }

    private function partidos(): PartidoService
    {
        return app(PartidoService::class);
    }

    /** @return array{0:Torneo, 1:\Illuminate\Support\Collection<int, Equipo>} */
    private function torneoCon(int $cuantos): array
    {
        $t = Torneo::create(['nombre' => 'Torneo FASE '.uniqid(), 'fecha_inicio' => '2030-01-01']);

        $equipos = collect(range(1, $cuantos))->map(fn (int $i) => Equipo::create([
            'nombre' => sprintf('FA%02d %s', $i, uniqid()),
            'torneo_id' => $t->id,
            'categoria' => '50',
            'estado' => Equipo::ESTADO_ACTIVO,
        ]));

        return [$t, $equipos];
    }

    /** Programa un partido como lo haria el formulario de Partidos. */
    private function programar(Torneo $t, Equipo $local, Equipo $visitante, string $fase, array $extra = []): Partido
    {
        return $this->partidos()->crear(array_merge([
            'torneo_id' => $t->id,
            'equipo_local_id' => $local->id,
            'equipo_visitante_id' => $visitante->id,
            'fecha_hora' => '2030-03-01 20:00',
            'fase_tipo' => $fase,
            'estado' => Partido::ESTADO_PROGRAMADO,
        ], $extra));
    }

    private function jugado(int $gl, int $gv, array $penales = []): array
    {
        return [
            'estado' => Partido::ESTADO_JUGADO,
            'goles_local' => $gl,
            'goles_visitante' => $gv,
            'penales_local' => $penales[0] ?? null,
            'penales_visitante' => $penales[1] ?? null,
        ];
    }

    // ================= EL CRUCE NACE SOLO =================

    public function test_programar_una_semifinal_desde_partidos_crea_su_cruce(): void
    {
        [$t, $e] = $this->torneoCon(2);

        $partido = $this->programar($t, $e[0], $e[1], Partido::FASE_SEMIFINAL);

        $llave = Llave::where('torneo_id', $t->id)->where('fase_tipo', Partido::FASE_SEMIFINAL)->first();

        $this->assertNotNull($llave, 'Programar una semifinal tiene que crear su cruce.');
        $this->assertSame($llave->id, $partido->llave_id);
        $this->assertSame($e[0]->id, $llave->equipo_a_id);
        $this->assertSame($e[1]->id, $llave->equipo_b_id);
        $this->assertTrue($llave->creada_por_partido);
    }

    public function test_el_cruce_creado_asi_sale_en_el_cuadro_publico(): void
    {
        [$t, $e] = $this->torneoCon(2);

        $this->programar($t, $e[0], $e[1], Partido::FASE_FINAL, $this->jugado(2, 1));

        $cuadro = $this->llaves()->cuadroAlineado($t);

        $this->assertNotNull($cuadro['final'], 'La final programada desde Partidos tiene que salir en el cuadro.');
        $this->assertSame('2 - 1', $cuadro['final']->global_etiqueta);
    }

    public function test_cualquiera_de_las_fases_eliminatorias_crea_cruce(): void
    {
        foreach ([Partido::FASE_OCTAVOS, Partido::FASE_CUARTOS, Partido::FASE_SEMIFINAL, Partido::FASE_TERCER_PUESTO, Partido::FASE_FINAL] as $fase) {
            [$t, $e] = $this->torneoCon(2);

            $this->programar($t, $e[0], $e[1], $fase);

            $this->assertSame(
                1,
                Llave::where('torneo_id', $t->id)->where('fase_tipo', $fase)->count(),
                "La fase {$fase} tiene que poder programarse desde Partidos.",
            );
        }
    }

    public function test_un_partido_de_grupos_no_crea_ningun_cruce(): void
    {
        [$t, $e] = $this->torneoCon(2);

        $partido = $this->programar($t, $e[0], $e[1], Partido::FASE_GRUPOS);

        $this->assertNull($partido->llave_id);
        $this->assertSame(0, Llave::where('torneo_id', $t->id)->count());
    }

    // ================= NO SE DUPLICAN CRUCES =================

    public function test_la_vuelta_de_la_misma_pareja_usa_el_cruce_que_ya_existe(): void
    {
        [$t, $e] = $this->torneoCon(2);

        $ida = $this->programar($t, $e[0], $e[1], Partido::FASE_SEMIFINAL);
        // La vuelta invierte local y visitante: sigue siendo el mismo cruce.
        $vuelta = $this->programar($t, $e[1], $e[0], Partido::FASE_SEMIFINAL);

        $this->assertSame($ida->llave_id, $vuelta->llave_id);
        $this->assertSame(1, Llave::where('torneo_id', $t->id)->count());
    }

    public function test_si_el_cuadro_ya_tenia_ese_cruce_se_reutiliza(): void
    {
        [$t, $e] = $this->torneoCon(2);

        $hecha = Llave::create([
            'torneo_id' => $t->id,
            'fase_tipo' => Partido::FASE_SEMIFINAL,
            'orden' => 1,
            'equipo_a_id' => $e[0]->id,
            'equipo_b_id' => $e[1]->id,
        ]);

        $partido = $this->programar($t, $e[1], $e[0], Partido::FASE_SEMIFINAL);

        $this->assertSame($hecha->id, $partido->llave_id);
        $this->assertSame(1, Llave::where('torneo_id', $t->id)->count());
    }

    public function test_un_cruce_a_medias_se_completa_en_vez_de_crear_otro(): void
    {
        [$t, $e] = $this->torneoCon(3);

        // La semifinal ya tiene a uno: llego por ganar una ronda previa.
        $esperando = Llave::create([
            'torneo_id' => $t->id,
            'fase_tipo' => Partido::FASE_SEMIFINAL,
            'orden' => 1,
            'equipo_a_id' => $e[0]->id,
            'equipo_b_id' => null,
        ]);

        $partido = $this->programar($t, $e[0], $e[2], Partido::FASE_SEMIFINAL);

        $this->assertSame($esperando->id, $partido->llave_id);
        $this->assertSame($e[2]->id, $esperando->refresh()->equipo_b_id);
        $this->assertSame(1, Llave::where('torneo_id', $t->id)->count());
    }

    public function test_un_cruce_vacio_y_sin_partidos_se_llena_en_vez_de_crear_otro(): void
    {
        [$t, $e] = $this->torneoCon(2);

        $vacia = Llave::create([
            'torneo_id' => $t->id,
            'fase_tipo' => Partido::FASE_SEMIFINAL,
            'orden' => 1,
        ]);

        $partido = $this->programar($t, $e[0], $e[1], Partido::FASE_SEMIFINAL);

        $this->assertSame($vacia->id, $partido->llave_id);
        $this->assertSame($e[0]->id, $vacia->refresh()->equipo_a_id);
        $this->assertSame(1, Llave::where('torneo_id', $t->id)->count());
    }

    public function test_un_cruce_mal_emparejado_se_corrige_en_vez_de_duplicarse(): void
    {
        /*
         * Lo que se vio en produccion: la plantilla del formato dejo la
         * semifinal con una pareja que no fue la que se jugo. El cruce es
         * ese; lo que esta mal es con quien lo emparejaron.
         */
        [$t, $e] = $this->torneoCon(4);

        $plantilla = Llave::create([
            'torneo_id' => $t->id, 'fase_tipo' => Partido::FASE_SEMIFINAL, 'orden' => 1,
            'equipo_a_id' => $e[0]->id, 'equipo_b_id' => $e[1]->id,
        ]);

        // Se programa al 1 contra el 3, no contra el 2.
        $partido = $this->programar($t, $e[0], $e[2], Partido::FASE_SEMIFINAL);

        $this->assertSame($plantilla->id, $partido->llave_id, 'No debe crear una semifinal de mas.');
        $this->assertSame(1, Llave::where('torneo_id', $t->id)->count());
        $this->assertSame($e[0]->id, $plantilla->refresh()->equipo_a_id, 'El equipo que si coincide se respeta.');
        $this->assertSame($e[2]->id, $plantilla->equipo_b_id, 'El puesto equivocado se corrige.');
    }

    public function test_dos_semifinales_mal_emparejadas_quedan_las_dos_bien(): void
    {
        [$t, $e] = $this->torneoCon(4);

        $uno = Llave::create(['torneo_id' => $t->id, 'fase_tipo' => Partido::FASE_SEMIFINAL, 'orden' => 1,
            'equipo_a_id' => $e[0]->id, 'equipo_b_id' => $e[1]->id]);
        $dos = Llave::create(['torneo_id' => $t->id, 'fase_tipo' => Partido::FASE_SEMIFINAL, 'orden' => 2,
            'equipo_a_id' => $e[2]->id, 'equipo_b_id' => $e[3]->id]);

        // Lo que se jugo de verdad: 1 contra 3 y 2 contra 4.
        $this->programar($t, $e[0], $e[2], Partido::FASE_SEMIFINAL);
        $this->programar($t, $e[1], $e[3], Partido::FASE_SEMIFINAL);

        $this->assertSame(2, Llave::where('torneo_id', $t->id)->count(), 'Siguen siendo dos semifinales.');

        $parejas = Llave::where('torneo_id', $t->id)->orderBy('orden')->get()
            ->map(function (Llave $l) {
                $par = [(int) $l->equipo_a_id, (int) $l->equipo_b_id];
                sort($par);

                return $par;
            })->all();

        $esperadas = [[$e[0]->id, $e[2]->id], [$e[1]->id, $e[3]->id]];
        foreach ($esperadas as $par) {
            sort($par);
            $this->assertContains($par, $parejas);
        }
    }

    public function test_un_cruce_que_ya_sostiene_un_partido_no_se_reemplaza(): void
    {
        [$t, $e] = $this->torneoCon(4);

        $ocupada = $this->programar($t, $e[0], $e[1], Partido::FASE_SEMIFINAL);

        // Otra semifinal con equipos distintos: no puede pisar la anterior.
        $otra = $this->programar($t, $e[2], $e[3], Partido::FASE_SEMIFINAL);

        $this->assertNotSame($ocupada->llave_id, $otra->llave_id);
        $this->assertSame($e[0]->id, Llave::find($ocupada->llave_id)->equipo_a_id);
        $this->assertSame($e[1]->id, Llave::find($ocupada->llave_id)->equipo_b_id);
    }

    public function test_dos_parejas_distintas_en_la_misma_fase_son_dos_cruces(): void
    {
        [$t, $e] = $this->torneoCon(4);

        $uno = $this->programar($t, $e[0], $e[1], Partido::FASE_SEMIFINAL);
        $dos = $this->programar($t, $e[2], $e[3], Partido::FASE_SEMIFINAL);

        $this->assertNotSame($uno->llave_id, $dos->llave_id);
        $this->assertSame([1, 2], Llave::where('torneo_id', $t->id)->orderBy('orden')->pluck('orden')->all());
    }

    // ================= EL CUADRO SIGUE A LO QUE SE JUGO =================

    public function test_la_semifinal_se_cuelga_de_los_cuartos_que_de_verdad_la_alimentan(): void
    {
        [$t, $e] = $this->torneoCon(4);

        // Dos cuartos: gana el equipo 1 y gana el equipo 3.
        $c1 = $this->programar($t, $e[0], $e[1], Partido::FASE_CUARTOS, $this->jugado(2, 0));
        $c2 = $this->programar($t, $e[2], $e[3], Partido::FASE_CUARTOS, $this->jugado(3, 1));

        // La semifinal real la juegan esos dos ganadores.
        $this->programar($t, $e[0], $e[2], Partido::FASE_SEMIFINAL);

        $semi = Llave::where('torneo_id', $t->id)->where('fase_tipo', Partido::FASE_SEMIFINAL)->firstOrFail();

        $this->assertSame($semi->id, Llave::find($c1->llave_id)->ganador_va_a_id);
        $this->assertSame(Llave::PUESTO_A, Llave::find($c1->llave_id)->ganador_va_a_puesto);
        $this->assertSame($semi->id, Llave::find($c2->llave_id)->ganador_va_a_id);
        $this->assertSame(Llave::PUESTO_B, Llave::find($c2->llave_id)->ganador_va_a_puesto);
    }

    public function test_lo_programado_manda_sobre_la_plantilla_del_formato(): void
    {
        /*
         * El caso que se vio en produccion. El formato de cuatro dice que
         * la final la juegan los ganadores de las semifinales 1 y 2, y eso
         * sigue siendo cierto; lo que cambia es a que puesto va cada uno
         * cuando quien organiza programa el cruce al reves de la plantilla.
         */
        [$t, $e] = $this->torneoCon(4);

        $s1 = Llave::create(['torneo_id' => $t->id, 'fase_tipo' => Partido::FASE_SEMIFINAL, 'orden' => 1,
            'equipo_a_id' => $e[0]->id, 'equipo_b_id' => $e[1]->id]);
        $s2 = Llave::create(['torneo_id' => $t->id, 'fase_tipo' => Partido::FASE_SEMIFINAL, 'orden' => 2,
            'equipo_a_id' => $e[2]->id, 'equipo_b_id' => $e[3]->id]);
        $final = Llave::create(['torneo_id' => $t->id, 'fase_tipo' => Partido::FASE_FINAL, 'orden' => 1]);

        // La plantilla dice: gana s1 -> puesto a, gana s2 -> puesto b.
        $s1->update(['ganador_va_a_id' => $final->id, 'ganador_va_a_puesto' => Llave::PUESTO_A]);
        $s2->update(['ganador_va_a_id' => $final->id, 'ganador_va_a_puesto' => Llave::PUESTO_B]);

        $this->programar($t, $e[0], $e[1], Partido::FASE_SEMIFINAL, $this->jugado(1, 0));
        $this->programar($t, $e[2], $e[3], Partido::FASE_SEMIFINAL, $this->jugado(1, 0));

        // Pero la final se programa con el ganador de s2 como local.
        $this->programar($t, $e[2], $e[0], Partido::FASE_FINAL);

        $this->assertSame(Llave::PUESTO_B, $s1->refresh()->ganador_va_a_puesto, 'El ganador de la semifinal 1 quedo de visitante en la final.');
        $this->assertSame(Llave::PUESTO_A, $s2->refresh()->ganador_va_a_puesto, 'El ganador de la semifinal 2 quedo de local en la final.');
        $this->assertSame($final->id, $s1->ganador_va_a_id);
        $this->assertSame($final->id, $s2->ganador_va_a_id);
    }

    public function test_nunca_quedan_dos_cruces_apuntando_al_mismo_puesto(): void
    {
        [$t, $e] = $this->torneoCon(4);

        $this->programar($t, $e[0], $e[1], Partido::FASE_CUARTOS, $this->jugado(2, 0));
        $this->programar($t, $e[2], $e[3], Partido::FASE_CUARTOS, $this->jugado(2, 0));
        $this->programar($t, $e[0], $e[2], Partido::FASE_SEMIFINAL);

        $semi = Llave::where('torneo_id', $t->id)->where('fase_tipo', Partido::FASE_SEMIFINAL)->firstOrFail();

        foreach ([Llave::PUESTO_A, Llave::PUESTO_B] as $puesto) {
            $this->assertSame(
                1,
                Llave::where('ganador_va_a_id', $semi->id)->where('ganador_va_a_puesto', $puesto)->count(),
                "Dos cruces apuntando al puesto {$puesto} dejarian el cuadro contradiciendose.",
            );
        }
    }

    public function test_el_tercer_puesto_se_cuelga_de_los_que_perdieron_la_semifinal(): void
    {
        [$t, $e] = $this->torneoCon(4);

        $s1 = $this->programar($t, $e[0], $e[1], Partido::FASE_SEMIFINAL, $this->jugado(2, 0));
        $s2 = $this->programar($t, $e[2], $e[3], Partido::FASE_SEMIFINAL, $this->jugado(2, 0));

        // Lo juegan los que perdieron: el 2 y el 4.
        $this->programar($t, $e[1], $e[3], Partido::FASE_TERCER_PUESTO);

        $tercero = Llave::where('torneo_id', $t->id)->where('fase_tipo', Partido::FASE_TERCER_PUESTO)->firstOrFail();

        $this->assertSame($tercero->id, Llave::find($s1->llave_id)->perdedor_va_a_id);
        $this->assertSame($tercero->id, Llave::find($s2->llave_id)->perdedor_va_a_id);
        $this->assertNull(Llave::find($s1->llave_id)->ganador_va_a_id, 'El ganador de la semifinal no va al tercer puesto.');
    }

    public function test_sin_resultados_en_la_ronda_previa_no_se_inventa_ningun_enlace(): void
    {
        [$t, $e] = $this->torneoCon(4);

        // Cuartos programados pero sin jugar: todavia no hay ganadores.
        $c1 = $this->programar($t, $e[0], $e[1], Partido::FASE_CUARTOS);
        $this->programar($t, $e[2], $e[3], Partido::FASE_CUARTOS);
        $this->programar($t, $e[0], $e[2], Partido::FASE_SEMIFINAL);

        $this->assertNull(Llave::find($c1->llave_id)->ganador_va_a_id);
    }

    // ================= CORREGIR Y BORRAR =================

    public function test_borrar_el_partido_retira_el_cruce_que_habia_nacido_de_el(): void
    {
        [$t, $e] = $this->torneoCon(2);

        $partido = $this->programar($t, $e[0], $e[1], Partido::FASE_SEMIFINAL);
        $llaveId = $partido->llave_id;

        $this->partidos()->eliminar($partido);

        $this->assertNull(Llave::find($llaveId), 'Un cruce sin partidos que nacio de uno no debe quedarse.');
    }

    public function test_borrar_el_partido_no_toca_un_cruce_armado_desde_el_cuadro(): void
    {
        [$t, $e] = $this->torneoCon(2);

        $hecha = Llave::create([
            'torneo_id' => $t->id,
            'fase_tipo' => Partido::FASE_SEMIFINAL,
            'orden' => 1,
            'equipo_a_id' => $e[0]->id,
            'equipo_b_id' => $e[1]->id,
        ]);

        $partido = $this->programar($t, $e[0], $e[1], Partido::FASE_SEMIFINAL);
        $this->partidos()->eliminar($partido);

        $this->assertNotNull(Llave::find($hecha->id), 'Un cruce hecho a mano se queda: vacio significa "falta por definir".');
    }

    public function test_corregir_los_equipos_mueve_el_cruce_y_no_deja_fantasmas(): void
    {
        [$t, $e] = $this->torneoCon(4);

        $partido = $this->programar($t, $e[0], $e[1], Partido::FASE_SEMIFINAL);
        $primera = $partido->llave_id;

        $this->partidos()->actualizar($partido, [
            'torneo_id' => $t->id,
            'equipo_local_id' => $e[2]->id,
            'equipo_visitante_id' => $e[3]->id,
            'fecha_hora' => '2030-03-01 20:00',
            'fase_tipo' => Partido::FASE_SEMIFINAL,
            'estado' => Partido::ESTADO_PROGRAMADO,
        ]);

        $llaves = Llave::where('torneo_id', $t->id)->get();

        $this->assertCount(1, $llaves, 'El cruce viejo no puede quedarse sin partidos.');
        $this->assertSame($e[2]->id, $llaves->first()->equipo_a_id);
        $this->assertNull(Llave::find($primera));
    }

    public function test_pasar_un_partido_a_grupos_lo_saca_del_cuadro(): void
    {
        [$t, $e] = $this->torneoCon(2);

        $partido = $this->programar($t, $e[0], $e[1], Partido::FASE_SEMIFINAL);

        $this->partidos()->actualizar($partido, [
            'torneo_id' => $t->id,
            'equipo_local_id' => $e[0]->id,
            'equipo_visitante_id' => $e[1]->id,
            'fecha_hora' => '2030-03-01 20:00',
            'fase_tipo' => Partido::FASE_GRUPOS,
            'estado' => Partido::ESTADO_PROGRAMADO,
        ]);

        $this->assertNull($partido->refresh()->llave_id);
        $this->assertSame(0, Llave::where('torneo_id', $t->id)->count());
    }

    // ================= REPARAR LO QUE YA ESTABA MAL =================

    public function test_reconstruir_mete_al_cuadro_los_partidos_sueltos(): void
    {
        [$t, $e] = $this->torneoCon(4);

        // Partidos creados sin pasar por el servicio: el estado de antes.
        foreach ([[0, 1], [2, 3]] as [$i, $j]) {
            Partido::create([
                'torneo_id' => $t->id,
                'equipo_local_id' => $e[$i]->id,
                'equipo_visitante_id' => $e[$j]->id,
                'fecha_hora' => '2030-03-01 20:00',
                'fase_tipo' => Partido::FASE_CUARTOS,
                'estado' => Partido::ESTADO_JUGADO,
                'goles_local' => 2, 'goles_visitante' => 0,
            ]);
        }

        $hecho = $this->llaves()->reconstruirDesdePartidos($t);

        $this->assertSame(2, $hecho['vinculados']);
        $this->assertSame(2, $hecho['creadas']);
        $this->assertSame(0, Partido::where('torneo_id', $t->id)->eliminatorias()->whereNull('llave_id')->count());
    }

    public function test_reconstruir_no_borra_ningun_partido_ni_ningun_resultado(): void
    {
        [$t, $e] = $this->torneoCon(4);

        Partido::create([
            'torneo_id' => $t->id,
            'equipo_local_id' => $e[0]->id,
            'equipo_visitante_id' => $e[1]->id,
            'fecha_hora' => '2030-03-01 20:00',
            'fase_tipo' => Partido::FASE_CUARTOS,
            'estado' => Partido::ESTADO_JUGADO,
            'goles_local' => 3, 'goles_visitante' => 1,
        ]);

        $antes = Partido::where('torneo_id', $t->id)->get()->map->only(['id', 'goles_local', 'goles_visitante'])->toArray();

        $this->llaves()->reconstruirDesdePartidos($t);

        $despues = Partido::where('torneo_id', $t->id)->get()->map->only(['id', 'goles_local', 'goles_visitante'])->toArray();

        $this->assertSame($antes, $despues, 'Reconstruir solo arma cruces: los partidos no se tocan.');
    }

    public function test_reconstruir_tambien_cuelga_la_final_que_ya_tenia_a_los_dos(): void
    {
        /*
         * El torneo que quedo con la final armada a mano y las
         * semifinales sueltas: la final ya sabe quienes la juegan, pero
         * nadie apunta a ella y el cuadro publico la dibuja aparte.
         */
        [$t, $e] = $this->torneoCon(4);

        $final = Llave::create([
            'torneo_id' => $t->id, 'fase_tipo' => Partido::FASE_FINAL, 'orden' => 1,
            'equipo_a_id' => $e[0]->id, 'equipo_b_id' => $e[2]->id,
        ]);

        foreach ([[0, 1], [2, 3]] as [$i, $j]) {
            Partido::create([
                'torneo_id' => $t->id,
                'equipo_local_id' => $e[$i]->id, 'equipo_visitante_id' => $e[$j]->id,
                'fecha_hora' => '2030-03-01 20:00', 'fase_tipo' => Partido::FASE_SEMIFINAL,
                'estado' => Partido::ESTADO_JUGADO, 'goles_local' => 2, 'goles_visitante' => 0,
            ]);
        }

        $this->llaves()->reconstruirDesdePartidos($t);

        $semis = Llave::where('torneo_id', $t->id)->where('fase_tipo', Partido::FASE_SEMIFINAL)->get();

        $this->assertCount(2, $semis);
        foreach ($semis as $semi) {
            $this->assertSame($final->id, $semi->ganador_va_a_id, 'Cada semifinal tiene que llevar a la final.');
        }
        $this->assertNotSame(
            $semis[0]->ganador_va_a_puesto,
            $semis[1]->ganador_va_a_puesto,
            'Cada una a un puesto distinto de la final.',
        );
    }

    public function test_reconstruir_respeta_quien_se_enfrento_de_verdad(): void
    {
        /*
         * El caso exacto del torneo que fallo: el cuadro traia los cuartos
         * cruzados 1-4 y 2-3 hacia las semifinales, pero las semifinales
         * que se jugaron fueron entre los ganadores de 1-3 y de 2-4.
         */
        [$t, $e] = $this->torneoCon(8);

        $cuartos = [];
        foreach ([[0, 1], [2, 3], [4, 5], [6, 7]] as $n => [$i, $j]) {
            $cuartos[$n] = Llave::create([
                'torneo_id' => $t->id, 'fase_tipo' => Partido::FASE_CUARTOS, 'orden' => $n + 1,
                'equipo_a_id' => $e[$i]->id, 'equipo_b_id' => $e[$j]->id,
            ]);
            Partido::create([
                'torneo_id' => $t->id, 'llave_id' => $cuartos[$n]->id,
                'equipo_local_id' => $e[$i]->id, 'equipo_visitante_id' => $e[$j]->id,
                'fecha_hora' => '2030-03-0'.($n + 1).' 20:00',
                'fase_tipo' => Partido::FASE_CUARTOS,
                'estado' => Partido::ESTADO_JUGADO, 'goles_local' => 1, 'goles_visitante' => 0,
            ]);
        }

        $semis = [];
        foreach ([1, 2] as $n) {
            $semis[$n] = Llave::create([
                'torneo_id' => $t->id, 'fase_tipo' => Partido::FASE_SEMIFINAL, 'orden' => $n,
            ]);
        }

        // La plantilla: cuartos 1 y 4 -> semifinal 1; cuartos 2 y 3 -> semifinal 2.
        $cuartos[0]->update(['ganador_va_a_id' => $semis[1]->id, 'ganador_va_a_puesto' => Llave::PUESTO_A]);
        $cuartos[3]->update(['ganador_va_a_id' => $semis[1]->id, 'ganador_va_a_puesto' => Llave::PUESTO_B]);
        $cuartos[1]->update(['ganador_va_a_id' => $semis[2]->id, 'ganador_va_a_puesto' => Llave::PUESTO_A]);
        $cuartos[2]->update(['ganador_va_a_id' => $semis[2]->id, 'ganador_va_a_puesto' => Llave::PUESTO_B]);

        // Lo que de verdad se jugo: ganador de cuartos 1 contra ganador de cuartos 3.
        Partido::create([
            'torneo_id' => $t->id,
            'equipo_local_id' => $e[0]->id, 'equipo_visitante_id' => $e[4]->id,
            'fecha_hora' => '2030-03-10 20:00', 'fase_tipo' => Partido::FASE_SEMIFINAL,
            'estado' => Partido::ESTADO_JUGADO, 'goles_local' => 2, 'goles_visitante' => 1,
        ]);

        $this->llaves()->reconstruirDesdePartidos($t);

        $this->assertSame(
            $cuartos[0]->refresh()->ganador_va_a_id,
            $cuartos[2]->refresh()->ganador_va_a_id,
            'Los cuartos 1 y 3 tienen que terminar en la misma semifinal, que es lo que se jugo.',
        );
        $this->assertNotSame(
            $cuartos[0]->ganador_va_a_puesto,
            $cuartos[2]->ganador_va_a_puesto,
            'Cada uno en un puesto distinto de esa semifinal.',
        );
        $this->assertNull($cuartos[3]->refresh()->ganador_va_a_id, 'El cuarto 4 ya no alimenta el puesto que le quitaron.');
    }

    // ================= LAS PANTALLAS =================

    public function test_la_pantalla_del_cuadro_avisa_de_los_partidos_sueltos(): void
    {
        [$t, $e] = $this->torneoCon(2);

        Partido::create([
            'torneo_id' => $t->id,
            'equipo_local_id' => $e[0]->id, 'equipo_visitante_id' => $e[1]->id,
            'fecha_hora' => '2030-03-01 20:00', 'fase_tipo' => Partido::FASE_SEMIFINAL,
            'estado' => Partido::ESTADO_PROGRAMADO,
        ]);

        $this->actingAs($this->admin())
            ->get(route('torneos.llaves.index', $t))
            ->assertOk()
            ->assertSee('fuera del cuadro', false)
            ->assertSee('Meterlos al cuadro', false);
    }

    public function test_el_boton_de_reconstruir_funciona_desde_la_pantalla(): void
    {
        [$t, $e] = $this->torneoCon(2);

        Partido::create([
            'torneo_id' => $t->id,
            'equipo_local_id' => $e[0]->id, 'equipo_visitante_id' => $e[1]->id,
            'fecha_hora' => '2030-03-01 20:00', 'fase_tipo' => Partido::FASE_SEMIFINAL,
            'estado' => Partido::ESTADO_PROGRAMADO,
        ]);

        $this->actingAs($this->admin())
            ->post(route('torneos.llaves.reconstruir', $t))
            ->assertRedirect(route('torneos.llaves.index', $t));

        $this->assertSame(1, Llave::where('torneo_id', $t->id)->count());
    }

    public function test_programar_desde_el_formulario_de_partidos_deja_el_cruce_puesto(): void
    {
        [$t, $e] = $this->torneoCon(2);

        $this->actingAs($this->admin())
            ->post(route('partidos.store'), [
                'torneo_id' => $t->id,
                'equipo_local_id' => $e[0]->id,
                'equipo_visitante_id' => $e[1]->id,
                'fecha_hora' => '2030-03-01T20:00',
                'fase_tipo' => Partido::FASE_CUARTOS,
                'estado' => Partido::ESTADO_PROGRAMADO,
            ])
            ->assertRedirect();

        $llave = Llave::where('torneo_id', $t->id)->first();

        $this->assertNotNull($llave);
        $this->assertSame($llave->id, Partido::where('torneo_id', $t->id)->first()->llave_id);
    }

    public function test_programar_desde_el_cuadro_respeta_el_cruce_elegido(): void
    {
        [$t, $e] = $this->torneoCon(4);

        // Dos cruces con los mismos equipos no se dan, pero si dos cruces
        // vacios: el que se elige en pantalla es el que manda.
        Llave::create(['torneo_id' => $t->id, 'fase_tipo' => Partido::FASE_SEMIFINAL, 'orden' => 1]);
        $elegida = Llave::create([
            'torneo_id' => $t->id, 'fase_tipo' => Partido::FASE_SEMIFINAL, 'orden' => 2,
            'equipo_a_id' => $e[0]->id, 'equipo_b_id' => $e[1]->id,
        ]);

        $this->actingAs($this->admin())
            ->post(route('partidos.store'), [
                'torneo_id' => $t->id,
                'llave_id' => $elegida->id,
                'equipo_local_id' => $e[0]->id,
                'equipo_visitante_id' => $e[1]->id,
                'fecha_hora' => '2030-03-01T20:00',
                'fase_tipo' => Partido::FASE_SEMIFINAL,
                'estado' => Partido::ESTADO_PROGRAMADO,
            ])
            ->assertRedirect();

        $this->assertSame($elegida->id, Partido::where('torneo_id', $t->id)->first()->llave_id);
    }
}
