<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Distingue los cruces que armo el sistema solo, al programar un
 * partido, de los que armo quien administra desde el cuadro.
 *
 * Hace falta para saber que se puede retirar sin preguntar. Si alguien
 * programa una semifinal con los equipos equivocados y la corrige, el
 * cruce que habia nacido de la version anterior tiene que desaparecer;
 * si se quedara, la vista publica mostraria un cruce fantasma que no
 * corresponde a ningun partido. En cambio un cruce hecho a mano desde
 * el cuadro no se toca nunca, aunque quede sin partidos: ahi vacio
 * significa "todavia no se sabe quien llega", que es informacion.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('llaves', function (Blueprint $table) {
            $table->boolean('creada_por_partido')->default(false)->after('ida_y_vuelta');
        });
    }

    public function down(): void
    {
        Schema::table('llaves', function (Blueprint $table) {
            $table->dropColumn('creada_por_partido');
        });
    }
};
