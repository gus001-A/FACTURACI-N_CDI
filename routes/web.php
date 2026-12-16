<?php

use App\Http\Controllers\ArticuloController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\BitacoraController;
use App\Http\Controllers\CfdiEmitidoController;
use App\Http\Controllers\CfdiRecibidoController;
use App\Http\Controllers\ClienteController;
use App\Http\Controllers\CodigoPostalController;
use App\Http\Controllers\ConciliacionController;
use App\Http\Controllers\CuentaController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\EmpresaController;
use App\Http\Controllers\FacturarController;
use App\Http\Controllers\NotaVentaController;
use App\Http\Controllers\PrefacturaController;
use App\Http\Controllers\ReporteController;
use App\Http\Controllers\UsuarioController;
use App\Http\Controllers\VisorCfdiController;
use Illuminate\Support\Facades\Route;

Route::middleware('guest')->group(function () {
    Route::get('/login', [AuthController::class, 'create'])->name('login');
    Route::post('/login', [AuthController::class, 'store'])->middleware('throttle:20,1');
});

Route::middleware('auth')->group(function () {
    Route::post('/logout', [AuthController::class, 'destroy']);
    Route::get('/', DashboardController::class);
    Route::put('/cuenta/password', [CuentaController::class, 'password']);
    Route::get('/cuenta/nueva-password', [CuentaController::class, 'nuevaPassword']);
    Route::put('/cuenta/nueva-password', [CuentaController::class, 'guardarNuevaPassword']);
    Route::put('/cuenta/datos', [CuentaController::class, 'datos']);
    Route::put('/cuenta/empresa', [CuentaController::class, 'empresa']);
    Route::get('/cp/{cp}', CodigoPostalController::class)->middleware('throttle:60,1');

    Route::middleware('usuarios')->group(function () {
        Route::get('/usuarios', [UsuarioController::class, 'index']);
        Route::get('/usuarios/sugerir', [UsuarioController::class, 'sugerir']);
        Route::get('/usuarios/{usuario}', [UsuarioController::class, 'show']);
        Route::post('/usuarios', [UsuarioController::class, 'store']);
        Route::put('/usuarios/{usuario}', [UsuarioController::class, 'update']);
        Route::put('/usuarios/{usuario}/estado', [UsuarioController::class, 'estado']);
        Route::put('/usuarios/{usuario}/password', [UsuarioController::class, 'password']);
        Route::delete('/usuarios/{usuario}', [UsuarioController::class, 'destroy']);
    });

    // Clientes de la empresa con la que se trabaja (permiso «clientes» en esa empresa)
    Route::prefix('clientes')->group(function () {
        Route::get('/', [ClienteController::class, 'index']);
        Route::get('/nuevo', [ClienteController::class, 'create']);
        Route::get('/rfc', [ClienteController::class, 'rfc']);
        Route::post('/constancia', [ClienteController::class, 'constancia'])->middleware('throttle:20,1');
        Route::get('/{cliente}', [ClienteController::class, 'show']);
        Route::get('/{cliente}/editar', [ClienteController::class, 'edit']);
        Route::post('/', [ClienteController::class, 'store']);
        Route::put('/{cliente}', [ClienteController::class, 'update']);
        Route::put('/{cliente}/estado', [ClienteController::class, 'estado']);
        Route::delete('/{cliente}', [ClienteController::class, 'destroy']);
    });

    // Notas de venta de la empresa de trabajo (permiso «notas»; el capturista solo las suyas; cancelar: administrador o súper usuario)
    Route::prefix('notas')->controller(NotaVentaController::class)->group(function () {
        Route::get('/', 'index');
        Route::post('/', 'store');
        Route::get('/{nota}', 'historial');
        Route::put('/{nota}', 'update');
        Route::put('/{nota}/observaciones', 'observaciones')->middleware('throttle:120,1');
        Route::put('/{nota}/cancelar', 'cancelar');
        Route::get('/{nota}/pdf', 'pdf');
    });

    // Prefacturas de la empresa de trabajo (permiso «prefacturas»; el capturista solo las suyas)
    Route::prefix('prefacturas')->controller(PrefacturaController::class)->group(function () {
        Route::get('/', 'index');
        Route::get('/nueva', 'create');
        Route::get('/sat/productos', 'buscarProducto');
        Route::post('/', 'store');
        Route::get('/{prefactura}', 'historial');
        Route::get('/{prefactura}/editar', 'edit');
        Route::get('/{prefactura}/duplicar', 'duplicar');
        Route::put('/{prefactura}', 'update');
        Route::put('/{prefactura}/estado', 'estado');
        Route::put('/{prefactura}/descartar', 'descartar');
        Route::post('/{prefactura}/timbrar', 'timbrar')->middleware('throttle:30,1');
        Route::get('/{prefactura}/pdf', 'pdf');
    });

    // Catálogo de artículos de la empresa de trabajo (permiso «articulos»)
    Route::prefix('articulos')->controller(ArticuloController::class)->group(function () {
        Route::get('/', 'index');
        Route::get('/sat/productos', 'buscarProducto');
        Route::get('/plantilla', 'plantilla');
        Route::post('/importar/previsualizar', 'previsualizar')->middleware('throttle:30,1');
        Route::post('/importar', 'importar');
        Route::get('/importaciones', 'importaciones');
        Route::post('/', 'store');
        Route::get('/{articulo}', 'historial');
        Route::put('/{articulo}', 'update');
        Route::put('/{articulo}/estado', 'estado');
        Route::delete('/{articulo}', 'destroy');
    });

    // Bitácora de movimientos (súper usuario: todo; administrador: sus empresas)
    Route::middleware('rol:super,admin')->group(function () {
        Route::get('/bitacora', [BitacoraController::class, 'index']);
        Route::get('/bitacora/exportar', [BitacoraController::class, 'exportar'])->middleware('throttle:20,1');
    });

    // Reportes de la empresa de trabajo (permiso «consultar»)
    Route::get('/reportes', [ReporteController::class, 'index']);
    Route::get('/reportes/exportar', [ReporteController::class, 'exportar'])->middleware('throttle:20,1');
    Route::get('/reportes/pdf', [ReporteController::class, 'pdf'])->middleware('throttle:30,1');

    // Visor de CFDI: cualquier usuario abre un XML; los de los registros, según sus permisos
    Route::prefix('visor')->controller(VisorCfdiController::class)->group(function () {
        Route::get('/', 'index');
        Route::post('/leer', 'leer')->middleware('throttle:60,1');
        Route::get('/pdf/{token}', 'pdf')->where('token', '[A-Za-z0-9]{32}');
        Route::get('/cfdi/{tipo}/{id}', 'cfdi')->whereIn('tipo', ['emitido', 'recibido'])->whereNumber('id');
    });

    // Facturar (permiso «facturar»): individual, público en general y masiva desde Excel
    Route::prefix('facturar')->controller(FacturarController::class)->group(function () {
        Route::get('/individual', 'individual');
        Route::get('/publico', 'publico');
        Route::get('/masiva', 'masiva');
        Route::get('/pago', 'pago');
        Route::post('/pago', 'storePago')->middleware('throttle:30,1');
        Route::post('/masiva/leer', 'leerExcel')->middleware('throttle:30,1');
        Route::get('/masiva/plantilla', 'plantilla')->middleware('throttle:30,1');
        Route::post('/', 'store')->middleware('throttle:30,1');
        Route::get('/{emitido}/pdf', 'pdf')->whereNumber('emitido');
        Route::get('/{emitido}/xml', 'xml')->whereNumber('emitido');
    });

    // Registro de CFDI emitidos (permiso «consultar» en la empresa de trabajo)
    Route::prefix('emitidos')->controller(CfdiEmitidoController::class)->group(function () {
        Route::get('/', 'index');
        Route::post('/previsualizar', 'previsualizar')->middleware('throttle:30,1');
        Route::post('/importar', 'importar');
        Route::get('/exportar', 'exportar');
        Route::get('/descargar', 'descargar')->middleware('throttle:20,1');
        Route::post('/enviar', 'enviar')->middleware('throttle:10,1');
        Route::get('/cargas', 'cargas');
        Route::delete('/cargas/{carga}', 'deshacer')->whereNumber('carga');
        Route::get('/{emitido}', 'show')->whereNumber('emitido');
        Route::get('/{emitido}/historial', 'historial');
        Route::put('/{emitido}', 'update')->middleware('throttle:120,1');
        Route::delete('/{emitido}', 'destroy');
        Route::post('/{emitido}/cancelar', 'cancelar');
        Route::post('/{emitido}/cancelacion', 'resolverCancelacion');
        Route::get('/{emitido}/xml', 'xml');
        Route::get('/{emitido}/pdf', 'pdf');
    });

    // CFDI recibidos de proveedores (permiso «consultar» en la empresa de trabajo)
    Route::prefix('recibidos')->controller(CfdiRecibidoController::class)->group(function () {
        Route::get('/', 'index');
        Route::post('/previsualizar', 'previsualizar')->middleware('throttle:30,1');
        Route::post('/importar', 'importar');
        Route::get('/exportar', 'exportar');
        Route::get('/cargas', 'cargas');
        Route::delete('/cargas/{carga}', 'deshacer')->whereNumber('carga');
        Route::get('/{recibido}', 'show');
        Route::get('/{recibido}/historial', 'historial');
        Route::put('/{recibido}', 'update')->middleware('throttle:120,1');
        Route::delete('/{recibido}', 'destroy');
        Route::get('/{recibido}/xml', 'xml');
        Route::get('/{recibido}/pdf', 'pdf');
    });

    // Conciliación bancaria (permiso «conciliar» en la empresa de la cuenta)
    Route::prefix('conciliacion')->controller(ConciliacionController::class)->group(function () {
        Route::get('/', 'index');
        Route::post('/previsualizar', 'previsualizar')->middleware('throttle:30,1');
        Route::post('/importar', 'importar');
        Route::get('/exportar', 'exportar');
        Route::get('/resumen', 'resumen');
        Route::get('/movimientos/{movimiento}', 'historial');
        Route::put('/movimientos/{movimiento}', 'conciliar');
        Route::put('/diferencias/{diferencia}', 'resolverDiferencia');
        Route::get('/importaciones/{importacion}/archivo', 'archivo');
        Route::delete('/importaciones/{importacion}', 'deshacer');
        Route::post('/marcadores', 'guardarMarcador');
        Route::put('/marcadores/{marcador}', 'guardarMarcador');
        Route::delete('/marcadores/{marcador}', 'eliminarMarcador');
    });

    // Empresas: datos fiscales, domicilio, cuentas bancarias, giros y series (solo súper usuario)
    Route::middleware('rol:super')->prefix('empresas')->group(function () {
        Route::get('/', [EmpresaController::class, 'index']);
        Route::get('/{empresa}', [EmpresaController::class, 'show']);
        Route::get('/{empresa}/giros/{giro}/formato', [EmpresaController::class, 'formato']);
        Route::post('/', [EmpresaController::class, 'store']);
        Route::put('/{empresa}', [EmpresaController::class, 'update']);
        Route::put('/{empresa}/estado', [EmpresaController::class, 'estado']);
        Route::delete('/{empresa}', [EmpresaController::class, 'destroy']);
    });
    Route::redirect('/configuracion', '/empresas');
});
