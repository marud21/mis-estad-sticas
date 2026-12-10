<?php

namespace App\Http\Controllers;

use App\Models\CarruselImagen;
use App\Models\Noticia;
use App\Models\Torneo;
use App\Services\CumpleanosService;
use App\Services\EstadisticasTorneoService;
use App\Services\LlaveService;
use Illuminate\Http\Request;

class EstadisticasPublicasController extends Controller
{
    public function __construct(
        private readonly EstadisticasTorneoService $estadisticas,
        private readonly CumpleanosService $cumpleanos,
        private readonly LlaveService $llaves,
    ) {
    }

    /** La portada publica: lo primero que se ve son las estadisticas. */
    public function index(Request $request)
    {
        $torneos = Torneo::orderByDesc('fecha_inicio')->orderByDesc('id')->get();

        // Solo se acepta un torneo existente: por defecto, el mas reciente.
        $torneo = $torneos->firstWhere('id', $request->integer('torneo_id')) ?? $torneos->first();

        // El saludo de cumpleaños no depende del torneo: se muestra igual
        // aunque todavia no haya ninguno publicado.
        $cumpleaneros = $this->cumpleanos->deHoy();

        // El carrusel no depende del torneo: se muestra siempre que haya
        // alguna imagen publicada.
        $carrusel = CarruselImagen::visibles()->get();

        // La noticia que salta al entrar. Puede venir vacia: si no hay
        // ninguna marcada para la ventana, o la marcada ya es vieja,
        // simplemente no salta nada.
        $noticiaDestacada = Noticia::paraLaVentana();

        if (! $torneo) {
            return view('home', [
                'torneos' => $torneos,
                'torneo' => null,
                'cumpleaneros' => $cumpleaneros,
                'carrusel' => $carrusel,
                'noticiaDestacada' => $noticiaDestacada,
                'cuadro' => ['rondas' => [], 'tercerPuesto' => null, 'final' => null],
                'mejoresPorCategoria' => collect(),
                'programacionPorCategoria' => collect(),
                'posicionesPorCategoria' => collect(),
                'goleadoresPorCategoria' => collect(),
                'sancionados' => collect(),
                'tarjetas' => collect(),
                'vallaPorCategoria' => collect(),
                'resultadosPorCategoria' => collect(),
            ]);
        }

        return view('home', [
            'torneos' => $torneos,
            'torneo' => $torneo,
            'cumpleaneros' => $cumpleaneros,
            'carrusel' => $carrusel,
            'noticiaDestacada' => $noticiaDestacada,
            // El cuadro del mata x mata. Viene vacio mientras el torneo
            // siga en el todos contra todos, y entonces no se dibuja.
            'cuadro' => $this->llaves->cuadroAlineado($torneo),
            'mejoresPorCategoria' => $this->estadisticas->mejoresPorCategoria($torneo),
            'programacionPorCategoria' => $this->estadisticas->programacionPorCategoria($torneo),
            'posicionesPorCategoria' => $this->estadisticas->posicionesPorCategoria($torneo),
            'goleadoresPorCategoria' => $this->estadisticas->goleadoresPorCategoria($torneo),
            'sancionados' => $this->estadisticas->sancionados($torneo),
            'tarjetas' => $this->estadisticas->tarjetas($torneo),
            'vallaPorCategoria' => $this->estadisticas->vallaPorCategoria($torneo),
            'resultadosPorCategoria' => $this->estadisticas->resultadosPorCategoria($torneo),
        ]);
    }
}
