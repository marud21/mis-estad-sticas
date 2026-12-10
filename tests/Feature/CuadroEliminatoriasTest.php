<?php

namespace Tests\Feature;

use App\Models\Equipo;
use App\Models\IncidenciaPartido;
use App\Models\Llave;
use App\Models\Partido;
use App\Models\Socio;
use App\Models\Torneo;
use App\Models\User;
use App\Services\LlaveService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * El cuadro del mata x mata: armarlo, cambiarlo y hacerlo avanzar.
 *
 * Lo que mas se cuida es que el ganador pase solo y que corregir un
 * resultado deshaga lo que habia hecho el resultado anterior: si un
 * equipo paso por error a semifinales y despues se corrige el marcador,
 * no puede quedarse ahi.
 */
class CuadroEliminatoriasTest extends TestCase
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

    private function servicio(): LlaveService
    {
        return app(LlaveService::class);
    }

    /**
     * Un torneo con equipos y una fase de grupos ya jugada, de modo que
     * la tabla tenga un orden claro: el equipo 1 queda primero, el 2
     * segundo, y asi.
     *
     * @return array{0:Torneo, 1:\Illuminate\Support\Collection<int, Equipo>}
     */
    private function torneoConTabla(int $cuantos): array
    {
        $t = Torneo::create(['nombre' => 'Torneo CUADRO '.uniqid(), 'fecha_inicio' => '2030-01-01']);

        $equipos = collect(range(1, $cuantos))->map(fn (int $i) => Equipo::create([
            'nombre' => sprintf('CU%02d %s', $i, uniqid()),
            'torneo_id' => $t->id,
            'categoria' => '50',
            'estado' => Equipo::ESTADO_ACTIVO,
        ]));

        /*
         * Para que la tabla quede en un orden conocido, cada equipo le
         * gana a todos los que estan despues de el. Asi el primero gana
         * todo y el ultimo pierde todo.
         */
        foreach ($equipos as $i => $local) {
            foreach ($equipos->slice($i + 1) as $visitante) {
                Partido::create([
                    'torneo_id' => $t->id,
                    'equipo_local_id' => $local->id,
                    'equipo_visitante_id' => $visitante->id,
                    'fecha_hora' => '2030-01-10 10:00',
                    'estado' => Partido::ESTADO_JUGADO,
                    'fase_tipo' => Partido::FASE_GRUPOS,
                    'goles_local' => 1, 'goles_visitante' => 0,
                ]);
            }
        }

        return [$t, $equipos];
    }

    private function llave(Torneo $t, string $fase, int $orden): Llave
    {
        return Llave::where('torneo_id', $t->id)
            ->where('fase_tipo', $fase)
            ->where('orden', $orden)
            ->firstOrFail();
    }

    /** Juega un partido de una llave y devuelve el partido. */
    private function jugar(Llave $llave, int $golesA, int $golesB, ?array $penales = null): Partido
    {
        $partido = Partido::create([
            'torneo_id' => $llave->torneo_id,
            'llave_id' => $llave->id,
            'equipo_local_id' => $llave->equipo_a_id,
            'equipo_visitante_id' => $llave->equipo_b_id,
            'fecha_hora' => '2030-03-01 10:00',
            'estado' => Partido::ESTADO_JUGADO,
            'fase_tipo' => $llave->fase_tipo,
            'goles_local' => $golesA,
            'goles_visitante' => $golesB,
            'penales_local' => $penales[0] ?? null,
            'penales_visitante' => $penales[1] ?? null,
        ]);

        $this->servicio()->propagar($llave->fresh());

        return $partido;
    }

    // ================= LA PROPUESTA =================

    public function test_propone_los_cruces_por_posicion(): void
    {
        [$t, $equipos] = $this->torneoConTabla(8);

        $propuesta = $this->servicio()->proponer($t, 8);
        $cuartos = $propuesta[Partido::FASE_CUARTOS];

        $this->assertCount(4, $cuartos);
        $this->assertSame($equipos[0]->id, $cuartos[0]['a'], 'El primero abre contra el ultimo.');
        $this->assertSame($equipos[7]->id, $cuartos[0]['b']);
        $this->assertSame($equipos[1]->id, $cuartos[1]['a']);
        $this->assertSame($equipos[6]->id, $cuartos[1]['b']);
        $this->assertSame($equipos[3]->id, $cuartos[3]['a']);
        $this->assertSame($equipos[4]->id, $cuartos[3]['b']);
    }

    public function test_los_puestos_que_dependen_de_otra_llave_vienen_vacios(): void
    {
        [$t] = $this->torneoConTabla(8);

        $semis = $this->servicio()->proponer($t, 8)[Partido::FASE_SEMIFINAL];

        $this->assertNull($semis[0]['a'], 'Todavia no se sabe quien gana cuartos.');
        $this->assertStringContainsString('Gana', $semis[0]['a_texto']);
    }

    public function test_con_6_clasificados_el_1_y_el_2_esperan(): void
    {
        [$t, $equipos] = $this->torneoConTabla(6);

        $propuesta = $this->servicio()->proponer($t, 6);

        $this->assertCount(2, $propuesta[Partido::FASE_CUARTOS], 'Solo juegan cuartos el 3,4,5 y 6.');
        $this->assertSame($equipos[2]->id, $propuesta[Partido::FASE_CUARTOS][0]['a']);
        $this->assertSame($equipos[5]->id, $propuesta[Partido::FASE_CUARTOS][0]['b']);
        // El 1 y el 2 entran directo en semifinales.
        $this->assertSame($equipos[0]->id, $propuesta[Partido::FASE_SEMIFINAL][0]['a']);
        $this->assertSame($equipos[1]->id, $propuesta[Partido::FASE_SEMIFINAL][1]['a']);
    }

    public function test_solo_se_ofrecen_los_formatos_que_caben(): void
    {
        [$chico] = $this->torneoConTabla(3);
        [$grande] = $this->torneoConTabla(8);

        $this->assertSame([2], array_keys($this->servicio()->formatosPosibles($chico)));
        $this->assertSame([2, 4, 6, 8], array_keys($this->servicio()->formatosPosibles($grande)));
    }

    // ================= ARMAR EL CUADRO =================

    public function test_arma_el_cuadro_con_todas_sus_rondas(): void
    {
        [$t] = $this->torneoConTabla(8);
        $propuesta = $this->servicio()->proponer($t, 8);

        $this->servicio()->crear($t, 8, $this->comoFormulario($propuesta));

        $this->assertSame(4, Llave::where('torneo_id', $t->id)->where('fase_tipo', Partido::FASE_CUARTOS)->count());
        $this->assertSame(2, Llave::where('torneo_id', $t->id)->where('fase_tipo', Partido::FASE_SEMIFINAL)->count());
        $this->assertSame(1, Llave::where('torneo_id', $t->id)->where('fase_tipo', Partido::FASE_TERCER_PUESTO)->count());
        $this->assertSame(1, Llave::where('torneo_id', $t->id)->where('fase_tipo', Partido::FASE_FINAL)->count());
    }

    public function test_el_cuadro_queda_enlazado(): void
    {
        [$t] = $this->torneoConTabla(8);
        $this->servicio()->crear($t, 8, $this->comoFormulario($this->servicio()->proponer($t, 8)));

        $cuartos1 = $this->llave($t, Partido::FASE_CUARTOS, 1);
        $semi1 = $this->llave($t, Partido::FASE_SEMIFINAL, 1);
        $final = $this->llave($t, Partido::FASE_FINAL, 1);
        $tercero = $this->llave($t, Partido::FASE_TERCER_PUESTO, 1);

        $this->assertSame($semi1->id, $cuartos1->ganador_va_a_id, 'El que gana cuartos 1 va a semifinal 1.');
        $this->assertSame($final->id, $semi1->ganador_va_a_id);
        $this->assertSame($tercero->id, $semi1->perdedor_va_a_id, 'Y el que pierde, al tercer puesto.');
    }

    public function test_se_puede_cambiar_un_cruce_propuesto(): void
    {
        [$t, $equipos] = $this->torneoConTabla(4);
        $propuesta = $this->comoFormulario($this->servicio()->proponer($t, 4));

        // El sistema propone 1 vs 4; se cambia a 1 vs 3.
        $propuesta[Partido::FASE_SEMIFINAL][1]['b'] = $equipos[2]->id;
        $propuesta[Partido::FASE_SEMIFINAL][2]['b'] = $equipos[3]->id;

        $this->servicio()->crear($t, 4, $propuesta);

        $this->assertSame($equipos[2]->id, $this->llave($t, Partido::FASE_SEMIFINAL, 1)->equipo_b_id);
        $this->assertSame($equipos[3]->id, $this->llave($t, Partido::FASE_SEMIFINAL, 2)->equipo_b_id);
    }

    public function test_no_acepta_un_equipo_de_otro_torneo(): void
    {
        [$t] = $this->torneoConTabla(4);
        [$otro, $ajenos] = $this->torneoConTabla(4);

        $propuesta = $this->comoFormulario($this->servicio()->proponer($t, 4));
        $propuesta[Partido::FASE_SEMIFINAL][1]['a'] = $ajenos[0]->id;

        $this->servicio()->crear($t, 4, $propuesta);

        $this->assertNull(
            $this->llave($t, Partido::FASE_SEMIFINAL, 1)->equipo_a_id,
            'Lo que llega del formulario son identificadores y no hay que creerles.',
        );
    }

    public function test_armar_el_cuadro_de_nuevo_reemplaza_el_anterior(): void
    {
        [$t] = $this->torneoConTabla(8);
        $this->servicio()->crear($t, 8, $this->comoFormulario($this->servicio()->proponer($t, 8)));
        $this->assertSame(8, Llave::where('torneo_id', $t->id)->count());

        $this->servicio()->crear($t, 4, $this->comoFormulario($this->servicio()->proponer($t, 4)));

        $this->assertSame(4, Llave::where('torneo_id', $t->id)->count(), 'Queda solo el nuevo.');
    }

    public function test_ida_y_vuelta_salvo_el_tercer_puesto(): void
    {
        [$t] = $this->torneoConTabla(4);
        $this->servicio()->crear($t, 4, $this->comoFormulario($this->servicio()->proponer($t, 4)), idaYVuelta: true);

        $this->assertTrue($this->llave($t, Partido::FASE_SEMIFINAL, 1)->ida_y_vuelta);
        $this->assertTrue($this->llave($t, Partido::FASE_FINAL, 1)->ida_y_vuelta);
        $this->assertFalse(
            $this->llave($t, Partido::FASE_TERCER_PUESTO, 1)->ida_y_vuelta,
            'El tercer puesto es un partido.',
        );
    }

    public function test_el_cuadro_sale_en_el_orden_en_que_se_juega(): void
    {
        [$t] = $this->torneoConTabla(8);
        $this->servicio()->crear($t, 8, $this->comoFormulario($this->servicio()->proponer($t, 8)));

        $cuadro = $this->servicio()->cuadro($t);

        $this->assertSame(
            [Partido::FASE_CUARTOS, Partido::FASE_SEMIFINAL, Partido::FASE_TERCER_PUESTO, Partido::FASE_FINAL],
            $cuadro->keys()->all(),
            'Primero cuartos y al final la final, no al reves.',
        );

        $this->assertSame(
            [1, 2, 3, 4],
            $cuadro[Partido::FASE_CUARTOS]->pluck('orden')->all(),
            'Y dentro de cada ronda, por numero de cruce.',
        );
    }

    // ================= EL GANADOR AVANZA =================

    public function test_el_ganador_pasa_solo_a_la_ronda_siguiente(): void
    {
        [$t, $equipos] = $this->torneoConTabla(4);
        $this->servicio()->crear($t, 4, $this->comoFormulario($this->servicio()->proponer($t, 4)));

        $semi1 = $this->llave($t, Partido::FASE_SEMIFINAL, 1);
        $this->jugar($semi1, 2, 0);

        $final = $this->llave($t, Partido::FASE_FINAL, 1);
        $this->assertSame($semi1->equipo_a_id, $final->fresh()->equipo_a_id);
    }

    public function test_el_perdedor_va_al_tercer_puesto(): void
    {
        [$t] = $this->torneoConTabla(4);
        $this->servicio()->crear($t, 4, $this->comoFormulario($this->servicio()->proponer($t, 4)));

        $semi1 = $this->llave($t, Partido::FASE_SEMIFINAL, 1);
        $this->jugar($semi1, 2, 0);

        $this->assertSame(
            $semi1->equipo_b_id,
            $this->llave($t, Partido::FASE_TERCER_PUESTO, 1)->fresh()->equipo_a_id,
        );
    }

    public function test_una_llave_empatada_no_hace_pasar_a_nadie(): void
    {
        [$t] = $this->torneoConTabla(4);
        $this->servicio()->crear($t, 4, $this->comoFormulario($this->servicio()->proponer($t, 4)));

        $semi1 = $this->llave($t, Partido::FASE_SEMIFINAL, 1);
        $this->jugar($semi1, 1, 1);

        $this->assertNull($this->llave($t, Partido::FASE_FINAL, 1)->fresh()->equipo_a_id);
        $this->assertTrue($semi1->fresh()->falta_definir);
    }

    public function test_los_penaltis_hacen_pasar_al_que_gano(): void
    {
        [$t] = $this->torneoConTabla(4);
        $this->servicio()->crear($t, 4, $this->comoFormulario($this->servicio()->proponer($t, 4)));

        $semi1 = $this->llave($t, Partido::FASE_SEMIFINAL, 1);
        $this->jugar($semi1, 1, 1, [3, 5]);

        $this->assertSame($semi1->equipo_b_id, $this->llave($t, Partido::FASE_FINAL, 1)->fresh()->equipo_a_id);
        $this->assertFalse($semi1->fresh()->falta_definir);
    }

    public function test_corregir_el_resultado_saca_al_que_habia_pasado_por_error(): void
    {
        [$t] = $this->torneoConTabla(4);
        $this->servicio()->crear($t, 4, $this->comoFormulario($this->servicio()->proponer($t, 4)));

        $semi1 = $this->llave($t, Partido::FASE_SEMIFINAL, 1);
        $partido = $this->jugar($semi1, 2, 0);
        $this->assertSame($semi1->equipo_a_id, $this->llave($t, Partido::FASE_FINAL, 1)->fresh()->equipo_a_id);

        // En realidad habia ganado el otro.
        $partido->update(['goles_local' => 0, 'goles_visitante' => 2]);
        $this->servicio()->propagar($semi1->fresh());

        $this->assertSame(
            $semi1->equipo_b_id,
            $this->llave($t, Partido::FASE_FINAL, 1)->fresh()->equipo_a_id,
            'El que habia pasado por error no puede quedarse en la final.',
        );
    }

    // ================= IDA Y VUELTA =================

    public function test_a_ida_y_vuelta_manda_el_global(): void
    {
        [$t] = $this->torneoConTabla(4);
        $this->servicio()->crear($t, 4, $this->comoFormulario($this->servicio()->proponer($t, 4)), idaYVuelta: true);
        $semi = $this->llave($t, Partido::FASE_SEMIFINAL, 1);

        // Ida: A gana 2-0 en su casa.
        $this->jugar($semi, 2, 0);
        $this->assertNull($semi->fresh()->ganador_id, 'Con un solo partido la llave no esta decidida.');

        // Vuelta: B gana 1-0, pero el global es 2-1 para A.
        Partido::create([
            'torneo_id' => $t->id, 'llave_id' => $semi->id,
            'equipo_local_id' => $semi->equipo_b_id,
            'equipo_visitante_id' => $semi->equipo_a_id,
            'fecha_hora' => '2030-03-08 10:00',
            'estado' => Partido::ESTADO_JUGADO,
            'fase_tipo' => $semi->fase_tipo,
            'goles_local' => 1, 'goles_visitante' => 0,
        ]);

        $semi = $semi->fresh();
        $this->assertSame([2, 1], $semi->global);
        $this->assertSame($semi->equipo_a_id, $semi->ganador_id);
    }

    public function test_el_global_empatado_se_define_por_penaltis_en_la_vuelta(): void
    {
        [$t] = $this->torneoConTabla(4);
        $this->servicio()->crear($t, 4, $this->comoFormulario($this->servicio()->proponer($t, 4)), idaYVuelta: true);
        $semi = $this->llave($t, Partido::FASE_SEMIFINAL, 1);

        $this->jugar($semi, 2, 1);
        Partido::create([
            'torneo_id' => $t->id, 'llave_id' => $semi->id,
            'equipo_local_id' => $semi->equipo_b_id,
            'equipo_visitante_id' => $semi->equipo_a_id,
            'fecha_hora' => '2030-03-08 10:00',
            'estado' => Partido::ESTADO_JUGADO,
            'fase_tipo' => $semi->fase_tipo,
            'goles_local' => 1, 'goles_visitante' => 0,
            // B gano los penaltis siendo local en la vuelta.
            'penales_local' => 4, 'penales_visitante' => 2,
        ]);

        $semi = $semi->fresh();
        $this->assertSame([2, 2], $semi->global, 'El global esta empatado.');
        $this->assertSame($semi->equipo_b_id, $semi->ganador_id, 'Paso el que gano los penaltis.');
    }

    public function test_el_global_no_se_confunde_con_la_localia(): void
    {
        [$t] = $this->torneoConTabla(4);
        $this->servicio()->crear($t, 4, $this->comoFormulario($this->servicio()->proponer($t, 4)), idaYVuelta: true);
        $semi = $this->llave($t, Partido::FASE_SEMIFINAL, 1);

        // A gana 3-0 de local; B gana 1-0 de local en la vuelta.
        $this->jugar($semi, 3, 0);
        Partido::create([
            'torneo_id' => $t->id, 'llave_id' => $semi->id,
            'equipo_local_id' => $semi->equipo_b_id,
            'equipo_visitante_id' => $semi->equipo_a_id,
            'fecha_hora' => '2030-03-08 10:00',
            'estado' => Partido::ESTADO_JUGADO,
            'fase_tipo' => $semi->fase_tipo,
            'goles_local' => 1, 'goles_visitante' => 0,
        ]);

        $this->assertSame(
            [3, 1],
            $semi->fresh()->global,
            'Si se sumara por localia en vez de por equipo, daria cualquier cosa.',
        );
    }

    public function test_una_llave_programada_y_sin_jugar_no_muestra_cero_a_cero(): void
    {
        [$t] = $this->torneoConTabla(4);
        $this->servicio()->crear($t, 4, $this->comoFormulario($this->servicio()->proponer($t, 4)));
        $semi = $this->llave($t, Partido::FASE_SEMIFINAL, 1);

        Partido::create([
            'torneo_id' => $t->id, 'llave_id' => $semi->id,
            'equipo_local_id' => $semi->equipo_a_id,
            'equipo_visitante_id' => $semi->equipo_b_id,
            'fecha_hora' => '2030-03-01 10:00',
            'estado' => Partido::ESTADO_PROGRAMADO,
            'fase_tipo' => Partido::FASE_SEMIFINAL,
        ]);

        $this->assertSame(
            'vs',
            $semi->fresh()->global_etiqueta,
            'Un "0 - 0" pareceria un empate, y lo que pasa es que no se ha jugado.',
        );
    }

    // ================= BORRAR EL CUADRO =================

    public function test_borrar_el_cuadro_no_toca_la_fase_de_grupos(): void
    {
        [$t] = $this->torneoConTabla(4);
        $deGrupos = Partido::where('torneo_id', $t->id)->deGrupos()->count();

        $this->servicio()->crear($t, 4, $this->comoFormulario($this->servicio()->proponer($t, 4)));
        $this->jugar($this->llave($t, Partido::FASE_SEMIFINAL, 1), 2, 0);

        $this->servicio()->eliminar($t);

        $this->assertSame(0, Llave::where('torneo_id', $t->id)->count());
        $this->assertSame(0, Partido::where('torneo_id', $t->id)->eliminatorias()->count(), 'Sus partidos se van con el.');
        $this->assertSame($deGrupos, Partido::where('torneo_id', $t->id)->deGrupos()->count(), 'El todos contra todos queda intacto.');
    }

    // ================= LAS PANTALLAS =================

    public function test_la_pantalla_ofrece_los_formatos(): void
    {
        [$t] = $this->torneoConTabla(8);

        $html = $this->actingAs($this->admin())
            ->get(route('torneos.llaves.index', $t))->assertOk()->getContent();

        $this->assertStringContainsString('8 clasifican', $html);
        $this->assertStringContainsString('Ida y vuelta', $html);
    }

    public function test_la_propuesta_se_puede_revisar_antes_de_confirmar(): void
    {
        [$t, $equipos] = $this->torneoConTabla(8);

        $html = $this->actingAs($this->admin())
            ->get(route('torneos.llaves.proponer', [$t, 'clasifican' => 8]))->assertOk()->getContent();

        $this->assertStringContainsString('es una <strong>propuesta</strong>', $html);
        $this->assertStringContainsString($equipos[0]->nombre, $html);
        $this->assertStringContainsString('name="equipos['.Partido::FASE_CUARTOS.'][1][a]"', $html);
    }

    public function test_se_guarda_el_cuadro_desde_la_pantalla(): void
    {
        [$t, $equipos] = $this->torneoConTabla(4);

        $this->actingAs($this->admin())->post(route('torneos.llaves.store', $t), [
            'clasifican' => 4,
            'equipos' => [
                Partido::FASE_SEMIFINAL => [
                    1 => ['a' => $equipos[0]->id, 'b' => $equipos[3]->id],
                    2 => ['a' => $equipos[1]->id, 'b' => $equipos[2]->id],
                ],
            ],
        ])->assertRedirect(route('torneos.llaves.index', $t));

        $this->assertSame(4, Llave::where('torneo_id', $t->id)->count());
        $this->assertSame($equipos[0]->id, $this->llave($t, Partido::FASE_SEMIFINAL, 1)->equipo_a_id);
    }

    public function test_sin_un_formato_valido_devuelve_a_elegir(): void
    {
        [$t] = $this->torneoConTabla(8);

        // Un formato que no existe, y ninguno.
        foreach ([['clasifican' => 7], []] as $parametros) {
            $this->actingAs($this->admin())
                ->get(route('torneos.llaves.proponer', [$t] + $parametros))
                ->assertRedirect(route('torneos.llaves.index', $t));
        }

        $this->assertSame(
            0,
            Llave::where('torneo_id', $t->id)->count(),
            'Y no armo nada por su cuenta.',
        );
    }

    public function test_el_directivo_no_entra_al_cuadro(): void
    {
        [$t] = $this->torneoConTabla(4);
        $directivo = User::where('role', User::ROLE_DIRECTIVO)->first();

        if (! $directivo) {
            $this->markTestSkipped('No hay un directivo en esta base.');
        }

        $this->actingAs($directivo)
            ->get(route('torneos.llaves.index', $t))
            ->assertRedirect(route('socios.index'));
    }

    public function test_programar_un_partido_desde_el_cuadro_llega_con_todo_puesto(): void
    {
        [$t] = $this->torneoConTabla(4);
        $this->servicio()->crear($t, 4, $this->comoFormulario($this->servicio()->proponer($t, 4)));
        $semi = $this->llave($t, Partido::FASE_SEMIFINAL, 1);

        $html = $this->actingAs($this->admin())
            ->get(route('partidos.create', ['torneo_id' => $t->id, 'llave_id' => $semi->id]))
            ->assertOk()->getContent();

        $this->assertStringContainsString('name="llave_id" value="'.$semi->id.'"', $html);
        $this->assertStringContainsString('name="fase_tipo" value="'.Partido::FASE_SEMIFINAL.'"', $html);
        $this->assertStringContainsString('name="equipo_local_id" value="'.$semi->equipo_a_id.'"', $html);
    }

    // ================= REGISTRAR DESDE LA PANTALLA HACE AVANZAR =================

    public function test_registrar_el_resultado_hace_avanzar_el_cuadro(): void
    {
        [$t, $equipos] = $this->torneoConTabla(4);
        $this->servicio()->crear($t, 4, $this->comoFormulario($this->servicio()->proponer($t, 4)));
        $semi = $this->llave($t, Partido::FASE_SEMIFINAL, 1);

        $socio = Socio::create([
            'nombre_completo' => 'JUGADOR CUADRO '.uniqid(),
            'numero_documento' => uniqid('c'),
            'fecha_nacimiento' => '1990-01-01', 'entidad_salud' => 'X', 'celular' => '300',
            'tipo_sangre' => 'O+', 'direccion_residencia' => 'X', 'posicion_juego' => 'Medio',
            'nivel_jugador' => 2, 'estado' => Socio::ESTADO_ACTIVO,
        ]);
        $socio->equipos()->attach($semi->equipo_a_id);

        $partido = Partido::create([
            'torneo_id' => $t->id, 'llave_id' => $semi->id,
            'equipo_local_id' => $semi->equipo_a_id,
            'equipo_visitante_id' => $semi->equipo_b_id,
            'fecha_hora' => '2030-03-01 10:00',
            'estado' => Partido::ESTADO_PROGRAMADO,
            'fase_tipo' => Partido::FASE_SEMIFINAL,
        ]);

        $this->actingAs($this->admin())->post(route('partidos.registro.guardar', $partido), [
            'jugadores' => [$socio->id => [
                'equipo_id' => $semi->equipo_a_id,
                'cantidades' => [IncidenciaPartido::TIPO_GOL => 1],
            ]],
        ])->assertRedirect();

        $this->assertSame(
            $semi->equipo_a_id,
            $this->llave($t, Partido::FASE_FINAL, 1)->fresh()->equipo_a_id,
            'Registrar el resultado tiene que hacer avanzar el cuadro solo.',
        );
    }

    // ---------- Ayudantes ----------

    /**
     * Pasa la propuesta al formato que manda el formulario: por fase y
     * por orden, con los equipos de cada puesto.
     */
    private function comoFormulario(array $propuesta): array
    {
        $salida = [];

        foreach ($propuesta as $fase => $cruces) {
            foreach ($cruces as $cruce) {
                $salida[$fase][$cruce['orden']] = ['a' => $cruce['a'], 'b' => $cruce['b']];
            }
        }

        return $salida;
    }

    // ================= EL CUADRO ALINEADO PARA DIBUJARLO =================

    public function test_alineado_acomoda_cada_ronda_segun_a_donde_va_su_ganador(): void
    {
        [$t] = $this->torneoConTabla(8);
        $this->servicio()->crear($t, 8, $this->comoFormulario($this->servicio()->proponer($t, 8)));

        $rondas = $this->servicio()->cuadroAlineado($t)['rondas'];

        $this->assertSame(
            [Partido::FASE_CUARTOS, Partido::FASE_SEMIFINAL, Partido::FASE_FINAL],
            array_column($rondas, 'fase'),
            'El tercer puesto no es una ronda del camino a la final.',
        );

        /*
         * La semifinal 1 la juegan los ganadores de cuartos 1 y 4. Si
         * cuartos saliera 1,2,3,4 las lineas se cruzarian; puestos
         * 1,4,2,3 cada cruce queda pegado a los dos que lo alimentan.
         */
        $this->assertSame(
            [1, 4, 2, 3],
            array_map(fn ($l) => $l->orden, $rondas[0]['llaves']),
            'Cuartos va en el orden del cuadro, no en orden numerico.',
        );
    }

    public function test_alineado_dice_que_dos_cruces_se_juntan_en_uno(): void
    {
        [$t] = $this->torneoConTabla(8);
        $this->servicio()->crear($t, 8, $this->comoFormulario($this->servicio()->proponer($t, 8)));

        $rondas = $this->servicio()->cuadroAlineado($t)['rondas'];

        $this->assertSame(2, $rondas[0]['une'], 'Dos cuartos alimentan cada semifinal.');
        $this->assertSame(2, $rondas[1]['une'], 'Y dos semifinales la final.');
        $this->assertSame(0, $rondas[2]['une'], 'La final no alimenta a nadie.');
    }

    public function test_alineado_con_seis_la_ronda_anterior_va_derecho(): void
    {
        [$t] = $this->torneoConTabla(8);
        $this->servicio()->crear($t, 6, $this->comoFormulario($this->servicio()->proponer($t, 6)));

        $rondas = $this->servicio()->cuadroAlineado($t)['rondas'];

        /*
         * Con seis, el 1 y el 2 esperan en semifinales: hay dos cuartos
         * y dos semifinales, asi que cada cuartos va derecho al suyo y
         * no se junta con nadie.
         */
        $this->assertSame(1, $rondas[0]['une'], 'Cada cuartos alimenta una sola semifinal.');
        $this->assertSame(2, $rondas[1]['une'], 'Las semifinales si se juntan en la final.');

        // Cuartos 2 alimenta la semifinal 1, asi que va arriba.
        $this->assertSame(
            [2, 1],
            array_map(fn ($l) => $l->orden, $rondas[0]['llaves']),
            'Cuartos 2 va primero porque es el que alimenta la semifinal 1.',
        );
    }

    public function test_alineado_con_dos_es_solo_la_final(): void
    {
        [$t] = $this->torneoConTabla(8);
        $this->servicio()->crear($t, 2, $this->comoFormulario($this->servicio()->proponer($t, 2)));

        $alineado = $this->servicio()->cuadroAlineado($t);

        $this->assertCount(1, $alineado['rondas']);
        $this->assertSame(0, $alineado['rondas'][0]['une'], 'Sin rondas antes, no hay lineas que dibujar.');
        $this->assertNull($alineado['tercerPuesto'], 'Con dos clasificados no hay tercer puesto.');
    }

    public function test_alineado_sin_cuadro_no_devuelve_rondas(): void
    {
        [$t] = $this->torneoConTabla(8);

        $alineado = $this->servicio()->cuadroAlineado($t);

        $this->assertSame([], $alineado['rondas']);
        $this->assertNull($alineado['final']);
    }
}
