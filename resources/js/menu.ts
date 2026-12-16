import {
    BarChart3, BookUser, Boxes, FileSearch, HandCoins, History, BriefcaseBusiness, Building2, ClipboardList, FileInput, FileSpreadsheet, FileText, Keyboard, Landmark, LayoutDashboard, NotebookPen, ReceiptText, ShieldCheck, Store, Users,
} from '@lucide/vue';

export type Rol = 'super' | 'admin' | 'capturista';

export interface ItemMenu {
    id: string;
    label: string;
    desc: string;
    icono: any;
    href?: string;
    /** Perfiles que lo ven; sin valor lo ven todos. */
    roles?: Rol[];
    /** Módulo de la presentación que aún no se construye. */
    pronto?: boolean;
    /** Texto corto para la barra superior. */
    corto?: string;
    /** Los módulos con el mismo grupo se juntan en un solo desplegable de la barra superior. */
    grupo?: string;
}

export interface SeccionMenu {
    id: string;
    titulo: string;
    items: ItemMenu[];
}

/**
 * Módulos de la presentación «FACTURACION SISTEMA».
 * Súper usuario: todo · Administrador: facturar, registro y usuarios · Capturista: solo facturar.
 * En la barra superior cada módulo es un enlace directo; solo los tipos de factura se juntan en «Facturar».
 */
export const MENU: SeccionMenu[] = [
    {
        id: 'inicio',
        titulo: 'Panel',
        items: [{ id: 'panel', label: 'Panel', desc: 'Resumen de tu espacio de trabajo', icono: LayoutDashboard, href: '/' }],
    },
    {
        id: 'facturacion',
        titulo: 'Facturación',
        items: [
            { id: 'masiva', label: 'Facturación masiva', desc: 'Genera muchas facturas desde un Excel', icono: FileSpreadsheet, href: '/facturar/masiva', grupo: 'Facturar' },
            { id: 'individual', label: 'Factura individual', desc: 'Factura a un cliente paso a paso', icono: FileText, href: '/facturar/individual', grupo: 'Facturar' },
            { id: 'publico', label: 'Público en general', desc: 'Factura global con datos precargados', icono: Store, href: '/facturar/publico', grupo: 'Facturar' },
            { id: 'pago', label: 'Complemento de pago', desc: 'Recibo de pago de facturas PPD', icono: HandCoins, href: '/facturar/pago', grupo: 'Facturar' },
            { id: 'notas', label: 'Notas de venta', desc: 'Notas internas con folio propio', icono: NotebookPen, href: '/notas', corto: 'Notas' },
            { id: 'prefacturas', label: 'Prefacturas', desc: 'Borradores para revisar antes de timbrar', icono: ClipboardList, href: '/prefacturas' },
            { id: 'clientes', label: 'Clientes', desc: 'Receptores con datos del SAT', icono: BookUser, href: '/clientes' },
            { id: 'articulos', label: 'Catálogo de artículos', desc: 'Productos y servicios con claves del SAT', icono: Boxes, href: '/articulos', corto: 'Artículos' },
        ],
    },
    {
        id: 'consulta',
        titulo: 'Consulta',
        items: [
            { id: 'registro', label: 'Registro de CFDI', desc: 'Todos los CFDI emitidos', icono: ReceiptText, href: '/emitidos', corto: 'Emitidos', roles: ['super', 'admin'] },
            { id: 'recibidos', label: 'CFDI recibidos', desc: 'Facturas de proveedores', icono: FileInput, href: '/recibidos', corto: 'Recibidos', roles: ['super', 'admin'] },
            { id: 'reportes', label: 'Reportes', desc: 'Ventas, cobranza, impuestos, notas y proveedores', icono: BarChart3, href: '/reportes', roles: ['super', 'admin'] },
            { id: 'visor', label: 'Visor de XML', desc: 'Abre un CFDI y míralo como factura, XML o PDF', icono: FileSearch, href: '/visor', corto: 'Visor XML' },
            { id: 'conciliacion', label: 'Conciliación bancaria', desc: 'Depósitos, retiros y marcadores', icono: Landmark, href: '/conciliacion', corto: 'Conciliación', roles: ['super', 'admin'] },
        ],
    },
    {
        id: 'admin',
        titulo: 'Administración',
        items: [
            { id: 'usuarios', label: 'Usuarios', desc: 'Cuentas, perfiles y empresas asignadas', icono: Users, href: '/usuarios', roles: ['super', 'admin'] },
            { id: 'bitacora', label: 'Bitácora', desc: 'Todo lo que hacen los usuarios, en palabras sencillas', icono: History, href: '/bitacora', roles: ['super', 'admin'] },
            { id: 'empresas', label: 'Empresas', desc: 'Datos fiscales, cuentas, giros y series', icono: Building2, href: '/empresas', roles: ['super'] },
        ],
    },
];

export const ICONO_ROL: Record<string, any> = { super: ShieldCheck, admin: BriefcaseBusiness, capturista: Keyboard };

/** Menú visible para un perfil. */
export function menuDe(rol?: string): SeccionMenu[] {
    return MENU.map((s) => ({ ...s, items: s.items.filter((i) => !i.roles || i.roles.includes(rol as Rol)) })).filter((s) => s.items.length);
}

export type EntradaBarra = { tipo: 'link'; item: ItemMenu } | { tipo: 'grupo'; id: string; titulo: string; items: ItemMenu[] };

/** Entradas de la barra superior: enlaces directos y, a lo sumo, un desplegable por grupo. */
export function barraDe(rol?: string): EntradaBarra[] {
    const salida: EntradaBarra[] = [];
    for (const i of menuDe(rol).flatMap((s) => s.items)) {
        if (!i.grupo) {
            salida.push({ tipo: 'link', item: i });
            continue;
        }
        const g = salida.find((e) => e.tipo === 'grupo' && e.titulo === i.grupo);
        if (g && g.tipo === 'grupo') g.items.push(i);
        else salida.push({ tipo: 'grupo', id: i.grupo, titulo: i.grupo, items: [i] });
    }
    // Un grupo con un solo módulo visible se muestra como enlace
    return salida.map((e) => (e.tipo === 'grupo' && e.items.length === 1 ? { tipo: 'link', item: e.items[0] } : e));
}
