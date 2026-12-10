{{--
    Un cruce del cuadro, para el publico.

    Esta aparte porque lo dibujan dos sitios: las rondas del camino a la
    final y el tercer puesto. Cuando estaban escritos dos veces, el
    tercer puesto se quedo sin las notas de penaltis y de ida y vuelta,
    y nadie lo noto hasta mirar la pantalla.

    Recibe: $llave
--}}
@php($ganador = $llave->ganador_id)
<div class="llave-publica">
    @foreach ([[\App\Models\Llave::PUESTO_A, $llave->equipoA, $llave->equipo_a_id], [\App\Models\Llave::PUESTO_B, $llave->equipoB, $llave->equipo_b_id]] as [$puesto, $equipo, $equipoId])
        <div class="lado {{ $ganador && $ganador === $equipoId ? 'paso' : ($ganador ? 'queda' : '') }}">
            <span class="nombre">{{ $equipo->nombre ?? 'Por definir' }}</span>
            <span class="goles">{{ $llave->golesDe($puesto) }}</span>
        </div>
    @endforeach

    @if ($llave->ida_y_vuelta)
        <div class="nota">global de ida y vuelta</div>
    @endif
    @if ($llave->se_definio_por_penales)
        <div class="nota">se definio por penaltis</div>
    @endif
    @if (! $llave->tiene_los_dos)
        <div class="nota">esperando a los dos equipos</div>
    @endif
</div>
