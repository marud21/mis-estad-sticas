{{--
    El cuadro del mata x mata, para el publico.

    Solo aparece cuando el torneo ya tiene cuadro armado; mientras siga
    en el todos contra todos no se dibuja nada.

    Las rondas van en columnas de izquierda a derecha, en el orden en
    que se juegan, y cada cruce queda a la altura del punto medio de los
    dos que lo alimentan: por eso la semifinal cae entre sus dos cuartos
    y la final entre sus dos semifinales, en vez de que todas las
    columnas arranquen pegadas arriba.

    El orden de cada ronda y la forma de las lineas vienen calculados
    del cuadro de verdad, no supuestos aqui. Ver LlaveService::cuadroAlineado().

    El tercer puesto va aparte, debajo: no es una ronda mas del camino a
    la final, es un partido suelto entre los que perdieron las
    semifinales, y ponerlo en la fila rompia la lectura.
--}}
@if (! empty($cuadro['rondas']))
    @php
        $laFinal = $cuadro['final'];
        $campeon = $laFinal?->ganador_id;
    @endphp

    <div class="card cuadro-publico">
        <h2>&#127942; Fase final</h2>

        @if ($campeon)
            <p class="campeon">
                Campeon:
                <strong>{{ $campeon === $laFinal->equipo_a_id ? $laFinal->equipoA->nombre : $laFinal->equipoB->nombre }}</strong>
            </p>
        @endif

        <div class="cuadro-rondas">
            @foreach ($cuadro['rondas'] as $ronda)
                <div class="ronda une-{{ $ronda['une'] }}">
                    <h3>{{ $ronda['etiqueta'] }}</h3>

                    <div class="ronda-llaves">
                        @foreach ($ronda['llaves'] as $llave)
                            <div class="ranura">
                                @include('partials.llave-publica', ['llave' => $llave])
                            </div>
                        @endforeach
                    </div>
                </div>
            @endforeach
        </div>

        @if ($cuadro['tercerPuesto'])
            <div class="tercero">
                <h3>{{ \App\Models\Partido::FASES[\App\Models\Partido::FASE_TERCER_PUESTO] }}</h3>
                @include('partials.llave-publica', ['llave' => $cuadro['tercerPuesto']])
            </div>
        @endif
    </div>

    <style>
        .cuadro-publico .campeon {
            margin: -6px 0 14px;
            font-size: 15px;
            color: var(--marca-oscura);
        }
        .cuadro-publico .campeon strong { font-size: 17px; }

        /* Las rondas en columnas. Se deslizan de lado si no caben, que
           es lo que pasa en un telefono con un cuadro de ocho.

           --canal es el espacio entre dos columnas: ahi van las lineas,
           media por cada lado, y por eso no se usa gap. */
        .cuadro-rondas {
            --canal: 24px;
            --linea: #c6d6cb;
            display: flex;
            align-items: stretch;
            overflow-x: auto;
            padding-bottom: 6px;
        }
        .cuadro-rondas .ronda {
            flex: 1 0 190px;
            min-width: 190px;
            display: flex;
            flex-direction: column;
        }
        .cuadro-rondas .ronda + .ronda { margin-left: var(--canal); }
        .cuadro-rondas h3,
        .cuadro-publico .tercero h3 {
            margin: 0 0 8px;
            font-size: 12px;
            letter-spacing: .6px;
            text-transform: uppercase;
            color: var(--marca);
        }

        /* Rejilla y no columna flexible: 1fr en una rejilla da filas
           todas iguales y del alto de la mas alta, que es lo que hace
           que los centros caigan donde deben. Con flex, un recuadro
           mas alto que los demas (el que lleva la nota de penaltis, por
           ejemplo) se quedaba con su alto y corria los centros. */
        .ronda-llaves {
            flex: 1;
            display: grid;
            grid-auto-rows: 1fr;
        }

        /* Cada cruce ocupa la misma franja de alto y va centrado en
           ella. Asi una semifinal cae exactamente a la mitad de los dos
           cuartos que la alimentan, sin importar cuanto mida cada
           recuadro: con cuatro franjas los centros quedan en 1/8, 3/8,
           5/8 y 7/8, y con dos en 1/4 y 3/4, que son justo los puntos
           medios de las de al lado. */
        .ranura {
            display: flex;
            align-items: center;
            position: relative;
            padding: 5px 0;
        }
        .ranura > .llave-publica { width: 100%; }

        /* ---- Las lineas que unen las columnas ----

           Cada una se dibuja con los bordes de un rectangulo invisible
           metido en el canal, no con elementos sueltos: el borde de
           arriba (o el de abajo) hace el tramo horizontal a la altura
           del cruce, y el de la derecha hace el tramo vertical. */

        /* Dos cruces se juntan en uno. El de arriba baja hasta el borde
           inferior de su franja y el de abajo sube hasta el superior:
           como las franjas miden igual, se encuentran exactamente a la
           altura del cruce que sigue. */
        .ronda.une-2 .ranura::after {
            content: '';
            position: absolute;
            left: 100%;
            width: calc(var(--canal) / 2);
            border-right: 1px solid var(--linea);
        }
        .ronda.une-2 .ranura:nth-child(odd)::after {
            top: 50%;
            height: 50%;
            border-top: 1px solid var(--linea);
        }
        .ronda.une-2 .ranura:nth-child(even)::after {
            top: 0;
            height: 50%;
            border-bottom: 1px solid var(--linea);
        }

        /* Un cruce va derecho al siguiente: pasa cuando dos equipos
           esperan en semifinales y la ronda anterior tiene tantos
           cruces como la que sigue. */
        .ronda.une-1 .ranura::after {
            content: '';
            position: absolute;
            left: 100%;
            top: 50%;
            width: calc(var(--canal) / 2);
            border-top: 1px solid var(--linea);
        }

        /* La otra mitad del canal: el tramo que entra al cruce. Solo se
           dibuja si la columna de la izquierda dibujo su mitad, para no
           dejar una linea colgando de la nada. */
        .ronda.une-1 + .ronda .ranura::before,
        .ronda.une-2 + .ronda .ranura::before {
            content: '';
            position: absolute;
            right: 100%;
            top: 50%;
            width: calc(var(--canal) / 2);
            border-top: 1px solid var(--linea);
        }

        .llave-publica {
            border: 1px solid var(--gris-borde);
            border-left: 3px solid var(--marca);
            border-radius: 6px;
            overflow: hidden;
            background: var(--blanco);
        }
        .llave-publica .lado {
            display: flex;
            justify-content: space-between;
            gap: 8px;
            padding: 7px 10px;
            font-size: 13px;
        }
        .llave-publica .lado + .lado { border-top: 1px solid var(--gris-borde); }
        .llave-publica .nombre { overflow-wrap: anywhere; }
        .llave-publica .goles { font-weight: 700; flex: none; }
        /* El que paso en verde y en negrita; el que quedo, apagado. Asi
           se lee quien sigue sin tener que comparar los marcadores. */
        .llave-publica .paso { color: var(--marca); font-weight: 700; background: var(--verde-palido); }
        .llave-publica .queda { color: #8a8a8a; }
        .llave-publica .nota {
            padding: 4px 10px 6px;
            font-size: 11px;
            color: #888;
            border-top: 1px dashed var(--gris-borde);
        }

        .cuadro-publico .tercero { margin-top: 16px; max-width: 320px; }

        @media (max-width: 640px) {
            .cuadro-rondas { --canal: 18px; }
            .cuadro-rondas .ronda { flex: 0 0 170px; min-width: 170px; }
        }
    </style>
@endif
