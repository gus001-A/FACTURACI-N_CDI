<div align="center">

# SIFAC · Sistema de Facturación

**Factura, concilia y controla en un solo lugar.**
Facturación electrónica CFDI 4.0 para varias empresas: emisión individual, a público en general y masiva desde Excel, registro de CFDI, cobranza, conciliación bancaria, reportes y bitácora.

![Laravel](https://img.shields.io/badge/Laravel-13-FF2D20?logo=laravel&logoColor=white)
![PHP](https://img.shields.io/badge/PHP-8.3%2B-777BB4?logo=php&logoColor=white)
![Vue](https://img.shields.io/badge/Vue-3-42B883?logo=vuedotjs&logoColor=white)
![Inertia](https://img.shields.io/badge/Inertia-3-9553E9)
![PrimeVue](https://img.shields.io/badge/PrimeVue-4-41B883)
![TypeScript](https://img.shields.io/badge/TypeScript-6-3178C6?logo=typescript&logoColor=white)
![CFDI](https://img.shields.io/badge/SAT-CFDI%204.0-0F766E)

</div>

---

## Contenido

- [¿Qué hace?](#qué-hace)
- [Módulos](#módulos)
- [Perfiles y permisos](#perfiles-y-permisos)
- [Tecnología](#tecnología)
- [Instalación](#instalación)
- [Configuración](#configuración)
- [Pruebas](#pruebas)
- [Estructura del proyecto](#estructura-del-proyecto)
- [Timbrado y modo de pruebas](#timbrado-y-modo-de-pruebas)

## ¿Qué hace?

SIFAC acompaña todo el ciclo de una factura:

```
Nota de venta ─► Prefactura ─► Factura timbrada (CFDI) ─► Envío al cliente ─► Cobro / complemento de pago ─► Conciliación bancaria ─► Reportes
```

- **Multiempresa:** cada usuario trabaja en una «empresa de trabajo» y solo ve las empresas que tiene asignadas.
- **Catálogos del SAT** integrados: claves de producto o servicio, unidades, usos de CFDI, regímenes, formas y métodos de pago, y códigos postales.
- **Trazabilidad completa:** cada registro guarda quién lo creó o modificó y cuándo, y la **Bitácora** lo cuenta en lenguaje sencillo.

## Módulos

| Módulo | Para qué sirve |
|---|---|
| **Panel** | Indicadores del mes de la empresa de trabajo: facturado, por cobrar, prefacturas, notas, ingresos y egresos bancarios. |
| **Facturar** | Factura **individual** en tres pasos, con vista previa y lista de revisión antes de timbrar. También factura **a público en general** (global, con periodicidad), **masiva** desde Excel y **complemento de pago** (Pagos 2.0). |
| **Notas de venta** | Captura de ventas por giro; luego se incluyen en una factura y quedan marcadas como «Facturada». |
| **Prefacturas** | Borradores para revisión fiscal antes de timbrar. |
| **Clientes / Artículos** | Catálogos con datos fiscales (lectura de la constancia de situación fiscal en PDF) y claves SAT. |
| **Registro de CFDI (emitidos)** | Todas las facturas, con vistas rápidas (por cobrar, sin enviar, canceladas…) y el ciclo de cada factura (timbrada → enviada → cobrada). Incluye PDF, XML, envío por correo, cancelación y carga de XML o ZIP del SAT. |
| **CFDI recibidos** | Gastos de proveedores cargados desde XML. |
| **Visor XML** | Abre cualquier CFDI y muestra la factura, el XML resaltado y el PDF. |
| **Conciliación bancaria** | Importa estados de cuenta, relaciona depósitos con facturas y genera el resumen contable en PDF. |
| **Reportes** | Ventas contra gastos por mes (gráfica), clientes, cuentas por cobrar por antigüedad, IVA trasladado contra acreditable, notas por giro y proveedores. Cada reporte se exporta por separado a **Excel** o **PDF**. |
| **Bitácora** | Cada movimiento escrito como frase (*«Laura timbró la factura ILF-12 a ACME por $1,160.00»*), con filtros y descarga a Excel. |
| **Usuarios / Empresas** | Cuentas por perfil, empresas asignadas, series de folios y formato de impresión. |

## Perfiles y permisos

| Perfil | Alcance |
|---|---|
| **Súper usuario** | Todo el sistema y todas las empresas. |
| **Administrador** | Sus empresas asignadas: usuarios, bitácora, reportes y registro. |
| **Capturista** | Factura, notas y prefacturas según los permisos que le otorguen en cada empresa. |

Permisos por empresa: `facturar`, `notas`, `prefacturas`, `clientes`, `articulos`, `consultar`, `cancelar` y `conciliar`.

El inicio de sesión es con **nombre de usuario** (por ejemplo `nombre.apellido`), no con correo.

## Tecnología

- **Backend:** Laravel 13 · PHP 8.3+ · MySQL o MariaDB (SQLite en pruebas)
- **Frontend:** Vue 3 + TypeScript · Inertia 3 · PrimeVue 4 · Tailwind 4 · iconos Lucide · Vite 8
- **Documentos:** `barryvdh/laravel-dompdf` (PDF) · `phpoffice/phpspreadsheet` (Excel) · `smalot/pdfparser` (constancias fiscales)

## Instalación

Requisitos: PHP 8.3+ con `ext-zip`, `ext-gd`, `ext-intl` y `ext-mbstring`; Composer 2; Node 20+; y MySQL 8 o MariaDB 10.6+.

```bash
git clone <url-del-repositorio> sifac
cd sifac

composer install
npm install

cp .env.example .env
php artisan key:generate
```

Configura la base de datos en `.env` (ver abajo) y después:

```bash
php artisan migrate --seed   # crea tablas, catálogos SAT y datos de demostración
npm run build                # o «npm run dev» mientras desarrollas
php artisan serve --port=8007
```

Abre <http://localhost:8007>. Los usuarios de demostración y su contraseña están en `database/seeders/DatabaseSeeder.php`; cámbialos antes de usar el sistema en serio.

> ⚠️ `migrate:fresh` borra todos los datos. En una instalación con información real usa solo `php artisan migrate`.

## Configuración

Variables principales de `.env`:

```dotenv
APP_NAME=SIFAC
APP_URL=http://localhost:8007
APP_LOCALE=es

DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=facturacion
DB_USERNAME=usuario
DB_PASSWORD=secreto

# Timbrado: «pruebas» simula el timbre (sin validez fiscal)
SIFAC_TIMBRADO=pruebas

# Envío de facturas por correo
MAIL_MAILER=smtp
MAIL_FROM_ADDRESS=facturacion@tu-dominio.mx
```

## Pruebas

```bash
php artisan test                 # pruebas de PHPUnit en SQLite en memoria
npx vue-tsc --noEmit             # revisión de tipos del frontend
vendor/bin/pint                  # formato de código PHP
```

Hay pruebas de funcionalidad para facturación, complemento de pago, visor de XML, emitidos, recibidos, clientes, artículos, notas, prefacturas, conciliación, usuarios, bitácora y reportes.

## Estructura del proyecto

```
app/
├── Http/Controllers/      # Un controlador por módulo (Facturar, Reporte, Bitacora, …)
├── Models/                # Empresa, Cliente, CfdiEmitido, CfdiRecibido, NotaVenta, SysLog, …
└── Support/               # Lógica de negocio
    ├── CalculoCfdi.php        # Importes, impuestos y retenciones
    ├── GeneradorCfdi.php      # XML CFDI 4.0
    ├── GeneradorPago.php      # Complemento de pagos 2.0
    ├── Facturador.php         # Emisión y timbrado
    ├── Timbrado/              # Timbrador (interfaz) y TimbradorPruebas
    ├── Cobranza.php           # Saldos de facturas PPD
    ├── LectorCfdi.php         # Lectura de XML
    ├── VisorCfdi.php          # Análisis para el visor
    └── Bitacora.php           # Redacción de movimientos en lenguaje sencillo
resources/
├── js/Pages/              # Pantallas Vue (Facturar, Emitidos, Reportes, Bitacora, …)
├── js/Components/         # TablaApp, Modal, Campo, PrefacturaForm, VisorCfdi, …
└── views/formatos/        # Plantillas PDF (factura, nota, conciliación, reportes)
config/sifac.php           # Configuración propia del sistema
```

## Timbrado y modo de pruebas

Mientras no haya un PAC conectado, SIFAC trabaja en **modo de pruebas** (`SIFAC_TIMBRADO=pruebas`):

- Genera el XML CFDI 4.0 completo y le asigna un **UUID simulado**.
- Las facturas quedan marcadas como **«Prueba · sin validez fiscal»** en el registro, en el PDF y en la bitácora.
- Para timbrar de verdad, implementa la interfaz `App\Support\Timbrado\Timbrador` con el servicio de tu PAC y regístrala en `AppServiceProvider` (según `sifac.timbrado`).

La cancelación ante el SAT se hace en el portal del SAT o con el PAC. SIFAC registra el motivo, el folio de sustitución y la respuesta del receptor.

---

<div align="center">
Hecho con Laravel y Vue · CFDI 4.0 · México
</div>
