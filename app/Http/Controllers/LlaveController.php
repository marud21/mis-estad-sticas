<?php

namespace App\Http\Controllers;

use App\Models\Partido;
use App\Models\Torneo;
use App\Services\LlaveService;
use Illuminate\Http\Request;

/**
 * El cuadro del mata x mata de un torneo.
 *
 * Armar el cuadro no crea partidos: crea los cruces. Los partidos se
 * programan despues, uno por uno, desde el mismo cuadro, porque cada
 * uno necesita su fecha, su cancha y su arbitro y el sistema no tiene
 * de donde inventarlos.
 */
class LlaveController extends Controller
{
    public function __construct(private readonly LlaveService $llaves) {}

    public function index(Torneo $torneo)
    {
        return view('llaves.index', [
            'torneo' => $torneo,
            'cuadro' => $this->llaves->cuadro($torneo),
            'formatos' => $this->llaves->formatosPosibles($torneo),
            'clasificados' => $this->llaves->clasificados($torneo),
            'sueltos' => $this->sueltos($torneo),
        ]);
    }

    /**
     * Mete en el cuadro los partidos de eliminatoria que quedaron
     * sueltos.
     *
     * Hace falta para los torneos de antes, donde programar una fase
     * final desde Partidos no creaba el cruce y el partido quedaba sin
     * aparecer en la vista publica. No se hace solo al abrir la
     * pantalla: toca el cuadro, y tocar algo asi tiene que ser una
     * decision de quien administra y no un efecto de haber mirado.
     */
    public function reconstruir(Torneo $torneo)
    {
        $hecho = $this->llaves->reconstruirDesdePartidos($torneo);

        if ($hecho['vinculados'] === 0) {
            return redirect()
                ->route('torneos.llaves.index', $torneo)
                ->with('status', 'No habia partidos de eliminatoria sueltos: el cuadro ya estaba completo.');
        }

        $aviso = $hecho['vinculados'] === 1
            ? 'Se metio 1 partido al cuadro'
            : "Se metieron {$hecho['vinculados']} partidos al cuadro";

        if ($hecho['creadas'] > 0) {
            $aviso .= $hecho['creadas'] === 1
                ? ' y se creo 1 cruce nuevo'
                : " y se crearon {$hecho['creadas']} cruces nuevos";
        }

        return redirect()
            ->route('torneos.llaves.index', $torneo)
            ->with('status', $aviso.'. Los cruces quedaron colgados de quien de verdad se enfrento.');
    }

    /** Partidos de eliminatoria del torneo que todavia no estan en el cuadro. */
    private function sueltos(Torneo $torneo)
    {
        return Partido::where('torneo_id', $torneo->id)
            ->eliminatorias()
            ->whereNull('llave_id')
            ->whereNotNull('equipo_local_id')
            ->whereNotNull('equipo_visitante_id')
            ->with(['equipoLocal', 'equipoVisitante'])
            ->orderBy('fecha_hora')
            ->get();
    }

    /**
     * La propuesta de cruces para un formato. Todavia no guarda nada:
     * se muestra para que quien administra la revise y la cambie si en
     * su torneo los cruces se arman de otra forma.
     */
    public function proponer(Request $request, Torneo $torneo)
    {
        $clasifican = (int) $request->integer('clasifican');

        /*
         * Sin formato, o con uno que no existe, se devuelve a elegir en
         * vez de responder "no existe": quien llega aqui esta armando un
         * cuadro, y una pantalla de error no le dice que hacer.
         */
        if (! array_key_exists($clasifican, LlaveService::FORMATOS)) {
            return redirect()
                ->route('torneos.llaves.index', $torneo)
                ->with('status', 'Elige cuantos equipos clasifican para ver la propuesta de cruces.');
        }

        return view('llaves.proponer', [
            'torneo' => $torneo,
            'clasifican' => $clasifican,
            'formato' => LlaveService::FORMATOS[$clasifican],
            'propuesta' => $this->llaves->proponer($torneo, $clasifican),
            'clasificados' => $this->llaves->clasificados($torneo),
            'idaYVuelta' => $request->boolean('ida_y_vuelta'),
        ]);
    }

    public function store(Request $request, Torneo $torneo)
    {
        $datos = $request->validate([
            'clasifican' => ['required', 'integer', 'in:'.implode(',', array_keys(LlaveService::FORMATOS))],
            'ida_y_vuelta' => ['sometimes', 'boolean'],
            'equipos' => ['sometimes', 'array'],
        ]);

        $this->llaves->crear(
            $torneo,
            (int) $datos['clasifican'],
            $request->input('equipos', []),
            $request->boolean('ida_y_vuelta'),
        );

        return redirect()
            ->route('torneos.llaves.index', $torneo)
            ->with('status', 'Cuadro armado. Ahora programa los partidos de la primera ronda.');
    }

    public function destroy(Torneo $torneo)
    {
        $this->llaves->eliminar($torneo);

        return redirect()
            ->route('torneos.llaves.index', $torneo)
            ->with('status', 'Se borro el cuadro y los partidos que colgaban de el. La tabla del todos contra todos no se toco.');
    }
}
