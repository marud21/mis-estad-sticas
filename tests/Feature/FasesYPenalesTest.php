<?php

namespace Tests\Feature;

use App\Models\Equipo;
use App\Models\IncidenciaPartido;
use App\Models\Partido;
use App\Models\Socio;
use App\Models\Torneo;
use App\Models\User;
use App\Services\TablaPosicionesService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Fases de un torneo y definicion por penaltis.
 *
 * Lo que mas se cuida aqui es la tabla de posiciones. Antes contaba
 * TODOS los partidos del torneo, asi que la primera semifinal registrada
 * le habria sumado tres puntos a alguien en una tabla que ya estaba
 * cerrada, cambiando las posiciones con las que se armaron las llaves.
 *
 * Cada prueba corre dentro de una transaccion que se deshace al final,
 * porque la base de este equipo tiene los datos reales del club.
 */
class FasesYPenalesTest extends TestCase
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

    /** @return array{0:Torneo,1:Equipo,2:Equipo} */
    private function escenario(): array
    {
        $t = Torneo::create(['nombre' => 'Torneo FASES '.uniqid(), 'fecha_inicio' => '2030-01-01']);
        $a = Equipo::create(['nombre' => 'FA '.uniqid(), 'torneo_id' => $t->id, 'categoria' => '50', 'estado' => Equipo::ESTADO_ACTIVO]);
        $b = Equipo::create(['nombre' => 'FB '.uniqid(), 'torneo_id' => $t->id, 'categoria' => '50', 'estado' => Equipo::ESTADO_ACTIVO]);

        return [$t, $a, $b];
    }

    private function partido(Torneo $t, Equipo $l, Equipo $v, array $extra = []): Partido
    {
        return Partido::create(array_merge([
            'torneo_id' => $t->id,
            'equipo_local_id' => $l->id,
            'equipo_visitante_id' => $v->id,
            'fecha_hora' => '2030-02-01 10:00',
            'estado' => Partido::ESTADO_PROGRAMADO,
        ], $extra));
    }

    /**
     * Los puntos de un equipo en la tabla.
     *
     * Si no encuentra la fila falla en vez de devolver cero: un cero
     * silencioso haria pasar por buenas las pruebas que justamente
     * comprueban que algo NO suma.
     */
    private function puntosDe(Torneo $t, Equipo $e): int
    {
        $fila = app(TablaPosicionesService::class)->calcular($t)
            ->firstWhere('equipo_id', $e->id);

        $this->assertNotNull($fila, "El equipo {$e->nombre} no aparece en la tabla del torneo.");

        return (int) $fila['pts'];
    }

    // ================= LA TABLA SOLO CUENTA GRUPOS =================

    public function test_un_partido_de_grupos_suma_en_la_tabla(): void
    {
        [$t, $a, $b] = $this->escenario();
        $this->partido($t, $a, $b, [
            'fase_tipo' => Partido::FASE_GRUPOS,
            'estado' => Partido::ESTADO_JUGADO,
            'goles_local' => 2, 'goles_visitante' => 0,
        ]);

        $this->assertSame(3, $this->puntosDe($t, $a));
    }

    public function test_una_semifinal_NO_suma_en_la_tabla(): void
    {
        [$t, $a, $b] = $this->escenario();
        $this->partido($t, $a, $b, [
            'fase_tipo' => Partido::FASE_SEMIFINAL,
            'estado' => Partido::ESTADO_JUGADO,
            'goles_local' => 2, 'goles_visitante' => 0,
        ]);

        $this->assertSame(
            0,
            $this->puntosDe($t, $a),
            'En una eliminatoria no se reparten puntos: se pasa o se queda.',
        );
    }

    public function test_la_eliminatoria_no_le_cambia_la_tabla_al_todos_contra_todos(): void
    {
        [$t, $a, $b] = $this->escenario();
        // Fase de grupos: empatan, un punto cada uno.
        $this->partido($t, $a, $b, [
            'fase_tipo' => Partido::FASE_GRUPOS,
            'estado' => Partido::ESTADO_JUGADO,
            'goles_local' => 1, 'goles_visitante' => 1,
        ]);
        $antesA = $this->puntosDe($t, $a);
        $antesB = $this->puntosDe($t, $b);

        // Y despues juegan la final.
        $this->partido($t, $a, $b, [
            'fase_tipo' => Partido::FASE_FINAL,
            'estado' => Partido::ESTADO_JUGADO,
            'goles_local' => 3, 'goles_visitante' => 0,
        ]);

        $this->assertSame($antesA, $this->puntosDe($t, $a), 'La tabla quedo como estaba.');
        $this->assertSame($antesB, $this->puntosDe($t, $b));
    }

    public function test_todas_las_fases_que_no_son_grupos_quedan_fuera(): void
    {
        [$t, $a, $b] = $this->escenario();

        foreach ([Partido::FASE_OCTAVOS, Partido::FASE_CUARTOS, Partido::FASE_SEMIFINAL,
            Partido::FASE_TERCER_PUESTO, Partido::FASE_FINAL] as $fase) {
            $this->partido($t, $a, $b, [
                'fase_tipo' => $fase,
                'estado' => Partido::ESTADO_JUGADO,
                'goles_local' => 5, 'goles_visitante' => 0,
            ]);
        }

        $this->assertSame(0, $this->puntosDe($t, $a), "Ninguna eliminatoria suma.");
    }

    public function test_un_partido_sin_fase_nace_en_grupos(): void
    {
        [$t, $a, $b] = $this->escenario();

        // Sin decir nada de la fase, como lo hacia el sistema antes de
        // que las fases existieran.
        $p = Partido::create([
            'torneo_id' => $t->id,
            'equipo_local_id' => $a->id,
            'equipo_visitante_id' => $b->id,
            'fecha_hora' => '2030-02-01 10:00',
            'estado' => Partido::ESTADO_PROGRAMADO,
        ]);

        $this->assertSame(
            Partido::FASE_GRUPOS,
            $p->fresh()->fase_tipo,
            'Es lo que hace que los 180 partidos que ya existian sigan contando igual en la tabla.',
        );
    }

    public function test_el_pie_de_la_tabla_cuenta_solo_los_de_grupos(): void
    {
        [$t, $a, $b] = $this->escenario();
        $this->partido($t, $a, $b, [
            'fase_tipo' => Partido::FASE_GRUPOS,
            'estado' => Partido::ESTADO_JUGADO,
            'goles_local' => 1, 'goles_visitante' => 0,
        ]);
        $this->partido($t, $a, $b, [
            'fase_tipo' => Partido::FASE_FINAL,
            'estado' => Partido::ESTADO_JUGADO,
            'goles_local' => 1, 'goles_visitante' => 0,
        ]);

        $html = $this->actingAs($this->admin())
            ->get(route('partidos.posiciones', ['torneo_id' => $t->id]))
            ->assertOk()->getContent();

        $this->assertStringContainsString(
            'Calculada con 1 partido(s)',
            $html,
            'Decir 2 seria mentir: la tabla se hizo con uno solo.',
        );
    }

    // ================= QUIEN PASA =================

    public function test_gana_el_que_hizo_mas_goles(): void
    {
        [$t, $a, $b] = $this->escenario();
        $p = $this->partido($t, $a, $b, [
            'fase_tipo' => Partido::FASE_SEMIFINAL,
            'estado' => Partido::ESTADO_JUGADO,
            'goles_local' => 2, 'goles_visitante' => 1,
        ]);

        $this->assertSame($a->id, $p->ganador_id);
        $this->assertFalse($p->falta_definir);
    }

    public function test_empatada_y_sin_penaltis_no_tiene_ganador(): void
    {
        [$t, $a, $b] = $this->escenario();
        $p = $this->partido($t, $a, $b, [
            'fase_tipo' => Partido::FASE_SEMIFINAL,
            'estado' => Partido::ESTADO_JUGADO,
            'goles_local' => 1, 'goles_visitante' => 1,
        ]);

        $this->assertNull($p->ganador_id, 'No es que empataran y ya: falta el dato.');
        $this->assertTrue($p->falta_definir, 'Y el sistema lo sabe, para poder avisarlo.');
    }

    public function test_los_penaltis_definen_quien_pasa(): void
    {
        [$t, $a, $b] = $this->escenario();
        $p = $this->partido($t, $a, $b, [
            'fase_tipo' => Partido::FASE_SEMIFINAL,
            'estado' => Partido::ESTADO_JUGADO,
            'goles_local' => 1, 'goles_visitante' => 1,
            'penales_local' => 3, 'penales_visitante' => 5,
        ]);

        $this->assertSame($b->id, $p->ganador_id);
        $this->assertFalse($p->falta_definir);
        $this->assertSame('1 - 1 (3-5 pen.)', $p->marcador_con_penales);
    }

    public function test_un_partido_sin_jugar_no_tiene_ganador(): void
    {
        [$t, $a, $b] = $this->escenario();
        $p = $this->partido($t, $a, $b, [
            'fase_tipo' => Partido::FASE_FINAL,
            'estado' => Partido::ESTADO_PROGRAMADO,
        ]);

        $this->assertNull($p->ganador_id);
        $this->assertFalse($p->falta_definir, 'Todavia no se jugo: no falta nada.');
    }

    public function test_un_empate_en_grupos_no_queda_pendiente_de_nada(): void
    {
        [$t, $a, $b] = $this->escenario();
        $p = $this->partido($t, $a, $b, [
            'fase_tipo' => Partido::FASE_GRUPOS,
            'estado' => Partido::ESTADO_JUGADO,
            'goles_local' => 1, 'goles_visitante' => 1,
        ]);

        $this->assertFalse($p->falta_definir, 'En grupos un empate es un empate.');
    }

    // ================= EL FORMULARIO DEL PARTIDO =================

    public function test_el_formulario_ofrece_las_fases(): void
    {
        [$t, $a, $b] = $this->escenario();
        $p = $this->partido($t, $a, $b);

        $html = $this->actingAs($this->admin())
            ->get(route('partidos.edit', $p))->assertOk()->getContent();

        $this->assertStringContainsString('name="fase_tipo"', $html);
        foreach (Partido::FASES as $etiqueta) {
            $this->assertStringContainsString($etiqueta, $html);
        }
    }

    public function test_guarda_la_fase_elegida(): void
    {
        [$t, $a, $b] = $this->escenario();
        $p = $this->partido($t, $a, $b);

        $this->actingAs($this->admin())->put(route('partidos.update', $p), [
            'torneo_id' => $t->id,
            'equipo_local_id' => $a->id,
            'equipo_visitante_id' => $b->id,
            'fecha_hora' => '2030-02-01T10:00',
            'fase_tipo' => Partido::FASE_SEMIFINAL,
            'estado' => Partido::ESTADO_PROGRAMADO,
        ])->assertRedirect();

        $this->assertSame(Partido::FASE_SEMIFINAL, $p->fresh()->fase_tipo);
    }

    public function test_una_eliminatoria_empatada_exige_los_penaltis(): void
    {
        [$t, $a, $b] = $this->escenario();
        $p = $this->partido($t, $a, $b, ['fase_tipo' => Partido::FASE_FINAL]);

        $this->actingAs($this->admin())->put(route('partidos.update', $p), [
            'torneo_id' => $t->id,
            'equipo_local_id' => $a->id,
            'equipo_visitante_id' => $b->id,
            'fecha_hora' => '2030-02-01T10:00',
            'fase_tipo' => Partido::FASE_FINAL,
            'estado' => Partido::ESTADO_JUGADO,
            'goles_local' => 2, 'goles_visitante' => 2,
        ])->assertSessionHasErrors('penales_local');

        $this->assertSame(Partido::ESTADO_PROGRAMADO, $p->fresh()->estado, 'No se guardo nada a medias.');
    }

    public function test_los_penaltis_no_pueden_quedar_empatados(): void
    {
        [$t, $a, $b] = $this->escenario();
        $p = $this->partido($t, $a, $b, ['fase_tipo' => Partido::FASE_FINAL]);

        $this->actingAs($this->admin())->put(route('partidos.update', $p), [
            'torneo_id' => $t->id,
            'equipo_local_id' => $a->id,
            'equipo_visitante_id' => $b->id,
            'fecha_hora' => '2030-02-01T10:00',
            'fase_tipo' => Partido::FASE_FINAL,
            'estado' => Partido::ESTADO_JUGADO,
            'goles_local' => 2, 'goles_visitante' => 2,
            'penales_local' => 4, 'penales_visitante' => 4,
        ])->assertSessionHasErrors('penales_local');
    }

    public function test_en_grupos_no_se_aceptan_penaltis(): void
    {
        [$t, $a, $b] = $this->escenario();
        $p = $this->partido($t, $a, $b);

        $this->actingAs($this->admin())->put(route('partidos.update', $p), [
            'torneo_id' => $t->id,
            'equipo_local_id' => $a->id,
            'equipo_visitante_id' => $b->id,
            'fecha_hora' => '2030-02-01T10:00',
            'fase_tipo' => Partido::FASE_GRUPOS,
            'estado' => Partido::ESTADO_JUGADO,
            'goles_local' => 1, 'goles_visitante' => 1,
            'penales_local' => 5, 'penales_visitante' => 3,
        ])->assertSessionHasErrors('penales_local');
    }

    public function test_una_eliminatoria_con_ganador_no_admite_penaltis(): void
    {
        [$t, $a, $b] = $this->escenario();
        $p = $this->partido($t, $a, $b, ['fase_tipo' => Partido::FASE_FINAL]);

        $this->actingAs($this->admin())->put(route('partidos.update', $p), [
            'torneo_id' => $t->id,
            'equipo_local_id' => $a->id,
            'equipo_visitante_id' => $b->id,
            'fecha_hora' => '2030-02-01T10:00',
            'fase_tipo' => Partido::FASE_FINAL,
            'estado' => Partido::ESTADO_JUGADO,
            'goles_local' => 3, 'goles_visitante' => 1,
            'penales_local' => 5, 'penales_visitante' => 3,
        ])->assertSessionHasErrors('penales_local');
    }

    // ================= LA PANTALLA DE REGISTRO =================

    private function socio(Equipo $equipo): Socio
    {
        $s = Socio::create([
            'nombre_completo' => 'JUGADOR FASE '.uniqid(),
            'numero_documento' => uniqid('f'),
            'fecha_nacimiento' => '1990-01-01', 'entidad_salud' => 'X', 'celular' => '300',
            'tipo_sangre' => 'O+', 'direccion_residencia' => 'X', 'posicion_juego' => 'Medio',
            'nivel_jugador' => 2, 'estado' => Socio::ESTADO_ACTIVO,
        ]);
        $s->equipos()->attach($equipo->id);

        return $s;
    }

    public function test_la_pantalla_de_registro_pide_penaltis_en_una_eliminatoria(): void
    {
        [$t, $a, $b] = $this->escenario();
        $this->socio($a);
        $p = $this->partido($t, $a, $b, ['fase_tipo' => Partido::FASE_SEMIFINAL]);

        $html = $this->actingAs($this->admin())
            ->get(route('partidos.registro', $p))->assertOk()->getContent();

        $this->assertStringContainsString('name="penales_local"', $html);
        $this->assertStringContainsString('Definicion por penaltis', $html);
    }

    public function test_la_pantalla_de_registro_no_los_pide_en_grupos(): void
    {
        [$t, $a, $b] = $this->escenario();
        $this->socio($a);
        $p = $this->partido($t, $a, $b, ['fase_tipo' => Partido::FASE_GRUPOS]);

        $html = $this->actingAs($this->admin())
            ->get(route('partidos.registro', $p))->assertOk()->getContent();

        $this->assertStringNotContainsString('name="penales_local"', $html);
    }

    public function test_registrar_una_eliminatoria_empatada_exige_los_penaltis(): void
    {
        [$t, $a, $b] = $this->escenario();
        $uno = $this->socio($a);
        $otro = $this->socio($b);
        $p = $this->partido($t, $a, $b, ['fase_tipo' => Partido::FASE_SEMIFINAL]);

        $this->actingAs($this->admin())->post(route('partidos.registro.guardar', $p), [
            'jugadores' => array_replace([],
                [$uno->id => ['equipo_id' => $a->id, 'cantidades' => [IncidenciaPartido::TIPO_GOL => 1]]],
                [$otro->id => ['equipo_id' => $b->id, 'cantidades' => [IncidenciaPartido::TIPO_GOL => 1]]],
            ),
        ])->assertSessionHasErrors('penales_local');

        $this->assertSame(Partido::ESTADO_PROGRAMADO, $p->fresh()->estado);
        $this->assertSame(0, $p->incidencias()->count(), 'No se registro nada a medias.');
    }

    public function test_registrar_una_eliminatoria_con_penaltis_guarda_quien_paso(): void
    {
        [$t, $a, $b] = $this->escenario();
        $uno = $this->socio($a);
        $otro = $this->socio($b);
        $p = $this->partido($t, $a, $b, ['fase_tipo' => Partido::FASE_SEMIFINAL]);

        $this->actingAs($this->admin())->post(route('partidos.registro.guardar', $p), [
            'jugadores' => array_replace([],
                [$uno->id => ['equipo_id' => $a->id, 'cantidades' => [IncidenciaPartido::TIPO_GOL => 1]]],
                [$otro->id => ['equipo_id' => $b->id, 'cantidades' => [IncidenciaPartido::TIPO_GOL => 1]]],
            ),
            'penales_local' => 4,
            'penales_visitante' => 2,
        ])->assertRedirect();

        $p->refresh();
        $this->assertSame(1, $p->goles_local);
        $this->assertSame(1, $p->goles_visitante);
        $this->assertSame(4, $p->penales_local);
        $this->assertSame($a->id, $p->ganador_id);
    }

    public function test_corregir_a_un_marcador_con_ganador_borra_los_penaltis_viejos(): void
    {
        [$t, $a, $b] = $this->escenario();
        $uno = $this->socio($a);
        $p = $this->partido($t, $a, $b, [
            'fase_tipo' => Partido::FASE_SEMIFINAL,
            'estado' => Partido::ESTADO_JUGADO,
            'goles_local' => 1, 'goles_visitante' => 1,
            'penales_local' => 2, 'penales_visitante' => 4,
        ]);
        $this->assertSame($b->id, $p->ganador_id);

        // Se corrige: en realidad gano el local 1-0.
        $this->actingAs($this->admin())->post(route('partidos.registro.guardar', $p), [
            'jugadores' => [$uno->id => ['equipo_id' => $a->id, 'cantidades' => [IncidenciaPartido::TIPO_GOL => 1]]],
        ])->assertRedirect();

        $p->refresh();
        $this->assertNull($p->penales_local, 'Si no, seguiria diciendo que paso el otro equipo.');
        $this->assertSame($a->id, $p->ganador_id);
    }

    public function test_el_walkover_no_deja_penaltis_colgando(): void
    {
        [$t, $a, $b] = $this->escenario();
        $p = $this->partido($t, $a, $b, [
            'fase_tipo' => Partido::FASE_SEMIFINAL,
            'estado' => Partido::ESTADO_JUGADO,
            'goles_local' => 1, 'goles_visitante' => 1,
            'penales_local' => 5, 'penales_visitante' => 4,
        ]);

        $this->actingAs($this->admin())->post(route('partidos.registro.guardar', $p), [
            'walkover' => '1',
            'equipo_ausente_id' => $b->id,
            'goles_local' => 3,
            'goles_visitante' => 0,
        ])->assertRedirect();

        $p->refresh();
        $this->assertNull($p->penales_local);
        $this->assertSame($a->id, $p->ganador_id);
    }

    // ================= LA REGLA DEL MARCADOR VIVE EN UN SOLO LUGAR =================

    public function test_el_autogol_suma_para_el_rival(): void
    {
        [, $a, $b] = $this->escenario();

        $this->assertSame(
            [0, 1],
            IncidenciaPartido::marcadorDe(
                [['equipo_id' => $a->id, 'tipo' => IncidenciaPartido::TIPO_AUTOGOL]],
                $a->id,
            ),
            'Un autogol del local es gol del visitante.',
        );

        $this->assertSame(
            [2, 0],
            IncidenciaPartido::marcadorDe([
                ['equipo_id' => $a->id, 'tipo' => IncidenciaPartido::TIPO_GOL],
                ['equipo_id' => $b->id, 'tipo' => IncidenciaPartido::TIPO_AUTOGOL],
                ['equipo_id' => $a->id, 'tipo' => IncidenciaPartido::TIPO_AMARILLA],
            ], $a->id),
            'Las tarjetas no cuentan como goles.',
        );
    }
}
