<script setup lang="ts">
import { router, useForm, usePage } from '@inertiajs/vue3';
import { computed, nextTick, ref, watch } from 'vue';
import Button from 'primevue/button';
import Select from 'primevue/select';
import InputText from 'primevue/inputtext';
import Textarea from 'primevue/textarea';
import {
    Ban, Boxes, CircleDollarSign, Download, FilePlus2, FileText, History, Landmark, LoaderCircle, MessageSquareText, NotebookPen, Pencil, Plus, ReceiptText, Trash2, XCircle,
} from '@lucide/vue';
import PageHeader from '@/Components/PageHeader.vue';
import TablaApp, { type Col } from '@/Components/TablaApp.vue';
import Modal from '@/Components/Modal.vue';
import Campo from '@/Components/Campo.vue';
import TrazaModal from '@/Components/TrazaModal.vue';
import ObservacionesModal from '@/Components/ObservacionesModal.vue';
import { alerta } from '@/alerta';
import { enviar } from '@/acciones';
import { fecha } from '@/utils';

interface Concepto { articulo_id?: number | null; cantidad: number | null; descripcion: string; precio: number | null; importe?: number }
interface ArticuloCat { id: number; codigo: string; descripcion: string; precio: number; unidad: string | null; giro_id: number | null; tipo: string }
interface Nota {
    id: number; folio: string; serie: string; giro_id: number; giro: string | null; color: string; fecha: string; cliente_id: number | null; cliente_nombre: string; cliente_rfc: string | null;
    forma_pago: string; forma_nombre: string; total: number; observaciones: string | null; estado: 'vigente' | 'cancelada'; estado_txt: string;
    motivo_cancelacion: string | null; cancelada_por: string | null; cancelada_at: string | null; conceptos: Concepto[];
    cobro: { monto: number; fecha: string; cuenta: string; n: number } | null; cobro_estado: string; editable: boolean;
    facturacion: string; prefactura: { folio: string; estado: string } | null; cfdi?: { folio: string; prueba: boolean } | null;
    fecha_factura: string | null; condiciones: 'contado' | 'credito'; vencimiento: string | null; pago_recibido: number; observaciones_cliente: string | null; saldo: number;
    creado: string | null; creado_por: string | null; modificado: string | null; modificado_por: string | null;
}
interface Giro { id: number; nombre: string; serie: string; color: string; siguiente: string }

const props = defineProps<{
    empresa: { id: number; nombre_corto: string }; notas: Nota[]; giros: Giro[];
    clientes: { id: number; rfc: string; razon_social: string; nombre_comercial: string | null }[];
    formasPago: { value: string; label: string }[]; puedeCancelar: boolean; soloPropias: boolean;
    articulos: ArticuloCat[]; puedeArticulos: boolean;
}>();

const dinero = (n: number) => n.toLocaleString('es-MX', { style: 'currency', currency: 'MXN' });
const hoy = () => new Date(Date.now() - new Date().getTimezoneOffset() * 60000).toISOString().slice(0, 10);

// ===== Pestañas por giro =====
const giroTab = ref<number | null>(null);
const porGiro = computed(() => (giroTab.value === null ? props.notas : props.notas.filter((n) => n.giro_id === giroTab.value)));
const cuenta = (id: number | null) => (id === null ? props.notas : props.notas.filter((n) => n.giro_id === id)).filter((n) => n.estado === 'vigente').length;
const giroActivo = computed(() => props.giros.find((g) => g.id === giroTab.value));

// ===== Indicadores (del giro elegido) =====
const vigentes = computed(() => porGiro.value.filter((n) => n.estado === 'vigente'));
const mes = hoy().slice(0, 7);
const delMes = computed(() => vigentes.value.filter((n) => n.fecha.startsWith(mes)));
const porCobrar = computed(() => vigentes.value.filter((n) => n.cobro_estado === 'Por cobrar' || n.cobro_estado === 'Cobro parcial'));
const cobradas = computed(() => vigentes.value.filter((n) => n.cobro_estado === 'Cobrada' || n.cobro_estado === 'Cobro mayor'));
const suma = (l: Nota[], f: (n: Nota) => number = (n) => n.total) => l.reduce((a, n) => a + f(n), 0);
const pendiente = (n: Nota) => Math.max(0, n.total - (n.cobro?.monto ?? 0));

// ===== Tabla =====
const columnas = computed<Col[]>(() => [
    { key: 'folio', label: 'Folio', tipo: 'mono', ancho: '115px' },
    { key: 'fecha', label: 'Fecha', tipo: 'fecha', ancho: '100px' },
    ...(giroTab.value === null ? [{ key: 'giro', label: 'Giro', filtro: 'lista' as const, ancho: '120px' }] : []),
    { key: 'cliente_nombre', label: 'Cliente', valor: (n: Nota) => `${n.cliente_nombre} ${n.cliente_rfc ?? ''}`, ancho: '185px' },
    { key: 'forma_nombre', label: 'Forma de pago', filtro: 'lista', ancho: '150px' },
    { key: 'total', label: 'Total', tipo: 'numero', alinear: 'right', filtro: false, ancho: '110px' },
    { key: 'cobro_estado', label: 'Cobro', filtro: 'lista', ancho: '125px' },
    { key: 'facturacion', label: 'Facturación', filtro: 'lista', ancho: '125px' },
    { key: 'estado_txt', label: 'Estado', filtro: 'lista', ancho: '100px' },
    { key: 'modifico', label: 'Modificó', filtro: 'lista', valor: (n: Nota) => n.modificado_por ?? n.creado_por ?? '', ancho: '125px' },
    { key: 'fecha_hora', label: 'Fecha y hora', tipo: 'fechahora', valor: (n: Nota) => n.modificado ?? n.creado ?? '', ancho: '135px' },
]);
const FACT: Record<string, string> = { 'En prefactura': 'pf', 'Sin facturar': 'warn', Facturada: 'ok', 'No aplica': '' };
const COBRO: Record<string, string> = { Cobrada: 'ok', 'Cobro parcial': 'warn', 'Cobro mayor': 'warn', 'Por cobrar': 'borde', 'No aplica': '' };

// ===== Alta y edición =====
const modalForm = ref(false);
const editando = ref<Nota | null>(null);
const vacio = (): Concepto => ({ articulo_id: null, cantidad: 1, descripcion: '', precio: null });
const form = useForm({
    giro_id: null as number | null, fecha: hoy(), cliente_id: null as number | null, cliente_nombre: '', forma_pago: '01', observaciones: '',
    fecha_factura: '' as string, condiciones: 'contado' as 'contado' | 'credito', vencimiento: '' as string, pago_recibido: null as number | null, observaciones_cliente: '',
    conceptos: [vacio()] as Concepto[],
});
const opcionesCliente = computed(() => [{ id: null, label: 'Público en general', rfc: '' }, ...props.clientes.map((c) => ({ id: c.id, label: c.razon_social, rfc: c.rfc }))]);
const giroSel = computed(() => props.giros.find((g) => g.id === form.giro_id));
const importe = (c: Concepto) => Math.round((Number(c.cantidad) || 0) * (Number(c.precio) || 0) * 100) / 100;
const totalForm = computed(() => form.conceptos.reduce((a, c) => a + importe(c), 0));
// Crédito: vencimiento sugerido a 30 días; el saldo es lo que falta después del anticipo
const pagadoForm = computed(() => (form.condiciones === 'contado' ? totalForm.value : Math.min(Number(form.pago_recibido) || 0, totalForm.value)));
watch(() => form.condiciones, (c) => {
    if (c === 'credito' && !form.vencimiento) {
        const d = new Date(`${form.fecha}T12:00:00`);
        d.setDate(d.getDate() + 30);
        form.vencimiento = d.toISOString().slice(0, 10);
    }
});

function nueva() {
    if (!props.giros.length) return alerta.aviso('Sin giros', 'Esta empresa no tiene giros (series de notas de venta). El súper usuario los configura en Empresas › Giros.');
    editando.value = null;
    form.clearErrors();
    form.giro_id = giroTab.value ?? props.giros[0].id;
    form.fecha = hoy();
    form.cliente_id = null;
    form.cliente_nombre = '';
    form.forma_pago = '01';
    form.observaciones = '';
    Object.assign(form, { fecha_factura: '', condiciones: 'contado', vencimiento: '', pago_recibido: null, observaciones_cliente: '' });
    form.conceptos = [vacio()];
    modalForm.value = true;
}
function editar(n: Nota) {
    editando.value = n;
    form.clearErrors();
    form.giro_id = n.giro_id;
    form.fecha = n.fecha;
    form.cliente_id = n.cliente_id;
    form.cliente_nombre = n.cliente_id ? '' : (n.cliente_nombre === 'Público en general' ? '' : n.cliente_nombre);
    form.forma_pago = n.forma_pago;
    form.observaciones = n.observaciones ?? '';
    Object.assign(form, { fecha_factura: n.fecha_factura ?? '', condiciones: n.condiciones, vencimiento: n.vencimiento ?? '',
        pago_recibido: n.condiciones === 'credito' ? n.pago_recibido : null, observaciones_cliente: n.observaciones_cliente ?? '' });
    form.conceptos = n.conceptos.map((c) => ({ articulo_id: c.articulo_id ?? null, cantidad: c.cantidad, descripcion: c.descripcion, precio: c.precio }));
    modalForm.value = true;
}
const tabla = ref<HTMLElement>();
function agregarConcepto() {
    form.conceptos.push(vacio());
    nextTick(() => tabla.value?.querySelector<HTMLInputElement>(`tr:nth-child(${form.conceptos.length}) input[data-c="desc"]`)?.focus());
}
function quitarConcepto(i: number) {
    form.conceptos.splice(i, 1);
    if (!form.conceptos.length) form.conceptos.push(vacio());
}
/** Enter en el precio del último concepto agrega otro renglón. */
function enterPrecio(i: number) {
    if (i === form.conceptos.length - 1) agregarConcepto();
}
function guardar() {
    const n = editando.value;
    enviar(form, n ? 'put' : 'post', n ? `/notas/${n.id}` : '/notas', {
        transformar: (d) => ({ ...d, fecha_factura: d.fecha_factura || null, vencimiento: d.condiciones === 'credito' ? d.vencimiento || null : null,
            conceptos: d.conceptos.filter((c: Concepto) => c.descripcion.trim() || Number(c.precio)) }),
        exito: () => (modalForm.value = false),
    });
}

// ===== Artículos del catálogo en los conceptos =====
const sug = ref<{ i: number; x: number; y: number; w: number; arriba: boolean } | null>(null);
const sugMarca = ref(0);
const normal = (t: string) => t.normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase();
const sugerencias = computed<ArticuloCat[]>(() => {
    if (!sug.value) return [];
    const q = normal(form.conceptos[sug.value.i]?.descripcion.trim() ?? '');
    const palabras = q.split(/\s+/).filter(Boolean);
    return props.articulos
        .filter((a) => !a.giro_id || a.giro_id === form.giro_id)
        .filter((a) => palabras.every((p) => normal(`${a.codigo} ${a.descripcion}`).includes(p)))
        .sort((a, b) => Number(b.giro_id === form.giro_id) - Number(a.giro_id === form.giro_id) || a.descripcion.localeCompare(b.descripcion))
        .slice(0, 8);
});
function abrirSug(i: number, e: Event) {
    if (!props.articulos.length) return;
    const r = (e.target as HTMLElement).getBoundingClientRect();
    const arriba = window.innerHeight - r.bottom < 300;
    sug.value = { i, x: r.left, y: arriba ? window.innerHeight - r.top + 4 : r.bottom + 4, w: Math.max(r.width, 420), arriba };
    sugMarca.value = 0;
}
function escribirDesc(c: Concepto, i: number, e: Event) {
    c.articulo_id = null;
    if (!sug.value || sug.value.i !== i) abrirSug(i, e);
    sugMarca.value = 0;
}
function usarArticulo(a: ArticuloCat) {
    if (!sug.value) return;
    const c = form.conceptos[sug.value.i];
    Object.assign(c, { articulo_id: a.id, descripcion: a.descripcion, precio: a.precio });
    const i = sug.value.i;
    sug.value = null;
    nextTick(() => tabla.value?.querySelector<HTMLInputElement>(`tr:nth-child(${i + 1}) input[data-c="cant"]`)?.select());
}
function teclasDesc(e: KeyboardEvent) {
    if (!sug.value || !sugerencias.value.length) return;
    if (e.key === 'ArrowDown') { e.preventDefault(); sugMarca.value = (sugMarca.value + 1) % sugerencias.value.length; }
    else if (e.key === 'ArrowUp') { e.preventDefault(); sugMarca.value = (sugMarca.value - 1 + sugerencias.value.length) % sugerencias.value.length; }
    else if (e.key === 'Enter') { e.preventDefault(); usarArticulo(sugerencias.value[sugMarca.value]); }
    else if (e.key === 'Escape') { e.stopPropagation(); sug.value = null; }
}
function cerrarSug() {
    setTimeout(() => (sug.value = null), 120);
}
watch(modalForm, (v) => !v && (sug.value = null));
const articuloDe = (id?: number | null) => (id ? props.articulos.find((a) => a.id === id) : undefined);

const errConcepto = (i: number) => (['cantidad', 'descripcion', 'precio'] as const).some((k) => (form.errors as any)[`conceptos.${i}.${k}`]);

// ===== PDF =====
const modalPdf = ref(false);
const pdfNota = ref<Nota | null>(null);
const urlPdf = ref('');
const cargandoPdf = ref(false);
function verPdf(n: Nota) {
    pdfNota.value = n;
    urlPdf.value = `/notas/${n.id}/pdf?t=${Date.now()}`;
    cargandoPdf.value = true;
    modalPdf.value = true;
}
// Al emitir una nota se abre su PDF
const page = usePage<any>();
watch(() => page.props.flash?.nota, (id) => {
    const n = id && props.notas.find((x) => x.id === id);
    if (n) verPdf(n);
});

// ===== Observaciones =====
const modalObs = ref(false);
const obsNota = ref<Nota | null>(null);
function observaciones(n: Nota) {
    obsNota.value = n;
    modalObs.value = true;
}
function obsGuardadas(j: any) {
    if (!obsNota.value) return;
    Object.assign(obsNota.value, { observaciones: j.observaciones, modificado: j.modificado, modificado_por: j.modificado_por });
}

// ===== Cancelación =====
const modalCancelar = ref(false);
const cancelando = ref<Nota | null>(null);
const fCancel = useForm({ motivo: '' });
function cancelar(n: Nota) {
    cancelando.value = n;
    fCancel.reset();
    fCancel.clearErrors();
    modalCancelar.value = true;
}
function confirmarCancelacion() {
    if (!cancelando.value) return;
    enviar(fCancel, 'put', `/notas/${cancelando.value.id}/cancelar`, { exito: () => (modalCancelar.value = false) });
}

// ===== Historial =====
const modalTraza = ref(false);
const traza = ref<Nota | null>(null);
function historial(n: Nota) {
    traza.value = n;
    modalTraza.value = true;
}
</script>

<template>
    <div class="page">
        <PageHeader titulo="Notas de venta" :desc="`Notas internas de ${empresa.nombre_corto} con folio consecutivo por giro. No son CFDI; su cobro se reconoce en la conciliación bancaria.`" :icono="NotebookPen">
            <Button class="btn-nuevo" @click="nueva"><FilePlus2 :size="16" /> Nueva nota</Button>
        </PageHeader>

        <div v-if="giros.length > 1" class="giros" role="tablist" aria-label="Giro">
            <button type="button" role="tab" class="gt" :class="{ on: giroTab === null }" :aria-selected="giroTab === null" @click="giroTab = null">
                Todos los giros <em>{{ cuenta(null) }}</em>
            </button>
            <button v-for="g in giros" :key="g.id" type="button" role="tab" class="gt" :class="{ on: giroTab === g.id }" :aria-selected="giroTab === g.id" :style="{ '--g': g.color }" @click="giroTab = g.id">
                <i />{{ g.nombre }} <small>serie {{ g.serie }}</small> <em>{{ cuenta(g.id) }}</em>
            </button>
        </div>

        <div class="kpis anim">
            <div class="kpi c1"><span>Vendido este mes</span><b>{{ dinero(suma(delMes)) }}</b><small>{{ delMes.length }} nota(s) vigentes</small><i class="k-ico"><ReceiptText :size="19" /></i></div>
            <div class="kpi c3"><span>Por cobrar</span><b>{{ dinero(suma(porCobrar, pendiente)) }}</b><small>{{ porCobrar.length }} nota(s) sin cobro completo en el banco</small><i class="k-ico"><CircleDollarSign :size="19" /></i></div>
            <div class="kpi c2"><span>Cobradas</span><b>{{ cobradas.length }}</b><small>{{ dinero(suma(cobradas)) }} reconocidos en la conciliación</small><i class="k-ico"><Landmark :size="19" /></i></div>
            <div class="kpi c4"><span>Canceladas</span><b>{{ notas.length - vigentes.length }}</b><small>sus folios no se vuelven a usar</small><i class="k-ico"><Ban :size="19" /></i></div>
        </div>

        <section class="panel tabla">
            <TablaApp :key="giroTab ?? 'todos'" :filas="porGiro" :columnas="columnas" :clase-fila="(n: Nota) => (n.estado === 'cancelada' ? 'inactivo' : '')"
                :vacio="!giros.length ? 'Esta empresa no tiene giros configurados para emitir notas de venta.' : giroActivo ? `Aún no hay notas de ${giroActivo.nombre}.` : 'Aún no hay notas de venta en esta empresa. Usa «Nueva nota» para emitir la primera.'">
                <template #folio="{ fila }"><span class="folio"><i :style="{ background: fila.color }" />{{ fila.folio }}</span></template>
                <template #cliente_nombre="{ fila }">
                    <div class="cli"><b>{{ fila.cliente_nombre }}</b><small v-if="fila.cliente_rfc" class="mono">{{ fila.cliente_rfc }}</small></div>
                </template>
                <template #forma_nombre="{ fila }"><span class="muted mono">{{ fila.forma_pago }}</span> {{ fila.forma_nombre }}</template>
                <template #total="{ fila }"><b class="num">{{ dinero(fila.total) }}</b><small v-if="fila.saldo > 0" class="saldo-t" v-tooltip.top="fila.condiciones === 'credito' && fila.vencimiento ? `Crédito · vence el ${fecha(fila.vencimiento)}` : ''">saldo {{ dinero(fila.saldo) }}</small></template>
                <template #cobro_estado="{ fila }">
                    <span class="pill" :class="COBRO[fila.cobro_estado]"
                        v-tooltip.top="fila.cobro ? `${dinero(fila.cobro.monto)} el ${fecha(fila.cobro.fecha)} · ${fila.cobro.cuenta}${fila.cobro.n > 1 ? ` (${fila.cobro.n} movimientos)` : ''}` : fila.estado === 'vigente' ? 'Aún no hay un abono en el banco con este folio' : ''">
                        {{ fila.cobro_estado }}
                    </span>
                </template>
                <template #giro="{ fila }"><span class="gchip" :style="{ '--g': fila.color }"><i />{{ fila.giro }}</span></template>
                <template #facturacion="{ fila }">
                    <span v-if="fila.facturacion !== 'No aplica'" class="pill fact" :class="FACT[fila.facturacion]"
                        v-tooltip.top="fila.cfdi ? `Facturada en el CFDI ${fila.cfdi.folio}${fila.cfdi.prueba ? ' (pruebas)' : ''}` : fila.prefactura ? `Prefactura ${fila.prefactura.folio} (${fila.prefactura.estado === 'lista' ? 'lista para timbrar' : 'borrador'})` : 'Aún no se incluye en una prefactura'">{{ fila.facturacion }}</span>
                    <span v-else class="muted">—</span>
                </template>
                <template #estado_txt="{ fila }">
                    <span class="pill" :class="fila.estado === 'vigente' ? 'ok' : 'bad'" v-tooltip.top="fila.motivo_cancelacion ? `Canceló ${fila.cancelada_por} el ${fecha(fila.cancelada_at)}: ${fila.motivo_cancelacion}` : ''">{{ fila.estado_txt }}</span>
                </template>
                <template #acciones="{ fila }">
                    <div class="acc">
                        <button type="button" class="ver" v-tooltip.top="'Ver PDF'" aria-label="Ver PDF" @click.stop="verPdf(fila)"><FileText :size="16" /></button>
                        <button type="button" class="obs" :class="{ con: fila.observaciones }" v-tooltip.top="fila.observaciones ? fila.observaciones.slice(0, 160) : 'Observaciones'" aria-label="Observaciones" @click.stop="observaciones(fila)"><MessageSquareText :size="16" /></button>
                        <button v-if="fila.editable" type="button" class="editar" v-tooltip.top="'Editar'" aria-label="Editar" @click.stop="editar(fila)"><Pencil :size="16" /></button>
                        <button type="button" class="his" v-tooltip.top="'Historial'" aria-label="Historial" @click.stop="historial(fila)"><History :size="16" /></button>
                        <button v-if="puedeCancelar && fila.editable" type="button" class="eliminar" v-tooltip.top="'Cancelar nota'" aria-label="Cancelar nota" @click.stop="cancelar(fila)"><Ban :size="16" /></button>
                    </div>
                </template>
            </TablaApp>
        </section>
    </div>

    <!-- Alta / edición -->
    <Modal v-model="modalForm" :titulo="editando ? `Editar nota ${editando.folio}` : 'Nueva nota de venta'" :sub="editando ? 'El folio y el giro no cambian.' : `Folio que se asignará: ${giroSel?.siguiente ?? '—'}`" :icono="NotebookPen" ancho="xl">
        <form class="nf" @submit.prevent="guardar">
            <div class="g4">
                <Campo label="Giro / serie" req :error="form.errors.giro_id">
                    <Select v-model="form.giro_id" :options="giros" option-label="nombre" option-value="id" :disabled="!!editando">
                        <template #value="{ value }"><span v-if="giros.find((g) => g.id === value)" class="gopt"><i :style="{ background: giros.find((g) => g.id === value)!.color }" />{{ giros.find((g) => g.id === value)!.nombre }} <small>serie {{ giros.find((g) => g.id === value)!.serie }}</small></span></template>
                        <template #option="{ option }"><span class="gopt"><i :style="{ background: option.color }" />{{ option.nombre }} <small>serie {{ option.serie }} · sigue {{ option.siguiente }}</small></span></template>
                    </Select>
                </Campo>
                <Campo label="Fecha" req :error="form.errors.fecha"><InputText v-model="form.fecha" type="date" :max="hoy()" /></Campo>
                <Campo label="Forma de pago" req :error="form.errors.forma_pago">
                    <Select v-model="form.forma_pago" :options="formasPago" option-label="label" option-value="value" filter />
                </Campo>
                <Campo label="Cliente" :error="form.errors.cliente_id" info="Del catálogo de clientes. Déjalo en «Público en general» para ventas de mostrador.">
                    <Select v-model="form.cliente_id" :options="opcionesCliente" option-label="label" option-value="id" filter :filter-fields="['label', 'rfc']" placeholder="Público en general">
                        <template #option="{ option }"><span class="copt"><b>{{ option.label }}</b><small v-if="option.rfc" class="mono">{{ option.rfc }}</small></span></template>
                    </Select>
                </Campo>
            </div>
            <div class="g4b">
                <Campo v-if="!form.cliente_id" label="Nombre del cliente (opcional)" info="Si es público en general puedes anotar a quién se le vendió; se imprime en la nota." :error="form.errors.cliente_nombre">
                    <InputText v-model="form.cliente_nombre" maxlength="255" placeholder="Público en general" />
                </Campo>
                <Campo label="Fecha de factura relacionada" info="Opcional e independiente de la fecha de la nota; se imprime si la capturas." :error="form.errors.fecha_factura">
                    <InputText v-model="form.fecha_factura" type="date" />
                </Campo>
                <Campo label="Condiciones" req :error="form.errors.condiciones">
                    <div class="seg-c">
                        <button type="button" :class="{ on: form.condiciones === 'contado' }" @click="form.condiciones = 'contado'">Contado</button>
                        <button type="button" :class="{ on: form.condiciones === 'credito' }" @click="form.condiciones = 'credito'">Crédito</button>
                    </div>
                </Campo>
                <template v-if="form.condiciones === 'credito'">
                    <Campo label="Vencimiento" req :error="form.errors.vencimiento"><InputText v-model="form.vencimiento" type="date" :min="form.fecha" /></Campo>
                    <Campo label="Anticipo recibido" info="Lo que el cliente pagó al momento; el resto queda como saldo pendiente." :error="form.errors.pago_recibido">
                        <input v-model.number="form.pago_recibido" class="p-inputtext p-component" type="number" min="0" step="0.01" placeholder="0.00" />
                    </Campo>
                </template>
            </div>

            <div class="conc">
                <div class="conc-h"><b>Conceptos</b><small class="muted">{{ articulos.length ? 'Escribe para buscar en el catálogo de artículos · ' : '' }}Enter en el precio del último renglón agrega otro</small><span style="flex: 1" /><Button size="small" severity="secondary" outlined type="button" @click="agregarConcepto"><Plus :size="15" /> Agregar concepto</Button></div>
                <div ref="tabla" class="conc-t">
                    <table>
                        <colgroup><col style="width: 40px" /><col style="width: 110px" /><col /><col style="width: 140px" /><col style="width: 140px" /><col style="width: 44px" /></colgroup>
                        <thead><tr><th>#</th><th>Cantidad</th><th>Descripción</th><th class="num">Precio unitario</th><th class="num">Importe</th><th /></tr></thead>
                        <tbody>
                            <tr v-for="(c, i) in form.conceptos" :key="i" :class="{ mal: errConcepto(i) }">
                                <td class="muted">{{ i + 1 }}</td>
                                <td><input v-model.number="c.cantidad" data-c="cant" type="number" min="0" step="any" aria-label="Cantidad" /></td>
                                <td>
                                    <div class="desc-c" :class="{ ligado: c.articulo_id }">
                                        <span v-if="c.articulo_id" class="art-chip" v-tooltip.top="`Del catálogo: ${articuloDe(c.articulo_id)?.codigo ?? 'artículo'}`"><Boxes :size="13" /></span>
                                        <input v-model="c.descripcion" data-c="desc" maxlength="500" :placeholder="articulos.length ? 'Busca en el catálogo o escribe el concepto' : 'Producto o servicio'" aria-label="Descripción" autocomplete="off"
                                            @focus="abrirSug(i, $event)" @input="escribirDesc(c, i, $event)" @keydown="teclasDesc" @blur="cerrarSug" />
                                    </div>
                                </td>
                                <td><input v-model.number="c.precio" type="number" min="0" step="0.01" class="num" placeholder="0.00" aria-label="Precio unitario" @keydown.enter.prevent="enterPrecio(i)" /></td>
                                <td class="num imp">{{ dinero(importe(c)) }}</td>
                                <td><button type="button" class="quitar" aria-label="Quitar concepto" v-tooltip.left="'Quitar'" @click="quitarConcepto(i)"><Trash2 :size="15" /></button></td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>

            <div class="nf-pie">
                <Campo label="Observaciones para el cliente" info="Se imprimen en la nota. Si lo dejas vacío se usa la leyenda del giro." class="obs-c" :error="form.errors.observaciones_cliente">
                    <Textarea v-model="form.observaciones_cliente" rows="2" maxlength="500" auto-resize :placeholder="giroSel ? 'Ej. Gracias por su confianza.' : ''" />
                </Campo>
                <Campo label="Observaciones internas" info="No se imprimen. Útiles para aclaraciones, referencias de pago o documentación pendiente." class="obs-c">
                    <Textarea v-model="form.observaciones" rows="2" maxlength="2000" auto-resize placeholder="Aclaraciones, referencia de pago, documentación pendiente…" />
                </Campo>
                <div class="tot">
                    <span>{{ form.conceptos.filter((c) => c.descripcion.trim()).length }} concepto(s)</span>
                    <b>{{ dinero(totalForm) }}</b>
                    <small>Total de la nota</small>
                    <small v-if="form.condiciones === 'credito'" class="saldo-f">Saldo pendiente {{ dinero(Math.max(0, totalForm - pagadoForm)) }}</small>
                </div>
            </div>
        </form>
        <template #pie>
            <Button severity="secondary" text @click="modalForm = false">Cancelar</Button>
            <Button :loading="form.processing" @click="guardar"><FileText :size="16" /> {{ editando ? 'Guardar cambios' : 'Emitir nota' }}</Button>
        </template>
    </Modal>

    <!-- PDF -->
    <Modal v-model="modalPdf" :titulo="pdfNota ? `Nota de venta ${pdfNota.folio}` : 'Nota de venta'" :sub="pdfNota ? `${pdfNota.cliente_nombre} · ${dinero(pdfNota.total)}` : ''" :icono="FileText" ancho="lg">
        <div class="pdf-caja">
            <div v-if="cargandoPdf" class="pdf-cargando"><LoaderCircle :size="26" class="gira" /> Generando PDF…</div>
            <iframe v-if="modalPdf" :src="urlPdf" title="Nota de venta en PDF" @load="cargandoPdf = false" />
        </div>
        <template #pie>
            <Button severity="secondary" text @click="modalPdf = false">Cerrar</Button>
            <a :href="`${urlPdf}&descargar=1`"><Button><Download :size="16" /> Descargar PDF</Button></a>
        </template>
    </Modal>

    <ObservacionesModal v-model="modalObs" :titulo="obsNota ? `Observaciones · ${obsNota.folio}` : 'Observaciones'" :sub="obsNota ? `${obsNota.cliente_nombre} · ${dinero(obsNota.total)}` : ''"
        :texto="obsNota?.observaciones ?? null" :url="obsNota ? `/notas/${obsNota.id}/observaciones` : null" campo="observaciones" @guardado="obsGuardadas" />

    <!-- Cancelación -->
    <Modal v-model="modalCancelar" :titulo="cancelando ? `Cancelar nota ${cancelando.folio}` : 'Cancelar nota'" sub="La nota se conserva con la marca de cancelada y su folio no se vuelve a usar." :icono="XCircle" color="#dc2626" ancho="sm">
        <div class="canc">
            <div v-if="cancelando?.cobro" class="banda warn">Esta nota ya tiene un abono en el banco ({{ dinero(cancelando.cobro.monto) }} el {{ fecha(cancelando.cobro.fecha) }}). Revisa la conciliación después de cancelarla.</div>
            <Campo label="Motivo" req :error="fCancel.errors.motivo"><Textarea v-model="fCancel.motivo" rows="3" maxlength="255" placeholder="Ej. Error en el importe; se emitió la nota A-0015 en su lugar." /></Campo>
        </div>
        <template #pie>
            <Button severity="secondary" text @click="modalCancelar = false">No cancelar</Button>
            <Button severity="danger" :loading="fCancel.processing" :disabled="fCancel.motivo.trim().length < 5" @click="confirmarCancelacion"><Ban :size="16" /> Cancelar nota</Button>
        </template>
    </Modal>

    <Teleport to="body">
        <div v-if="sug && sugerencias.length" class="sug-art" :style="{ left: sug.x + 'px', width: sug.w + 'px', [sug.arriba ? 'bottom' : 'top']: sug.y + 'px' }">
            <small class="sug-t">Catálogo de artículos · ↑ ↓ y Enter para elegir</small>
            <button v-for="(a, k) in sugerencias" :key="a.id" type="button" class="sug-op" :class="{ marca: k === sugMarca }" @mousedown.prevent="usarArticulo(a)" @mouseenter="sugMarca = k">
                <span class="sug-cod">{{ a.codigo }}</span>
                <span class="sug-tx"><b>{{ a.descripcion }}</b><small>{{ a.tipo === 'servicio' ? 'Servicio' : 'Producto' }}{{ a.unidad ? ` · ${a.unidad}` : '' }}{{ a.giro_id && a.giro_id === form.giro_id ? ' · de este giro' : '' }}</small></span>
                <b class="sug-pre">{{ dinero(a.precio) }}</b>
            </button>
        </div>
    </Teleport>

    <TrazaModal v-model="modalTraza" :sub="traza ? `${traza.folio} · ${traza.cliente_nombre}` : ''" :url="traza ? `/notas/${traza.id}` : null"
        :registro="traza ? { creado: traza.creado, creado_por: traza.creado_por, modificado: traza.modificado, modificado_por: traza.modificado_por } : null" />
</template>

<style scoped>
.giros { display: flex; gap: 6px; flex-wrap: wrap; flex-shrink: 0; padding: 4px; border-radius: 14px; background: var(--surface); border: 1px solid var(--line); box-shadow: var(--shadow); align-self: flex-start; }
.gt { display: inline-flex; align-items: center; gap: 7px; height: 34px; padding: 0 14px; border: 0; border-radius: 10px; background: transparent; font: inherit; font-size: 13px; font-weight: 600; color: var(--ink-2); cursor: pointer; transition: background .15s; }
.gt:hover { background: var(--surface-3); }
.gt i { width: 9px; height: 9px; border-radius: 50%; background: var(--g); }
.gt small { font-size: 11px; color: var(--ink-3); font-weight: 500; }
.gt em { font-style: normal; min-width: 22px; height: 19px; padding: 0 6px; border-radius: 99px; background: var(--surface-3); font-size: 11px; display: inline-grid; place-items: center; color: var(--ink-2); }
.gt.on { background: var(--violeta); color: #fff; box-shadow: 0 4px 12px rgba(109, 93, 252, .3); }
.gt.on[style] { background: var(--g); box-shadow: 0 4px 12px color-mix(in srgb, var(--g) 35%, transparent); }
.gt.on small { color: rgba(255, 255, 255, .8); }
.gt.on i { background: #fff; }
.gt.on em { background: rgba(255, 255, 255, .25); color: #fff; }
.gchip { display: inline-flex; align-items: center; gap: 6px; font-weight: 600; }
.gchip i { width: 8px; height: 8px; border-radius: 50%; background: var(--g); }
.pill.fact.pf { background: #f3e8ff; color: #7e22ce; }
.folio { display: inline-flex; align-items: center; gap: 7px; font-weight: 700; }
.folio i { width: 9px; height: 9px; border-radius: 50%; }
.cli { display: flex; flex-direction: column; line-height: 1.25; min-width: 0; }
.cli b { font-weight: 600; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.cli small { color: var(--ink-3); font-size: 11px; }
.num { font-variant-numeric: tabular-nums; }
.saldo-t { display: block; font-size: 10.5px; color: var(--bad); font-weight: 600; }
.acc { display: flex; gap: 6px; }
.acc button { display: inline-grid; place-items: center; width: 30px; height: 30px; border-radius: 9px; border: 0; cursor: pointer; }
.acc .ver { background: var(--violeta-soft); color: var(--violeta); }
.acc .obs { background: var(--surface-3); color: var(--ink-3); position: relative; }
.acc .obs.con { background: #fef3c7; color: #b45309; }
.acc .obs.con::after { content: ''; position: absolute; top: 5px; right: 5px; width: 6px; height: 6px; border-radius: 50%; background: #d97706; }
.acc .editar { background: #e0f2fe; color: #0369a1; }
.acc .his { background: var(--surface-3); color: var(--ink-2); }
.acc .eliminar { background: var(--bad-soft); color: var(--bad); }

.nf { display: flex; flex-direction: column; gap: 12px; }
.g4 { display: grid; grid-template-columns: 1.1fr .7fr 1fr 1.4fr; gap: 12px; }
.gopt, .copt { display: inline-flex; align-items: center; gap: 7px; min-width: 0; }
.gopt i { width: 10px; height: 10px; border-radius: 50%; flex-shrink: 0; }
.gopt small, .copt small { color: var(--ink-3); font-size: 11.5px; }
.copt { flex-direction: column; align-items: flex-start; gap: 0; }
.conc { border: 1px solid var(--line); border-radius: 14px; overflow: hidden; }
.conc-h { display: flex; align-items: center; gap: 10px; padding: 8px 12px; background: var(--surface-2); border-bottom: 1px solid var(--line); }
.conc-t { max-height: 34vh; overflow: auto; }
.conc table { width: 100%; border-collapse: collapse; table-layout: fixed; font-size: 13px; }
.conc th { position: sticky; top: 0; background: var(--surface); text-align: left; font-size: 10.5px; letter-spacing: .06em; text-transform: uppercase; color: var(--ink-3); padding: 7px 8px; border-bottom: 1px solid var(--line); z-index: 1; }
.conc td { padding: 3px 6px; border-bottom: 1px solid var(--line); }
.conc th.num, .conc td.num { text-align: right; }
.conc input { width: 100%; border: 1px solid transparent; background: transparent; border-radius: 8px; padding: 7px 8px; font: inherit; color: inherit; outline: none; }
.conc input:hover { border-color: var(--line); }
.conc input:focus { border-color: var(--violeta); background: var(--surface); box-shadow: 0 0 0 3px var(--violeta-soft); }
.conc input.num { text-align: right; }
.conc tr.mal td { background: #fff7f7; }
.conc td.imp { font-weight: 600; padding-right: 12px; }
.desc-c { display: flex; align-items: center; gap: 2px; }
.desc-c input { flex: 1; min-width: 0; }
.art-chip { display: grid; place-items: center; width: 24px; height: 24px; border-radius: 7px; background: var(--violeta-soft); color: var(--violeta); flex-shrink: 0; }
.quitar { display: inline-grid; place-items: center; width: 28px; height: 28px; border: 0; border-radius: 8px; background: transparent; color: var(--ink-3); cursor: pointer; }
.quitar:hover { background: var(--bad-soft); color: var(--bad); }
.g4b { display: grid; grid-template-columns: 1.4fr 1fr .9fr 1fr 1fr; gap: 12px; align-items: start; }
.g4b :deep(input) { width: 100%; }
.seg-c { display: flex; padding: 3px; border-radius: 10px; background: var(--surface-3); gap: 2px; height: 40px; }
.seg-c button { flex: 1; border: 0; border-radius: 8px; background: transparent; font: inherit; font-size: 13px; font-weight: 600; color: var(--ink-3); cursor: pointer; }
.seg-c button.on { background: #fff; color: var(--violeta); box-shadow: 0 1px 3px rgba(15, 23, 42, .12); }
.saldo-f { margin-top: 2px; padding: 2px 8px; border-radius: 99px; background: rgba(255, 255, 255, .2); opacity: 1 !important; }
.nf-pie { display: grid; grid-template-columns: 1fr 1fr 260px; gap: 14px; align-items: stretch; }
.obs-c :deep(textarea) { width: 100%; }
.tot { display: flex; flex-direction: column; justify-content: center; align-items: flex-end; padding: 10px 16px; border-radius: 14px; background: linear-gradient(135deg, var(--violeta), #ec4899); color: #fff; }
.tot span, .tot small { font-size: 12px; opacity: .85; }
.tot b { font-size: 26px; font-variant-numeric: tabular-nums; line-height: 1.2; }
.pdf-caja { position: relative; height: 66vh; border-radius: 12px; overflow: hidden; border: 1px solid var(--line); background: #525659; }
.pdf-caja iframe { width: 100%; height: 100%; border: 0; display: block; }
.pdf-cargando { position: absolute; inset: 0; display: flex; align-items: center; justify-content: center; gap: 10px; color: #fff; font-size: 14px; }
.gira { animation: gira 1s linear infinite; }
@keyframes gira { to { transform: rotate(360deg); } }
.canc { display: flex; flex-direction: column; gap: 10px; }
.canc :deep(textarea) { width: 100%; }
</style>

<style>
/* Sugerencias del catálogo de artículos (teletransportadas al body para no quedar recortadas) */
.sug-art { position: fixed; z-index: 1300; max-height: 320px; overflow: auto; padding: 6px; background: var(--surface, #fff); border: 1px solid var(--line, #e5e5ea); border-radius: 12px; box-shadow: 0 16px 36px rgba(15, 23, 42, .18); }
.sug-t { display: block; padding: 3px 8px 6px; font-size: 10.5px; letter-spacing: .06em; text-transform: uppercase; color: var(--ink-3, #8a8a96); font-weight: 650; }
.sug-op { display: flex; align-items: center; gap: 10px; width: 100%; padding: 7px 8px; border: 0; border-radius: 9px; background: transparent; cursor: pointer; text-align: left; font: inherit; color: var(--ink, #1d1d24); }
.sug-op.marca { background: var(--violeta-soft, #f1efff); }
.sug-cod { flex-shrink: 0; width: 78px; font-family: ui-monospace, monospace; font-size: 11.5px; font-weight: 650; color: var(--violeta, #6d5dfc); }
.sug-tx { flex: 1; min-width: 0; display: flex; flex-direction: column; line-height: 1.25; }
.sug-tx b { font-size: 13px; font-weight: 600; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.sug-tx small { font-size: 11px; color: var(--ink-3, #8a8a96); }
.sug-pre { flex-shrink: 0; font-size: 13px; font-variant-numeric: tabular-nums; }
</style>
