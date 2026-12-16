<?php

namespace App\Support;

use App\Models\Articulo;
use App\Models\CfdiEmitido;
use App\Models\CfdiRecibido;
use App\Models\Cliente;
use App\Models\CuentaBancaria;
use App\Models\Empresa;
use App\Models\ImportacionBanco;
use App\Models\Marcador;
use App\Models\MovimientoBancario;
use App\Models\NotaVenta;
use App\Models\Prefactura;
use App\Models\SysLog;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * Redacta la bitácora en lenguaje claro: «Laura Méndez canceló la nota de venta A-00003».
 * Traduce cada acción técnica a un verbo y describe el registro afectado con su folio o nombre.
 */
class Bitacora
{
    public const MODULOS = [
        'usuarios' => 'Usuarios y accesos', 'empresas' => 'Empresas', 'clientes' => 'Clientes', 'articulos' => 'Artículos', 'notas' => 'Notas de venta',
        'prefacturas' => 'Prefacturas', 'emitidos' => 'Facturación y registro', 'recibidos' => 'CFDI recibidos', 'conciliacion' => 'Conciliación bancaria',
    ];

    /** Tipo de movimiento para el color: alta, cambio, baja, fiscal, acceso, consulta. */
    public const TIPOS = ['alta' => 'Alta', 'cambio' => 'Cambio', 'baja' => 'Baja o cancelación', 'fiscal' => 'Timbrado y pagos', 'acceso' => 'Acceso', 'archivo' => 'Cargas y descargas'];

    /**
     * Frases de una página de movimientos (carga los registros afectados en lote).
     *
     * @param  Collection<int, SysLog>  $logs
     */
    public static function redactar(Collection $logs): Collection
    {
        $objetos = self::objetos($logs);

        return $logs->map(function (SysLog $l) use ($objetos) {
            $quien = $l->usuario?->name ?? 'El sistema';
            $obj = $objetos[$l->tabla][$l->registro_id] ?? self::respaldo($l);
            $propio = $l->tabla === 'users' && (int) $l->registro_id === (int) $l->usuario_id;
            [$verbo, $tipo] = self::verbo($l, $obj, $propio);

            return [
                'id' => $l->id, 'fecha' => $l->created_at?->format('Y-m-d H:i:s'), 'cuando' => self::cuando($l->created_at),
                'usuario' => $quien, 'usuario_id' => $l->usuario_id, 'rol' => $l->usuario?->rol,
                'frase' => "{$quien} {$verbo}.", 'tipo' => $tipo,
                'modulo' => self::MODULOS[$l->modulo] ?? ucfirst($l->modulo), 'empresa' => $l->empresa?->nombre_corto,
                'detalle' => self::detalle($l->detalle), 'ip' => $l->ip, 'accion' => $l->accion,
            ];
        });
    }

    /** @return array{0: string, 1: string} verbo con objeto y tipo */
    private static function verbo(SysLog $l, string $obj, bool $propio): array
    {
        // «CFDI timbrado (pruebas)»: misma acción, con la aclaración al final
        $prueba = str_ends_with($l->accion, ' (pruebas)');
        $a = $prueba ? substr($l->accion, 0, -10) : $l->accion;
        $d = (string) $l->detalle;
        [$verbo, $tipo] = self::traducir($a, $d, $l, $obj, $propio);

        return [$verbo.($prueba ? ' en modo de pruebas (sin validez fiscal)' : ''), $tipo];
    }

    /** @return array{0: string, 1: string} */
    private static function traducir(string $a, string $d, SysLog $l, string $obj, bool $propio): array
    {
        return match (true) {
            $a === 'Inicio de sesión' => ['entró al sistema', 'acceso'],
            $a === 'Cierre de sesión' => ['salió del sistema', 'acceso'],
            $a === 'Acceso fallido' => ['intentó entrar con una contraseña incorrecta', 'acceso'],
            $a === 'Cambio de empresa' => ['cambió la empresa en la que trabaja'.($d ? " ({$d})" : ''), 'acceso'],
            $a === 'Cambio de contraseña propia' => ['cambió su contraseña', 'acceso'],
            $a === 'Cambio de contraseña temporal' => ['cambió su contraseña temporal por una propia', 'acceso'],
            $a === 'Edición de datos propios' => ['actualizó sus datos personales', 'cambio'],
            $a === 'Restablecimiento de contraseña' => ["le dio una contraseña nueva a {$obj}", 'acceso'],
            $a === 'Activación' || $a === 'Artículo activado' => ['volvió a activar '.($l->tabla === 'users' ? 'la cuenta de '.preg_replace('/^al /', '', $obj) : preg_replace('/^al /', 'el ', $obj)), 'alta'],
            $a === 'Desactivación' || $a === 'Artículo desactivado' => ['desactivó '.($l->tabla === 'users' ? 'la cuenta de '.preg_replace('/^al /', '', $obj) : preg_replace('/^al /', 'el ', $obj)), 'baja'],
            $a === 'Carga masiva de artículos' => ['cargó artículos desde un Excel', 'archivo'],
            $a === 'Carga de CFDI emitidos' => ['subió XML de facturas emitidas', 'archivo'],
            $a === 'Carga de CFDI recibidos' => ['subió XML de facturas de proveedores', 'archivo'],
            str_contains($a, 'deshecha') => ['deshizo una carga de archivos'.(str_contains($a, 'recibidos') ? ' de facturas de proveedores' : (str_contains($a, 'emitidos') ? ' de facturas emitidas' : ' del banco')), 'baja'],
            $a === 'Descarga de CFDI emitidos' => ['descargó facturas emitidas', 'archivo'],
            $a === 'Descarga de reportes' => ['descargó los reportes en Excel', 'archivo'],
            $a === 'Descarga de bitácora' => ['descargó la bitácora en Excel', 'archivo'],
            str_starts_with($a, 'Importación') => ['importó un estado de cuenta del banco', 'archivo'],
            $a === 'CFDI timbrado' => ["timbró {$obj}", 'fiscal'],
            $a === 'Complemento de pago timbrado' => ["timbró {$obj}", 'fiscal'],
            $a === 'Pago registrado' => ["registró un pago de {$obj}", 'fiscal'],
            $a === 'Prefactura timbrada' => ["timbró {$obj}", 'fiscal'],
            $a === 'CFDI cancelado' || $a === 'Cancelación aceptada' => ["registró la cancelación de {$obj}", 'baja'],
            $a === 'Cancelación solicitada' => ["solicitó la cancelación de {$obj}", 'baja'],
            $a === 'Cancelación rechazada' => ["anotó que el cliente rechazó cancelar {$obj}", 'cambio'],
            $a === 'Notas de venta liberadas' => ["dejó libres para volver a facturar las notas de {$obj}", 'cambio'],
            $a === 'CFDI enviado por correo' => ["envió por correo {$obj}", 'archivo'],
            $a === 'Lista para timbrar' => ["marcó {$obj} como lista para timbrar", 'cambio'],
            $a === 'Regresó a borrador' => ["regresó {$obj} a borrador para corregirla", 'cambio'],
            $a === 'Prefactura descartada' => ["descartó {$obj}", 'baja'],
            $a === 'CFDI recibido clasificado' => ["clasificó {$obj}", 'cambio'],
            str_contains($a, 'restaurado') => ["volvió a mostrar {$obj}", 'alta'],
            str_starts_with($a, 'Observaciones') => ["escribió observaciones en {$obj}", 'cambio'],
            $a === 'Conciliación' => ["anotó la conciliación de {$obj}", 'cambio'],
            $a === 'Autorización' => ["autorizó {$obj}", 'cambio'],
            $a === 'Diferencia aplicada' => ["aplicó los datos nuevos del banco en {$obj}", 'cambio'],
            $a === 'Diferencia descartada' => ["conservó los datos anteriores de {$obj}", 'cambio'],
            str_starts_with($a, 'Alta') => ["dio de alta {$obj}", 'alta'],
            str_contains($a, 'cancelad') => ["canceló {$obj}", 'baja'],
            str_contains(mb_strtolower($a), 'eliminad') || $a === 'Eliminación' || str_contains($a, 'quitado') => ["eliminó {$obj}", 'baja'],
            str_contains(mb_strtolower($a), 'modific') || $a === 'Modificación' => [$propio ? 'modificó sus datos' : "modificó {$obj}", 'cambio'],
            default => [mb_strtolower($a)." · {$obj}", 'cambio'],
        };
    }

    /** Descripción de los registros afectados, cargados en lote por tabla. */
    private static function objetos(Collection $logs): array
    {
        $r = [];
        $ids = fn (string $t) => $logs->where('tabla', $t)->pluck('registro_id')->filter()->unique()->all();
        $tablas = [
            'notas_venta' => fn ($i) => NotaVenta::whereIn('id', $i)->get()->mapWithKeys(fn ($n) => [$n->id => "la nota de venta {$n->folio} ({$n->cliente_nombre}, $".number_format($n->total, 2).')']),
            'prefacturas' => fn ($i) => Prefactura::whereIn('id', $i)->get()->mapWithKeys(fn ($p) => [$p->id => "la prefactura {$p->folio} para {$p->receptor_nombre}"]),
            'cfdi_emitidos' => fn ($i) => CfdiEmitido::withTrashed()->whereIn('id', $i)->get()->mapWithKeys(fn ($c) => [$c->id => ($c->tipo === 'P' ? 'el complemento de pago ' : ($c->tipo === 'E' ? 'la nota de crédito ' : 'la factura '))
                ."{$c->serieFolio()} a {$c->receptor_nombre}".($c->tipo === 'P' ? '' : ' por $'.number_format($c->total, 2))]),
            'cfdi_recibidos' => fn ($i) => CfdiRecibido::withTrashed()->whereIn('id', $i)->get()->mapWithKeys(fn ($c) => [$c->id => "la factura {$c->serieFolio()} del proveedor {$c->emisor_nombre}"]),
            'clientes' => fn ($i) => Cliente::withTrashed()->whereIn('id', $i)->get()->mapWithKeys(fn ($c) => [$c->id => "al cliente {$c->razon_social} ({$c->rfc})"]),
            'articulos' => fn ($i) => Articulo::withTrashed()->whereIn('id', $i)->get()->mapWithKeys(fn ($a) => [$a->id => "el artículo «{$a->descripcion}»"]),
            'users' => fn ($i) => User::withTrashed()->whereIn('id', $i)->get()->mapWithKeys(fn ($u) => [$u->id => "al usuario {$u->name}"]),
            'empresas' => fn ($i) => Empresa::withTrashed()->whereIn('id', $i)->get()->mapWithKeys(fn ($e) => [$e->id => "la empresa {$e->nombre_corto}"]),
            'marcadores' => fn ($i) => Marcador::withTrashed()->whereIn('id', $i)->get()->mapWithKeys(fn ($m) => [$m->id => "el marcador «{$m->nombre}»"]),
            'movimientos_bancarios' => fn ($i) => MovimientoBancario::whereIn('id', $i)->get()->mapWithKeys(fn ($m) => [$m->id => 'el movimiento del banco del '.$m->fecha->format('d/m/Y').' por $'
                .number_format($m->deposito > 0 ? $m->deposito : $m->retiro, 2).($m->deposito > 0 ? ' (depósito)' : ' (retiro)')]),
            'importaciones_banco' => fn ($i) => ImportacionBanco::whereIn('id', $i)->get()->mapWithKeys(fn ($m) => [$m->id => "el estado de cuenta «{$m->archivo}»"]),
            'cuentas_bancarias' => fn ($i) => CuentaBancaria::withTrashed()->whereIn('id', $i)->get()->mapWithKeys(fn ($c) => [$c->id => "la cuenta bancaria {$c->banco}"]),
        ];
        foreach ($tablas as $t => $f) {
            if ($i = $ids($t)) {
                try {
                    $r[$t] = $f($i)->all();
                } catch (\Throwable) {
                    // Un modelo sin borrado lógico u otra diferencia no debe romper la bitácora
                    $r[$t] = [];
                }
            }
        }

        return $r;
    }

    private static function respaldo(SysLog $l): string
    {
        $que = ['notas_venta' => 'una nota de venta', 'prefacturas' => 'una prefactura', 'cfdi_emitidos' => 'una factura', 'cfdi_recibidos' => 'una factura de proveedor',
            'clientes' => 'a un cliente', 'articulos' => 'un artículo', 'users' => 'a un usuario', 'empresas' => 'una empresa', 'marcadores' => 'un marcador',
            'movimientos_bancarios' => 'un movimiento del banco'][$l->tabla] ?? 'un registro';

        return $que.($l->registro ? " ({$l->registro})" : '');
    }

    /** «hoy a las 10:15», «ayer a las 9:02», «el 3 de diciembre de 2026 a las 18:40». */
    public static function cuando(?CarbonInterface $f): string
    {
        if (! $f) {
            return '';
        }
        $f = $f->copy()->locale('es');
        $hora = 'a las '.$f->format('G:i');

        return match (true) {
            $f->isToday() => "hoy {$hora}",
            $f->isYesterday() => "ayer {$hora}",
            default => 'el '.$f->translatedFormat('j \\d\\e F \\d\\e Y')." {$hora}",
        };
    }

    /** Detalle técnico en texto más amable: separa los datos y cambia flechas. */
    private static function detalle(?string $d): ?string
    {
        if ($d === null || trim($d) === '') {
            return null;
        }

        return trim(str_replace([' → ', '->', ' — '], [' cambió a ', ' cambió a ', ' · '], $d));
    }
}
