<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Fases de verdad y penaltis, para poder manejar el mata x mata.
 *
 * Hasta ahora "fase" era texto libre ("Jornada 12", "Semifinal") y el
 * sistema no distinguia una cosa de la otra. Eso traia un problema que
 * todavia no se habia notado porque nunca hubo eliminatorias: la tabla
 * de posiciones cuenta TODOS los partidos del torneo, asi que la primera
 * semifinal registrada se le habria metido a la tabla del todos contra
 * todos y la habria descuadrado.
 *
 * Con fase_tipo el sistema sabe que partido pertenece a que fase y la
 * tabla puede contar solo los de grupos.
 *
 * Nace en "grupos" a proposito: los 180 partidos que ya existen son
 * todos del todos contra todos, conservan su etiqueta ("Jornada 12") y
 * la tabla sigue dando exactamente lo mismo que daba antes.
 *
 * Los penaltis van aqui porque sin ellos una eliminatoria empatada no
 * tiene ganador y no hay donde anotar quien paso. Quedan nulos: solo se
 * llenan cuando una llave termina empatada.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('partidos', function (Blueprint $table) {
            /*
             * El valor va escrito y no tomado de Partido::FASE_GRUPOS a
             * proposito. Una migracion es un registro historico y tiene
             * que poder correr siempre, incluso con un codigo que
             * todavia no conoce esa constante: al desplegar se aplican
             * las migraciones ANTES de poner el codigo nuevo, para no
             * dejar ni un momento con el codigo pidiendo una columna que
             * aun no existe. Si dependiera del modelo, fallaria ahi.
             */
            $table->string('fase_tipo', 20)->default('grupos')->after('fase');

            $table->unsignedTinyInteger('penales_local')->nullable()->after('goles_visitante');
            $table->unsignedTinyInteger('penales_visitante')->nullable()->after('penales_local');
        });
    }

    public function down(): void
    {
        Schema::table('partidos', function (Blueprint $table) {
            $table->dropColumn(['fase_tipo', 'penales_local', 'penales_visitante']);
        });
    }
};
