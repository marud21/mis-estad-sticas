<?php

namespace App\Services;

use App\Models\Partido;
use Illuminate\Support\Facades\DB;

class PartidoService
{
    public function __construct(private readonly LlaveService $llaves) {}

    public function crear(array $datos): Partido
    {
        return DB::transaction(function () use ($datos) {
            $partido = Partido::create($this->conMarcadorCoherente($datos));

            $this->acomodarEnElCuadro($partido, $datos);

            return $partido->refresh();
        });
    }

    public function actualizar(Partido $partido, array $datos): Partido
    {
        return DB::transaction(function () use ($partido, $datos) {
            $anterior = $partido->llave_id;

            $partido->update($this->conMarcadorCoherente($datos));

            $this->acomodarEnElCuadro($partido, $datos, $anterior);

            return $partido->refresh();
        });
    }

    public function eliminar(Partido $partido): void
    {
        DB::transaction(function () use ($partido) {
            $this->llaves->desvincularPartido($partido);

            $partido->delete();
        });
    }

    /**
     * Pone el partido en el cuadro del torneo, o lo saca de ahi si dejo
     * de ser una eliminatoria.
     *
     * Programar una fase final desde Partidos tiene que bastar para que
     * se vea en la portada. Antes no bastaba: el partido quedaba con su
     * fase puesta pero sin cruce, y como el cuadro publico se dibuja
     * desde los cruces, no aparecia hasta entrar a Torneos > Cuadro y
     * armarlo otra vez; armarlo otra vez borraba los partidos que ya
     * colgaban del cuadro anterior.
     */
    private function acomodarEnElCuadro(Partido $partido, array $datos, ?int $anterior = null): void
    {
        /*
         * Si se llego desde el cuadro, el cruce ya viene decidido ahi y
         * manda: quien programa desde esa pantalla esta diciendo
         * exactamente a que llave pertenece el partido.
         */
        if (! empty($datos['llave_id'])) {
            if ($anterior !== null && $anterior !== (int) $datos['llave_id']) {
                $this->llaves->retirarSiQuedoSuelta($anterior);
            }

            return;
        }

        if ($partido->fase_tipo === Partido::FASE_GRUPOS) {
            $this->llaves->desvincularPartido($partido);

            return;
        }

        $this->llaves->vincularPartido($partido);

        // Si el partido cambio de cruce (le corrigieron los equipos o la
        // fase), el de antes puede haber quedado sin nada que sostener.
        if ($anterior !== null && $anterior !== (int) $partido->refresh()->llave_id) {
            $this->llaves->retirarSiQuedoSuelta($anterior);
        }
    }

    /**
     * Solo un partido jugado conserva marcador: si pasa a aplazado,
     * suspendido o cancelado se limpian los goles para no dejar un
     * resultado fantasma contando en la tabla de posiciones.
     */
    private function conMarcadorCoherente(array $datos): array
    {
        if (($datos['estado'] ?? null) !== Partido::ESTADO_JUGADO) {
            $datos['goles_local'] = null;
            $datos['goles_visitante'] = null;
        }

        return $datos;
    }
}
