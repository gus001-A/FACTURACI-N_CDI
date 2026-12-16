<script setup lang="ts">
import { subir } from '@/carga';
import { router } from '@inertiajs/vue3';
import { computed, reactive, ref, watch } from 'vue';
import Button from 'primevue/button';
import Select from 'primevue/select';
import InputText from 'primevue/inputtext';
import { AlertTriangle, BadgeCheck, CheckCheck, Download, Eye, FileSpreadsheet, MousePointerClick, PencilLine, Upload, UploadCloud, X } from '@lucide/vue';
import PageHeader from '@/Components/PageHeader.vue';
import Campo from '@/Components/Campo.vue';
import Modal from '@/Components/Modal.vue';
import FacturaEmitida from '@/Components/FacturaEmitida.vue';
import { alerta } from '@/alerta';
import { baseDesdeTotal, dinero, hoy, r2 } from '@/facturar';

interface Op { value: string; label: string }
interface Uso extends Op { fisica: boolean; moral: boolean; regimenes: string[] }
interface Cliente { id: number; rfc: string; razon_social: string; nombre_comercial: string | null; codigo_postal: string | null; regimen_fiscal: string | null; uso_cfdi: string | null }
interface Bloque { n: number; nota: string; clave: string; unidad: string; importe: number; objeto: string; total_excel: number | null; partidas: number; descripcion: string; avisos: string[]; revisado: boolean }
const props = defineProps<{
    empresa: { id: number; nombre_corto: string; rfc: string; razon_social: string; regimen: string | null; cp: string | null };
    series: { id: number; serie: string; tipo: string; siguiente: string; predeterminada: boolean }[];
    clientes: Cliente[];
    catalogos: { formas: Op[]; metodos: Op[]; regimenes: Op[]; usos: Uso[]; unidades: { clave: string; nombre: string }[] };
}>();

// ===== Paso 1: cliente y pago =====
const datos = reactive({
    cliente_id: null as number | null,
    uso_cfdi: null as string | null,
    metodo_pago: 'PPD',
    forma_pago: '99',
    serie_id: props.series[0]?.id ?? null as number | null,
    fecha: hoy(),
    condiciones: '',
});
const opClientes = computed(() => props.clientes.map((c) => ({ ...c, label: `${c.razon_social} · ${c.rfc}` })));
const cliente = computed(() => props.clientes.find((c) => c.id === datos.cliente_id) ?? null);
const usosValidos = computed(() => {
    const c = cliente.value;
    if (!c) return props.catalogos.usos;
    const moral = c.rfc.length === 12;
    return props.catalogos.usos.filter((u) => (moral ? u.moral : u.fisica) && (!c.regimen_fiscal || u.regimenes.includes(c.regimen_fiscal)));
});
watch(cliente, (c) => {
    if (c?.uso_cfdi && usosValidos.value.some((u) => u.value === c.uso_cfdi)) datos.uso_cfdi = c.uso_cfdi;
    else if (!usosValidos.value.some((u) => u.value === datos.uso_cfdi)) datos.uso_cfdi = usosValidos.value.find((u) => u.value === 'G03')?.value ?? usosValidos.value[0]?.value ?? null;
});
const formas = computed(() => props.catalogos.formas.filter((f) => (datos.metodo_pago === 'PPD' ? f.value === '99' : f.value !== '99')));
watch(() => datos.metodo_pago, (m) => (datos.forma_pago = m === 'PPD' ? '99' : datos.forma_pago === '99' ? '03' : datos.forma_pago));
const regimenTxt = (k?: string | null) => (k ? props.catalogos.regimenes.find((r) => r.value === k)?.label ?? k : '—');
const faltaDato = computed(() => !!cliente.value && (!cliente.value.codigo_postal || !cliente.value.regimen_fiscal));
const listo1 = computed(() => !!cliente.value && !faltaDato.value && !!datos.uso_cfdi && !!datos.forma_pago);
const serieSel = computed(() => props.series.find((s) => s.id === datos.serie_id));

// ===== Paso 2: Excel =====
const archivo = ref<HTMLInputElement>();
const leyendo = ref(false);
const nombreArchivo = ref('');
const bloques = ref<Bloque[]>([]);
const arrastrando = ref(false);
function leer(e: Event) {
    const f = (e.target as HTMLInputElement).files?.[0];
    (e.target as HTMLInputElement).value = '';
    if (f) leerArchivo(f);
}
function soltar(e: DragEvent) {
    arrastrando.value = false;
    const f = e.dataTransfer?.files?.[0];
    if (!f) return;
    if (!listo1.value) return alerta.aviso('Primero el paso 1', 'Elige el cliente y la forma de pago antes de subir el Excel.');
    if (!/\.(xlsx|xls|csv)$/i.test(f.name)) return alerta.aviso('Archivo no válido', 'Sube un Excel (.xlsx o .xls) o un CSV.');
    leerArchivo(f);
}
async function leerArchivo(f: File) {
    if (bloques.value.length && !(await alerta.confirmar('¿Reemplazar las notas?', 'Se quitan las notas leídas del archivo anterior y tus cambios.', { aceptar: 'Sí, leer el nuevo' }))) return;
    leyendo.value = true;
    const fd = new FormData();
    fd.append('archivo', f);
    try {
        const { ok, status, json: j } = await subir('/facturar/masiva/leer', fd, { titulo: 'Cargando Excel de facturación masiva', exito: false });
        if ((j as any)?.cancelada) return;
        if (!ok) return; // el modal de carga ya explica el error
        bloques.value = j.bloques.map((b: Bloque) => ({ ...b, revisado: false }));
        nombreArchivo.value = j.archivo;
        const conAviso = bloques.value.filter((b) => b.avisos.length).length;
        alerta.exito(`${bloques.value.length} nota(s) leídas`, conAviso ? `${conAviso} tienen avisos: revísalas antes de timbrar.` : 'Revisa cada concepto y márcalo como revisado.');
    } catch {
        alerta.error('No se pudo leer el archivo', 'Revisa tu conexión e inténtalo de nuevo.');
    } finally {
        leyendo.value = false;
    }
}
async function quitarArchivo() {
    if (await alerta.confirmar('¿Quitar las notas?', 'Se quitan las notas leídas y tus cambios.', { aceptar: 'Sí, quitar', peligro: true })) {
        bloques.value = [];
        nombreArchivo.value = '';
    }
}
const marcarTodos = () => bloques.value.forEach((b) => (b.revisado = true));
const unidadTxt = (k: string) => props.catalogos.unidades.find((u) => u.clave === k)?.nombre;

// ===== Conceptos y totales (importe con IVA 16 % incluido) =====
const conceptos = computed(() => bloques.value.map((b) => ({
    clave_prod_serv: b.clave, no_identificacion: b.nota, cantidad: 1, clave_unidad: b.unidad, unidad: unidadTxt(b.unidad) ?? null, descripcion: b.descripcion.trim(),
    // Objeto 02: el importe trae IVA 16 % incluido; objeto 01: el importe es el valor sin impuestos
    valor_unitario: b.objeto === '02' ? baseDesdeTotal(Number(b.importe) || 0, 0.16) : r2(Number(b.importe) || 0), descuento: 0, objeto_imp: b.objeto, iva: b.objeto === '02' ? '0.16' : null, articulo_id: null, nota_venta_id: null,
})));
const totales = computed(() => {
    let subtotal = 0, iva = 0;
    for (const c of conceptos.value) {
        subtotal += c.valor_unitario;
        if (c.objeto_imp === '02') iva += r2(c.valor_unitario * 0.16);
    }
    return { subtotal: r2(subtotal), iva: r2(iva), total: r2(subtotal + iva) };
});
const revisados = computed(() => bloques.value.filter((b) => b.revisado).length);
const invalido = (b: Bloque) => !/^\d{8}$/.test(b.clave) || !(Number(b.importe) > 0) || !b.descripcion.trim() || !unidadTxt(b.unidad);

// ===== Vista previa y timbrado =====
const modalVista = ref(false);
const timbrando = ref(false);
function vistaPrevia() {
    if (!listo1.value) return alerta.aviso('Falta el cliente', 'Elige el cliente, el uso de CFDI y la forma de pago (paso 1).');
    const mal = bloques.value.filter(invalido);
    if (mal.length) return alerta.aviso('Hay conceptos incompletos', `Revisa las notas ${mal.map((b) => b.nota).slice(0, 8).join(', ')}: falta clave (8 dígitos), unidad válida, descripción o importe.`);
    if (revisados.value < bloques.value.length) return alerta.aviso('Falta revisar', `Marca como revisados los ${bloques.value.length - revisados.value} concepto(s) pendientes.`);
    modalVista.value = true;
}
function timbrar() {
    timbrando.value = true;
    router.post('/facturar', {
        origen: 'masiva', serie_id: datos.serie_id, fecha: datos.fecha, cliente_id: datos.cliente_id, uso_cfdi: datos.uso_cfdi, metodo_pago: datos.metodo_pago, forma_pago: datos.forma_pago,
        moneda: 'MXN', condiciones: datos.condiciones || null, conceptos: conceptos.value,
    }, {
        preserveScroll: true,
        onSuccess: (p: any) => {
            if (p.props.flash?.factura) {
                bloques.value = [];
                nombreArchivo.value = '';
                modalVista.value = false;
            }
        },
        onError: (e: any) => alerta.errores(e),
        onFinish: () => (timbrando.value = false),
    });
}
</script>

<template>
    <div class="page libre">
        <PageHeader titulo="Facturación masiva" desc="Una factura con varias notas a un cliente: elige el cliente y el pago, sube el Excel y revisa cada concepto." :icono="FileSpreadsheet">
            <a href="/facturar/masiva/plantilla"><Button severity="success" outlined><Download :size="16" /> Descargar plantilla</Button></a>
        </PageHeader>

        <section class="panel bloque anim">
            <h3><span class="paso">1</span> Cliente y pago</h3>
            <div class="g4">
                <Campo label="Cliente" req :span="2">
                    <Select v-model="datos.cliente_id" :options="opClientes" option-label="label" option-value="id" filter filter-placeholder="Buscar por nombre o RFC" placeholder="Elige el cliente" />
                </Campo>
                <Campo label="Uso de CFDI" req><Select v-model="datos.uso_cfdi" :options="usosValidos" option-label="label" option-value="value" filter placeholder="Uso" /></Campo>
                <Campo label="Serie"><Select v-model="datos.serie_id" :options="series" option-label="serie" option-value="id" /></Campo>
                <Campo label="Método de pago" req info="PPD: pago en parcialidades o diferido (forma 99, por definir)"><Select v-model="datos.metodo_pago" :options="catalogos.metodos" option-label="label" option-value="value" /></Campo>
                <Campo label="Forma de pago" req><Select v-model="datos.forma_pago" :options="formas" option-label="label" option-value="value" filter :disabled="datos.metodo_pago === 'PPD'" /></Campo>
                <Campo label="Fecha"><InputText v-model="datos.fecha" type="date" /></Campo>
                <Campo label="Condiciones de pago"><InputText v-model="datos.condiciones" maxlength="100" placeholder="Opcional" /></Campo>
            </div>
            <div v-if="cliente" class="ficha">
                <b>{{ cliente.razon_social }}</b><span class="mono">{{ cliente.rfc }}</span><span>CP {{ cliente.codigo_postal || '—' }}</span><span>{{ regimenTxt(cliente.regimen_fiscal) }}</span>
            </div>
            <div v-if="faltaDato" class="banda warn"><AlertTriangle :size="15" /> Al cliente le falta código postal o régimen fiscal: complétalo en Clientes antes de facturar.</div>
        </section>

        <section class="panel bloque anim">
            <div class="sec-h">
                <h3><span class="paso">2</span> Notas desde Excel</h3>
                <span style="flex: 1" />
                <span v-if="nombreArchivo" class="pill borde"><FileSpreadsheet :size="13" /> {{ nombreArchivo }} <button class="x" aria-label="Quitar archivo" @click="quitarArchivo"><X :size="12" /></button></span>
                <input ref="archivo" type="file" accept=".xlsx,.xls,.csv" hidden @change="leer" />
                <Button :disabled="!listo1" :loading="leyendo" @click="archivo?.click()"><Upload :size="16" /> {{ bloques.length ? 'Leer otro Excel' : 'Subir Excel' }}</Button>
            </div>
            <template v-if="!bloques.length">
                <ol class="guia">
                    <li class="g1"><span class="g-ico"><Download :size="20" /></span><b>1. Descarga la plantilla</b><small>Excel con las columnas listas, ejemplos y listas desplegables de unidad y objeto de impuesto.</small>
                        <a href="/facturar/masiva/plantilla"><Button size="small" severity="success"><Download :size="14" /> Plantilla .xlsx</Button></a></li>
                    <li class="g2"><span class="g-ico"><PencilLine :size="20" /></span><b>2. Llénala</b><small>Una nota por bloque: número, descripción, precio con IVA, clave SAT y unidad. Borra los ejemplos grises.</small></li>
                    <li class="g3"><span class="g-ico"><MousePointerClick :size="20" /></span><b>3. Súbela aquí</b><small>Arrástrala al recuadro o usa «Subir Excel». Después revisas cada concepto antes de timbrar.</small></li>
                </ol>
                <label class="soltar" :class="{ on: arrastrando, bloqueado: !listo1 }" @dragover.prevent="arrastrando = true" @dragleave.prevent="arrastrando = false" @drop.prevent="soltar"
                    @click.prevent="listo1 ? archivo?.click() : alerta.aviso('Primero el paso 1', 'Elige el cliente y la forma de pago antes de subir el Excel.')">
                    <UploadCloud :size="30" class="s-ico" />
                    <b>{{ listo1 ? 'Arrastra aquí tu Excel o haz clic para elegirlo' : 'Completa el paso 1 para subir el Excel' }}</b>
                    <small>.xlsx, .xls o .csv · hasta 10 MB · máximo 300 notas</small>
                </label>
            </template>

            <template v-if="bloques.length">
                <div class="kpis">
                    <div class="kpi c1"><span>Subtotal</span><b>{{ dinero(totales.subtotal) }}</b></div>
                    <div class="kpi c2"><span>Traslado IVA 16 %</span><b>{{ dinero(totales.iva) }}</b></div>
                    <div class="kpi c3"><span>Traslado IVA tasa 0 %</span><b>{{ dinero(0) }}</b></div>
                    <div class="kpi c4"><span>Total</span><b>{{ dinero(totales.total) }}</b><small>{{ bloques.length }} concepto(s) · {{ revisados }} revisado(s)</small></div>
                </div>
                <div class="vista">
                    <table>
                        <thead><tr><th>Revisión</th><th>Nota</th><th>Descripción</th><th>Clave</th><th>Unidad</th><th>Objeto imp.</th><th class="der">Importe</th></tr></thead>
                        <tbody>
                            <tr v-for="b in bloques" :key="b.n" :class="{ ok: b.revisado, mal: invalido(b) }">
                                <td class="centro"><input v-model="b.revisado" type="checkbox" :aria-label="`Nota ${b.nota} revisada`" /></td>
                                <td class="mono"><b>{{ b.nota }}</b><small v-if="b.partidas" class="muted d">{{ b.partidas }} estudio(s)</small></td>
                                <td class="desc">
                                    <textarea v-model="b.descripcion" rows="3" maxlength="1000" class="p-inputtext p-component" />
                                    <div v-for="(a, i) in b.avisos" :key="i" class="aviso"><AlertTriangle :size="12" /> {{ a }}</div>
                                </td>
                                <td><input v-model="b.clave" class="p-inputtext p-component mono w8" maxlength="8" /></td>
                                <td><input v-model="b.unidad" class="p-inputtext p-component mono w4" maxlength="3" @input="b.unidad = b.unidad.toUpperCase()" /><small class="muted d">{{ unidadTxt(b.unidad) ?? 'no válida' }}</small></td>
                                <td><select v-model="b.objeto" class="p-inputtext p-component obj"><option value="02">02 · Sí objeto (IVA 16 %)</option><option value="01">01 · No objeto</option></select></td>
                                <td class="der"><input v-model.number="b.importe" class="p-inputtext p-component num w10" type="number" min="0" step="0.01" /></td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <div class="acciones">
                    <Button severity="secondary" outlined @click="marcarTodos"><CheckCheck :size="16" /> Marcar todos revisados</Button>
                    <span style="flex: 1" />
                    <span class="muted folio">Folio que se asignará: <b>{{ serieSel?.siguiente ?? '—' }}</b></span>
                    <Button @click="vistaPrevia"><Eye :size="16" /> Vista previa y timbrar</Button>
                </div>
            </template>
        </section>

        <Modal v-model="modalVista" titulo="Vista previa de la factura" :sub="cliente ? `${cliente.razon_social} · ${cliente.rfc} · ${datos.metodo_pago} · forma ${datos.forma_pago} · uso ${datos.uso_cfdi}` : ''" :icono="Eye" ancho="lg">
            <div class="vista">
                <table>
                    <thead><tr><th>Clave</th><th>No. ident.</th><th>Cant.</th><th>Unidad</th><th>Descripción</th><th class="der">Valor unitario</th><th class="der">IVA 16 %</th></tr></thead>
                    <tbody>
                        <tr v-for="(c, i) in conceptos" :key="i">
                            <td class="mono">{{ c.clave_prod_serv }}</td><td class="mono">{{ c.no_identificacion }}</td><td>1</td><td>{{ c.clave_unidad }}</td>
                            <td class="pre">{{ c.descripcion }}</td><td class="der num">{{ dinero(c.valor_unitario) }}</td><td class="der num">{{ c.objeto_imp === '02' ? dinero(r2(c.valor_unitario * 0.16)) : 'No objeto' }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <div class="tot">
                <div><span>Subtotal</span><b>{{ dinero(totales.subtotal) }}</b></div>
                <div><span>IVA 16 %</span><b>{{ dinero(totales.iva) }}</b></div>
                <div class="final"><span>Total</span><b>{{ dinero(totales.total) }}</b></div>
            </div>
            <template #pie>
                <Button severity="secondary" text @click="modalVista = false">Seguir revisando</Button>
                <Button :loading="timbrando" @click="timbrar"><BadgeCheck :size="16" /> Timbrar factura {{ serieSel?.siguiente }}</Button>
            </template>
        </Modal>

        <FacturaEmitida />
    </div>
</template>

<style scoped>
.bloque { padding: 16px 20px; margin-bottom: 14px; display: flex; flex-direction: column; gap: 10px; }
.guia { list-style: none; margin: 4px 0 0; padding: 0; display: grid; grid-template-columns: repeat(3, 1fr); gap: 12px; }
.guia li { --c: #16a34a; --s: #ecfdf3; display: flex; flex-direction: column; align-items: flex-start; gap: 6px; padding: 14px 16px; border-radius: 16px; border: 1px solid color-mix(in srgb, var(--c) 25%, var(--line));
    background: linear-gradient(180deg, var(--s), var(--surface, #fff) 80%); animation: subir .45s cubic-bezier(.2, .8, .2, 1) both; transition: transform .2s, box-shadow .2s; }
.guia li:hover { transform: translateY(-3px); box-shadow: 0 14px 30px -16px var(--c); }
.guia .g2 { --c: #6d5dfc; --s: #f4f2ff; animation-delay: .08s; }
.guia .g3 { --c: #db2777; --s: #fff1f6; animation-delay: .16s; }
.guia small { font-size: 12.5px; color: var(--ink-3); line-height: 1.4; }
.guia a { margin-top: auto; }
.g-ico { width: 40px; height: 40px; border-radius: 12px; display: grid; place-items: center; color: #fff; background: linear-gradient(135deg, var(--c), color-mix(in srgb, var(--c) 60%, #f59e0b)); box-shadow: 0 8px 18px -8px var(--c); }
.soltar { display: flex; flex-direction: column; align-items: center; gap: 4px; padding: 26px; border: 2px dashed color-mix(in srgb, var(--violeta) 45%, var(--line)); border-radius: 18px; cursor: pointer; text-align: center;
    background: color-mix(in srgb, var(--violeta-soft) 40%, var(--surface)); transition: all .2s; }
.soltar:hover, .soltar.on { background: var(--violeta-soft); border-color: var(--violeta); transform: scale(1.005); }
.soltar.on .s-ico { animation: brinca .6s ease infinite alternate; }
.soltar.bloqueado { cursor: not-allowed; opacity: .6; }
.soltar b { color: var(--violeta); font-size: 14px; }
.soltar small { color: var(--ink-3); font-size: 12px; }
.s-ico { color: var(--violeta); }
@keyframes subir { from { opacity: 0; transform: translateY(12px); } to { opacity: 1; transform: none; } }
@keyframes brinca { to { transform: translateY(-6px); } }
.bloque h3 { margin: 0; font-size: 16px; display: flex; align-items: center; gap: 8px; }
.paso { display: inline-grid; place-items: center; width: 22px; height: 22px; border-radius: 50%; background: var(--violeta); color: #fff; font-size: 12px; }
.g4 { display: grid; grid-template-columns: repeat(4, 1fr); gap: 10px; }
.g4 :deep(.p-select), .g4 :deep(.p-inputtext) { width: 100%; }
.ficha { display: flex; flex-wrap: wrap; gap: 6px 16px; font-size: 13px; color: var(--ink-2); border: 1px dashed var(--line); border-radius: 10px; padding: 8px 12px; }
.sec-h { display: flex; align-items: center; gap: 10px; }
.x { border: 0; background: none; cursor: pointer; padding: 0; display: inline-grid; color: var(--ink-3); }
.ayuda { display: flex; align-items: center; gap: 6px; margin: 0; font-size: 12.5px; }
.banda { display: flex; align-items: center; gap: 8px; padding: 9px 12px; border-radius: 10px; font-size: 12.5px; }
.banda.warn { background: var(--warn-soft, #fff7e6); color: var(--warn, #b45309); }
.vista { max-height: 56vh; overflow: auto; border: 1px solid var(--line); border-radius: 12px; }
.vista table { width: 100%; border-collapse: collapse; font-size: 13px; }
.vista th { position: sticky; top: 0; background: var(--surface-2, #f7f7fa); text-align: left; padding: 8px 10px; font-size: 11px; text-transform: uppercase; letter-spacing: .04em; color: var(--ink-3); z-index: 1; }
.vista td { padding: 7px 10px; border-top: 1px solid var(--line); vertical-align: top; }
.vista tr.ok td { background: color-mix(in srgb, var(--ok, #16a34a) 6%, transparent); }
.vista tr.mal td:first-child { box-shadow: inset 3px 0 0 var(--bad); }
.vista input[type='checkbox'] { accent-color: var(--violeta); width: 17px; height: 17px; }
.centro { text-align: center; }
.der { text-align: right; }
.num { text-align: right; font-variant-numeric: tabular-nums; }
.d { display: block; font-size: 11px; }
.desc { min-width: 320px; }
.desc textarea { width: 100%; font-size: 12.5px; resize: vertical; }
.aviso { display: flex; align-items: center; gap: 5px; color: var(--warn, #b45309); font-size: 11.5px; margin-top: 3px; }
.obj { width: 150px; font-size: 12px; }
.w8 { width: 96px; } .w4 { width: 60px; } .w10 { width: 120px; }
.pre { white-space: pre-line; font-size: 12px; }
.acciones { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; }
.folio { font-size: 12.5px; }
.tot { margin: 12px 0 0 auto; width: 300px; display: flex; flex-direction: column; gap: 5px; font-size: 13px; }
.tot div { display: flex; justify-content: space-between; }
.tot .final { border-top: 1.5px solid var(--ink); padding-top: 5px; font-size: 16px; }
@media (max-width: 1100px) { .g4 { grid-template-columns: 1fr 1fr; } .guia { grid-template-columns: 1fr; } }
</style>
