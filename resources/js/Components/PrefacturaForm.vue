<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import { computed, nextTick, reactive, ref, watch } from 'vue';
import Button from 'primevue/button';
import InputText from 'primevue/inputtext';
import Select from 'primevue/select';
import Textarea from 'primevue/textarea';
import Checkbox from 'primevue/checkbox';
import {
    AlertTriangle, Boxes, Calculator, Info, LoaderCircle, NotebookPen, Plus, Save, Search, Settings2, Store, Trash2, Users,
} from '@lucide/vue';
import Campo from '@/Components/Campo.vue';
import Modal from '@/Components/Modal.vue';
import { alerta } from '@/alerta';
import { enviar } from '@/acciones';
import { fecha, getJson } from '@/utils';

interface Op { value: string; label: string }
interface Concepto {
    articulo_id: number | null; nota_venta_id: number | null; clave_prod_serv: string; no_identificacion: string | null; cantidad: number | null; clave_unidad: string;
    unidad: string | null; descripcion: string; valor_unitario: number | null; descuento: number | null; objeto_imp: string; iva: string | null; ret_isr_tasa: string | null; ret_iva_tasa: string | null;
}
interface Cliente { id: number; rfc: string; razon_social: string; nombre_comercial: string | null; codigo_postal: string | null; regimen_fiscal: string | null; uso_cfdi: string | null }
interface Articulo { id: number; codigo: string; descripcion: string; clave_prod_serv: string; clave_unidad: string; unidad: string | null; precio: number; objeto_imp: string; iva: string; tipo: string }
interface Nota { id: number; folio: string; fecha: string; cliente_id: number | null; cliente: string; total: number; conceptos: { cantidad: number; descripcion: string; precio: number; articulo: number | null }[] }

/** Datos que el servidor entrega para capturar una prefactura (GET /prefacturas/nueva, /{id}/editar o /{id}/duplicar). */
export interface DatosPrefactura {
    empresa: { id: number; nombre_corto: string; rfc: string; razon_social: string; regimen: string | null; cp: string | null };
    prefactura: (Record<string, any> & { id: number | null; folio: string | null; origen: string | null; publico: boolean; conceptos: Concepto[] }) | null;
    series: { id: number; serie: string; tipo?: string; siguiente: string; predeterminada: boolean }[];
    clientes: Cliente[]; articulos: Articulo[]; notas: Nota[];
    catalogos: {
        regimenes: (Op & { fisica: boolean; moral: boolean })[]; usos: (Op & { fisica: boolean; moral: boolean; regimenes: string[] })[];
        formas: Op[]; metodos: Op[]; monedas: Op[]; objetos: Op[]; ivas: Op[]; retIsr: Op[]; retIva: Op[]; periodicidades: Op[]; meses: Op[];
        unidades: { clave: string; nombre: string }[]; comunes: { clave: string; descripcion: string }[]; productos: Record<string, string>;
    };
}
/** modo «factura»: la misma captura sirve para timbrar una factura individual (POST /facturar). */
const props = defineProps<DatosPrefactura & { modo?: 'prefactura' | 'factura' }>();
const esFactura = computed(() => props.modo === 'factura');
const emit = defineEmits<{ guardado: [] }>();

const editando = computed(() => !!props.prefactura?.id);
const hoy = () => new Date(Date.now() - new Date().getTimezoneOffset() * 60000).toISOString().slice(0, 10);
const dinero = (n: number) => n.toLocaleString('es-MX', { style: 'currency', currency: form.moneda || 'MXN' });
const r2 = (n: number) => Math.round((n + Number.EPSILON) * 100) / 100;
const normal = (t: string) => t.normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase();

// ===== Formulario =====
const nuevoConcepto = (o: Partial<Concepto> = {}): Concepto => ({
    articulo_id: null, nota_venta_id: null, clave_prod_serv: '', no_identificacion: null, cantidad: 1, clave_unidad: 'H87', unidad: null, descripcion: '',
    valor_unitario: null, descuento: null, objeto_imp: '02', iva: '0.16', ret_isr_tasa: null, ret_iva_tasa: null, ...o,
});
const conceptoPublico = () => nuevoConcepto({ clave_prod_serv: '01010101', clave_unidad: 'ACT', unidad: 'Actividad', descripcion: 'Venta' });
const p = props.prefactura;
const mesActual = String(new Date().getMonth() + 1).padStart(2, '0');
const form = useForm({
    serie_id: (p?.serie_id ?? props.series.find((s) => s.predeterminada)?.id ?? props.series[0]?.id ?? null) as number | null,
    fecha: (p?.fecha ?? hoy()) as string,
    cliente_id: (p?.cliente_id ?? null) as number | null,
    uso_cfdi: (p?.uso_cfdi ?? null) as string | null,
    periodicidad: (p?.periodicidad ?? '04') as string | null,
    meses: (p?.meses ?? mesActual) as string | null,
    anio: (p?.anio ?? new Date().getFullYear()) as number | null,
    metodo_pago: (p?.metodo_pago ?? 'PUE') as string,
    forma_pago: (p?.forma_pago ?? '03') as string,
    moneda: (p?.moneda ?? 'MXN') as string,
    tipo_cambio: (p?.tipo_cambio ?? null) as number | null,
    condiciones: (p?.condiciones ?? '') as string,
    observaciones: (p?.observaciones ?? '') as string,
    conceptos: (p?.conceptos?.length ? p.conceptos.map((c) => ({ ...nuevoConcepto(), ...c })) : [nuevoConcepto()]) as Concepto[],
});
const publico = ref(p ? p.publico : false);

// ===== Receptor =====
const cliente = computed(() => props.clientes.find((c) => c.id === form.cliente_id) ?? null);
const opClientes = computed(() => props.clientes.map((c) => ({ ...c, label: c.razon_social })));
const moral = computed(() => (cliente.value?.rfc.length ?? 13) === 12);
const regimenTxt = (k?: string | null) => (k ? props.catalogos.regimenes.find((r) => r.value === k)?.label ?? k : '—');
const usosValidos = computed(() => {
    if (publico.value) return props.catalogos.usos.filter((u) => u.value === 'S01');
    const c = cliente.value;
    if (!c) return props.catalogos.usos;
    return props.catalogos.usos.filter((u) => (moral.value ? u.moral : u.fisica) && (!c.regimen_fiscal || u.regimenes.includes(c.regimen_fiscal)));
});
const receptor = computed(() => publico.value
    ? { rfc: 'XAXX010101000', nombre: 'PUBLICO EN GENERAL', cp: props.empresa.cp ?? '', regimen: '616' }
    : { rfc: cliente.value?.rfc ?? '', nombre: cliente.value?.razon_social ?? '', cp: cliente.value?.codigo_postal ?? '', regimen: cliente.value?.regimen_fiscal ?? '' });
const faltaDato = computed(() => (!publico.value && cliente.value && (!cliente.value.codigo_postal || !cliente.value.regimen_fiscal)) || (publico.value && !props.empresa.cp));

watch(() => form.cliente_id, (id, antes) => {
    if (id === antes || publico.value) return;
    const c = cliente.value;
    if (c?.uso_cfdi && usosValidos.value.some((u) => u.value === c.uso_cfdi)) form.uso_cfdi = c.uso_cfdi;
    else if (!usosValidos.value.some((u) => u.value === form.uso_cfdi)) form.uso_cfdi = usosValidos.value.find((u) => u.value === 'G03')?.value ?? usosValidos.value[0]?.value ?? null;
});
function elegirReceptor(esPublico: boolean) {
    if (publico.value === esPublico) return;
    publico.value = esPublico;
    // En factura, la serie sigue al receptor: la de público en general o la de facturas
    if (esFactura.value) form.serie_id = (props.series.find((s) => s.tipo === (esPublico ? 'publico' : 'factura')) ?? props.series[0])?.id ?? null;
    if (esPublico) {
        form.cliente_id = null;
        form.uso_cfdi = 'S01';
        // Concepto precargado para la factura global (clave 01010101, unidad ACT, «Venta»)
        if (form.conceptos.every((c) => !c.descripcion.trim() && !c.valor_unitario)) form.conceptos = [conceptoPublico()];
    } else {
        form.uso_cfdi = null;
    }
}
if (publico.value) form.uso_cfdi = 'S01';
const bimestral = computed(() => form.periodicidad === '05');
const opMeses = computed(() => props.catalogos.meses.filter((m) => (Number(m.value) >= 13) === bimestral.value));
watch(bimestral, (b) => {
    const n = Number(form.meses);
    if (b && n <= 12) form.meses = String(12 + Math.ceil(n / 2));
    if (!b && n >= 13) form.meses = String((n - 12) * 2 - 1).padStart(2, '0');
});

// ===== Pago =====
watch(() => form.metodo_pago, (m) => {
    if (m === 'PPD') form.forma_pago = '99';
    else if (form.forma_pago === '99') form.forma_pago = '03';
});
const avisoPago = computed(() => (form.metodo_pago === 'PPD' && form.forma_pago !== '99' ? 'Con PPD la forma de pago debe ser 99 · Por definir.'
    : form.metodo_pago === 'PUE' && form.forma_pago === '99' ? 'Con PUE indica cómo se pagó (no 99).' : ''));

// ===== Cálculo (igual que el servidor) =====
function calc(c: Concepto) {
    const importe = r2((Number(c.cantidad) || 0) * (Number(c.valor_unitario) || 0));
    const descuento = r2(Math.min(Number(c.descuento) || 0, importe));
    const base = importe - descuento;
    const con = c.objeto_imp === '02';
    const tasa = con && c.iva && c.iva !== 'exento' ? Number(c.iva) : 0;
    return {
        importe, descuento, base, iva: r2(base * tasa),
        isr: con && c.ret_isr_tasa ? r2(base * Number(c.ret_isr_tasa)) : 0, retIva: con && c.ret_iva_tasa ? r2(base * Number(c.ret_iva_tasa)) : 0,
    };
}
const totales = computed(() => {
    const t = { subtotal: 0, descuento: 0, iva16: 0, iva8: 0, base0: 0, exento: 0, isr: 0, retIva: 0, total: 0 };
    for (const c of form.conceptos) {
        const x = calc(c);
        t.subtotal += x.importe;
        t.descuento += x.descuento;
        if (c.objeto_imp === '02' && c.iva === '0.16') t.iva16 += x.iva;
        if (c.objeto_imp === '02' && c.iva === '0.08') t.iva8 += x.iva;
        if (c.objeto_imp === '02' && c.iva === '0.00') t.base0 += x.base;
        if (c.objeto_imp === '02' && c.iva === 'exento') t.exento += x.base;
        t.isr += x.isr;
        t.retIva += x.retIva;
    }
    for (const k of Object.keys(t) as (keyof typeof t)[]) t[k] = r2(t[k]);
    t.total = r2(t.subtotal - t.descuento + t.iva16 + t.iva8 - t.isr - t.retIva);
    return t;
});
// Precio por unidad con impuestos (para capturar precios con IVA incluido)
const factor = (c: Concepto) => (c.objeto_imp === '02' ? 1 + (c.iva && c.iva !== 'exento' ? Number(c.iva) : 0) - Number(c.ret_isr_tasa || 0) - Number(c.ret_iva_tasa || 0) : 1);
const conIva = ref(false);
const precioVista = (c: Concepto) => (c.valor_unitario === null ? null : conIva.value ? r2(c.valor_unitario * factor(c)) : c.valor_unitario);
function ponerPrecio(c: Concepto, e: Event) {
    const v = (e.target as HTMLInputElement).value;
    if (v === '') return (c.valor_unitario = null);
    const n = Number(v);
    if (!Number.isFinite(n) || n < 0) return;
    c.valor_unitario = conIva.value ? Math.round((n / factor(c)) * 1e6) / 1e6 : n;
}

// ===== Conceptos =====
const tabla = ref<HTMLElement>();
const descClave = reactive<Record<string, string>>({ ...props.catalogos.productos, ...Object.fromEntries(props.catalogos.comunes.map((x) => [x.clave, x.descripcion])) });
const nombreUnidad = (k: string) => props.catalogos.unidades.find((u) => u.clave === k)?.nombre ?? '';
const IVA_CORTO: Record<string, string> = { '0.16': '16 %', '0.08': '8 %', '0.00': '0 %', exento: 'Exento' };
function agregarConcepto() {
    form.conceptos.push(publico.value ? conceptoPublico() : nuevoConcepto());
    nextTick(() => tabla.value?.querySelector<HTMLInputElement>('tbody tr:last-child input[data-c="desc"]')?.focus());
}
function quitarConcepto(i: number) {
    form.conceptos.splice(i, 1);
    if (!form.conceptos.length) form.conceptos.push(publico.value ? conceptoPublico() : nuevoConcepto());
}
const errConcepto = (i: number) => Object.keys(form.errors).some((k) => k.startsWith(`conceptos.${i}.`));
const errTexto = (i: number) => Object.entries(form.errors).filter(([k]) => k.startsWith(`conceptos.${i}.`)).map(([, v]) => v).join(' · ');
const pendientes = (c: Concepto) => [!/^\d{8}$/.test(c.clave_prod_serv) && 'clave SAT', !c.clave_unidad && 'unidad'].filter(Boolean) as string[];

// Sugerencias del catálogo de artículos al escribir la descripción
const sug = ref<{ i: number; x: number; y: number; w: number; arriba: boolean } | null>(null);
const sugMarca = ref(0);
const sugerencias = computed<Articulo[]>(() => {
    if (!sug.value) return [];
    const palabras = normal(form.conceptos[sug.value.i]?.descripcion.trim() ?? '').split(/\s+/).filter(Boolean);
    return props.articulos.filter((a) => palabras.every((w) => normal(`${a.codigo} ${a.descripcion} ${a.clave_prod_serv}`).includes(w))).slice(0, 8);
});
function abrirSug(i: number, e: Event) {
    if (!props.articulos.length) return;
    const r = (e.target as HTMLElement).getBoundingClientRect();
    const arriba = window.innerHeight - r.bottom < 300;
    sug.value = { i, x: r.left, y: arriba ? window.innerHeight - r.top + 4 : r.bottom + 4, w: Math.max(r.width, 460), arriba };
    sugMarca.value = 0;
}
function escribirDesc(c: Concepto, i: number, e: Event) {
    c.articulo_id = null;
    if (!sug.value || sug.value.i !== i) abrirSug(i, e);
    sugMarca.value = 0;
}
function usarArticulo(a: Articulo) {
    if (!sug.value) return;
    const i = sug.value.i;
    Object.assign(form.conceptos[i], {
        articulo_id: a.id, descripcion: a.descripcion, no_identificacion: a.codigo, clave_prod_serv: a.clave_prod_serv, clave_unidad: a.clave_unidad, unidad: a.unidad,
        valor_unitario: a.precio, objeto_imp: a.objeto_imp, iva: a.objeto_imp === '02' ? a.iva : null,
    });
    sug.value = null;
    nextTick(() => tabla.value?.querySelector<HTMLInputElement>(`tbody tr:nth-child(${i + 1}) input[data-c="cant"]`)?.select());
}
function teclasDesc(e: KeyboardEvent) {
    if (!sug.value || !sugerencias.value.length) return;
    if (e.key === 'ArrowDown') { e.preventDefault(); sugMarca.value = (sugMarca.value + 1) % sugerencias.value.length; }
    else if (e.key === 'ArrowUp') { e.preventDefault(); sugMarca.value = (sugMarca.value - 1 + sugerencias.value.length) % sugerencias.value.length; }
    else if (e.key === 'Enter') { e.preventDefault(); usarArticulo(sugerencias.value[sugMarca.value]); }
    else if (e.key === 'Escape') { e.stopPropagation(); sug.value = null; }
}
const cerrarSug = () => setTimeout(() => (sug.value = null), 120);

// ===== Detalle fiscal del concepto =====
const modalDet = ref(false);
const detIdx = ref(-1);
const det = reactive<Concepto>(nuevoConcepto());
const inverso = ref<number | null>(null);
const satQ = ref('');
const satRes = ref<{ clave: string; descripcion: string }[]>([]);
const buscandoSat = ref(false);
function abrirDetalle(i: number) {
    detIdx.value = i;
    Object.assign(det, JSON.parse(JSON.stringify(form.conceptos[i])));
    inverso.value = null;
    satQ.value = '';
    satRes.value = [];
    modalDet.value = true;
}
let reloj: ReturnType<typeof setTimeout> | undefined;
let pedido = 0;
watch(satQ, (q) => {
    clearTimeout(reloj);
    if (q.trim().length < 2) return (satRes.value = []);
    reloj = setTimeout(async () => {
        const n = ++pedido;
        buscandoSat.value = true;
        try {
            const j = await getJson<{ resultados: { clave: string; descripcion: string }[] }>(`/prefacturas/sat/productos?q=${encodeURIComponent(q.trim())}`);
            if (n === pedido) satRes.value = j.resultados;
        } finally {
            if (n === pedido) buscandoSat.value = false;
        }
    }, 250);
});
function elegirClave(x: { clave: string; descripcion: string }) {
    det.clave_prod_serv = x.clave;
    descClave[x.clave] = x.descripcion;
    satQ.value = '';
    satRes.value = [];
}
const detCalc = computed(() => calc(det));
watch(() => det.objeto_imp, (o) => {
    if (o !== '02') Object.assign(det, { iva: null, ret_isr_tasa: null, ret_iva_tasa: null });
    else if (!det.iva) det.iva = '0.16';
});
function calcularInverso() {
    if (!inverso.value || inverso.value <= 0) return;
    const cant = Number(det.cantidad) || 1;
    det.valor_unitario = Math.round((inverso.value / cant / factor(det)) * 1e6) / 1e6;
}
function aplicarDetalle() {
    if (!/^\d{8}$/.test(det.clave_prod_serv)) return alerta.aviso('Clave de producto', 'La clave de producto o servicio del SAT tiene 8 dígitos.');
    Object.assign(form.conceptos[detIdx.value], JSON.parse(JSON.stringify(det)));
    modalDet.value = false;
}

// ===== Notas de venta =====
const modalNotas = ref(false);
const selNotas = ref<number[]>([]);
const buscaNota = ref('');
const soloCliente = ref(true);
const modoNotas = ref<'nota' | 'detalle'>('nota');
const ivaNotas = ref<'0.16' | '0.00'>('0.16');
const notasEnForm = computed(() => new Set(form.conceptos.map((c) => c.nota_venta_id).filter(Boolean)));
const notasDisponibles = computed(() => {
    const q = normal(buscaNota.value.trim());
    return props.notas.filter((n) => !notasEnForm.value.has(n.id))
        .filter((n) => !(soloCliente.value && form.cliente_id) || n.cliente_id === form.cliente_id)
        .filter((n) => !q || normal(`${n.folio} ${n.cliente} ${n.conceptos.map((c) => c.descripcion).join(' ')}`).includes(q));
});
const totalSel = computed(() => props.notas.filter((n) => selNotas.value.includes(n.id)).reduce((a, n) => a + n.total, 0));
function abrirNotas() {
    selNotas.value = [];
    buscaNota.value = '';
    soloCliente.value = !!form.cliente_id && props.notas.some((n) => n.cliente_id === form.cliente_id);
    modalNotas.value = true;
}
function alternarTodas() {
    const ids = notasDisponibles.value.map((n) => n.id);
    selNotas.value = ids.every((id) => selNotas.value.includes(id)) ? selNotas.value.filter((id) => !ids.includes(id)) : [...new Set([...selNotas.value, ...ids])];
}
function incluirNotas() {
    const elegidas = props.notas.filter((n) => selNotas.value.includes(n.id));
    if (!elegidas.length) return;
    // Los importes de las notas ya incluyen IVA: se desglosa el valor unitario
    const sinIva = (precio: number, iva: string) => Math.round((precio / (1 + (iva === 'exento' ? 0 : Number(iva)))) * 1e6) / 1e6;
    const nuevos: Concepto[] = [];
    for (const n of elegidas) {
        if (modoNotas.value === 'nota') {
            nuevos.push(nuevoConcepto({ nota_venta_id: n.id, no_identificacion: n.folio, clave_prod_serv: '01010101', clave_unidad: 'ACT', unidad: 'Actividad', descripcion: 'Venta',
                cantidad: 1, valor_unitario: sinIva(n.total, ivaNotas.value), iva: ivaNotas.value }));
            continue;
        }
        for (const c of n.conceptos) {
            const a = props.articulos.find((x) => x.id === c.articulo);
            const iva = a ? (a.objeto_imp === '02' ? a.iva : 'exento') : ivaNotas.value;
            nuevos.push(nuevoConcepto({
                nota_venta_id: n.id, articulo_id: a?.id ?? null, no_identificacion: n.folio, descripcion: c.descripcion, cantidad: c.cantidad,
                clave_prod_serv: a?.clave_prod_serv ?? '01010101', clave_unidad: a?.clave_unidad ?? 'H87', unidad: a?.unidad ?? null,
                objeto_imp: a?.objeto_imp ?? '02', iva: a && a.objeto_imp !== '02' ? null : iva, valor_unitario: a && a.objeto_imp !== '02' ? c.precio : sinIva(c.precio, iva),
            }));
        }
    }
    // Reemplaza el renglón vacío inicial
    form.conceptos = [...form.conceptos.filter((c) => c.descripcion.trim() || c.valor_unitario), ...nuevos];
    modalNotas.value = false;
    alerta.exito(`${elegidas.length} nota(s) incluida(s)`, `${nuevos.length} concepto(s) agregado(s) por ${dinero(elegidas.reduce((a, n) => a + n.total, 0))}. Revisa las claves del SAT y la tasa de IVA.`);
}
const folioNota = (id: number | null) => (id ? props.notas.find((n) => n.id === id)?.folio : undefined);

// ===== Guardar =====
const serieSel = computed(() => props.series.find((s) => s.id === form.serie_id));
function guardar(lista: boolean) {
    if (!publico.value && !form.cliente_id) return alerta.aviso('Falta el receptor', 'Elige un cliente del catálogo o cambia a «Público en general».');
    const url = esFactura.value ? '/facturar' : editando.value ? `/prefacturas/${props.prefactura!.id}` : '/prefacturas';
    enviar(form, editando.value && !esFactura.value ? 'put' : 'post', url, {
        transformar: (d) => ({
            ...d, lista, origen: esFactura.value ? 'individual' : undefined, cliente_id: publico.value ? null : d.cliente_id,
            periodicidad: publico.value ? d.periodicidad : null, meses: publico.value ? d.meses : null, anio: publico.value ? d.anio : null,
            tipo_cambio: d.moneda === 'MXN' ? null : d.tipo_cambio,
            conceptos: d.conceptos.filter((c: Concepto) => c.descripcion.trim() || c.valor_unitario),
        }),
        exito: () => emit('guardado'),
    });
}
/** Limpia la captura después de timbrar. */
function reiniciar() {
    form.reset();
    form.clearErrors();
    form.conceptos = [nuevoConcepto()];
    publico.value = false;
}
const conceptosValidos = computed(() => form.conceptos.filter((c) => c.descripcion.trim() || c.valor_unitario));
const etiqueta = (lista: Op[], v: string | null) => (v ? lista.find((o) => o.value === v)?.label ?? v : '—');
/** Revisión previa al timbrado, en el orden en que se captura. */
const revision = computed(() => [
    { ok: publico.value || !!cliente.value, txt: 'Receptor elegido', ayuda: 'Elige un cliente o cambia a «Público en general».' },
    { ok: !faltaDato.value && (publico.value || !!cliente.value), txt: 'Código postal y régimen del receptor', ayuda: publico.value ? 'Falta el código postal de la empresa.' : 'Complétalos en el catálogo de Clientes.' },
    { ok: !!form.uso_cfdi, txt: 'Uso del CFDI', ayuda: 'Elige para qué usará la factura el cliente.' },
    { ok: !avisoPago.value, txt: 'Método y forma de pago', ayuda: avisoPago.value },
    { ok: conceptosValidos.value.length > 0 && conceptosValidos.value.every((c) => (Number(c.cantidad) || 0) > 0 && (Number(c.valor_unitario) || 0) > 0), txt: 'Conceptos con cantidad e importe', ayuda: 'Cada concepto necesita cantidad y precio mayores a cero.' },
    { ok: conceptosValidos.value.length > 0 && conceptosValidos.value.every((c) => !pendientes(c).length), txt: 'Claves del SAT de cada concepto', ayuda: 'Abre el engrane del concepto marcado en amarillo.' },
]);
const resumen = computed(() => ({
    fecha: form.fecha, moneda: form.moneda, uso: etiqueta(usosValidos.value, form.uso_cfdi), metodo: etiqueta(props.catalogos.metodos, form.metodo_pago),
    forma: etiqueta(props.catalogos.formas, form.forma_pago), conceptos: conceptosValidos.value.map((c) => ({ descripcion: c.descripcion || 'Sin descripción', cantidad: Number(c.cantidad) || 0, importe: calc(c).importe })),
    totales: totales.value,
}));
defineExpose({ guardar, reiniciar, procesando: computed(() => form.processing), serieSel, editando, total: computed(() => totales.value.total), receptor: computed(() => receptor.value), publico, conceptosN: computed(() => conceptosValidos.value.length), revision, resumen });
</script>

<template>
    <div class="pf-cuerpo">
                <!-- ===== Receptor ===== -->
                <div class="sec s1">
                    <div class="sec-h">
                        <h3><span class="paso">1</span><span class="h-tx">¿A quién le facturas?<small>Datos fiscales del receptor, tal como están en su constancia de situación fiscal</small></span></h3>
                        <div class="seg" role="tablist">
                            <button type="button" :class="{ on: !publico }" @click="elegirReceptor(false)"><Users :size="14" /> Cliente del catálogo</button>
                            <button type="button" :class="{ on: publico }" @click="elegirReceptor(true)"><Store :size="14" /> Público en general</button>
                        </div>
                    </div>
                    <div class="g-cli" :class="{ pub: publico }">
                    <Campo v-if="!publico" label="Cliente" req :error="form.errors.cliente_id" info="Búscalo por nombre o por RFC. Si no está, agrégalo en Clientes.">
                        <Select v-model="form.cliente_id" :options="opClientes" option-label="label" option-value="id" filter :filter-fields="['razon_social', 'rfc', 'nombre_comercial']"
                            placeholder="Busca por nombre o RFC" empty-filter-message="Ningún cliente coincide" reset-filter-on-hide>
                            <template #option="{ option }"><span class="copt"><b>{{ option.razon_social }}</b><small class="mono">{{ option.rfc }}{{ option.nombre_comercial && option.nombre_comercial !== option.razon_social ? ` · ${option.nombre_comercial}` : '' }}</small></span></template>
                        </Select>
                    </Campo>
                        <Campo label="Uso CFDI" req :error="form.errors.uso_cfdi" :info="publico ? 'Público en general siempre usa S01.' : 'Solo se muestran los usos que aplican al régimen y tipo de persona del receptor.'">
                            <Select v-model="form.uso_cfdi" :options="usosValidos" option-label="label" option-value="value" filter :disabled="publico" placeholder="Elige el uso" />
                        </Campo>
                        <template v-if="publico">
                            <Campo label="Periodicidad" req :error="form.errors.periodicidad"><Select v-model="form.periodicidad" :options="catalogos.periodicidades" option-label="label" option-value="value" /></Campo>
                            <Campo :label="bimestral ? 'Bimestre' : 'Mes'" req :error="form.errors.meses"><Select v-model="form.meses" :options="opMeses" option-label="label" option-value="value" /></Campo>
                            <Campo label="Año" req :error="form.errors.anio"><input class="p-inputtext p-component" v-model.number="form.anio" type="number" :min="2021" :max="new Date().getFullYear() + 1" /></Campo>
                        </template>
                    </div>
                    <div class="rec">
                        <div><span>RFC</span><b class="mono">{{ receptor.rfc || '—' }}</b></div>
                        <div class="ancho"><span>Nombre o razón social</span><b>{{ receptor.nombre || '—' }}</b></div>
                        <div><span>Código postal fiscal</span><b class="mono" :class="{ falta: (cliente || publico) && !receptor.cp }">{{ receptor.cp || (cliente || publico ? 'Falta' : '—') }}</b></div>
                        <div class="ancho"><span>Régimen fiscal</span><b :class="{ falta: cliente && !receptor.regimen }">{{ receptor.regimen ? regimenTxt(receptor.regimen) : cliente ? 'Falta' : '—' }}</b></div>
                    </div>
                    <div v-if="faltaDato" class="banda warn"><AlertTriangle :size="15" /> {{ publico ? 'La empresa no tiene código postal registrado (lugar de expedición). Captúralo en Empresas › Datos fiscales.' : 'Al cliente le falta código postal o régimen fiscal: complétalo en Clientes antes de guardar.' }}</div>
                </div>

                <div v-if="!esFactura" class="banda info"><Info :size="16" /> Preparación de datos pendiente de revisión fiscal y timbrado. Captura los conceptos con su clave del SAT y su tasa de IVA, o incluye las notas de venta que deseas facturar; guarda la prefactura para recuperarla después.</div>

                <!-- ===== Comprobante ===== -->
                <div class="sec s2">
                    <h3><span class="paso">2</span><span class="h-tx">Datos del comprobante<small>Serie, fecha y cómo te va a pagar el cliente</small></span></h3>
                    <div class="g4">
                        <Campo label="Serie" req :error="form.errors.serie_id" :info="editando ? 'El folio no cambia al editar.' : undefined">
                            <Select v-model="form.serie_id" :options="series" option-label="serie" option-value="id" :disabled="editando">
                                <template #option="{ option }">{{ option.serie }} <small class="muted">· sigue {{ option.siguiente }}</small></template>
                            </Select>
                        </Campo>
                        <Campo label="Fecha" req :error="form.errors.fecha"><InputText v-model="form.fecha" type="date" /></Campo>
                        <Campo label="Método de pago" req :error="form.errors.metodo_pago"><Select v-model="form.metodo_pago" :options="catalogos.metodos" option-label="label" option-value="value" /></Campo>
                        <Campo label="Forma de pago" req :error="form.errors.forma_pago || avisoPago" :info="form.metodo_pago === 'PPD' ? 'Pago diferido o en parcialidades: la forma es 99 y se paga con complemento de pago.' : undefined">
                            <Select v-model="form.forma_pago" :options="catalogos.formas" option-label="label" option-value="value" filter />
                        </Campo>
                        <Campo label="Moneda" req :error="form.errors.moneda"><Select v-model="form.moneda" :options="catalogos.monedas" option-label="label" option-value="value" /></Campo>
                        <Campo v-if="form.moneda !== 'MXN'" label="Tipo de cambio" req :error="form.errors.tipo_cambio"><input class="p-inputtext p-component" v-model.number="form.tipo_cambio" type="number" step="0.0001" min="0" placeholder="0.0000" /></Campo>
                        <Campo label="Condiciones de pago" :error="form.errors.condiciones" :class="form.moneda !== 'MXN' ? 'span2' : 'span3'"><InputText v-model="form.condiciones" maxlength="255" placeholder="Opcional · ej. Crédito a 30 días" /></Campo>
                    </div>
                </div>

                <!-- ===== Conceptos ===== -->
                <div class="sec s3">
                    <div class="sec-h">
                        <h3><span class="paso">3</span><span class="h-tx">¿Qué le vendes?<small>{{ articulos.length ? 'Escribe en la descripción para buscar en tu catálogo; el engrane abre la clave del SAT y las retenciones' : 'Descripción, cantidad y precio; el engrane abre la clave del SAT y las retenciones' }}</small></span></h3>
                        <span style="flex: 1" />
                        <label class="con-iva"><Checkbox v-model="conIva" binary input-id="con-iva" /> <span>Precios con IVA incluido</span></label>
                        <Button size="small" severity="secondary" outlined type="button" :disabled="!notas.length" v-tooltip.top="notas.length ? '' : 'No hay notas de venta vigentes sin prefactura'" @click="abrirNotas">
                            <NotebookPen :size="15" /> Incluir notas de venta <span v-if="notas.length" class="cnt">{{ notas.length }}</span>
                        </Button>
                        <Button size="small" type="button" @click="agregarConcepto"><Plus :size="15" /> Agregar concepto</Button>
                    </div>
                    <div v-if="form.errors.conceptos" class="banda warn"><AlertTriangle :size="15" /> {{ form.errors.conceptos }}</div>
                    <div ref="tabla" class="conc">
                        <table>
                            <colgroup><col style="width: 34px" /><col /><col style="width: 90px" /><col style="width: 150px" /><col style="width: 128px" /><col style="width: 96px" /><col style="width: 120px" /><col style="width: 70px" /></colgroup>
                            <thead><tr><th>#</th><th>Descripción · clave SAT</th><th class="num">Cantidad</th><th>Unidad</th><th class="num">{{ conIva ? 'Precio c/IVA' : 'Valor unitario' }}</th><th>IVA</th><th class="num">Importe</th><th /></tr></thead>
                            <tbody>
                                <tr v-for="(c, i) in form.conceptos" :key="i" :class="{ mal: errConcepto(i) }" v-tooltip.top="errConcepto(i) ? errTexto(i) : ''">
                                    <td class="muted">{{ i + 1 }}</td>
                                    <td>
                                        <div class="desc-c">
                                            <span v-if="c.articulo_id" class="chip-art" v-tooltip.top="'Del catálogo de artículos'"><Boxes :size="13" /></span>
                                            <input v-model="c.descripcion" data-c="desc" maxlength="1000" :placeholder="articulos.length ? 'Busca en el catálogo o escribe el concepto' : 'Descripción del concepto'" aria-label="Descripción" autocomplete="off"
                                                @focus="abrirSug(i, $event)" @input="escribirDesc(c, i, $event)" @keydown="teclasDesc" @blur="cerrarSug" />
                                        </div>
                                        <button type="button" class="meta" @click="abrirDetalle(i)">
                                            <span v-if="/^\d{8}$/.test(c.clave_prod_serv)" class="mono clave">{{ c.clave_prod_serv }}</span>
                                            <span v-if="/^\d{8}$/.test(c.clave_prod_serv)" class="cdesc">{{ descClave[c.clave_prod_serv] ?? 'Clave del SAT' }}</span>
                                            <span v-else class="pend"><AlertTriangle :size="11" /> Elegir clave del SAT</span>
                                            <span v-if="c.no_identificacion" class="tag">No. ident. {{ c.no_identificacion }}</span>
                                            <span v-if="c.nota_venta_id" class="tag nota"><NotebookPen :size="11" /> {{ folioNota(c.nota_venta_id) ?? 'Nota de venta' }}</span>
                                            <span v-if="c.objeto_imp !== '02'" class="tag">Objeto {{ c.objeto_imp }}</span>
                                            <span v-if="c.ret_isr_tasa || c.ret_iva_tasa" class="tag ret">Con retenciones</span>
                                            <span v-if="c.descuento" class="tag">Desc. {{ dinero(Number(c.descuento)) }}</span>
                                        </button>
                                    </td>
                                    <td><input v-model.number="c.cantidad" data-c="cant" type="number" min="0" step="any" class="num" aria-label="Cantidad" /></td>
                                    <td>
                                        <select v-model="c.clave_unidad" aria-label="Unidad" class="sel">
                                            <option v-for="u in catalogos.unidades" :key="u.clave" :value="u.clave">{{ u.clave }} · {{ u.nombre }}</option>
                                        </select>
                                    </td>
                                    <td><input :value="precioVista(c)" type="number" min="0" step="any" class="num" placeholder="0.00" :aria-label="conIva ? 'Precio con IVA' : 'Valor unitario'" @change="ponerPrecio(c, $event)" /></td>
                                    <td>
                                        <select v-if="c.objeto_imp === '02'" v-model="c.iva" aria-label="Tasa de IVA" class="sel">
                                            <option v-for="o in catalogos.ivas" :key="o.value" :value="o.value">{{ IVA_CORTO[o.value] ?? o.label }}</option>
                                        </select>
                                        <span v-else class="muted noobj">No objeto</span>
                                    </td>
                                    <td class="num imp">{{ dinero(calc(c).importe) }}<small v-if="calc(c).iva">+ IVA {{ dinero(calc(c).iva) }}</small></td>
                                    <td>
                                        <div class="fil-acc">
                                            <button type="button" class="cfg" :class="{ pend: pendientes(c).length }" :aria-label="'Datos fiscales del concepto ' + (i + 1)" v-tooltip.left="pendientes(c).length ? `Falta: ${pendientes(c).join(', ')}` : 'Claves del SAT, retenciones y cálculo inverso'" @click="abrirDetalle(i)"><Settings2 :size="15" /></button>
                                            <button type="button" class="quitar" aria-label="Quitar concepto" v-tooltip.left="'Quitar'" @click="quitarConcepto(i)"><Trash2 :size="15" /></button>
                                        </div>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>

                <!-- ===== Totales ===== -->
                <div class="pie-g" :class="{ solo: esFactura }">
                    <Campo label="Observaciones internas" :info="esFactura ? 'No se imprimen en la factura; solo las ve tu equipo.' : 'No se imprimen como parte del CFDI; quedan en la prefactura para quien la revise.'" :error="form.errors.observaciones">
                        <Textarea v-model="form.observaciones" rows="5" maxlength="2000" auto-resize placeholder="Aclaraciones para la revisión, referencias de pago, pendientes…" />
                    </Campo>
                    <div v-if="!esFactura" class="tot">
                        <div><span>Subtotal</span><b>{{ dinero(totales.subtotal) }}</b></div>
                        <div v-if="totales.descuento"><span>Descuento</span><b>−{{ dinero(totales.descuento) }}</b></div>
                        <div><span>Traslado IVA tasa 0.160000</span><b>{{ dinero(totales.iva16) }}</b></div>
                        <div v-if="totales.iva8"><span>Traslado IVA tasa 0.080000</span><b>{{ dinero(totales.iva8) }}</b></div>
                        <div><span>Traslado IVA tasa 0.000000</span><b>{{ dinero(0) }}<small v-if="totales.base0">base {{ dinero(totales.base0) }}</small></b></div>
                        <div v-if="totales.exento"><span>IVA exento</span><b>base {{ dinero(totales.exento) }}</b></div>
                        <div v-if="totales.isr"><span>Retención ISR</span><b>−{{ dinero(totales.isr) }}</b></div>
                        <div v-if="totales.retIva"><span>Retención IVA</span><b>−{{ dinero(totales.retIva) }}</b></div>
                        <div class="final"><span>Total</span><b>{{ dinero(totales.total) }} <small>{{ form.moneda }}</small></b></div>
                    </div>
                </div>
    </div>

    <!-- Detalle fiscal del concepto -->
    <Modal v-model="modalDet" :titulo="`Concepto ${detIdx + 1} · datos para el CFDI`" :sub="det.descripcion || 'Sin descripción'" :icono="Settings2" ancho="lg">
        <div class="det">
            <Campo label="Clave de producto o servicio (SAT)" req info="Busca por palabra o por clave en el catálogo c_ClaveProdServ.">
                <div class="sat">
                    <div class="sat-sel">
                        <span v-if="/^\d{8}$/.test(det.clave_prod_serv)" class="mono clave">{{ det.clave_prod_serv }}</span>
                        <span>{{ descClave[det.clave_prod_serv] ?? (det.clave_prod_serv ? 'Clave capturada' : 'Sin clave') }}</span>
                    </div>
                    <span class="sat-q"><Search :size="15" /><input v-model="satQ" placeholder="Buscar: consulta, laboratorio, 851215…" aria-label="Buscar clave del SAT" />
                        <LoaderCircle v-if="buscandoSat" :size="15" class="gira" /></span>
                    <div v-if="satRes.length" class="sat-res">
                        <button v-for="x in satRes" :key="x.clave" type="button" @click="elegirClave(x)"><span class="mono">{{ x.clave }}</span>{{ x.descripcion }}</button>
                    </div>
                    <div v-else-if="!satQ" class="comunes">
                        <small>Comunes:</small>
                        <button v-for="x in catalogos.comunes.slice(0, 10)" :key="x.clave" type="button" class="chip" :class="{ on: det.clave_prod_serv === x.clave }" v-tooltip.top="x.descripcion" @click="elegirClave(x)">{{ x.clave }}</button>
                    </div>
                </div>
            </Campo>
            <div class="g3">
                <Campo label="No. identificación" info="Código interno, SKU o folio del ticket."><InputText v-model="det.no_identificacion" maxlength="40" /></Campo>
                <Campo label="Clave unidad" req>
                    <Select v-model="det.clave_unidad" :options="catalogos.unidades" option-value="clave" :option-label="(u: any) => `${u.clave} · ${u.nombre}`" filter />
                </Campo>
                <Campo label="Unidad (texto)" info="Opcional, como se imprime."><InputText v-model="det.unidad" maxlength="40" :placeholder="nombreUnidad(det.clave_unidad)" /></Campo>
            </div>
            <div class="g3">
                <Campo label="Objeto de impuesto" req><Select v-model="det.objeto_imp" :options="catalogos.objetos" option-label="label" option-value="value" /></Campo>
                <Campo label="Traslado IVA" :req="det.objeto_imp === '02'"><Select v-model="det.iva" :options="catalogos.ivas" option-label="label" option-value="value" :disabled="det.objeto_imp !== '02'" placeholder="No aplica" /></Campo>
                <Campo label="Descuento ($)"><input class="p-inputtext p-component" v-model.number="det.descuento" type="number" min="0" step="0.01" placeholder="0.00" /></Campo>
            </div>
            <div class="g3">
                <Campo label="Retención ISR" info="Ej. servicios profesionales a personas morales."><Select v-model="det.ret_isr_tasa" :options="catalogos.retIsr" option-label="label" option-value="value" show-clear placeholder="Sin retención" :disabled="det.objeto_imp !== '02'" /></Campo>
                <Campo label="Retención IVA"><Select v-model="det.ret_iva_tasa" :options="catalogos.retIva" option-label="label" option-value="value" show-clear placeholder="Sin retención" :disabled="det.objeto_imp !== '02'" /></Campo>
                <Campo label="Cantidad y valor unitario">
                    <div class="cv"><input class="p-inputtext p-component" v-model.number="det.cantidad" type="number" min="0" step="any" /><input class="p-inputtext p-component" v-model.number="det.valor_unitario" type="number" min="0" step="any" placeholder="0.00" /></div>
                </Campo>
            </div>
            <div class="inv">
                <Calculator :size="18" />
                <div class="inv-t"><b>Cálculo inverso de impuestos</b><small>Escribe el importe final que debe pagar el cliente por este concepto y se obtiene el valor unitario antes de impuestos.</small></div>
                <input class="p-inputtext p-component" v-model.number="inverso" type="number" min="0" step="0.01" placeholder="Importe final" aria-label="Importe final con impuestos" @keydown.enter.prevent="calcularInverso" />
                <Button severity="secondary" outlined type="button" :disabled="!inverso" @click="calcularInverso">Calcular</Button>
            </div>
            <div class="det-res">
                <span>Importe <b>{{ dinero(detCalc.importe) }}</b></span>
                <span v-if="detCalc.descuento">Descuento <b>−{{ dinero(detCalc.descuento) }}</b></span>
                <span>IVA <b>{{ dinero(detCalc.iva) }}</b></span>
                <span v-if="detCalc.isr">Ret. ISR <b>−{{ dinero(detCalc.isr) }}</b></span>
                <span v-if="detCalc.retIva">Ret. IVA <b>−{{ dinero(detCalc.retIva) }}</b></span>
                <span class="fin">Total del concepto <b>{{ dinero(r2(detCalc.base + detCalc.iva - detCalc.isr - detCalc.retIva)) }}</b></span>
            </div>
        </div>
        <template #pie>
            <Button severity="secondary" text @click="modalDet = false">Cancelar</Button>
            <Button @click="aplicarDetalle"><Save :size="16" /> Aplicar al concepto</Button>
        </template>
    </Modal>

    <!-- Notas de venta -->
    <Modal v-model="modalNotas" titulo="Incluir notas de venta" sub="Notas vigentes de la empresa que aún no están en otra prefactura" :icono="NotebookPen" ancho="lg">
        <div class="nts">
            <div class="nts-h">
                <span class="sat-q"><Search :size="15" /><input v-model="buscaNota" placeholder="Folio, cliente o concepto" aria-label="Buscar nota" /></span>
                <label v-if="form.cliente_id" class="con-iva"><Checkbox v-model="soloCliente" binary input-id="solo-cli" /> <span>Solo de {{ cliente?.razon_social }}</span></label>
            </div>
            <div class="nts-l">
                <table>
                    <thead><tr><th style="width: 36px"><Checkbox :model-value="notasDisponibles.length > 0 && notasDisponibles.every((n) => selNotas.includes(n.id))" binary aria-label="Seleccionar todas" @update:model-value="alternarTodas" /></th><th>Folio</th><th>Fecha</th><th>Cliente</th><th>Conceptos</th><th class="num">Total</th></tr></thead>
                    <tbody>
                        <tr v-for="n in notasDisponibles" :key="n.id" :class="{ on: selNotas.includes(n.id) }" @click="selNotas = selNotas.includes(n.id) ? selNotas.filter((x) => x !== n.id) : [...selNotas, n.id]">
                            <td @click.stop><Checkbox v-model="selNotas" :value="n.id" :aria-label="`Nota ${n.folio}`" /></td>
                            <td class="mono"><b>{{ n.folio }}</b></td>
                            <td>{{ fecha(n.fecha) }}</td>
                            <td class="ell">{{ n.cliente }}</td>
                            <td class="ell muted">{{ n.conceptos.map((c) => c.descripcion).join(', ') }}</td>
                            <td class="num"><b>{{ dinero(n.total) }}</b></td>
                        </tr>
                        <tr v-if="!notasDisponibles.length"><td colspan="6" class="vacio">No hay notas que coincidan.</td></tr>
                    </tbody>
                </table>
            </div>
            <div class="nts-op">
                <div><b>¿Cómo incluirlas?</b>
                    <label :class="{ on: modoNotas === 'nota' }"><input v-model="modoNotas" type="radio" value="nota" /> Un concepto por nota <small>(clave 01010101, unidad ACT, «Venta», No. ident. = folio)</small></label>
                    <label :class="{ on: modoNotas === 'detalle' }"><input v-model="modoNotas" type="radio" value="detalle" /> Detallar los conceptos de cada nota <small>(usa las claves del catálogo de artículos)</small></label>
                </div>
                <div><b>IVA de los importes</b>
                    <label :class="{ on: ivaNotas === '0.16' }"><input v-model="ivaNotas" type="radio" value="0.16" /> Incluyen IVA 16 %</label>
                    <label :class="{ on: ivaNotas === '0.00' }"><input v-model="ivaNotas" type="radio" value="0.00" /> Tasa 0 %</label>
                </div>
            </div>
        </div>
        <template #pie>
            <span class="muted">{{ selNotas.length }} nota(s) · {{ dinero(totalSel) }}</span>
            <span style="flex: 1" />
            <Button severity="secondary" text @click="modalNotas = false">Cancelar</Button>
            <Button :disabled="!selNotas.length" @click="incluirNotas"><Plus :size="16" /> Incluir {{ selNotas.length || '' }} nota(s)</Button>
        </template>
    </Modal>

    <Teleport to="body">
        <div v-if="sug && sugerencias.length" class="sug-art" :style="{ left: sug.x + 'px', width: sug.w + 'px', [sug.arriba ? 'bottom' : 'top']: sug.y + 'px' }">
            <small class="sug-t">Catálogo de artículos · ↑ ↓ y Enter para elegir</small>
            <button v-for="(a, k) in sugerencias" :key="a.id" type="button" class="sug-op" :class="{ marca: k === sugMarca }" @mousedown.prevent="usarArticulo(a)" @mouseenter="sugMarca = k">
                <span class="sug-cod">{{ a.codigo }}</span>
                <span class="sug-tx"><b>{{ a.descripcion }}</b><small>{{ a.clave_prod_serv }} · {{ a.clave_unidad }}{{ a.unidad ? ` ${a.unidad}` : '' }} · IVA {{ a.objeto_imp === '02' ? IVA_CORTO[a.iva] : 'no objeto' }}</small></span>
                <b class="sug-pre">{{ dinero(a.precio) }}<small> + imp.</small></b>
            </button>
        </div>
    </Teleport>
</template>

<style scoped>
.pf-cuerpo { display: flex; flex-direction: column; gap: 18px; padding: 2px 2px 6px; }
.sec { --c: var(--violeta); --c2: #a78bfa; --suave: #f4f2ff; position: relative; display: flex; flex-direction: column; gap: 12px; padding: 18px 20px 18px 22px; border: 1px solid var(--line); border-radius: 18px;
    background: linear-gradient(180deg, var(--suave), var(--surface, #fff) 90px); overflow: hidden; transition: box-shadow .25s, transform .25s, border-color .25s;
    animation: subir .45s cubic-bezier(.2, .8, .2, 1) both; }
.sec::before { content: ''; position: absolute; inset: 0 auto 0 0; width: 4px; background: linear-gradient(180deg, var(--c), var(--c2)); }
.sec:hover, .sec:focus-within { box-shadow: 0 14px 34px -14px color-mix(in srgb, var(--c) 45%, transparent); border-color: color-mix(in srgb, var(--c) 35%, var(--line)); }
.sec.s2 { --c: #0d9488; --c2: #22d3ee; --suave: #ecfdf9; animation-delay: .07s; }
.sec.s3 { --c: #db2777; --c2: #f59e0b; --suave: #fff1f6; animation-delay: .14s; }
.sec :deep(.p-select:focus-within), .sec :deep(.p-inputtext:focus) { border-color: var(--c); box-shadow: 0 0 0 3px color-mix(in srgb, var(--c) 18%, transparent); }
@keyframes subir { from { opacity: 0; transform: translateY(14px); } to { opacity: 1; transform: none; } }
@keyframes latido { 0%, 100% { box-shadow: 0 0 0 0 color-mix(in srgb, var(--c) 45%, transparent); } 50% { box-shadow: 0 0 0 7px transparent; } }
.g-cli { display: grid; grid-template-columns: minmax(0, 2fr) minmax(0, 1fr); gap: 12px; }
.g-cli.pub { grid-template-columns: repeat(4, minmax(0, 1fr)); }
.sec h3 { display: flex; align-items: center; gap: 10px; font-size: 15px; font-weight: 700; margin: 0; }
.paso { display: inline-grid; place-items: center; flex: 0 0 30px; height: 30px; border-radius: 10px; background: linear-gradient(135deg, var(--c), var(--c2)); color: #fff; font-size: 14px; font-weight: 800;
    box-shadow: 0 6px 14px -6px var(--c); animation: latido 2.6s ease-in-out infinite; }
.h-tx { display: flex; flex-direction: column; line-height: 1.2; }
.h-tx small { font-size: 12px; font-weight: 500; color: var(--ink-3); margin-top: 2px; }
.sec h3 .lucide { color: var(--violeta); }
.sec-h { display: flex; align-items: center; gap: 10px; flex-wrap: wrap; }
.sec-h small { font-size: 12px; display: inline-flex; align-items: center; gap: 3px; }
.seg { margin-left: auto; display: inline-flex; padding: 3px; border-radius: 11px; background: var(--surface-3); gap: 2px; }
.seg button { display: inline-flex; align-items: center; gap: 6px; height: 30px; padding: 0 12px; border: 0; border-radius: 8px; background: transparent; font: inherit; font-size: 12.5px; font-weight: 600; color: var(--ink-3); cursor: pointer; }
.seg button { transition: background .2s, color .2s, box-shadow .2s; }
.seg button.on { background: linear-gradient(135deg, var(--violeta), #a855f7); color: #fff; box-shadow: 0 4px 12px -4px var(--violeta); }
.copt { display: flex; flex-direction: column; line-height: 1.25; }
.copt small { color: var(--ink-3); font-size: 11.5px; }
.rec { display: grid; grid-template-columns: 1fr 2fr 1fr 2fr; gap: 1px; border: 1px solid var(--line); border-radius: 12px; overflow: hidden; background: var(--line); }
.rec > div { background: var(--surface, #fff); padding: 9px 12px; display: flex; flex-direction: column; gap: 2px; min-width: 0; transition: background .3s; }
.rec > div:hover { background: var(--suave); }
.rec span { font-size: 10.5px; letter-spacing: .06em; text-transform: uppercase; color: var(--c); font-weight: 700; }
.rec b { font-size: 13px; font-weight: 600; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.rec b.falta { color: var(--bad); }
.g4 { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 12px; }
.g3 { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 12px; }
.span2 { grid-column: span 2; }
.span3 { grid-column: span 3; }
.banda { display: flex; align-items: center; gap: 8px; padding: 10px 14px; border-radius: 12px; font-size: 13px; }
.banda.info { background: #e6f6f4; color: #115e59; border: 1px solid #b9e6df; }
.banda.warn { background: var(--warn-soft); color: var(--warn); }
.banda .lucide { flex-shrink: 0; }
.con-iva { display: inline-flex; align-items: center; gap: 7px; font-size: 12.5px; font-weight: 600; color: var(--ink-2); cursor: pointer; }
.cnt { display: inline-grid; place-items: center; min-width: 20px; height: 18px; padding: 0 5px; border-radius: 99px; background: var(--violeta); color: #fff; font-size: 11px; }

.conc { border: 1px solid var(--line); border-radius: 14px; overflow: hidden; }
.conc table { width: 100%; border-collapse: collapse; table-layout: fixed; font-size: 13px; }
.conc th { background: var(--suave); text-align: left; font-size: 10.5px; letter-spacing: .06em; text-transform: uppercase; color: var(--ink-3); padding: 8px; border-bottom: 1px solid var(--line); }
.conc td { padding: 4px 6px; border-bottom: 1px solid var(--line); vertical-align: top; }
.conc tbody tr:last-child td { border-bottom: 0; }
.conc th.num, .conc td.num { text-align: right; }
.conc td.muted { padding-top: 12px; text-align: center; }
.conc input, .conc .sel { width: 100%; border: 1px solid transparent; background: transparent; border-radius: 8px; padding: 7px 8px; font: inherit; color: inherit; outline: none; }
.conc .sel { cursor: pointer; padding: 7px 4px; text-overflow: ellipsis; }
.conc input:hover, .conc .sel:hover { border-color: var(--line); }
.conc input:focus, .conc .sel:focus { border-color: var(--violeta); background: var(--surface); box-shadow: 0 0 0 3px var(--violeta-soft); }
.conc input.num { text-align: right; }
.conc tr.mal td { background: #fff7f7; }
.conc tbody tr { animation: subir .3s ease both; transition: background .2s; }
.conc tbody tr:hover td { background: color-mix(in srgb, var(--suave) 70%, transparent); }
.conc td.imp { font-weight: 650; padding: 11px 10px 0 0; font-variant-numeric: tabular-nums; }
.conc td.imp small { display: block; font-weight: 500; font-size: 11px; color: var(--ink-3); }
.noobj { display: block; padding: 11px 4px 0; font-size: 12px; }
.desc-c { display: flex; align-items: center; gap: 2px; }
.desc-c input { flex: 1; min-width: 0; font-weight: 600; }
.chip-art { display: grid; place-items: center; width: 24px; height: 24px; border-radius: 7px; background: var(--violeta-soft); color: var(--violeta); flex-shrink: 0; }
.meta { display: flex; align-items: center; gap: 6px; flex-wrap: wrap; width: 100%; padding: 0 8px 6px; border: 0; background: none; font: inherit; font-size: 11.5px; color: var(--ink-3); cursor: pointer; text-align: left; }
.meta:hover .cdesc { color: var(--violeta); text-decoration: underline; }
.meta .clave { font-weight: 700; color: var(--violeta); }
.meta .cdesc { max-width: 340px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.meta .pend { display: inline-flex; align-items: center; gap: 4px; font-weight: 700; color: var(--warn); }
.meta .tag { display: inline-flex; align-items: center; gap: 3px; padding: 0 7px; border-radius: 99px; background: var(--surface-3); font-size: 10.5px; font-weight: 600; color: var(--ink-2); }
.meta .tag.nota { background: #fef3c7; color: #92400e; }
.meta .tag.ret { background: #fce7f3; color: #9d174d; }
.fil-acc { display: flex; gap: 2px; padding-top: 3px; }
.fil-acc button { display: inline-grid; place-items: center; width: 28px; height: 28px; border: 0; border-radius: 8px; background: transparent; color: var(--ink-3); cursor: pointer; }
.fil-acc .cfg:hover { background: var(--violeta-soft); color: var(--violeta); }
.fil-acc .cfg.pend { background: var(--warn-soft); color: var(--warn); }
.fil-acc .quitar:hover { background: var(--bad-soft); color: var(--bad); }

.pie-g { display: grid; grid-template-columns: 1fr 360px; gap: 16px; align-items: start; }
.pie-g.solo { grid-template-columns: 1fr; padding: 16px 20px; border: 1px solid var(--line); border-radius: 18px; background: linear-gradient(180deg, #fffbeb, var(--surface, #fff) 70px); animation: subir .45s .2s cubic-bezier(.2, .8, .2, 1) both; }
.pie-g :deep(textarea) { width: 100%; }
.tot { border: 1px solid var(--line); border-radius: 14px; overflow: hidden; }
.tot > div { display: flex; justify-content: space-between; align-items: baseline; gap: 10px; padding: 7px 14px; font-size: 12.5px; border-bottom: 1px dashed var(--line); }
.tot span { color: var(--ink-2); font-weight: 650; text-transform: uppercase; font-size: 11px; letter-spacing: .03em; }
.tot b { font-variant-numeric: tabular-nums; font-weight: 650; text-align: right; }
.tot b small { display: block; font-size: 10.5px; color: var(--ink-3); font-weight: 500; }
.tot .final { border: 0; background: linear-gradient(135deg, var(--violeta), #ec4899); color: #fff; padding: 12px 14px; }
.tot .final span { color: #fff; font-size: 12px; }
.tot .final b { font-size: 22px; }
.tot .final b small { display: inline; color: #fff; opacity: .85; font-size: 12px; }

.det { display: flex; flex-direction: column; gap: 12px; }
.sat { display: flex; flex-direction: column; gap: 8px; }
.sat-sel { display: flex; align-items: center; gap: 8px; padding: 8px 12px; border-radius: 10px; background: var(--violeta-soft); font-size: 13px; font-weight: 600; color: #3b2fc0; }
.sat-sel .clave { font-weight: 800; }
.sat-q { display: flex; align-items: center; gap: 8px; height: 38px; padding: 0 12px; border: 1px solid var(--line-2); border-radius: 10px; background: #fff; color: var(--ink-3); }
.sat-q input { flex: 1; border: 0; outline: none; font: inherit; font-size: 13px; color: var(--ink); background: transparent; min-width: 0; }
.sat-q:focus-within { border-color: var(--violeta); box-shadow: 0 0 0 3px var(--violeta-soft); }
.sat-res { max-height: 200px; overflow: auto; border: 1px solid var(--line); border-radius: 10px; }
.sat-res button { display: flex; gap: 10px; width: 100%; padding: 7px 12px; border: 0; border-bottom: 1px solid var(--line); background: #fff; font: inherit; font-size: 12.5px; text-align: left; cursor: pointer; }
.sat-res button:hover { background: var(--violeta-soft); }
.sat-res .mono { font-weight: 700; color: var(--violeta); flex-shrink: 0; }
.comunes { display: flex; align-items: center; flex-wrap: wrap; gap: 5px; }
.comunes small { color: var(--ink-3); font-size: 11.5px; margin-right: 2px; }
.chip { height: 24px; padding: 0 9px; border-radius: 99px; border: 1px solid var(--line-2); background: #fff; font: inherit; font-family: ui-monospace, monospace; font-size: 11.5px; cursor: pointer; }
.chip.on, .chip:hover { border-color: var(--violeta); color: var(--violeta); background: var(--violeta-soft); }
.cv { display: grid; grid-template-columns: 80px 1fr; gap: 6px; }
.cv :deep(input) { width: 100%; }
.inv { display: flex; align-items: center; gap: 12px; padding: 10px 14px; border-radius: 12px; border: 1px dashed #c9bfff; background: #faf9ff; color: var(--violeta); }
.inv-t { flex: 1; display: flex; flex-direction: column; color: var(--ink); }
.inv-t small { color: var(--ink-3); font-size: 11.5px; }
.inv :deep(input) { width: 140px; }
.det-res { display: flex; flex-wrap: wrap; gap: 6px 18px; padding: 10px 14px; border-radius: 12px; background: var(--surface-2); font-size: 12.5px; color: var(--ink-2); }
.det-res b { font-variant-numeric: tabular-nums; color: var(--ink); }
.det-res .fin { margin-left: auto; }
.det-res .fin b { color: var(--violeta); font-size: 14px; }

.nts { display: flex; flex-direction: column; gap: 10px; }
.nts-h { display: flex; align-items: center; gap: 14px; }
.nts-h .sat-q { flex: 1; }
.nts-l { max-height: 40vh; overflow: auto; border: 1px solid var(--line); border-radius: 12px; }
.nts-l table { width: 100%; border-collapse: collapse; font-size: 12.5px; table-layout: fixed; }
.nts-l th { position: sticky; top: 0; z-index: 1; background: var(--surface-2); text-align: left; font-size: 10.5px; letter-spacing: .05em; text-transform: uppercase; color: var(--ink-3); padding: 8px; border-bottom: 1px solid var(--line); }
.nts-l td { padding: 7px 8px; border-bottom: 1px solid var(--line); cursor: pointer; }
.nts-l tr.on td { background: var(--violeta-soft); }
.nts-l .num { text-align: right; font-variant-numeric: tabular-nums; width: 110px; }
.nts-l th:nth-child(2) { width: 100px; } .nts-l th:nth-child(3) { width: 96px; } .nts-l th:nth-child(4) { width: 190px; }
.ell { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.vacio { text-align: center; color: var(--ink-3); padding: 24px !important; cursor: default !important; }
.nts-op { display: grid; grid-template-columns: 1.6fr 1fr; gap: 14px; }
.nts-op > div { display: flex; flex-direction: column; gap: 4px; padding: 10px 12px; border-radius: 12px; background: var(--surface-2); font-size: 12.5px; }
.nts-op label { display: flex; align-items: baseline; gap: 7px; flex-wrap: wrap; padding: 4px 8px; border-radius: 8px; cursor: pointer; }
.nts-op label.on { background: #fff; box-shadow: 0 1px 3px rgba(15, 23, 42, .1); font-weight: 600; }
.nts-op small { color: var(--ink-3); font-weight: 400; }
.gira { animation: gira 1s linear infinite; color: var(--violeta); }
@keyframes gira { to { transform: rotate(360deg); } }
@media (max-width: 1100px) { .g-cli, .g-cli.pub { grid-template-columns: 1fr 1fr; } .g4 { grid-template-columns: repeat(2, minmax(0, 1fr)); } .rec { grid-template-columns: 1fr 1fr; } .pie-g { grid-template-columns: 1fr; } .span3 { grid-column: span 2; } }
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
.sug-pre small { font-size: 10.5px; font-weight: 500; color: var(--ink-3, #8a8a96); }
</style>
