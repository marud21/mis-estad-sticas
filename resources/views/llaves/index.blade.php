@extends('layouts.app')

@section('title', 'Cuadro del torneo')

@section('content')
    <x-breadcrumbs :items="['Torneos' => route('torneos.index'), $torneo->nombre => null, 'Cuadro' => null]" />

    <div class="card">
        <div class="card-header">
            <h1 style="margin:0;">Cuadro &mdash; {{ $torneo->nombre }}</h1>
            @if ($cuadro->isNotEmpty())
                <form action="{{ route('torneos.llaves.destroy', $torneo) }}" method="POST"
                      onsubmit="return confirm('¿Borrar el cuadro? Se eliminan tambien los partidos de las eliminatorias que ya esten programados. La tabla del todos contra todos no se toca.');">
                    @csrf
                    @method('DELETE')
                    <button class="btn btn-sm btn-danger" type="submit">Borrar el cuadro</button>
                </form>
            @endif
        </div>

        @php($sueltos = $sueltos ?? collect())

        @if ($sueltos->isNotEmpty())
            {{-- Partidos de eliminatoria que existen pero no estan en el
                 cuadro: se juegan, tienen resultado, y aun asi la vista
                 publica no los muestra porque el cuadro se dibuja desde
                 los cruces. --}}
            <div class="alert alert-error" style="margin-bottom:16px;">
                <strong>Hay {{ $sueltos->count() }} partido(s) de eliminatoria fuera del cuadro.</strong>
                Estan programados, pero no salen en la vista publica porque todavia no
                tienen cruce.
                <ul style="margin:8px 0 10px 18px; font-size:13px;">
                    @foreach ($sueltos as $suelto)
                        <li>
                            {{ \App\Models\Partido::FASES[$suelto->fase_tipo] ?? $suelto->fase_tipo }}:
                            {{ $suelto->equipoLocal->nombre ?? '-' }}
                            <strong>{{ $suelto->marcador_con_penales }}</strong>
                            {{ $suelto->equipoVisitante->nombre ?? '-' }}
                            <span style="color:#666;">({{ $suelto->fecha_hora->format('d/m/Y') }})</span>
                        </li>
                    @endforeach
                </ul>
                <form action="{{ route('torneos.llaves.reconstruir', $torneo) }}" method="POST"
                      onsubmit="return confirm('Se van a meter estos partidos al cuadro, respetando quien se enfrento de verdad. No se borra ningun partido ni ningun resultado. Continuar?');">
                    @csrf
                    <button class="btn btn-sm" type="submit">Meterlos al cuadro</button>
                </form>
                <p style="font-size:12px; color:#666; margin:8px 0 0;">
                    No se borra ningun partido ni ningun resultado: solo se crean o se
                    completan los cruces que faltan, y cada cruce queda colgado de los
                    equipos que de verdad se enfrentaron.
                </p>
            </div>
        @endif

        @if ($cuadro->isEmpty())
            <p style="color:#666; font-size:14px;">
                Este torneo todavia no tiene cuadro. Cuando termine el todos contra todos,
                elige cuantos equipos clasifican y el sistema te propone los cruces segun la tabla.
                Podras cambiarlos antes de confirmar.
            </p>

            @if (empty($formatos))
                <div class="alert alert-error">
                    El torneo no tiene equipos activos suficientes para armar ningun cuadro.
                </div>
            @else
                <div class="formatos">
                    @foreach ($formatos as $clasifican => $nombre)
                        <div class="formato">
                            <h3>{{ $nombre }}</h3>
                            <div class="formato-acciones">
                                <a class="btn btn-sm" href="{{ route('torneos.llaves.proponer', [$torneo, 'clasifican' => $clasifican]) }}">
                                    A un partido
                                </a>
                                <a class="btn btn-sm btn-secondary" href="{{ route('torneos.llaves.proponer', [$torneo, 'clasifican' => $clasifican, 'ida_y_vuelta' => 1]) }}">
                                    Ida y vuelta
                                </a>
                            </div>
                        </div>
                    @endforeach
                </div>

                <p style="font-size:12px; color:#666; margin-top:14px;">
                    A ida y vuelta, el que pasa se decide por el global de los dos partidos;
                    si queda empatado, por penaltis en el segundo. El tercer puesto siempre
                    se juega a un partido.
                </p>
            @endif
        @else
            @foreach ($cuadro as $fase => $llaves)
                <h2 style="margin-top:22px;">{{ \App\Models\Partido::FASES[$fase] ?? $fase }}</h2>

                @foreach ($llaves as $llave)
                    @php($ganador = $llave->ganador_id)
                    <div class="llave {{ $llave->falta_definir ? 'llave-pendiente' : '' }}">
                        <div class="llave-cabeza">
                            <span class="llave-numero">{{ $llave->orden }}</span>
                            <span class="llave-equipos">
                                <strong class="{{ $ganador && $ganador === $llave->equipo_a_id ? 'paso' : '' }}">
                                    {{ $llave->equipoA->nombre ?? 'Por definir' }}
                                </strong>
                                <span class="llave-vs">vs</span>
                                <strong class="{{ $ganador && $ganador === $llave->equipo_b_id ? 'paso' : '' }}">
                                    {{ $llave->equipoB->nombre ?? 'Por definir' }}
                                </strong>
                            </span>
                            <span class="llave-global">{{ $llave->global_etiqueta }}</span>
                            @if ($llave->ida_y_vuelta)
                                <span class="llave-marca">ida y vuelta</span>
                            @endif
                        </div>

                        @if ($llave->falta_definir)
                            <div class="llave-aviso">
                                El cruce quedo empatado y faltan los penaltis: sin eso no se sabe quien sigue.
                            </div>
                        @endif

                        <div class="llave-partidos">
                            @forelse ($llave->partidos as $partido)
                                <div class="llave-partido">
                                    <span>{{ $partido->fecha_hora->format('d/m/Y H:i') }}</span>
                                    <span>{{ $partido->equipoLocal->nombre ?? '-' }}
                                        <strong>{{ $partido->marcador_con_penales }}</strong>
                                        {{ $partido->equipoVisitante->nombre ?? '-' }}</span>
                                    <a class="btn btn-sm" href="{{ route('partidos.registro', $partido) }}">
                                        {{ $partido->tiene_resultado ? 'Ver/corregir' : 'Registrar' }}
                                    </a>
                                </div>
                            @empty
                                <div class="llave-partido llave-sin-partido">
                                    @if ($llave->tiene_los_dos)
                                        <span>Sin programar.</span>
                                        <a class="btn btn-sm" href="{{ route('partidos.create', ['torneo_id' => $torneo->id, 'llave_id' => $llave->id]) }}">
                                            Programar partido
                                        </a>
                                    @else
                                        <span>Esperando a que se definan los dos equipos.</span>
                                    @endif
                                </div>
                            @endforelse

                            @if ($llave->ida_y_vuelta && $llave->tiene_los_dos && $llave->partidos->count() === 1)
                                <div class="llave-partido llave-sin-partido">
                                    <span>Falta el partido de vuelta.</span>
                                    <a class="btn btn-sm" href="{{ route('partidos.create', ['torneo_id' => $torneo->id, 'llave_id' => $llave->id]) }}">
                                        Programar la vuelta
                                    </a>
                                </div>
                            @endif
                        </div>
                    </div>
                @endforeach
            @endforeach
        @endif
    </div>

    <style>
        .formatos { display: grid; grid-template-columns: repeat(auto-fit, minmax(260px, 1fr)); gap: 12px; }
        .formato {
            padding: 14px 16px;
            border: 1px solid var(--gris-borde);
            border-radius: 6px;
            background: var(--gris-claro);
        }
        .formato h3 { margin: 0 0 10px; font-size: 15px; }
        .formato-acciones { display: flex; gap: 8px; flex-wrap: wrap; }

        .llave {
            border: 1px solid var(--gris-borde);
            border-left: 3px solid var(--marca);
            border-radius: 6px;
            margin-bottom: 10px;
            background: var(--blanco);
        }
        .llave-pendiente { border-left-color: var(--rojo); }
        .llave-cabeza {
            display: flex;
            align-items: center;
            gap: 10px;
            flex-wrap: wrap;
            padding: 10px 12px;
            background: var(--gris-claro);
        }
        .llave-numero {
            flex: none;
            width: 24px; height: 24px;
            display: flex; align-items: center; justify-content: center;
            background: var(--marca);
            color: var(--blanco);
            border-radius: 50%;
            font-size: 12px;
            font-weight: 700;
        }
        .llave-equipos { flex: 1 1 280px; font-size: 14px; }
        .llave-vs { color: #888; margin: 0 6px; }
        .llave-equipos .paso { color: var(--marca); }
        .llave-equipos .paso::after { content: ' ✔'; }
        .llave-global { font-weight: 700; color: var(--marca-oscura); white-space: nowrap; }
        .llave-marca {
            font-size: 11px;
            background: var(--acento);
            color: #3a3700;
            border-radius: 3px;
            padding: 1px 6px;
            white-space: nowrap;
        }
        .llave-aviso {
            padding: 8px 12px;
            font-size: 13px;
            color: var(--rojo);
            border-top: 1px solid var(--gris-borde);
        }
        .llave-partidos { padding: 4px 12px 10px; }
        .llave-partido {
            display: flex;
            align-items: center;
            gap: 10px;
            flex-wrap: wrap;
            padding: 8px 0;
            font-size: 13px;
            border-top: 1px solid var(--gris-borde);
        }
        .llave-partido span:nth-child(2) { flex: 1 1 240px; }
        .llave-sin-partido { color: #777; }

        @media (max-width: 560px) {
            .llave-cabeza { flex-direction: column; align-items: flex-start; }
            .llave-partido { flex-direction: column; align-items: flex-start; }
        }
    </style>
@endsection
