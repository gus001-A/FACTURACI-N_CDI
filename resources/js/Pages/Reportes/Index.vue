<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { computed, reactive, ref } from 'vue';
import Button from 'primevue/button';
import { BarChart3, Check, Download, FileText, HandCoins, Landmark, LoaderCircle, NotebookPen, ReceiptText, RefreshCw, Sheet, Truck, UsersRound, Wallet } from '@lucide/vue';
import Modal from '@/Components/Modal.vue';
import { alerta } from '@/alerta';
import PageHeader from '@/Components/PageHeader.vue';
import { dinero } from '@/facturar';
import { fecha } from '@/utils';

interface Mes { mes: string; nombre: string; facturado: number; gastos: number; facturas: number; recibidos: number; iva_trasladado: number; iva_acreditable: number; ret_emitidas: number; ret_recibidas: number }
interface Cli { rfc: string; nombre: string; facturas: number; subtotal: number; iva: number; total: number; porcentaje: number }
interface Prov { rfc: string; nombre: string; facturas: number; subtotal: number; iva: number; total: number }
interface CobCli { rfc: string; nombre: string; facturas: number; b0: number; b30: number; b60: number; b90: number; saldo: number; mas_antigua: string | null }
const props = defineProps<{
    empresa: { id: number; nombre_corto: string; rfc: string; razon_social: string };
    periodo: { desde: string; hasta: string };
    resumen: {
        facturado: number; subtotal: number; iva_trasladado: number; facturas: number; notas_credito: number; clientes: number; gastos: number; iva_acreditable: number;
        iva_por_pagar: number; ret_emitidas: number; ret_recibidas: number; por_cobrar: number; ventas_notas: number; notas_sin_facturar: number;
    };
    mensual: Mes[];
    clientes: Cli[];
    cobranza: { total: number; cubos: { clave: string; nombre: string; saldo: number; facturas: number }[]; clientes: CobCli[] };
    giros: { giro: string; color: string; notas: number; vendido: number; facturadas: number; facturado: number; sin_facturar: number; pendiente: number; canceladas: number }[];
    proveedores: Prov[];
}>();

// ===== Periodo =====
const p = reactive({ ...props.periodo });
const hoyStr = new Date(Date.now() - new Date().getTimezoneOffset() * 60000).toISOString().slice(0, 10);
const iso = (d: Date) => new Date(d.getTime() - d.getTimezoneOffset() * 60000).toISOString().slice(0, 10);
function ver(desde = p.desde, hasta = p.hasta) {
    Object.assign(p, { desde, hasta });
    router.get('/reportes', { desde, hasta }, { preserveState: true, preserveScroll: true, replace: true });
}
const ahora = new Date();
const rapidos = [
    { t: 'Este mes', f: () => ver(iso(new Date(ahora.getFullYear(), ahora.getMonth(), 1)), hoyStr) },
    { t: 'Mes pasado', f: () => ver(iso(new Date(ahora.getFullYear(), ahora.getMonth() - 1, 1)), iso(new Date(ahora.getFullYear(), ahora.getMonth(), 0))) },
    { t: 'Este año', f: () => ver(`${ahora.getFullYear()}-01-01`, hoyStr) },
    { t: 'Año pasado', f: () => ver(`${ahora.getFullYear() - 1}-01-01`, `${ahora.getFullYear() - 1}-12-31`) },
];
const exportar = computed(() => `/reportes/exportar?desde=${props.periodo.desde}&hasta=${props.periodo.hasta}`);
const excelDe = (k: string) => `${exportar.value}&seccion=${k}`;

// ===== Pestañas =====
const TABS = [
    { k: 'resumen', t: 'Ventas y gastos', i: BarChart3 }, { k: 'clientes', t: 'Clientes', i: UsersRound }, { k: 'cobranza', t: 'Cuentas por cobrar', i: HandCoins },
    { k: 'impuestos', t: 'Impuestos', i: Landmark }, { k: 'notas', t: 'Notas por giro', i: NotebookPen }, { k: 'proveedores', t: 'Proveedores', i: Truck },
] as const;
const tab = ref<(typeof TABS)[number]['k']>('resumen');

// ===== Gráfica: facturado contra gastos por mes (barras agrupadas, una sola escala) =====
const SERIES = [{ k: 'facturado', t: 'Facturado', c: '#6d5dfc' }, { k: 'gastos', t: 'Gastos (CFDI recibidos)', c: '#0d9488' }] as const;
const G = { w: 900, h: 260, izq: 64, der: 12, arr: 14, abj: 30 };
const maximo = computed(() => {
    const m = Math.max(1, ...props.mensual.flatMap((x) => [x.facturado, x.gastos]));
    const paso = 10 ** Math.floor(Math.log10(m));
    return Math.ceil(m / paso) * paso;
});
const ancho = computed(() => (G.w - G.izq - G.der) / Math.max(1, props.mensual.length));
const y = (v: number) => G.arr + (G.h - G.arr - G.abj) * (1 - Math.max(0, v) / maximo.value);
const marcas = computed(() => [0, 0.25, 0.5, 0.75, 1].map((f) => ({ v: maximo.value * f, y: y(maximo.value * f) })));
const corto = (n: number) => (n >= 1e6 ? `$${+(n / 1e6).toFixed(1)} M` : n >= 1e3 ? `$${+(n / 1e3).toFixed(0)} mil` : `$${n.toFixed(0)}`);
const barra = computed(() => Math.min(28, (ancho.value - 10) / 2 - 1));
/** Barra con las esquinas de arriba redondeadas (4px) y la base plana sobre el eje. */
function rect(x: number, v: number) {
    const top = y(v);
    const base = y(0);
    const h = base - top;
    if (h <= 0.5) return '';
    const r = Math.min(4, h, barra.value / 2);
    const w = barra.value;
    return `M${x},${base} V${top + r} Q${x},${top} ${x + r},${top} H${x + w - r} Q${x + w},${top} ${x + w},${top + r} V${base} Z`;
}
const hover = ref<number | null>(null);
const tip = computed(() => (hover.value === null ? null : props.mensual[hover.value]));
const tipX = computed(() => (hover.value === null ? 0 : ((G.izq + ancho.value * (hover.value + 0.5)) / G.w) * 100));
const totalGastos = computed(() => props.mensual.reduce((s, m) => s + m.gastos, 0));
const pct = (n: number, t: number) => (t > 0 ? `${((n / t) * 100).toFixed(1)} %` : '—');

// ===== PDF en modal =====
const modalPdf = ref(false);
const cargandoPdf = ref(false);
const elegidas = ref<string[]>(TABS.map((t) => t.k));
const urlPdf = ref('');
function alternar(k: string) {
    elegidas.value = elegidas.value.includes(k) ? elegidas.value.filter((x) => x !== k) : TABS.map((t) => t.k).filter((x) => x === k || elegidas.value.includes(x));
}
/** PDF de un solo reporte: abre el modal con esa sección marcada. */
function pdfDe(k: string) {
    elegidas.value = [k];
    generarPdf();
}
function generarPdf() {
    if (!elegidas.value.length) return alerta.aviso('Elige al menos una sección para el PDF.');
    urlPdf.value = `/reportes/pdf?desde=${props.periodo.desde}&hasta=${props.periodo.hasta}&secciones=${elegidas.value.join(',')}`;
    cargandoPdf.value = true;
    modalPdf.value = true;
}
</script>

<template>
    <div class="page libre rep">
        <PageHeader titulo="Reportes" :desc="`${empresa.razon_social} (${empresa.rfc}) · del ${fecha(periodo.desde)} al ${fecha(periodo.hasta)}. Las facturas canceladas no cuentan y las notas de crédito restan.`" :icono="BarChart3">
            <Button severity="secondary" outlined class="no-print" @click="generarPdf"><FileText :size="16" /> Generar PDF</Button>
            <a :href="exportar" class="no-print"><Button><Download :size="16" /> Excel con todos los reportes</Button></a>
        </PageHeader>

        <section class="panel barra-p anim no-print">
            <form class="fila" @submit.prevent="ver()">
                <span class="muted">Periodo</span>
                <input v-model="p.desde" class="p-inputtext p-component fecha" type="date" :max="hoyStr" aria-label="Desde" />
                <span class="muted">a</span>
                <input v-model="p.hasta" class="p-inputtext p-component fecha" type="date" :min="p.desde" aria-label="Hasta" />
                <Button type="submit" size="small">Ver</Button>
                <span class="sep" />
                <button v-for="r in rapidos" :key="r.t" type="button" class="rap" @click="r.f">{{ r.t }}</button>
            </form>
        </section>

        <div class="kpis anim">
            <div class="kpi c1"><span>Facturado</span><b>{{ dinero(resumen.facturado) }}</b><small>{{ resumen.facturas }} factura(s) · {{ resumen.clientes }} cliente(s)<template v-if="resumen.notas_credito"> · {{ resumen.notas_credito }} nota(s) de crédito</template></small><i class="k-ico"><ReceiptText :size="19" /></i></div>
            <div class="kpi c2"><span>Gastos</span><b>{{ dinero(resumen.gastos) }}</b><small>CFDI recibidos de proveedores</small><i class="k-ico"><Truck :size="19" /></i></div>
            <div class="kpi c3"><span>IVA a pagar (estimado)</span><b>{{ dinero(resumen.iva_por_pagar) }}</b><small>trasladado {{ dinero(resumen.iva_trasladado) }} − acreditable {{ dinero(resumen.iva_acreditable) }}</small><i class="k-ico"><Landmark :size="19" /></i></div>
            <div class="kpi c4"><span>Por cobrar hoy</span><b>{{ dinero(resumen.por_cobrar) }}</b><small>facturas PPD con saldo</small><i class="k-ico"><Wallet :size="19" /></i></div>
        </div>

        <nav class="tabs no-print" role="tablist">
            <button v-for="t in TABS" :key="t.k" type="button" role="tab" :aria-selected="tab === t.k" :class="{ on: tab === t.k }" @click="tab = t.k"><component :is="t.i" :size="15" /> {{ t.t }}</button>
        </nav>

        <!-- ===== Ventas y gastos ===== -->
        <section v-show="tab === 'resumen'" class="panel cuerpo anim imprimible">
            <header class="sec-h">
                <h3>Facturado contra gastos por mes</h3>
                <span class="sec-acc no-print">
                    <a :href="excelDe('resumen')"><Button size="small" severity="success" text v-tooltip.top="'Descargar este reporte en Excel'"><Sheet :size="15" /> Excel</Button></a>
                    <Button size="small" severity="danger" text v-tooltip.top="'Ver este reporte en PDF'" @click="pdfDe('resumen')"><FileText :size="15" /> PDF</Button>
                </span>
            </header>
            <div class="leyenda">
                <span v-for="s in SERIES" :key="s.k"><i :style="{ background: s.c }" /> {{ s.t }}</span>
            </div>
            <div class="grafica" @mouseleave="hover = null">
                <svg :viewBox="`0 0 ${G.w} ${G.h}`" role="img" :aria-label="`Facturado y gastos por mes del ${fecha(periodo.desde)} al ${fecha(periodo.hasta)}`">
                    <g v-for="m in marcas" :key="m.v">
                        <line :x1="G.izq" :x2="G.w - G.der" :y1="m.y" :y2="m.y" class="rejilla" :class="{ base: m.v === 0 }" />
                        <text :x="G.izq - 8" :y="m.y + 4" class="eje" text-anchor="end">{{ corto(m.v) }}</text>
                    </g>
                    <g v-for="(m, i) in mensual" :key="m.mes">
                        <rect :x="G.izq + ancho * i" :y="G.arr" :width="ancho" :height="G.h - G.arr - G.abj" :class="['hit', { on: hover === i }]" @mouseenter="hover = i" />
                        <path :d="rect(G.izq + ancho * i + ancho / 2 - barra - 1, m.facturado)" :fill="SERIES[0].c" class="bar" />
                        <path :d="rect(G.izq + ancho * i + ancho / 2 + 1, m.gastos)" :fill="SERIES[1].c" class="bar" />
                        <text v-if="mensual.length <= 18 || i % 2 === 0" :x="G.izq + ancho * (i + 0.5)" :y="G.h - 10" class="eje" text-anchor="middle">{{ m.nombre }}</text>
                    </g>
                </svg>
                <div v-if="tip" class="tip" :style="{ left: `${tipX}%` }">
                    <b>{{ tip.nombre }}</b>
                    <span><i :style="{ background: SERIES[0].c }" /> Facturado <b>{{ dinero(tip.facturado) }}</b></span>
                    <span><i :style="{ background: SERIES[1].c }" /> Gastos <b>{{ dinero(tip.gastos) }}</b></span>
                    <span class="muted">Diferencia {{ dinero(tip.facturado - tip.gastos) }} · {{ tip.facturas }} factura(s)</span>
                </div>
            </div>
            <div class="tabla">
                <table>
                    <thead><tr><th>Mes</th><th class="der">Facturado</th><th class="der">Facturas</th><th class="der">Gastos</th><th class="der">Recibidos</th><th class="der">Diferencia</th></tr></thead>
                    <tbody>
                        <tr v-for="m in mensual" :key="m.mes"><td>{{ m.nombre }}</td><td class="der num">{{ dinero(m.facturado) }}</td><td class="der num">{{ m.facturas }}</td><td class="der num">{{ dinero(m.gastos) }}</td><td class="der num">{{ m.recibidos }}</td><td class="der num" :class="{ neg: m.facturado - m.gastos < 0 }">{{ dinero(m.facturado - m.gastos) }}</td></tr>
                    </tbody>
                    <tfoot><tr><td>Total</td><td class="der num">{{ dinero(resumen.facturado) }}</td><td class="der num">{{ resumen.facturas }}</td><td class="der num">{{ dinero(totalGastos) }}</td><td /><td class="der num">{{ dinero(resumen.facturado - totalGastos) }}</td></tr></tfoot>
                </table>
            </div>
        </section>

        <!-- ===== Clientes ===== -->
        <section v-show="tab === 'clientes'" class="panel cuerpo anim imprimible">
            <header class="sec-h">
                <h3>Facturación por cliente</h3>
                <span class="sec-acc no-print">
                    <a :href="excelDe('clientes')"><Button size="small" severity="success" text v-tooltip.top="'Descargar este reporte en Excel'"><Sheet :size="15" /> Excel</Button></a>
                    <Button size="small" severity="danger" text v-tooltip.top="'Ver este reporte en PDF'" @click="pdfDe('clientes')"><FileText :size="15" /> PDF</Button>
                </span>
            </header>
            <div class="tabla">
                <table>
                    <thead><tr><th>Cliente</th><th>RFC</th><th class="der">Facturas</th><th class="der">Subtotal</th><th class="der">IVA</th><th class="der">Total</th><th>Participación</th></tr></thead>
                    <tbody>
                        <tr v-for="c in clientes" :key="c.rfc">
                            <td><b>{{ c.nombre }}</b></td><td class="mono">{{ c.rfc }}</td><td class="der num">{{ c.facturas }}</td><td class="der num">{{ dinero(c.subtotal) }}</td><td class="der num">{{ dinero(c.iva) }}</td><td class="der num"><b>{{ dinero(c.total) }}</b></td>
                            <td class="part"><span class="pb"><i :style="{ width: `${Math.max(0, Math.min(100, c.porcentaje))}%` }" /></span> {{ c.porcentaje.toFixed(1) }} %</td>
                        </tr>
                        <tr v-if="!clientes.length"><td colspan="7" class="vacio">No hay facturas en el periodo.</td></tr>
                    </tbody>
                </table>
            </div>
        </section>

        <!-- ===== Cobranza ===== -->
        <section v-show="tab === 'cobranza'" class="panel cuerpo anim imprimible">
            <header class="sec-h">
                <h3>Cuentas por cobrar por antigüedad <small class="muted">facturas PPD con saldo al día de hoy, sin importar el periodo</small></h3>
                <span class="sec-acc no-print">
                    <a :href="excelDe('cobranza')"><Button size="small" severity="success" text v-tooltip.top="'Descargar este reporte en Excel'"><Sheet :size="15" /> Excel</Button></a>
                    <Button size="small" severity="danger" text v-tooltip.top="'Ver este reporte en PDF'" @click="pdfDe('cobranza')"><FileText :size="15" /> PDF</Button>
                </span>
            </header>
            <div class="cubos">
                <div v-for="(b, i) in cobranza.cubos" :key="b.clave" class="cubo" :class="`n${i}`">
                    <span>{{ b.nombre }}</span><b>{{ dinero(b.saldo) }}</b><small>{{ b.facturas }} factura(s) · {{ pct(b.saldo, cobranza.total) }}</small>
                </div>
            </div>
            <div class="tabla">
                <table>
                    <thead><tr><th>Cliente</th><th class="der">Facturas</th><th class="der">0–30 días</th><th class="der">31–60</th><th class="der">61–90</th><th class="der">Más de 90</th><th class="der">Saldo</th><th>Desde</th></tr></thead>
                    <tbody>
                        <tr v-for="c in cobranza.clientes" :key="c.rfc">
                            <td><b>{{ c.nombre }}</b><small class="d mono">{{ c.rfc }}</small></td><td class="der num">{{ c.facturas }}</td>
                            <td class="der num">{{ c.b0 ? dinero(c.b0) : '—' }}</td><td class="der num">{{ c.b30 ? dinero(c.b30) : '—' }}</td><td class="der num">{{ c.b60 ? dinero(c.b60) : '—' }}</td>
                            <td class="der num" :class="{ neg: c.b90 > 0 }">{{ c.b90 ? dinero(c.b90) : '—' }}</td><td class="der num"><b>{{ dinero(c.saldo) }}</b></td><td>{{ fecha(c.mas_antigua) }}</td>
                        </tr>
                        <tr v-if="!cobranza.clientes.length"><td colspan="8" class="vacio">Nadie te debe: no hay facturas PPD con saldo.</td></tr>
                    </tbody>
                    <tfoot v-if="cobranza.clientes.length"><tr><td>Total</td><td /><td v-for="b in cobranza.cubos" :key="b.clave" class="der num">{{ dinero(b.saldo) }}</td><td class="der num">{{ dinero(cobranza.total) }}</td><td /></tr></tfoot>
                </table>
            </div>
        </section>

        <!-- ===== Impuestos ===== -->
        <section v-show="tab === 'impuestos'" class="panel cuerpo anim imprimible">
            <header class="sec-h">
                <h3>IVA y retenciones por mes</h3>
                <span class="sec-acc no-print">
                    <a :href="excelDe('impuestos')"><Button size="small" severity="success" text v-tooltip.top="'Descargar este reporte en Excel'"><Sheet :size="15" /> Excel</Button></a>
                    <Button size="small" severity="danger" text v-tooltip.top="'Ver este reporte en PDF'" @click="pdfDe('impuestos')"><FileText :size="15" /> PDF</Button>
                </span>
            </header>
            <p class="muted nota">Estimación con los CFDI cargados en el sistema (emitidos y recibidos), por fecha de emisión. No sustituye la declaración: en la declaración el IVA se calcula sobre lo efectivamente cobrado y pagado.</p>
            <div class="tabla">
                <table>
                    <thead><tr><th>Mes</th><th class="der">IVA trasladado</th><th class="der">IVA acreditable</th><th class="der">IVA a pagar (estimado)</th><th class="der">Te retuvieron</th><th class="der">Retuviste</th></tr></thead>
                    <tbody>
                        <tr v-for="m in mensual" :key="m.mes">
                            <td>{{ m.nombre }}</td><td class="der num">{{ dinero(m.iva_trasladado) }}</td><td class="der num">{{ dinero(m.iva_acreditable) }}</td>
                            <td class="der num" :class="{ favor: m.iva_trasladado - m.iva_acreditable < 0 }"><b>{{ dinero(m.iva_trasladado - m.iva_acreditable) }}</b><small v-if="m.iva_trasladado - m.iva_acreditable < 0" class="d">saldo a favor</small></td>
                            <td class="der num">{{ dinero(m.ret_emitidas) }}</td><td class="der num">{{ dinero(m.ret_recibidas) }}</td>
                        </tr>
                    </tbody>
                    <tfoot><tr><td>Total</td><td class="der num">{{ dinero(resumen.iva_trasladado) }}</td><td class="der num">{{ dinero(resumen.iva_acreditable) }}</td><td class="der num">{{ dinero(resumen.iva_por_pagar) }}</td><td class="der num">{{ dinero(resumen.ret_emitidas) }}</td><td class="der num">{{ dinero(resumen.ret_recibidas) }}</td></tr></tfoot>
                </table>
            </div>
        </section>

        <!-- ===== Notas por giro ===== -->
        <section v-show="tab === 'notas'" class="panel cuerpo anim imprimible">
            <header class="sec-h">
                <h3>Notas de venta por giro <small class="muted">{{ dinero(resumen.ventas_notas) }} vendido · {{ resumen.notas_sin_facturar }} sin facturar</small></h3>
                <span class="sec-acc no-print">
                    <a :href="excelDe('notas')"><Button size="small" severity="success" text v-tooltip.top="'Descargar este reporte en Excel'"><Sheet :size="15" /> Excel</Button></a>
                    <Button size="small" severity="danger" text v-tooltip.top="'Ver este reporte en PDF'" @click="pdfDe('notas')"><FileText :size="15" /> PDF</Button>
                </span>
            </header>
            <div class="tabla">
                <table>
                    <thead><tr><th>Giro</th><th class="der">Notas</th><th class="der">Vendido</th><th class="der">Facturadas</th><th class="der">Importe facturado</th><th class="der">Sin facturar</th><th class="der">Importe sin facturar</th><th class="der">Canceladas</th></tr></thead>
                    <tbody>
                        <tr v-for="g in giros" :key="g.giro">
                            <td><span class="punto" :style="{ background: g.color }" /> <b>{{ g.giro }}</b></td><td class="der num">{{ g.notas }}</td><td class="der num"><b>{{ dinero(g.vendido) }}</b></td>
                            <td class="der num">{{ g.facturadas }}</td><td class="der num">{{ dinero(g.facturado) }}</td><td class="der num">{{ g.sin_facturar }}</td><td class="der num">{{ dinero(g.pendiente) }}</td><td class="der num">{{ g.canceladas }}</td>
                        </tr>
                        <tr v-if="!giros.length"><td colspan="8" class="vacio">No hay notas de venta en el periodo.</td></tr>
                    </tbody>
                </table>
            </div>
        </section>

        <!-- ===== Proveedores ===== -->
        <section v-show="tab === 'proveedores'" class="panel cuerpo anim imprimible">
            <header class="sec-h">
                <h3>Gastos por proveedor</h3>
                <span class="sec-acc no-print">
                    <a :href="excelDe('proveedores')"><Button size="small" severity="success" text v-tooltip.top="'Descargar este reporte en Excel'"><Sheet :size="15" /> Excel</Button></a>
                    <Button size="small" severity="danger" text v-tooltip.top="'Ver este reporte en PDF'" @click="pdfDe('proveedores')"><FileText :size="15" /> PDF</Button>
                </span>
            </header>
            <div class="tabla">
                <table>
                    <thead><tr><th>Proveedor</th><th>RFC</th><th class="der">Facturas</th><th class="der">Subtotal</th><th class="der">IVA</th><th class="der">Total</th><th>Participación</th></tr></thead>
                    <tbody>
                        <tr v-for="pr in proveedores" :key="pr.rfc">
                            <td><b>{{ pr.nombre }}</b></td><td class="mono">{{ pr.rfc }}</td><td class="der num">{{ pr.facturas }}</td><td class="der num">{{ dinero(pr.subtotal) }}</td><td class="der num">{{ dinero(pr.iva) }}</td><td class="der num"><b>{{ dinero(pr.total) }}</b></td>
                            <td class="part"><span class="pb t"><i :style="{ width: `${resumen.gastos > 0 ? Math.max(0, Math.min(100, (pr.total / resumen.gastos) * 100)) : 0}%` }" /></span> {{ pct(pr.total, resumen.gastos) }}</td>
                        </tr>
                        <tr v-if="!proveedores.length"><td colspan="7" class="vacio">No hay CFDI recibidos en el periodo.</td></tr>
                    </tbody>
                </table>
            </div>
        </section>

        <!-- Reporte en PDF -->
        <Modal v-model="modalPdf" titulo="Reportes en PDF" :sub="`${empresa.nombre_corto} · del ${fecha(periodo.desde)} al ${fecha(periodo.hasta)}`" :icono="FileText" ancho="xl">
            <div class="pdf-bar">
                <span class="muted">Incluir:</span>
                <button v-for="t in TABS" :key="t.k" type="button" class="chip" :class="{ on: elegidas.includes(t.k) }" :aria-pressed="elegidas.includes(t.k)" @click="alternar(t.k)">
                    <Check v-if="elegidas.includes(t.k)" :size="13" /> {{ t.t }}
                </button>
                <span style="flex: 1" />
                <Button size="small" :loading="cargandoPdf" :disabled="!elegidas.length" @click="generarPdf"><RefreshCw :size="15" /> Actualizar</Button>
            </div>
            <div class="pdf-caja">
                <div v-if="cargandoPdf" class="pdf-cargando"><LoaderCircle :size="26" class="gira" /> Generando PDF…</div>
                <iframe v-if="modalPdf && urlPdf" :src="urlPdf" title="Reportes en PDF" @load="cargandoPdf = false" />
            </div>
            <template #pie>
                <Button severity="secondary" text @click="modalPdf = false">Cerrar</Button>
                <a :href="`${urlPdf}&descargar=1`"><Button><Download :size="16" /> Descargar PDF</Button></a>
            </template>
        </Modal>
    </div>
</template>

<style scoped>
.barra-p { padding: 10px 16px; margin: 14px 0; }
.fila { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; font-size: 13px; }
.fecha { width: 150px; }
.sep { width: 1px; height: 22px; background: var(--line); margin: 0 4px; }
.rap { border: 1px solid var(--line); background: var(--surface, #fff); border-radius: 999px; padding: 4px 12px; cursor: pointer; font: inherit; font-size: 12.5px; color: var(--ink-2); }
.rap:hover { border-color: var(--violeta); color: var(--violeta); }
.tabs { display: flex; flex-wrap: wrap; gap: 4px; margin: 14px 0 10px; }
.tabs button { display: inline-flex; align-items: center; gap: 6px; border: 1px solid var(--line); background: var(--surface, #fff); padding: 7px 14px; border-radius: 10px; cursor: pointer; font: inherit; font-size: 13px; color: var(--ink-2); }
.tabs button.on { background: var(--violeta); border-color: var(--violeta); color: #fff; font-weight: 600; }
.cuerpo { padding: 16px 20px; display: flex; flex-direction: column; gap: 12px; }
.cuerpo h3 { margin: 0; font-size: 16px; display: flex; flex-wrap: wrap; align-items: baseline; gap: 10px; }
.sec-h { display: flex; align-items: flex-start; gap: 10px; }
.sec-h h3 { flex: 1; }
.sec-acc { display: flex; gap: 2px; flex-shrink: 0; }
.cuerpo h3 small { font-size: 12px; font-weight: 400; }
.leyenda { display: flex; gap: 16px; font-size: 12.5px; color: var(--ink-2); }
.leyenda i, .tip i { display: inline-block; width: 10px; height: 10px; border-radius: 3px; margin-right: 5px; vertical-align: middle; }
.grafica { position: relative; }
.grafica svg { width: 100%; height: auto; display: block; }
.rejilla { stroke: var(--line); stroke-width: 1; }
.rejilla.base { stroke: var(--ink-3); }
.eje { fill: var(--ink-3); font-size: 11px; font-variant-numeric: tabular-nums; }
.hit { fill: transparent; }
.hit.on { fill: color-mix(in srgb, var(--violeta) 6%, transparent); }
.bar { pointer-events: none; }
.tip { position: absolute; top: 4px; transform: translateX(-50%); background: var(--surface, #fff); border: 1px solid var(--line); border-radius: 10px; padding: 8px 12px; box-shadow: 0 8px 24px rgba(20, 16, 50, .12);
    display: flex; flex-direction: column; gap: 3px; font-size: 12.5px; pointer-events: none; white-space: nowrap; z-index: 2; }
.tabla { overflow: auto; max-height: 52vh; border: 1px solid var(--line); border-radius: 12px; }
.tabla table { width: 100%; border-collapse: collapse; font-size: 13px; }
.tabla th { position: sticky; top: 0; background: var(--surface-2, #f7f7fa); text-align: left; padding: 8px 10px; font-size: 11px; text-transform: uppercase; letter-spacing: .04em; color: var(--ink-3); z-index: 1; }
.tabla td { padding: 7px 10px; border-top: 1px solid var(--line); }
.tabla tfoot td { position: sticky; bottom: 0; background: var(--surface-2, #f7f7fa); font-weight: 700; border-top: 1.5px solid var(--ink-3); }
.der { text-align: right; }
.num { font-variant-numeric: tabular-nums; white-space: nowrap; }
.neg { color: var(--bad); }
.favor { color: var(--ok); }
.d { display: block; font-size: 11px; color: var(--ink-3); font-weight: 400; }
.vacio { text-align: center; padding: 22px; color: var(--ink-3); }
.part { white-space: nowrap; font-size: 12px; color: var(--ink-2); }
.pb { display: inline-block; width: 90px; height: 7px; border-radius: 4px; background: var(--line); overflow: hidden; vertical-align: middle; margin-right: 6px; }
.pb i { display: block; height: 100%; background: #6d5dfc; border-radius: 4px; }
.pb.t i { background: #0d9488; }
.punto { display: inline-block; width: 9px; height: 9px; border-radius: 50%; margin-right: 4px; }
.nota { margin: 0; font-size: 12.5px; }
.cubos { display: grid; grid-template-columns: repeat(4, 1fr); gap: 10px; }
.cubo { display: flex; flex-direction: column; gap: 2px; border: 1px solid var(--line); border-radius: 12px; padding: 10px 14px; border-top: 3px solid; }
.cubo span { font-size: 12px; color: var(--ink-3); }
.cubo b { font-size: 18px; }
.cubo small { font-size: 11.5px; color: var(--ink-3); }
/* Antigüedad: secuencial de un solo tono, de claro a oscuro */
.cubo.n0 { border-top-color: #c9c3fe; } .cubo.n1 { border-top-color: #9d92fd; } .cubo.n2 { border-top-color: #6d5dfc; } .cubo.n3 { border-top-color: #3f2fc0; }
.pdf-bar { display: flex; flex-wrap: wrap; align-items: center; gap: 6px; margin-bottom: 10px; font-size: 13px; }
.chip { display: inline-flex; align-items: center; gap: 4px; border: 1px solid var(--line); background: var(--surface, #fff); border-radius: 999px; padding: 4px 11px; cursor: pointer; font: inherit; font-size: 12.5px; color: var(--ink-3); }
.chip.on { border-color: var(--violeta); background: color-mix(in srgb, var(--violeta) 10%, #fff); color: var(--violeta); font-weight: 600; }
.pdf-caja { position: relative; height: 62vh; border-radius: 12px; overflow: hidden; border: 1px solid var(--line); background: #525659; }
.pdf-caja iframe { width: 100%; height: 100%; border: 0; display: block; }
.gira { animation: gira 1s linear infinite; }
@keyframes gira { to { transform: rotate(360deg); } }
.pdf-cargando { position: absolute; inset: 0; display: flex; align-items: center; justify-content: center; gap: 10px; color: #fff; font-size: 14px; }
@media (max-width: 900px) { .cubos { grid-template-columns: 1fr 1fr; } }
@media print {
    .no-print { display: none !important; }
    .cuerpo { display: flex !important; break-inside: avoid; box-shadow: none; }
    .tabla { max-height: none; overflow: visible; }
}
</style>
