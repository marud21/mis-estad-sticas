@php($esJugado = old('estado', $partido->estado ?? \App\Models\Partido::ESTADO_PROGRAMADO) === \App\Models\Partido::ESTADO_JUGADO)
@php($llave = $llave ?? ($partido->llave ?? null))

@if ($llave)
    {{-- Se llego desde el cuadro: el torneo, la fase y los dos equipos ya
         estan decididos ahi, asi que van fijos. Volver a elegirlos solo
         seria una forma de equivocarse. --}}
    <div class="alert">
        <strong>{{ $llave->fase_etiqueta }} {{ $llave->orden }}</strong> del cuadro de
        {{ $llave->torneo->nombre }}:
        <strong>{{ $llave->equipoA->nombre ?? 'por definir' }}</strong> vs
        <strong>{{ $llave->equipoB->nombre ?? 'por definir' }}</strong>.
        Solo falta la fecha, la cancha y el arbitro.
    </div>
    <input type="hidden" name="llave_id" value="{{ $llave->id }}">
    <input type="hidden" name="torneo_id" value="{{ $llave->torneo_id }}">
    <input type="hidden" name="fase_tipo" value="{{ $llave->fase_tipo }}" id="campo-fase">
    <input type="hidden" name="equipo_local_id" value="{{ $llave->equipo_a_id }}">
    <input type="hidden" name="equipo_visitante_id" value="{{ $llave->equipo_b_id }}">
@endif

<div class="grid-2">
    @unless ($llave)
    <div>
        <label>Torneo</label>
        <select name="torneo_id" id="campo-torneo" required>
            @foreach ($torneos as $t)
                <option value="{{ $t->id }}" @selected(old('torneo_id', $partido->torneo_id ?? ($torneo->id ?? null)) == $t->id)>{{ $t->nombre }}</option>
            @endforeach
        </select>
        <p style="font-size:12px; color:#666; margin-top:-10px;">
            Solo se pueden enfrentar equipos inscritos en este torneo. Si falta alguno, asignale el torneo desde su ficha de equipo.
        </p>
    </div>
    <div>
        <label>Fase</label>
        <select name="fase_tipo" id="campo-fase" required onchange="alternarMarcador()">
            @foreach (\App\Models\Partido::FASES as $valor => $etiqueta)
                <option value="{{ $valor }}" @selected(old('fase_tipo', $partido->fase_tipo ?? \App\Models\Partido::FASE_GRUPOS) === $valor)>{{ $etiqueta }}</option>
            @endforeach
        </select>
        <p style="font-size:12px; color:#666; margin-top:-10px;">
            Solo el <strong>todos contra todos</strong> cuenta para la tabla de posiciones.
            En las fases eliminatorias no se reparten puntos: se pasa o se queda.
        </p>
        <p id="aviso-cuadro" class="oculto" style="font-size:12px; color:var(--marca-oscura); margin-top:-6px;">
            Al guardar, este partido entra solo al cuadro del torneo y se ve en la portada.
            Si los dos equipos vienen de ganar una ronda anterior, el cuadro se cuelga de
            esos cruces: manda lo que programes aqui, no la plantilla del formato.
        </p>
    </div>
    <div>
        <label>Jornada (opcional)</label>
        <input type="text" name="fase" maxlength="50" placeholder="Jornada 3, Ida, Vuelta..." value="{{ old('fase', $partido->fase ?? '') }}">
        <p style="font-size:12px; color:#666; margin-top:-10px;">
            Es solo una etiqueta para reconocerlo en los listados.
        </p>
    </div>
    <div>
        <label>Equipo local</label>
        <select name="equipo_local_id" required>
            <option value="">-- Selecciona --</option>
            @foreach ($equipos as $e)
                <option value="{{ $e->id }}" @selected(old('equipo_local_id', $partido->equipo_local_id ?? null) == $e->id)>{{ $e->nombre }}</option>
            @endforeach
        </select>
    </div>
    <div>
        <label>Equipo visitante</label>
        <select name="equipo_visitante_id" required>
            <option value="">-- Selecciona --</option>
            @foreach ($equipos as $e)
                <option value="{{ $e->id }}" @selected(old('equipo_visitante_id', $partido->equipo_visitante_id ?? null) == $e->id)>{{ $e->nombre }}</option>
            @endforeach
        </select>
    </div>
    @endunless
    <div>
        <label>Fecha y hora</label>
        <input type="datetime-local" name="fecha_hora" required
               value="{{ old('fecha_hora', optional($partido->fecha_hora ?? null)->format('Y-m-d\TH:i') ?? date('Y-m-d\TH:i')) }}">
    </div>
    <div>
        <label>Lugar (opcional)</label>
        <input type="text" name="lugar" maxlength="150" placeholder="Cancha principal" value="{{ old('lugar', $partido->lugar ?? '') }}">
    </div>
    <div>
        <label>Arbitro (opcional)</label>
        <input type="text" name="arbitro" maxlength="150" value="{{ old('arbitro', $partido->arbitro ?? '') }}">
        <p style="font-size:12px; color:#666; margin-top:-10px;">
            Se imprime en la planilla de juego. Si lo dejas vacio, queda el espacio en blanco para llenarlo a mano.
        </p>
    </div>
    <div>
        <label>Estado</label>
        <select name="estado" id="campo-estado" required onchange="alternarMarcador()">
            @foreach (\App\Models\Partido::ESTADOS as $valor => $etiqueta)
                <option value="{{ $valor }}" @selected(old('estado', $partido->estado ?? \App\Models\Partido::ESTADO_PROGRAMADO) === $valor)>{{ $etiqueta }}</option>
            @endforeach
        </select>
        <p style="font-size:12px; color:#666; margin-top:-10px;">
            Solo los partidos marcados como "Jugado" con marcador cargado cuentan para la tabla de posiciones.
        </p>
    </div>
    <div id="bloque-marcador" class="{{ $esJugado ? '' : 'oculto' }}">
        <label>Marcador (local - visitante)</label>
        <div style="display:flex; gap:8px; align-items:center;">
            <input type="number" name="goles_local" min="0" max="255" style="margin-bottom:0;"
                   value="{{ old('goles_local', $partido->goles_local ?? '') }}">
            <span style="font-weight:700;">-</span>
            <input type="number" name="goles_visitante" min="0" max="255" style="margin-bottom:0;"
                   value="{{ old('goles_visitante', $partido->goles_visitante ?? '') }}">
        </div>
    </div>
    {{-- Los penaltis solo tienen sentido en una llave empatada. Se
         muestran en cuanto la fase es eliminatoria y el partido se marca
         como jugado; si termino con ganador, se dejan vacios. --}}
    <div id="bloque-penales" class="oculto">
        <label>Penaltis (solo si la llave quedo empatada)</label>
        <div style="display:flex; gap:8px; align-items:center;">
            <input type="number" name="penales_local" min="0" max="99" style="margin-bottom:0;"
                   value="{{ old('penales_local', $partido->penales_local ?? '') }}">
            <span style="font-weight:700;">-</span>
            <input type="number" name="penales_visitante" min="0" max="99" style="margin-bottom:0;"
                   value="{{ old('penales_visitante', $partido->penales_visitante ?? '') }}">
        </div>
        <p style="font-size:12px; color:#666; margin-top:6px;">
            Si el partido termino empatado hay que cargarlos: es lo que define que equipo paso.
        </p>
    </div>
    <div style="grid-column: 1 / -1;">
        <label>Observaciones (opcional)</label>
        <textarea name="observaciones" rows="2" maxlength="1000">{{ old('observaciones', $partido->observaciones ?? '') }}</textarea>
    </div>
</div>

@if ($errors->any())
    <div class="alert alert-error">
        @foreach ($errors->all() as $error)
            <div>{{ $error }}</div>
        @endforeach
    </div>
@endif

<style>
    .oculto { display: none; }
</style>
<script>
    // El marcador solo tiene sentido si el partido ya se jugo, y los
    // penaltis solo en una eliminatoria ya jugada.
    function alternarMarcador() {
        // Se leen con cuidado: al llegar desde el cuadro, la fase viene en un
        // campo oculto y antes este script se caia buscando el desplegable,
        // asi que el bloque de penaltis no llegaba a mostrarse nunca.
        const campoEstado = document.getElementById('campo-estado');
        const campoFase = document.getElementById('campo-fase');

        if (!campoEstado || !campoFase) {
            return;
        }

        const jugado = campoEstado.value === '{{ \App\Models\Partido::ESTADO_JUGADO }}';
        const eliminatoria = campoFase.value !== '{{ \App\Models\Partido::FASE_GRUPOS }}';

        document.getElementById('bloque-marcador').classList.toggle('oculto', !jugado);
        document.getElementById('bloque-penales').classList.toggle('oculto', !(jugado && eliminatoria));

        // Al elegir una fase final conviene decir que el partido entra
        // solo al cuadro: antes habia que ir a armarlo aparte.
        const avisoCuadro = document.getElementById('aviso-cuadro');
        if (avisoCuadro) {
            avisoCuadro.classList.toggle('oculto', !eliminatoria);
        }
    }
    alternarMarcador();

    @if (($recargarAlCambiarTorneo ?? false))
        // Al programar un partido, cambiar de torneo recarga la pantalla para
        // traer los equipos inscritos en ese torneo.
        document.getElementById('campo-torneo').addEventListener('change', function () {
            window.location = '{{ route('partidos.create') }}?torneo_id=' + this.value;
        });
    @endif
</script>
