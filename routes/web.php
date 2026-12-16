<?php

use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\Auth\PasswordController;
use App\Http\Controllers\CargoController;
use App\Http\Controllers\CarruselController;
use App\Http\Controllers\CargoDuplicadoController;
use App\Http\Controllers\CierreCajaController;
use App\Http\Controllers\ConfiguracionController;
use App\Http\Controllers\DirectivoController;
use App\Http\Controllers\SocioInactivoController;
use App\Http\Controllers\CuotaModeradaController;
use App\Http\Controllers\ConsultaPublicaController;
use App\Http\Controllers\EquipoController;
use App\Http\Controllers\EstadisticasPublicasController;
use App\Http\Controllers\ImportController;
use App\Http\Controllers\LlaveController;
use App\Http\Controllers\NotificacionPushController;
use App\Http\Controllers\NoticiaController;
use App\Http\Controllers\NoticiaPublicaController;
use App\Http\Controllers\PagoController;
use App\Http\Controllers\PanelController;
use App\Http\Controllers\PartidoController;
use App\Http\Controllers\PlanillaJuegoController;
use App\Http\Controllers\ReporteContableController;
use App\Http\Controllers\ReporteController;
use App\Http\Controllers\SancionController;
use App\Http\Controllers\SocioController;
use App\Http\Controllers\TipoCargoController;
use App\Http\Controllers\TorneoController;
use Illuminate\Support\Facades\Route;

Route::get('/', [EstadisticasPublicasController::class, 'index'])->name('home');

Route::get('login', [LoginController::class, 'create'])->name('login')->middleware('guest');
Route::post('login', [LoginController::class, 'store'])->name('login.store')->middleware('guest');
Route::post('logout', [LoginController::class, 'destroy'])->name('logout')->middleware('auth');

Route::get('consulta', [ConsultaPublicaController::class, 'index'])->name('consulta.index');
// La consulta devuelve el nombre y el estado de cuenta de un socio a
// partir de su documento. Sin freno, alguien podria recorrer numeros de
// documento y llevarse los datos de todos. 10 por minuto le sobran a una
// persona y le estorban a un programa.
Route::post('consulta', [ConsultaPublicaController::class, 'consultar'])
    ->middleware('throttle:10,1')
    ->name('consulta.buscar');

// Se conserva para que los enlaces ya compartidos sigan funcionando.
Route::redirect('estadisticas', '/')->name('estadisticas-publicas.index');

// Avisos de resultados. Son publicos a proposito: cualquiera que entre a
// la pagina puede pedir que le avisen, sin crear ninguna cuenta.
Route::post('avisos/suscribir', [NotificacionPushController::class, 'suscribir'])->name('avisos.suscribir');
Route::post('avisos/desuscribir', [NotificacionPushController::class, 'desuscribir'])->name('avisos.desuscribir');

Route::get('noticias', [NoticiaPublicaController::class, 'index'])->name('noticias-publicas.index');
Route::get('noticias/{noticia}', [NoticiaPublicaController::class, 'show'])->name('noticias-publicas.show');
/*
 * Los adjuntos no se sirven desde /storage: viven en el disco privado y
 * salen solo por aqui, que comprueba antes que la noticia este publicada.
 * Asi no queda una direccion suelta del archivo circulando por ahi.
 */
Route::get('noticias/{noticia}/adjuntos/{adjunto}', [NoticiaPublicaController::class, 'adjunto'])
    ->whereNumber(['noticia', 'adjunto'])
    ->name('noticias-publicas.adjunto');

Route::middleware(['auth', \App\Http\Middleware\VerificarPermisos::class])->group(function () {
    // Antes /panel era un atajo que llevaba a la lista de socios. Ahora
    // es el panel de verdad, asi que ese redireccionamiento se quita.
    Route::get('panel', [PanelController::class, 'index'])->name('panel.index');

    Route::get('carrusel', [CarruselController::class, 'index'])->name('carrusel.index');
    Route::post('carrusel', [CarruselController::class, 'store'])->name('carrusel.store');
    Route::put('carrusel/{carrusel}', [CarruselController::class, 'update'])->name('carrusel.update');
    Route::delete('carrusel/{carrusel}', [CarruselController::class, 'destroy'])->name('carrusel.destroy');

    // Va antes del resource: "socios/inactivos" la tomaria el resource
    // como "socios/{socio}" y buscaria un socio con id "inactivos".
    Route::get('socios-inactivos', [SocioInactivoController::class, 'index'])->name('socios-inactivos.index');

    Route::resource('socios', SocioController::class);
    Route::patch('socios/{socio}/estado', [SocioController::class, 'cambiarEstado'])->name('socios.estado');
    Route::patch('socios/{socio}/carnet', [SocioController::class, 'cambiarCarnet'])->name('socios.carnet');
    Route::get('socios/{socio}/reporte', [ReporteController::class, 'socio'])->name('socios.reporte');
    Route::get('socios/{socio}/whatsapp', [ReporteController::class, 'whatsappSocio'])->name('socios.whatsapp');

    Route::post('socios/{socio}/cargos', [CargoController::class, 'store'])->name('socios.cargos.store');
    Route::get('socios/{socio}/cargos/{cargo}/edit', [CargoController::class, 'edit'])->name('socios.cargos.edit');
    Route::put('socios/{socio}/cargos/{cargo}', [CargoController::class, 'update'])->name('socios.cargos.update');
    Route::delete('socios/{socio}/cargos/{cargo}', [CargoController::class, 'destroy'])->name('socios.cargos.destroy');

    Route::post('socios/{socio}/equipos', [SocioController::class, 'agregarEquipo'])->name('socios.equipos.store');
    Route::delete('socios/{socio}/equipos/{equipo}', [SocioController::class, 'quitarEquipo'])->name('socios.equipos.destroy');

    Route::post('socios/{socio}/pagos', [PagoController::class, 'store'])->name('socios.pagos.store');
    Route::delete('socios/{socio}/pagos/{pago}', [PagoController::class, 'destroy'])->name('socios.pagos.destroy');
    Route::get('pagos/{pago}/recibo', [PagoController::class, 'recibo'])->name('pagos.recibo');
    Route::get('pagos/{pago}/recibo-pdf', [ReporteController::class, 'recibo'])->name('pagos.recibo-pdf');

    Route::resource('equipos', EquipoController::class);
    Route::post('equipos/{equipo}/socios', [EquipoController::class, 'agregarSocio'])->name('equipos.socios.store');
    Route::delete('equipos/{equipo}/socios/{socio}', [EquipoController::class, 'quitarSocio'])->name('equipos.socios.destroy');
    Route::post('equipos/{equipo}/pagos-multiples', [PagoController::class, 'ejecutarMultiples'])->name('equipos.pagos.ejecutar');
    Route::post('equipos/{equipo}/tarjetas', [CargoController::class, 'ejecutarTarjetas'])->name('equipos.tarjetas.ejecutar');
    Route::patch('equipos/{equipo}/estado', [EquipoController::class, 'cambiarEstado'])->name('equipos.estado');
    Route::post('equipos/reportes-multiples', [ReporteController::class, 'equiposMultiples'])->name('equipos.reporte.multiples');
    Route::get('equipos/{equipo}/reporte', [ReporteController::class, 'equipo'])->name('equipos.reporte');
    Route::get('equipos/{equipo}/planilla-pagos', [ReporteController::class, 'planillaPagos'])->name('equipos.planilla-pagos');

    Route::resource('tipos-cargo', TipoCargoController::class)->except(['show'])->parameters(['tipos-cargo' => 'tipoCargo']);
    Route::post('tipos-cargo/{tipoCargo}/aplicar-masivo', [TipoCargoController::class, 'aplicarMasivo'])->name('tipos-cargo.aplicar-masivo');
    Route::post('tipos-cargo/{tipoCargo}/modificar-masivo', [TipoCargoController::class, 'modificarMasivo'])->name('tipos-cargo.modificar-masivo');

    Route::get('cargos-duplicados', [CargoDuplicadoController::class, 'index'])->name('cargos-duplicados.index');
    Route::post('cargos-duplicados/eliminar', [CargoDuplicadoController::class, 'eliminar'])->name('cargos-duplicados.eliminar');

    Route::get('cuota-moderada', [CuotaModeradaController::class, 'index'])->name('cuota-moderada.index');
    Route::put('cuota-moderada/porcentaje', [CuotaModeradaController::class, 'actualizarPorcentaje'])->name('cuota-moderada.porcentaje');
    Route::post('cuota-moderada/recalcular', [CuotaModeradaController::class, 'recalcular'])->name('cuota-moderada.recalcular');

    Route::resource('noticias-admin', NoticiaController::class)->except(['show'])->parameters(['noticias-admin' => 'noticia']);
    Route::delete('noticias-admin/{noticia}/adjuntos/{adjunto}', [NoticiaController::class, 'eliminarAdjunto'])->name('noticias-admin.adjuntos.destroy');

    Route::resource('torneos', TorneoController::class);

    /*
     * El cuadro del mata x mata, que cuelga del torneo porque cada
     * categoria es un torneo aparte y lleva su propio cuadro.
     */
    Route::get('torneos/{torneo}/llaves', [LlaveController::class, 'index'])->name('torneos.llaves.index');
    Route::get('torneos/{torneo}/llaves/proponer', [LlaveController::class, 'proponer'])->name('torneos.llaves.proponer');
    Route::post('torneos/{torneo}/llaves', [LlaveController::class, 'store'])->name('torneos.llaves.store');
    Route::delete('torneos/{torneo}/llaves', [LlaveController::class, 'destroy'])->name('torneos.llaves.destroy');
    Route::post('torneos/{torneo}/llaves/reconstruir', [LlaveController::class, 'reconstruir'])->name('torneos.llaves.reconstruir');

    Route::get('posiciones', [PartidoController::class, 'posiciones'])->name('partidos.posiciones');
    Route::get('sanciones', [SancionController::class, 'index'])->name('sanciones.index');
    Route::post('sanciones', [SancionController::class, 'store'])->name('sanciones.store');
    Route::delete('sanciones/{sancion}', [SancionController::class, 'destroy'])->name('sanciones.destroy');
    Route::post('posiciones/ajustes', [PartidoController::class, 'guardarAjuste'])->name('partidos.ajustes.store');
    Route::delete('posiciones/ajustes/{ajuste}', [PartidoController::class, 'eliminarAjuste'])->name('partidos.ajustes.destroy');
    Route::get('partidos/{partido}/planilla', [PartidoController::class, 'planilla'])->name('partidos.planilla');
    Route::get('partidos/{partido}/registro', [PartidoController::class, 'registro'])->name('partidos.registro');
    Route::post('partidos/{partido}/registro', [PartidoController::class, 'guardarRegistro'])->name('partidos.registro.guardar');
    Route::resource('partidos', PartidoController::class)->except(['show']);

    Route::get('planilla-juego', [PlanillaJuegoController::class, 'index'])->name('planilla-juego.index');
    Route::post('planilla-juego', [PlanillaJuegoController::class, 'generar'])->name('planilla-juego.generar');

    Route::get('reportes-contables', [ReporteContableController::class, 'index'])->name('reportes-contables.index');
    Route::post('reportes-contables', [ReporteContableController::class, 'exportar'])->name('reportes-contables.exportar');
    Route::post('reportes-contables/excel', [ReporteContableController::class, 'exportarExcel'])->name('reportes-contables.exportar-excel');

    Route::get('cierre-caja', [CierreCajaController::class, 'index'])->name('cierre-caja.index');
    Route::get('cierre-caja/nuevo', [CierreCajaController::class, 'create'])->name('cierre-caja.create');
    Route::post('cierre-caja', [CierreCajaController::class, 'store'])->name('cierre-caja.store');
    Route::get('cierre-caja/{cierreCaja}', [CierreCajaController::class, 'show'])->name('cierre-caja.show');
    Route::patch('cierre-caja/{cierreCaja}/anular', [CierreCajaController::class, 'anular'])->name('cierre-caja.anular');

    Route::get('password', [PasswordController::class, 'edit'])->name('password.edit');
    Route::put('password', [PasswordController::class, 'update'])->name('password.update');

    Route::get('importar', [ImportController::class, 'index'])->name('importar.index');
    Route::post('importar/socios', [ImportController::class, 'socios'])->name('importar.socios');
    Route::post('importar/cargos', [ImportController::class, 'cargos'])->name('importar.cargos');
    Route::post('importar/pagos', [ImportController::class, 'pagos'])->name('importar.pagos');

    Route::get('configuracion', [ConfiguracionController::class, 'index'])->name('configuracion.index');
    Route::post('configuracion/nombre', [ConfiguracionController::class, 'actualizarNombre'])->name('configuracion.nombre');
    Route::put('configuracion/whatsapp', [ConfiguracionController::class, 'actualizarWhatsapp'])->name('configuracion.whatsapp');
    Route::post('configuracion/cuentas-bancarias', [ConfiguracionController::class, 'guardarCuenta'])->name('configuracion.cuentas.store');
    Route::put('configuracion/cuentas-bancarias/{cuentaBancaria}', [ConfiguracionController::class, 'actualizarCuenta'])->name('configuracion.cuentas.update');
    Route::delete('configuracion/cuentas-bancarias/{cuentaBancaria}', [ConfiguracionController::class, 'eliminarCuenta'])->name('configuracion.cuentas.destroy');

    /*
     * Cuentas de directivo. Van aparte de "configuracion" a proposito:
     * configuracion.* esta en la lista blanca del directivo, asi que
     * colgarlas de ahi se las habria abierto a el tambien y podria
     * cambiarle la clave a un compañero o a si mismo. Con nombre propio
     * nacen cerradas para todo el que no sea administrador.
     *
     * El parametro se limita a numeros para que /directivos/crear nunca
     * se interprete como un id.
     */
    Route::get('directivos', [DirectivoController::class, 'index'])->name('directivos.index');
    Route::post('directivos', [DirectivoController::class, 'store'])->name('directivos.store');
    Route::put('directivos/{directivo}', [DirectivoController::class, 'update'])
        ->whereNumber('directivo')->name('directivos.update');
    Route::put('directivos/{directivo}/password', [DirectivoController::class, 'password'])
        ->whereNumber('directivo')->name('directivos.password');
    Route::delete('directivos/{directivo}', [DirectivoController::class, 'destroy'])
        ->whereNumber('directivo')->name('directivos.destroy');
});
