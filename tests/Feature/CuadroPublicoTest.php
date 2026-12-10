<?php

namespace Tests\Feature;

use App\Models\Equipo;
use App\Models\Llave;
use App\Models\Partido;
use App\Models\Torneo;
use App\Services\LlaveService;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * El cuadro del mata x mata en la pagina publica.
 *
 * Lo que mas se cuida es que no aparezca cuando no corresponde: un
 * torneo que sigue en el todos contra todos no tiene cuadro, y dibujar
 * uno vacio solo confunde al que entra.
 */
class CuadroPublicoTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        DB::beginTransaction();
    }

    protected function tearDown(): void
    {
        DB::rollBack();
        parent::tearDown();
    }

    private function servicio(): LlaveService
    {
        return app(LlaveService::class);
    }

    /** @return array{0:Torneo, 1:\Illuminate\Support\Collection<int, Equipo>} */
    private function torneoConTabla(int $cuantos): array
    {
        $t = Torneo::create(['nombre' => 'Torneo PUB '.uniqid(), 'fecha_inicio' => '2030-01-01']);

        $equipos = collect(range(1, $cuantos))->map(fn (int $i) => Equipo::create([
            'nombre' => sprintf('PUB%02d %s', $i, uniqid()),
            'torneo_id' => $t->id,
            'categoria' => '50',
            'estado' => Equipo::ESTADO_ACTIVO,
        ]));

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

    private function armar(Torneo $t, int $clasifican, bool $idaYVuelta = false): void
    {
        $propuesta = $this->servicio()->proponer($t, $clasifican);
        $equipos = [];
        foreach ($propuesta as $fase => $cruces) {
            foreach ($cruces as $c) {
                $equipos[$fase][$c['orden']] = ['a' => $c['a'], 'b' => $c['b']];
            }
        }
        $this->servicio()->crear($t, $clasifican, $equipos, $idaYVuelta);
    }

    private function portada(Torneo $t): string
    {
        return $this->get(route('home', ['torneo_id' => $t->id]))->assertOk()->getContent();
    }

    private function llave(Torneo $t, string $fase, int $orden): Llave
    {
        return Llave::where('torneo_id', $t->id)->where('fase_tipo', $fase)->where('orden', $orden)->firstOrFail();
    }

    /**
     * Solo el recuadro del tercer puesto.
     *
     * Buscar en la pagina entera no sirve para esto: el aviso de
     * penaltis de una semifinal daria por buena una prueba sobre el
     * tercer puesto, que es justo lo que se escapo la primera vez.
     */
    private function bloqueTercero(string $html): string
    {
        $desde = strpos($html, 'class="tercero"');
        $this->assertNotFalse($desde, 'No se dibujo el tercer puesto.');

        return substr($html, $desde, strpos($html, '<style', $desde) - $desde);
    }

    private function jugar(Llave $llave, int $a, int $b, ?array $penales = null): void
    {
        Partido::create([
            'torneo_id' => $llave->torneo_id,
            'llave_id' => $llave->id,
            'equipo_local_id' => $llave->equipo_a_id,
            'equipo_visitante_id' => $llave->equipo_b_id,
            'fecha_hora' => '2030-03-01 10:00',
            'estado' => Partido::ESTADO_JUGADO,
            'fase_tipo' => $llave->fase_tipo,
            'goles_local' => $a, 'goles_visitante' => $b,
            'penales_local' => $penales[0] ?? null,
            'penales_visitante' => $penales[1] ?? null,
        ]);

        $this->servicio()->propagar($llave->fresh());
    }

    // ================= CUANDO NO SALE =================

    public function test_sin_cuadro_no_se_dibuja_nada(): void
    {
        [$t] = $this->torneoConTabla(4);

        $this->assertStringNotContainsString(
            'cuadro-publico',
            $this->portada($t),
            'Un torneo en todos contra todos no tiene cuadro que mostrar.',
        );
    }

    public function test_la_portada_sigue_funcionando_sin_cuadro(): void
    {
        [$t] = $this->torneoConTabla(4);
        $html = $this->portada($t);

        foreach (['Fatal error', 'Undefined variable', 'SQLSTATE', 'Whoops'] as $malo) {
            $this->assertStringNotContainsString($malo, $html);
        }
    }

    // ================= CUANDO SI SALE =================

    public function test_con_cuadro_armado_aparece_la_fase_final(): void
    {
        [$t, $equipos] = $this->torneoConTabla(4);
        $this->armar($t, 4);

        $html = $this->portada($t);

        $this->assertStringContainsString('cuadro-publico', $html);
        $this->assertStringContainsString('Fase final', $html);
        $this->assertStringContainsString('Semifinal', $html);
        $this->assertStringContainsString('Final', $html);
        $this->assertStringContainsString($equipos[0]->nombre, $html);
    }

    public function test_muestra_las_rondas_en_el_orden_en_que_se_juegan(): void
    {
        [$t] = $this->torneoConTabla(8);
        $this->armar($t, 8);

        $html = $this->portada($t);
        $trozo = substr($html, strpos($html, 'cuadro-rondas'));

        $cuartos = strpos($trozo, 'Cuartos de final');
        $semis = strpos($trozo, 'Semifinal');
        $final = strpos($trozo, '>Final<');

        $this->assertNotFalse($cuartos);
        $this->assertLessThan($semis, $cuartos, 'Cuartos va antes que semifinal.');
        $this->assertLessThan($final, $semis, 'Y semifinal antes que la final.');
    }

    public function test_el_tercer_puesto_va_aparte_y_no_entre_las_rondas(): void
    {
        [$t] = $this->torneoConTabla(4);
        $this->armar($t, 4);

        $html = $this->portada($t);
        $rondas = substr($html, strpos($html, 'cuadro-rondas'), strpos($html, 'class="tercero"') - strpos($html, 'cuadro-rondas'));

        $this->assertStringNotContainsString('Tercer puesto', $rondas, 'No es una ronda del camino a la final.');
        $this->assertStringContainsString('Tercer puesto', $html, 'Pero si se muestra, debajo.');
    }

    public function test_senala_al_que_paso(): void
    {
        [$t] = $this->torneoConTabla(4);
        $this->armar($t, 4);
        $semi = $this->llave($t, Partido::FASE_SEMIFINAL, 1);
        $this->jugar($semi, 3, 1);

        $html = $this->portada($t);
        $nombre = $semi->equipoA->nombre;

        $this->assertMatchesRegularExpression(
            '#class="lado paso">\s*<span class="nombre">'.preg_quote($nombre, '#').'#',
            $html,
            'El que paso se marca para no tener que comparar marcadores.',
        );
    }

    public function test_avisa_cuando_se_definio_por_penaltis(): void
    {
        [$t] = $this->torneoConTabla(4);
        $this->armar($t, 4);
        $this->jugar($this->llave($t, Partido::FASE_SEMIFINAL, 1), 2, 2, [4, 3]);

        $this->assertStringContainsString('se definio por penaltis', $this->portada($t));
    }

    public function test_avisa_cuando_la_llave_espera_equipos(): void
    {
        [$t] = $this->torneoConTabla(4);
        $this->armar($t, 4);

        $this->assertStringContainsString(
            'esperando a los dos equipos',
            $this->portada($t),
            'La final existe pero todavia no se sabe quien la juega.',
        );
    }

    public function test_avisa_cuando_es_ida_y_vuelta(): void
    {
        [$t] = $this->torneoConTabla(4);
        $this->armar($t, 4, idaYVuelta: true);

        $this->assertStringContainsString('global de ida y vuelta', $this->portada($t));
    }

    public function test_anuncia_al_campeon_cuando_se_juega_la_final(): void
    {
        [$t] = $this->torneoConTabla(4);
        $this->armar($t, 4);
        $this->jugar($this->llave($t, Partido::FASE_SEMIFINAL, 1), 2, 0);
        $this->jugar($this->llave($t, Partido::FASE_SEMIFINAL, 2), 2, 0);
        $final = $this->llave($t, Partido::FASE_FINAL, 1)->fresh();
        $this->jugar($final, 1, 0);

        $html = $this->portada($t);
        $this->assertStringContainsString('Campeon:', $html);
        $this->assertStringContainsString($final->fresh()->equipoA->nombre, $html);
    }

    public function test_sin_final_jugada_no_hay_campeon(): void
    {
        [$t] = $this->torneoConTabla(4);
        $this->armar($t, 4);
        $this->jugar($this->llave($t, Partido::FASE_SEMIFINAL, 1), 2, 0);

        $this->assertStringNotContainsString(
            'Campeon:',
            $this->portada($t),
            'Anunciar un campeon antes de la final seria inventarselo.',
        );
    }

    // ================= NO SE MEZCLAN LOS TORNEOS =================

    public function test_cada_torneo_muestra_solo_su_cuadro(): void
    {
        [$uno] = $this->torneoConTabla(4);
        [$otro, $equiposOtro] = $this->torneoConTabla(4);
        $this->armar($uno, 4);

        $html = $this->portada($otro);

        $this->assertStringNotContainsString(
            'cuadro-publico',
            $html,
            'El otro torneo no tiene cuadro, aunque este si.',
        );
        $this->assertStringContainsString($equiposOtro[0]->nombre, $html);
    }

    public function test_el_cuadro_se_ve_sin_iniciar_sesion(): void
    {
        [$t] = $this->torneoConTabla(4);
        $this->armar($t, 4);

        auth()->logout();

        $this->assertStringContainsString(
            'Fase final',
            $this->get(route('home', ['torneo_id' => $t->id]))->assertOk()->getContent(),
            'Es la pagina publica: se ve sin cuenta.',
        );
    }

    public function test_una_llave_sin_jugar_no_muestra_un_cero(): void
    {
        [$t] = $this->torneoConTabla(4);
        $this->armar($t, 4);

        $html = $this->portada($t);

        // Las semifinales tienen sus dos equipos pero no se han jugado.
        $this->assertDoesNotMatchRegularExpression(
            '#<span class="goles">0</span>#',
            $html,
            'Un cero pareceria un empate, y lo que pasa es que no se ha jugado.',
        );
        $this->assertMatchesRegularExpression(
            '#<span class="goles"></span>#',
            $html,
            'Va en blanco hasta que haya marcador.',
        );
    }

    public function test_jugada_la_llave_si_aparecen_los_goles(): void
    {
        [$t] = $this->torneoConTabla(4);
        $this->armar($t, 4);
        $this->jugar($this->llave($t, Partido::FASE_SEMIFINAL, 1), 3, 1);

        $html = $this->portada($t);
        $this->assertStringContainsString('<span class="goles">3</span>', $html);
        $this->assertStringContainsString('<span class="goles">1</span>', $html);
    }

    // ================= EL TERCER PUESTO SE DIBUJA IGUAL =================

    public function test_el_tercer_puesto_tambien_avisa_de_los_penaltis(): void
    {
        [$t] = $this->torneoConTabla(4);
        $this->armar($t, 4);
        $this->jugar($this->llave($t, Partido::FASE_SEMIFINAL, 1), 3, 1);
        $this->jugar($this->llave($t, Partido::FASE_SEMIFINAL, 2), 2, 0);
        $this->jugar($this->llave($t, Partido::FASE_TERCER_PUESTO, 1), 1, 1, [5, 4]);

        $this->assertStringContainsString(
            'se definio por penaltis',
            $this->bloqueTercero($this->portada($t)),
            'El tercer puesto lleva las mismas notas que cualquier otro cruce.',
        );
    }

    public function test_el_tercer_puesto_tambien_marca_al_que_gano(): void
    {
        [$t] = $this->torneoConTabla(4);
        $this->armar($t, 4);
        $this->jugar($this->llave($t, Partido::FASE_SEMIFINAL, 1), 3, 1);
        $this->jugar($this->llave($t, Partido::FASE_SEMIFINAL, 2), 2, 0);
        $tercero = $this->llave($t, Partido::FASE_TERCER_PUESTO, 1);
        $this->jugar($tercero, 2, 0);

        $bloque = $this->bloqueTercero($this->portada($t));

        $this->assertStringContainsString('class="lado paso"', $bloque);
        $this->assertStringContainsString('class="lado queda"', $bloque);
    }

    public function test_el_tercer_puesto_sin_jugar_no_muestra_un_cero(): void
    {
        [$t] = $this->torneoConTabla(4);
        $this->armar($t, 4);
        $this->jugar($this->llave($t, Partido::FASE_SEMIFINAL, 1), 3, 1);
        $this->jugar($this->llave($t, Partido::FASE_SEMIFINAL, 2), 2, 0);

        $bloque = $this->bloqueTercero($this->portada($t));

        $this->assertStringNotContainsString('<span class="goles">0</span>', $bloque);
    }

    public function test_el_tercer_puesto_avisa_que_espera_equipos(): void
    {
        [$t] = $this->torneoConTabla(4);
        $this->armar($t, 4);

        $this->assertStringContainsString(
            'esperando a los dos equipos',
            $this->bloqueTercero($this->portada($t)),
            'Sin semifinales jugadas, nadie llego al tercer puesto.',
        );
    }
}
