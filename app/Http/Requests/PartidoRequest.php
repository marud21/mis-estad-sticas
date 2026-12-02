<?php

namespace App\Http\Requests;

use App\Models\Partido;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class PartidoRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'torneo_id' => ['required', 'exists:torneos,id'],
            'equipo_local_id' => ['required', 'exists:equipos,id', 'different:equipo_visitante_id'],
            'equipo_visitante_id' => ['required', 'exists:equipos,id'],
            'fecha_hora' => ['required', 'date'],
            'lugar' => ['nullable', 'string', 'max:150'],
            'fase' => ['nullable', 'string', 'max:50'],
            'fase_tipo' => ['required', Rule::in(array_keys(Partido::FASES))],
            'llave_id' => ['nullable', 'integer', 'exists:llaves,id'],
            // Los penaltis solo se cargan cuando una llave queda empatada.
            // Que sean obligatorios en ese caso se revisa en withValidator:
            // depende de tres campos a la vez y no de uno solo.
            'penales_local' => ['nullable', 'integer', 'min:0', 'max:99'],
            'penales_visitante' => ['nullable', 'integer', 'min:0', 'max:99'],
            'arbitro' => ['nullable', 'string', 'max:150'],
            'estado' => ['required', Rule::in(array_keys(Partido::ESTADOS))],
            'observaciones' => ['nullable', 'string', 'max:1000'],
            // El marcador solo se exige cuando el partido se marca como jugado.
            'goles_local' => ['nullable', 'integer', 'min:0', 'max:255', 'required_if:estado,'.Partido::ESTADO_JUGADO],
            'goles_visitante' => ['nullable', 'integer', 'min:0', 'max:255', 'required_if:estado,'.Partido::ESTADO_JUGADO],
        ];
    }

    public function messages(): array
    {
        return [
            'equipo_local_id.different' => 'Un equipo no puede jugar contra si mismo.',
            'goles_local.required_if' => 'Para marcar el partido como jugado hay que cargar el marcador.',
            'goles_visitante.required_if' => 'Para marcar el partido como jugado hay que cargar el marcador.',
            'fase_tipo.required' => 'Indica a que fase pertenece el partido.',
        ];
    }

    /**
     * Las reglas de los penaltis, que dependen de varios campos juntos.
     *
     * En el todos contra todos un empate es un empate y cada equipo suma
     * su punto: ahi los penaltis no existen. En una eliminatoria, en
     * cambio, alguien tiene que pasar, asi que si la llave queda empatada
     * los penaltis son obligatorios y no pueden quedar iguales.
     */
    public function withValidator($validator): void
    {
        $validator->after(function ($validator) {
            $local = $this->input('penales_local');
            $visitante = $this->input('penales_visitante');
            $hayPenales = $local !== null && $local !== '' && $visitante !== null && $visitante !== '';
            $esEliminatoria = $this->input('fase_tipo') !== Partido::FASE_GRUPOS;

            if (! $esEliminatoria) {
                if ($hayPenales) {
                    $validator->errors()->add(
                        'penales_local',
                        'Los penaltis solo se cargan en una fase eliminatoria: en el todos contra todos el empate vale un punto para cada uno.',
                    );
                }

                return;
            }

            $jugado = $this->input('estado') === Partido::ESTADO_JUGADO;
            $golesLocal = $this->input('goles_local');
            $golesVisitante = $this->input('goles_visitante');
            $empatado = $jugado
                && $golesLocal !== null && $golesLocal !== ''
                && (int) $golesLocal === (int) $golesVisitante;

            if ($empatado && ! $hayPenales) {
                $validator->errors()->add(
                    'penales_local',
                    'La llave quedo empatada: carga los penaltis para saber que equipo paso.',
                );

                return;
            }

            if ($hayPenales && (int) $local === (int) $visitante) {
                $validator->errors()->add(
                    'penales_local',
                    'Los penaltis no pueden quedar empatados: alguno de los dos equipos tiene que pasar.',
                );
            }

            if ($hayPenales && ! $empatado) {
                $validator->errors()->add(
                    'penales_local',
                    'Solo se van a penaltis las llaves que terminan empatadas.',
                );
            }
        });
    }
}
