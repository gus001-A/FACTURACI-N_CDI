<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { computed, reactive, ref, watch } from 'vue';
import Button from 'primevue/button';
import Select from 'primevue/select';
import InputText from 'primevue/inputtext';
import { AlertTriangle, BadgeCheck, Download, Eye, Info, NotebookPen, Plus, Store, Trash2, X } from '@lucide/vue';
import PageHeader from '@/Components/PageHeader.vue';
import Campo from '@/Components/Campo.vue';
import Modal from '@/Components/Modal.vue';
import FacturaEmitida from '@/Components/FacturaEmitida.vue';
import { alerta } from '@/alerta';
import { fecha } from '@/utils';
import { baseDesdeTotal, descargarCsv, dinero, hoy, r2 } from '@/facturar';

interface Op { value: string; label: string }
interface Nota { id: number; folio: string; fecha: string; total: number; con16: number; tasa0: number; exento: number }
interface Venta { clave: number; ident: string; con16: number; tasa0: number; exento: number; nota_venta_id: number | null }
const props = defineProps<{
    empresa: { id: number; nombre_corto: string; rfc: string; razon_social: string; regimen: string | null; cp: string | null };
    series: { id: number; serie: string; tipo: string; siguiente: string; predeterminada: boolean }[];
    notas: Nota[];
    catalogos: { formas: Op[]; metodos: Op[]; periodicidades: Op[]; meses: Op[] };
}>();

// ===== Datos de la factura =====
const ahora = new Date();
const datos = reactive({
    serie_id: props.series[0]?.id ?? null as number | null,
    fecha: hoy(),
    periodicidad: '04',
    meses: String(ahora.getMonth() + 1).padStart(2, '0'),
    anio: ahora.getFullYear(),
    forma_pago: '01',
    metodo_pago: 'PUE',
});
const bimestral = computed(() => datos.periodicidad === '05');
const opMeses = computed(() => props.catalogos.meses.filter((m) => (Number(m.value) >= 13) === bimestral.value));
watch(bimestral, (b) => (datos.meses = b ? '13' : String(ahora.getMonth() + 1).padStart(2, '0')));
const serieSel = computed(() => props.series.find((s) => s.id === datos.serie_id));
const formasPue = computed(() => props.catalogos.formas.filter((f) => (datos.metodo_pago === 'PPD' ? f.value === '99' : f.value !== '99')));
watch(() => datos.metodo_pago, (m) => (datos.forma_pago = m === 'PPD' ? '99' : datos.forma_pago === '99' ? '01' : datos.forma_pago));

// ===== Ventas (se guardan en este navegador para no perder la captura) =====
const llave = `sifac:publico:${props.empresa.id}`;
const notasIds = new Set(props.notas.map((n) => n.id));
const guardadas: Venta[] = JSON.parse(localStorage.getItem(llave) ?? '[]');
// Notas que ya se facturaron (o ya no existen) se quitan de la captura guardada
const ventas = ref<Venta[]>(guardadas.filter((v) => !v.nota_venta_id || notasIds.has(v.nota_venta_id)));
watch(ventas, (v) => localStorage.setItem(llave, JSON.stringify(v)), { deep: true });
let sig = Math.max(0, ...ventas.value.map((v) => v.clave)) + 1;

const nueva = reactive({ ident: '', con16: null as number | null, tasa0: null as number | null });
const identRef = ref<any>();
function agregar() {
    const ident = nueva.ident.trim();
    const con16 = r2(Number(nueva.con16) || 0);
    const tasa0 = r2(Number(nueva.tasa0) || 0);
    if (!ident) return alerta.aviso('Falta el número', 'Escribe el número de ticket o nota (identificador de la venta).');
    if (con16 <= 0 && tasa0 <= 0) return alerta.aviso('Falta el importe', 'Captura el importe con IVA 16 % incluido, el importe a tasa 0 %, o ambos.');
    if (ventas.value.some((v) => v.ident === ident)) return alerta.aviso('Número repetido', `La venta ${ident} ya está en la lista.`);
    ventas.value.push({ clave: sig++, ident: ident.slice(0, 40), con16, tasa0, exento: 0, nota_venta_id: null });
    Object.assign(nueva, { ident: '', con16: null, tasa0: null });
    identRef.value?.$el?.focus();
}
const quitar = (v: Venta) => (ventas.value = ventas.value.filter((x) => x !== v));
async function limpiar() {
    if (ventas.value.length && (await alerta.confirmar('¿Limpiar las ventas?', 'Se quitan todas las ventas capturadas en esta factura.', { aceptar: 'Sí, limpiar', peligro: true }))) ventas.value = [];
}

// ===== Traer notas de venta a público en general =====
const modalNotas = ref(false);
const selNotas = ref<number[]>([]);
const soloPeriodo = ref(true);
const enPeriodo = (n: Nota) => {
    const [a, m] = n.fecha.split('-').map(Number);
    if (a !== Number(datos.anio)) return false;
    const mes = Number(datos.meses);
    return mes >= 13 ? Math.ceil(m / 2) === mes - 12 : m === mes;
};
const notasDisponibles = computed(() => props.notas.filter((n) => !ventas.value.some((v) => v.nota_venta_id === n.id) && (!soloPeriodo.value || enPeriodo(n))));
function abrirNotas() {
    selNotas.value = notasDisponibles.value.map((n) => n.id);
    modalNotas.value = true;
}
function traerNotas() {
    for (const n of props.notas.filter((x) => selNotas.value.includes(x.id))) {
        ventas.value.push({ clave: sig++, ident: n.folio, con16: n.con16, tasa0: n.tasa0, exento: n.exento, nota_venta_id: n.id });
    }
    modalNotas.value = false;
}

// ===== Conceptos y totales (un ticket genera un concepto por tasa) =====
const concepto = (v: Venta, monto: number, iva: string, tasa: number) => ({
    clave_prod_serv: '01010101', no_identificacion: v.ident, cantidad: 1, clave_unidad: 'ACT', unidad: 'Actividad', descripcion: 'Venta',
    valor_unitario: tasa ? baseDesdeTotal(monto, tasa) : monto, descuento: 0, objeto_imp: '02', iva, nota_venta_id: v.nota_venta_id, articulo_id: null,
});
const conceptos = computed(() => ventas.value.flatMap((v) => [
    ...(v.con16 > 0 ? [concepto(v, v.con16, '0.16', 0.16)] : []),
    ...(v.tasa0 > 0 ? [concepto(v, v.tasa0, '0.00', 0)] : []),
    ...(v.exento > 0 ? [concepto(v, v.exento, 'exento', 0)] : []),
]));
const totales = computed(() => {
    const t = { subtotal: 0, iva16: 0, tasa0: 0, exento: 0, total: 0 };
    for (const c of conceptos.value) {
        t.subtotal += c.valor_unitario;
        if (c.iva === '0.16') t.iva16 += r2(c.valor_unitario * 0.16);
        if (c.iva === '0.00') t.tasa0 += c.valor_unitario;
        if (c.iva === 'exento') t.exento += c.valor_unitario;
    }
    t.total = r2(t.subtotal + t.iva16);
    return t;
});
const hayExento = computed(() => ventas.value.some((v) => v.exento > 0));

function csv() {
    descargarCsv(`Ventas publico en general ${datos.anio}-${datos.meses}.csv`, [
        ['Ticket / nota', 'Concepto', 'Con IVA 16 %', 'Tasa 0 %', 'Exento', 'Total'],
        ...ventas.value.map((v) => [v.ident, 'Venta', v.con16.toFixed(2), v.tasa0.toFixed(2), v.exento.toFixed(2), (v.con16 + v.tasa0 + v.exento).toFixed(2)]),
    ]);
}

// ===== Vista previa y timbrado =====
const modalVista = ref(false);
const timbrando = ref(false);
const errores = ref<Record<string, string>>({});
function vistaPrevia() {
    if (!ventas.value.length) return alerta.aviso('Sin ventas', 'Agrega al menos una venta o trae las notas de venta del periodo.');
    if (conceptos.value.length > 300) return alerta.aviso('Demasiados conceptos', `Son ${conceptos.value.length} conceptos; una factura admite máximo 300. Divide las ventas en dos facturas.`);
    if (!props.empresa.cp) return alerta.aviso('Falta el código postal', 'La empresa no tiene código postal (lugar de expedición). Captúralo en Empresas.');
    modalVista.value = true;
}
function timbrar() {
    timbrando.value = true;
    errores.value = {};
    router.post('/facturar', {
        origen: 'publico', serie_id: datos.serie_id, fecha: datos.fecha, cliente_id: null, uso_cfdi: 'S01', periodicidad: datos.periodicidad, meses: datos.meses, anio: datos.anio,
        metodo_pago: datos.metodo_pago, forma_pago: datos.forma_pago, moneda: 'MXN', conceptos: conceptos.value,
    }, {
        preserveScroll: true,
        onSuccess: (p: any) => {
            if (p.props.flash?.factura) {
                ventas.value = [];
                modalVista.value = false;
            }
        },
        onError: (e: any) => {
            errores.value = e;
            alerta.errores(e);
        },
        onFinish: () => (timbrando.value = false),
    });
}
const nombreMes = computed(() => opMeses.value.find((m) => m.value === datos.meses)?.label ?? datos.meses);
</script>

<template>
    <div class="page libre">
        <PageHeader titulo="Público en general" desc="Factura global: los datos de público en general ya vienen precargados; solo indica el periodo, la forma de pago y las ventas." :icono="Store" />

        <section class="panel bloque anim">
            <h3>Datos de la factura</h3>
            <p class="receptor">PÚBLICO EN GENERAL · RFC XAXX010101000 · Régimen 616 · Uso S01 · CP {{ empresa.cp || '—' }} · MXN</p>
            <div v-if="!empresa.cp" class="banda warn"><AlertTriangle :size="15" /> La empresa no tiene código postal registrado: captúralo en Empresas antes de timbrar.</div>
            <div class="g7">
                <Campo label="Serie" :error="errores.serie_id">
                    <Select v-model="datos.serie_id" :options="series" option-label="serie" option-value="id">
                        <template #option="{ option }">{{ option.serie }} <small class="muted">· sigue {{ option.siguiente }}</small></template>
                    </Select>
                </Campo>
                <Campo label="Fecha" :error="errores.fecha"><InputText v-model="datos.fecha" type="date" /></Campo>
                <Campo label="Periodicidad" :error="errores.periodicidad"><Select v-model="datos.periodicidad" :options="catalogos.periodicidades" option-label="label" option-value="value" /></Campo>
                <Campo :label="bimestral ? 'Bimestre' : 'Mes'" :error="errores.meses"><Select v-model="datos.meses" :options="opMeses" option-label="label" option-value="value" /></Campo>
                <Campo label="Año" :error="errores.anio"><input v-model.number="datos.anio" class="p-inputtext p-component" type="number" min="2021" :max="ahora.getFullYear() + 1" /></Campo>
                <Campo label="Método" :error="errores.metodo_pago"><Select v-model="datos.metodo_pago" :options="catalogos.metodos" option-label="value" option-value="value" /></Campo>
                <Campo label="Forma de pago" :error="errores.forma_pago"><Select v-model="datos.forma_pago" :options="formasPue" option-label="label" option-value="value" filter /></Campo>
            </div>
        </section>

        <section class="panel bloque anim">
            <div class="sec-h">
                <h3>Agregar venta</h3>
                <span style="flex: 1" />
                <Button size="small" severity="secondary" outlined :disabled="!notas.length" @click="abrirNotas"><NotebookPen :size="15" /> Traer notas de venta <span v-if="notas.length" class="cnt">{{ notas.length }}</span></Button>
            </div>
            <p class="muted ayuda"><Info :size="13" /> Un ticket puede generar dos conceptos, separados por tasa. Descripción CFDI: Venta · Cantidad: 1 · Unidad: ACT · Clave: 01010101 · Objeto: 02.</p>
            <form class="captura" @submit.prevent="agregar">
                <Campo label="Clave de producto o servicio"><InputText model-value="01010101" disabled /></Campo>
                <Campo label="Unidad"><InputText model-value="ACT" disabled /></Campo>
                <Campo label="Número identificador"><InputText ref="identRef" v-model="nueva.ident" maxlength="40" placeholder="Número de ticket o nota" /></Campo>
                <Campo label="Importe con IVA 16 % incluido"><input v-model.number="nueva.con16" class="p-inputtext p-component num" type="number" min="0" step="0.01" placeholder="0.00" /></Campo>
                <Campo label="Importe a tasa IVA 0 %"><input v-model.number="nueva.tasa0" class="p-inputtext p-component num" type="number" min="0" step="0.01" placeholder="0.00" /></Campo>
                <Campo label="Concepto"><InputText model-value="Venta" disabled /></Campo>
                <Button type="submit"><Plus :size="16" /> Agregar venta</Button>
            </form>

            <div class="kpis">
                <div class="kpi c1"><span>Subtotal</span><b>{{ dinero(totales.subtotal) }}</b></div>
                <div class="kpi c2"><span>Traslado IVA 16 %</span><b>{{ dinero(totales.iva16) }}</b></div>
                <div class="kpi c3"><span>Traslado IVA tasa 0 %</span><b>{{ dinero(0) }}</b><small>base {{ dinero(totales.tasa0) }}<template v-if="totales.exento"> · exento {{ dinero(totales.exento) }}</template></small></div>
                <div class="kpi c4"><span>Total</span><b>{{ dinero(totales.total) }}</b><small>{{ ventas.length }} venta(s) · {{ conceptos.length }} concepto(s)</small></div>
            </div>
            <div v-if="errores.conceptos" class="banda warn"><AlertTriangle :size="15" /> {{ errores.conceptos }}</div>

            <div class="vista">
                <table>
                    <thead><tr><th>Ticket / nota</th><th>Concepto</th><th class="der">Con IVA 16 %</th><th class="der">Tasa 0 %</th><th v-if="hayExento" class="der">Exento</th><th class="der">Total</th><th /></tr></thead>
                    <tbody>
                        <tr v-for="v in ventas" :key="v.clave">
                            <td class="mono"><b>{{ v.ident }}</b> <span v-if="v.nota_venta_id" class="pill borde mini"><NotebookPen :size="11" /> nota</span></td>
                            <td>Venta</td>
                            <td class="der num">{{ v.con16 ? dinero(v.con16) : '—' }}</td>
                            <td class="der num">{{ v.tasa0 ? dinero(v.tasa0) : '—' }}</td>
                            <td v-if="hayExento" class="der num">{{ v.exento ? dinero(v.exento) : '—' }}</td>
                            <td class="der num"><b>{{ dinero(v.con16 + v.tasa0 + v.exento) }}</b></td>
                            <td class="der"><button type="button" class="quitar" aria-label="Quitar venta" v-tooltip.left="'Quitar'" @click="quitar(v)"><Trash2 :size="15" /></button></td>
                        </tr>
                        <tr v-if="!ventas.length"><td :colspan="hayExento ? 7 : 6" class="muted vacio">Sin ventas capturadas.</td></tr>
                    </tbody>
                </table>
            </div>
            <div class="acciones">
                <Button :disabled="!ventas.length" @click="vistaPrevia"><Eye :size="16" /> Vista previa de factura</Button>
                <Button severity="secondary" outlined :disabled="!ventas.length" @click="csv"><Download :size="16" /> Descargar ventas CSV</Button>
                <Button severity="secondary" text :disabled="!ventas.length" @click="limpiar"><X :size="16" /> Limpiar ventas</Button>
                <span style="flex: 1" />
                <small class="muted">La captura se guarda en este navegador hasta que timbres.</small>
            </div>
        </section>

        <!-- Notas de venta -->
        <Modal v-model="modalNotas" titulo="Traer notas de venta" sub="Notas a público en general vigentes que aún no se facturan; el importe se separa por la tasa de IVA de cada artículo" :icono="NotebookPen" ancho="lg">
            <label class="solo"><input v-model="soloPeriodo" type="checkbox" @change="selNotas = notasDisponibles.map((n) => n.id)" /> Solo las de {{ nombreMes.toLowerCase() }} {{ datos.anio }}</label>
            <div class="vista">
                <table>
                    <thead><tr><th><input type="checkbox" :checked="notasDisponibles.length > 0 && selNotas.length === notasDisponibles.length" @change="selNotas = selNotas.length === notasDisponibles.length ? [] : notasDisponibles.map((n) => n.id)" /></th><th>Nota</th><th>Fecha</th><th class="der">Con IVA 16 %</th><th class="der">Tasa 0 %</th><th class="der">Exento</th><th class="der">Total</th></tr></thead>
                    <tbody>
                        <tr v-for="n in notasDisponibles" :key="n.id">
                            <td><input v-model="selNotas" type="checkbox" :value="n.id" /></td>
                            <td class="mono"><b>{{ n.folio }}</b></td><td>{{ fecha(n.fecha) }}</td>
                            <td class="der num">{{ dinero(n.con16) }}</td><td class="der num">{{ dinero(n.tasa0) }}</td><td class="der num">{{ dinero(n.exento) }}</td><td class="der num"><b>{{ dinero(n.total) }}</b></td>
                        </tr>
                        <tr v-if="!notasDisponibles.length"><td colspan="7" class="muted vacio">No hay notas a público pendientes {{ soloPeriodo ? 'en este periodo' : '' }}.</td></tr>
                    </tbody>
                </table>
            </div>
            <template #pie>
                <Button severity="secondary" text @click="modalNotas = false">Cancelar</Button>
                <Button :disabled="!selNotas.length" @click="traerNotas"><Plus :size="16" /> Agregar {{ selNotas.length }} nota(s)</Button>
            </template>
        </Modal>

        <!-- Vista previa -->
        <Modal v-model="modalVista" titulo="Vista previa de la factura global" :sub="`Público en general · ${nombreMes} ${datos.anio} · ${datos.metodo_pago} · forma ${datos.forma_pago}`" :icono="Eye" ancho="lg">
            <div class="previa">
                <div class="cajas">
                    <div><span>Emisor</span><b>{{ empresa.razon_social }}</b><small class="mono">{{ empresa.rfc }} · régimen {{ empresa.regimen }}</small></div>
                    <div><span>Receptor</span><b>PÚBLICO EN GENERAL</b><small class="mono">XAXX010101000 · 616 · S01 · CP {{ empresa.cp }}</small></div>
                    <div><span>Folio</span><b>{{ serieSel?.siguiente ?? '—' }}</b><small>Fecha {{ fecha(datos.fecha) }}</small></div>
                </div>
                <div class="vista">
                    <table>
                        <thead><tr><th>Clave</th><th>No. ident.</th><th>Cant.</th><th>Unidad</th><th>Descripción</th><th class="der">Valor unitario</th><th>IVA</th></tr></thead>
                        <tbody>
                            <tr v-for="(c, i) in conceptos" :key="i"><td class="mono">01010101</td><td class="mono">{{ c.no_identificacion }}</td><td>1</td><td>ACT</td><td>Venta</td><td class="der num">{{ dinero(c.valor_unitario) }}</td><td>{{ c.iva === 'exento' ? 'Exento' : c.iva === '0.16' ? '16 %' : '0 %' }}</td></tr>
                        </tbody>
                    </table>
                </div>
                <div class="tot">
                    <div><span>Subtotal</span><b>{{ dinero(totales.subtotal) }}</b></div>
                    <div><span>IVA 16 %</span><b>{{ dinero(totales.iva16) }}</b></div>
                    <div><span>IVA tasa 0 %</span><b>{{ dinero(0) }}</b></div>
                    <div class="final"><span>Total</span><b>{{ dinero(totales.total) }}</b></div>
                </div>
            </div>
            <template #pie>
                <Button severity="secondary" text @click="modalVista = false">Seguir editando</Button>
                <Button :loading="timbrando" @click="timbrar"><BadgeCheck :size="16" /> Timbrar factura</Button>
            </template>
        </Modal>

        <FacturaEmitida />
    </div>
</template>

<style scoped>
.bloque { padding: 16px 20px; margin-bottom: 14px; display: flex; flex-direction: column; gap: 10px; }
.bloque h3 { margin: 0; font-size: 16px; }
.receptor { margin: 0; color: var(--ink-3); font-size: 13px; }
.g7 { display: grid; grid-template-columns: 110px 150px 1fr 1fr 100px 110px 1.4fr; gap: 10px; }
.g7 :deep(.p-select), .g7 :deep(.p-inputtext), .captura :deep(.p-inputtext) { width: 100%; }
.sec-h { display: flex; align-items: center; gap: 10px; }
.cnt { background: var(--violeta); color: #fff; border-radius: 999px; padding: 0 7px; font-size: 11px; margin-left: 4px; }
.ayuda { display: flex; align-items: center; gap: 6px; margin: 0; font-size: 12.5px; }
.captura { display: grid; grid-template-columns: 110px 70px 1.2fr 1.2fr 1.2fr 100px auto; gap: 10px; align-items: end; }
.num { text-align: right; font-variant-numeric: tabular-nums; }
.kpis { margin: 4px 0 0; }
.banda { display: flex; align-items: center; gap: 8px; padding: 9px 12px; border-radius: 10px; font-size: 12.5px; }
.banda.warn { background: var(--warn-soft, #fff7e6); color: var(--warn, #b45309); }
.vista { max-height: 44vh; overflow: auto; border: 1px solid var(--line); border-radius: 12px; }
.vista table { width: 100%; border-collapse: collapse; font-size: 13px; }
.vista th { position: sticky; top: 0; background: var(--surface-2, #f7f7fa); text-align: left; padding: 8px 10px; font-size: 11px; text-transform: uppercase; letter-spacing: .04em; color: var(--ink-3); z-index: 1; }
.vista td { padding: 7px 10px; border-top: 1px solid var(--line); }
.der { text-align: right; }
.vacio { text-align: center; padding: 18px; }
.mini { font-size: 10px; padding: 0 6px; }
.quitar { display: inline-grid; place-items: center; width: 28px; height: 28px; border-radius: 8px; border: 0; cursor: pointer; background: var(--bad-soft); color: var(--bad); }
.acciones { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; }
.solo { display: flex; align-items: center; gap: 7px; margin-bottom: 10px; font-size: 13px; cursor: pointer; }
.solo input, .vista input[type='checkbox'] { accent-color: var(--violeta); width: 15px; height: 15px; }
.previa { display: flex; flex-direction: column; gap: 12px; }
.cajas { display: grid; grid-template-columns: repeat(3, 1fr); gap: 10px; }
.cajas div { display: flex; flex-direction: column; gap: 2px; border: 1px solid var(--line); border-radius: 12px; padding: 9px 12px; font-size: 13px; }
.cajas span { font-size: 11px; text-transform: uppercase; letter-spacing: .06em; color: var(--violeta); font-weight: 700; }
.tot { align-self: flex-end; width: 300px; display: flex; flex-direction: column; gap: 5px; font-size: 13px; }
.tot div { display: flex; justify-content: space-between; }
.tot .final { border-top: 1.5px solid var(--ink); padding-top: 5px; font-size: 16px; }
@media (max-width: 1100px) { .g7, .captura { grid-template-columns: 1fr 1fr 1fr; } }
</style>
