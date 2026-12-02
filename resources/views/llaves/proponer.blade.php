@extends('layouts.app')

@section('title', 'Armar el cuadro')

@section('content')
    <x-breadcrumbs :items="['Torneos' => route('torneos.index'), $torneo->nombre => null, 'Armar el cuadro' => null]" />

    <div class="card">
        <h1>Armar el cuadro &mdash; {{ $torneo->nombre }}</h1>
        <p style="color:#666; font-size:14px; margin-top:-8px;">
            <strong>{{ $formato['nombre'] }}</strong>
            @if ($idaYVuelta) &middot; a ida y vuelta @else &middot; a un partido @endif
        </p>

        <div class="alert">
            Esto es una <strong>propuesta</strong>: los cruces vienen armados por posicion en la tabla,
            pero puedes cambiar cualquiera antes de confirmar. Los puestos que dicen
            &laquo;Gana...&raquo; los llena solo el sistema cuando se juegue esa llave.
            <br>
            Armar el cuadro <strong>no crea los partidos</strong>: los programas despues, uno por uno,
            con su fecha y su cancha.
        </div>

        @if ($errors->any())
            <div class="alert alert-error">
                @foreach ($errors->all() as $error)
                    <div>{{ $error }}</div>
                @endforeach
            </div>
        @endif

        <form action="{{ route('torneos.llaves.store', $torneo) }}" method="POST">
            @csrf
            <input type="hidden" name="clasifican" value="{{ $clasifican }}">
            <input type="hidden" name="ida_y_vuelta" value="{{ $idaYVuelta ? 1 : 0 }}">

            @foreach ($propuesta as $fase => $cruces)
                <h2 style="margin-top:22px;">{{ \App\Models\Partido::FASES[$fase] ?? $fase }}</h2>

                @foreach ($cruces as $cruce)
                    <div class="cruce">
                        <span class="cruce-numero">{{ $cruce['orden'] }}</span>

                        @foreach (['a', 'b'] as $puesto)
                            @php($valor = $cruce[$puesto])
                            <div class="cruce-lado">
                                @if ($valor === null)
                                    {{-- Lo llena el ganador o el perdedor de otra llave. --}}
                                    <div class="cruce-pendiente">{{ $cruce[$puesto.'_texto'] }}</div>
                                @else
                                    <select name="equipos[{{ $fase }}][{{ $cruce['orden'] }}][{{ $puesto }}]">
                                        @foreach ($clasificados as $c)
                                            <option value="{{ $c['equipo_id'] }}" @selected($c['equipo_id'] === $valor)>
                                                {{ $c['posicion'] }}. {{ $c['nombre'] }} ({{ $c['pts'] }} pts)
                                            </option>
                                        @endforeach
                                    </select>
                                @endif
                            </div>

                            @if ($puesto === 'a')
                                <span class="cruce-vs">vs</span>
                            @endif
                        @endforeach
                    </div>
                @endforeach
            @endforeach

            <div style="margin-top:20px;">
                <button class="btn" type="submit">Confirmar el cuadro</button>
                <a class="btn btn-secondary" href="{{ route('torneos.llaves.index', $torneo) }}">Cancelar</a>
            </div>
        </form>
    </div>

    <style>
        .cruce {
            display: flex;
            align-items: center;
            gap: 10px;
            flex-wrap: wrap;
            padding: 10px 12px;
            border: 1px solid var(--gris-borde);
            border-radius: 6px;
            margin-bottom: 8px;
            background: var(--gris-claro);
        }
        .cruce-numero {
            flex: none;
            width: 26px; height: 26px;
            display: flex; align-items: center; justify-content: center;
            background: var(--marca);
            color: var(--blanco);
            border-radius: 50%;
            font-size: 12px;
            font-weight: 700;
        }
        .cruce-lado { flex: 1 1 220px; min-width: 180px; }
        .cruce-lado select { margin-bottom: 0; }
        .cruce-vs { flex: none; font-weight: 700; color: var(--marca-oscura); }
        .cruce-pendiente {
            padding: 8px 10px;
            border: 1px dashed var(--gris-borde);
            border-radius: 6px;
            background: var(--blanco);
            color: #777;
            font-size: 14px;
        }

        @media (max-width: 560px) {
            .cruce { flex-direction: column; align-items: stretch; }
            .cruce-vs { text-align: center; }
        }
    </style>
@endsection
