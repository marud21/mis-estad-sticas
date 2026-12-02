<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * El cuadro del mata x mata.
 *
 * Una llave es un cruce: "cuartos, puesto 1, equipo A contra equipo B".
 * Aqui vive la ESTRUCTURA del cuadro; los resultados siguen viviendo
 * solo en los partidos y nunca se copian. Quien gano una llave no se
 * guarda: se calcula desde sus partidos cada vez que se pregunta. Si se
 * guardara, tarde o temprano diria una cosa distinta a los partidos y
 * nadie sabria cual de las dos tiene razon.
 *
 * Hace falta una tabla propia por dos razones:
 *
 *  - Un puesto puede estar VACIO. Al armar el cuadro, la semifinal
 *    existe aunque todavia no se sepa quien llega: la llena el ganador
 *    de cuartos. Eso no se puede representar con un partido, que exige
 *    sus dos equipos.
 *
 *  - Una llave puede ser a ida y vuelta: dos partidos que juntos
 *    deciden uno solo que pasa.
 *
 * ganador_va_a / perdedor_va_a son los que arman el arbol. El perdedor
 * se necesita para el tercer puesto, que lo juegan los que perdieron
 * las semifinales.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('llaves', function (Blueprint $table) {
            $table->id();
            $table->foreignId('torneo_id')->constrained('torneos')->cascadeOnDelete();
            $table->string('fase_tipo', 20);
            $table->unsignedTinyInteger('orden');

            // Los dos lados del cruce. Nulos mientras no se sepa quien
            // llega; al borrar un equipo el cruce se queda sin ese lado
            // en vez de desaparecer.
            $table->foreignId('equipo_a_id')->nullable()->constrained('equipos')->nullOnDelete();
            $table->foreignId('equipo_b_id')->nullable()->constrained('equipos')->nullOnDelete();

            $table->boolean('ida_y_vuelta')->default(false);

            // A donde van el que pasa y el que queda. Apuntan a otra
            // llave del mismo cuadro.
            $table->foreignId('ganador_va_a_id')->nullable()->constrained('llaves')->nullOnDelete();
            $table->string('ganador_va_a_puesto', 1)->nullable();
            $table->foreignId('perdedor_va_a_id')->nullable()->constrained('llaves')->nullOnDelete();
            $table->string('perdedor_va_a_puesto', 1)->nullable();

            $table->timestamps();

            $table->unique(['torneo_id', 'fase_tipo', 'orden']);
        });

        Schema::table('partidos', function (Blueprint $table) {
            // A que cruce pertenece el partido. Nulo en el todos contra
            // todos, que no tiene cuadro.
            $table->foreignId('llave_id')->nullable()->after('fase_tipo')
                ->constrained('llaves')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('partidos', function (Blueprint $table) {
            $table->dropConstrainedForeignId('llave_id');
        });

        Schema::dropIfExists('llaves');
    }
};
