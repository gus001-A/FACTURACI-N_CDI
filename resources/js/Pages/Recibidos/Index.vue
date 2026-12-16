<script setup lang="ts">
import { router, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import Button from 'primevue/button';
import Select from 'primevue/select';
import Textarea from 'primevue/textarea';
import {
    AlertTriangle, FileSearch, Banknote, CalendarDays, CheckCircle2, CircleSlash, CloudUpload, Download, FileCode2, FileInput, FileText, FolderArchive, History, Landmark, Link2, ListChecks,
    LoaderCircle, Receipt, RotateCcw, Save, Sparkles, Tag, Trash2, Undo2, Upload, Wallet, X,
} from '@lucide/vue';
import PageHeader from '@/Components/PageHeader.vue';
import TablaApp, { type Col } from '@/Components/TablaApp.vue';
import Modal from '@/Components/Modal.vue';
import Campo from '@/Components/Campo.vue';
import TrazaModal from '@/Components/TrazaModal.vue';
import VisorModal from '@/Components/VisorModal.vue';
import { alerta } from '@/alerta';
import { confirmarYEnviar, eliminar } from '@/acciones';
import { fecha, getJson } from '@/utils';

interface Marcador { id: number; nombre: string; color: string }
interface Cfdi {
    id: number; uuid: string; tipo: 'I' | 'E' | 'P' | 'N' | 'T'; tipo_txt: string; folio: string; fecha: string; emisor_rfc: string; emisor_nombre: string;
    uso_cfdi: string | null; metodo_pago: string | null; forma_pago: string | null; moneda: string; tc: number; subtotal: number; iva: number; retenciones: number; total: number; signo: number;
    n_conceptos: number; concepto: string | null; pago_estado: string; pagado: number; saldo: number; banco: { monto: number; fecha: string; n: number } | null; pago_monto: number | null;
    marcador_id: number | null; marcador: Marcador | null; observaciones: string | null; carga_id: number | null;
    creado: string | null; creado_por: string | null; modificado: string | null; modificado_por: string | null;
}
interface Detalle extends Cfdi {
    version: string; fecha_timbrado: string | null; emisor_regimen: string | null; receptor_nombre: string | null; receptor_rfc: string; uso_txt: string | null; forma_txt: string | null;
    tipo_cambio: number | null; descuento: number; iva_16: number; iva_8: number; base_iva_0: number; base_exenta: number; ieps: number; ret_isr: number; ret_iva: number;
    conceptos: { clave: string; no_identificacion: string | null; cantidad: number; clave_unidad: string; unidad: string | null; descripcion: string; valor_unitario: number; importe: number; descuento: number; iva: string | null }[];
    relacionados: { tipo_relacion: string; uuid: string; id: number | null; folio: string | null }[];
    pagos_complemento: { fecha: string; forma: string; moneda: string; monto: number; documentos: { uuid: string; serie: string | null; folio: string | null; parcialidad: number; pagado: number; saldo: number }[] }[];
    complementos: { id: number; uuid: string; folio: string; fecha: string; parcialidad: number; pagado: number; saldo: number }[];
}
const props = defineProps<{ empresa: { id: number; nombre_corto: string; rfc: string }; periodo: string; periodos: string[]; cfdis: Cfdi[]; marcadores: Marcador[]; puedeEliminar: boolean }>();

const dinero = (n: number, m = 'MXN') => (n ?? 0).toLocaleString('es-MX', { style: 'currency', currency: m.length === 3 ? m : 'MXN' });
const MESES = ['enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre'];
const nombrePeriodo = (p: string) => (p === 'todos' ? 'Todos los periodos' : `${MESES[Number(p.slice(5, 7)) - 1]} ${p.slice(0, 4)}`);
const opcionesPeriodo = computed(() => [...props.periodos.map((p) => ({ label: nombrePeriodo(p), value: p })), { label: 'Todos los periodos', value: 'todos' }]);
function cambiarPeriodo(p: string) {
    router.get('/recibidos', { periodo: p }, { preserveScroll: true });
}

// ===== Indicadores en pesos (otras monedas con su tipo de cambio; los egresos restan) =====
const enPesos = computed(() => props.cfdis.filter((c) => c.tc > 0));
const sinTc = computed(() => props.cfdis.filter((c) => c.signo && !c.tc).length);
const gasto = computed(() => enPesos.value.reduce((a, c) => a + c.signo * c.total * c.tc, 0));
const ivaAcreditable = computed(() => enPesos.value.reduce((a, c) => a + c.signo * c.iva * c.tc, 0));
const retenciones = computed(() => enPesos.value.reduce((a, c) => a + c.signo * c.retenciones * c.tc, 0));
const extranjeras = computed(() => props.cfdis.filter((c) => c.signo && c.moneda !== 'MXN').length);
const porPagar = computed(() => props.cfdis.filter((c) => c.saldo > 0));
const proveedores = computed(() => new Set(props.cfdis.map((c) => c.emisor_rfc)).size);
const pagos = computed(() => props.cfdis.filter((c) => c.tipo === 'P'));

// ===== Última carga: sus CFDI se resaltan =====
const page = usePage<any>();
const ultimaCarga = computed<number | null>(() => page.props.flash?.carga_recibidos ?? null);
const deLaCarga = computed(() => props.cfdis.filter((c) => ultimaCarga.value && c.carga_id === ultimaCarga.value).length);

// ===== Tabla =====
const columnas: Col[] = [
    { key: 'fecha', label: 'Fecha', tipo: 'fecha', ancho: '98px' },
    { key: 'folio', label: 'Folio', tipo: 'mono', ancho: '110px' },
    { key: 'emisor_nombre', label: 'Proveedor', valor: (c: Cfdi) => `${c.emisor_nombre} ${c.emisor_rfc}`, ancho: '230px' },
    { key: 'tipo_txt', label: 'Tipo', filtro: 'lista', ancho: '110px' },
    { key: 'concepto', label: 'Concepto', ancho: '220px' },
    { key: 'iva', label: 'IVA', tipo: 'numero', alinear: 'right', filtro: false, ancho: '100px' },
    { key: 'total', label: 'Total', tipo: 'numero', alinear: 'right', filtro: false, ancho: '120px' },
    { key: 'pago_estado', label: 'Pago', filtro: 'lista', ancho: '140px' },
    { key: 'marcador_id', label: 'Marcador', valor: (c: Cfdi) => c.marcador?.nombre ?? 'Sin marcador', filtro: 'lista', ancho: '130px' },
];
const TIPO: Record<string, string> = { I: 'ing', E: 'egr', P: 'pag', N: 'nom', T: 'tra' };
const PAGO: Record<string, string> = { 'Pagada (PUE)': 'ok', Pagada: 'ok', 'Pago parcial': 'warn', 'Por pagar': 'bad', 'No aplica': 'borde' };

// ===== Carga de XML =====
interface FilaCarga { n: number; archivo: string; situacion: 'nuevo' | 'duplicado' | 'omitido' | 'error'; mensaje: string | null; uuid?: string; tipo?: string; serie?: string | null; folio?: string | null; fecha?: string; emisor_rfc?: string; emisor_nombre?: string | null; total?: number; moneda?: string; empresa?: string | null }
interface VistaCarga { token: string; resumen: { leidos: number; nuevos: number; duplicados: number; omitidos: number; errores: number; total: number }; filas: FilaCarga[] }
const modalCarga = ref(false);
const archivos = ref<File[]>([]);
const arrastrando = ref(false);
const validando = ref(false);
const importando = ref(false);
const vista = ref<VistaCarga | null>(null);
const errorCarga = ref('');
const verSituacion = ref<'todas' | FilaCarga['situacion']>('todas');
const inputArchivos = ref<HTMLInputElement>();
function abrirCarga() {
    archivos.value = [];
    vista.value = null;
    errorCarga.value = '';
    verSituacion.value = 'todas';
    modalCarga.value = true;
}
function elegir(lista?: FileList | null) {
    if (!lista?.length) return;
    const validos = [...lista].filter((f) => /\.(xml|zip)$/i.test(f.name));
    if (validos.length < lista.length) errorCarga.value = 'Solo se aceptan archivos .xml o .zip; se ignoraron los demás.';
    else errorCarga.value = '';
    if (validos.length > 200) return (errorCarga.value = 'Selecciona máximo 200 archivos a la vez (o júntalos en un ZIP).');
    const grandes = validos.filter((f) => f.size > 50 * 1024 * 1024);
    if (grandes.length) return (errorCarga.value = `${grandes[0].name} pesa más de 50 MB.`);
    archivos.value = validos;
    vista.value = null;
}
const pesoTotal = computed(() => archivos.value.reduce((a, f) => a + f.size, 0));
const peso = (b: number) => (b > 1024 * 1024 ? `${(b / 1024 / 1024).toFixed(1)} MB` : `${Math.max(1, Math.round(b / 1024))} KB`);
async function validar() {
    if (!archivos.value.length) return inputArchivos.value?.click();
    validando.value = true;
    errorCarga.value = '';
    try {
        const datos = new FormData();
        archivos.value.forEach((f) => datos.append('archivos[]', f));
        const xsrf = decodeURIComponent(document.cookie.match(/XSRF-TOKEN=([^;]+)/)?.[1] ?? '');
        const r = await fetch('/recibidos/previsualizar', { method: 'POST', body: datos, credentials: 'same-origin', headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-XSRF-TOKEN': xsrf } });
        const j = await r.json().catch(() => ({}));
        if (!r.ok) return (errorCarga.value = (Object.values(j.errors ?? {}).flat()[0] as string) ?? j.message ?? `Error ${r.status}`);
        vista.value = j;
        verSituacion.value = 'todas';
    } catch {
        errorCarga.value = 'No se pudieron enviar los archivos. Revisa tu conexión e inténtalo de nuevo.';
    } finally {
        validando.value = false;
    }
}
const filasVista = computed(() => (vista.value?.filas ?? []).filter((f) => verSituacion.value === 'todas' || f.situacion === verSituacion.value));
const SITUACION: Record<string, { txt: string; clase: string; icono: any }> = {
    nuevo: { txt: 'Nuevo', clase: 'ok', icono: CheckCircle2 },
    duplicado: { txt: 'Ya registrado', clase: 'borde', icono: Link2 },
    omitido: { txt: 'Omitido', clase: 'warn', icono: CircleSlash },
    error: { txt: 'Error', clase: 'bad', icono: AlertTriangle },
};
function importar() {
    if (!vista.value?.resumen.nuevos) return;
    importando.value = true;
    router.post('/recibidos/importar', { token: vista.value.token, periodo: props.periodo }, {
        preserveScroll: true,
        onSuccess: () => (modalCarga.value = false),
        onError: (e: any) => alerta.errores(e),
        onFinish: () => (importando.value = false),
    });
}

// ===== Bitácora de cargas =====
interface Carga { id: number; archivos: string; leidos: number; nuevos: number; restaurados: number; duplicados: number; vigentes: number; periodos: string[]; usuario: string | null; fecha: string; deshecha_at: string | null; deshecha_por: string | null }
function deshacer(c: Carga) {
    confirmarYEnviar('¿Deshacer esta carga?', `Se quitarán los ${c.vigentes} CFDI que agregó (${c.archivos}). Los que ya existían antes no se tocan. No se puede si alguno ya tiene marcador u observaciones.`,
        'delete', `/recibidos/cargas/${c.id}`, {}, { aceptar: 'Sí, deshacer', peligro: true, exito: () => verCargas() });
}
const modalCargas = ref(false);
const cargas = ref<Carga[] | null>(null);
async function verCargas() {
    modalCargas.value = true;
    cargas.value = null;
    try {
        cargas.value = (await getJson<{ cargas: Carga[] }>('/recibidos/cargas')).cargas;
    } catch {
        modalCargas.value = false;
        alerta.error('No se pudo cargar el historial', 'Intenta de nuevo.');
    }
}

// ===== Detalle =====
const modalDet = ref(false);
const det = ref<Detalle | null>(null);
const cargandoDet = ref(false);
const fMarcador = ref<number | null>(null);
const fObs = ref('');
const guardando = ref(false);
async function ver(c: Cfdi) {
    det.value = null;
    cargandoDet.value = true;
    modalDet.value = true;
    try {
        det.value = await getJson<Detalle>(`/recibidos/${c.id}`);
        fMarcador.value = det.value.marcador_id;
        fObs.value = det.value.observaciones ?? '';
    } catch {
        modalDet.value = false;
        alerta.error('No se pudo abrir el CFDI', 'Intenta de nuevo.');
    } finally {
        cargandoDet.value = false;
    }
}
const cambioClasif = computed(() => !!det.value && (fMarcador.value !== det.value.marcador_id || fObs.value.trim() !== (det.value.observaciones ?? '')));
async function guardarClasif() {
    if (!det.value) return;
    guardando.value = true;
    try {
        const xsrf = decodeURIComponent(document.cookie.match(/XSRF-TOKEN=([^;]+)/)?.[1] ?? '');
        const r = await fetch(`/recibidos/${det.value.id}`, {
            method: 'PUT', credentials: 'same-origin', body: JSON.stringify({ marcador_id: fMarcador.value, observaciones: fObs.value }),
            headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-XSRF-TOKEN': xsrf },
        });
        const j = await r.json().catch(() => ({}));
        if (!r.ok) throw new Error((Object.values(j.errors ?? {}).flat()[0] as string) ?? j.message ?? `Error ${r.status}`);
        Object.assign(det.value, j);
        const fila = props.cfdis.find((x) => x.id === det.value!.id);
        if (fila) Object.assign(fila, j);
        alerta.exito('Clasificación guardada', 'El marcador y las observaciones quedaron registrados.');
    } catch (e: any) {
        alerta.error('No se pudo guardar', e?.message ?? 'Intenta de nuevo.');
    } finally {
        guardando.value = false;
    }
}

// ===== PDF / XML / historial / eliminar =====
const modalPdf = ref(false);
const pdfDe = ref<Cfdi | null>(null);
const urlPdf = ref('');
const cargandoPdf = ref(false);
function verPdf(c: Cfdi) {
    pdfDe.value = c;
    urlPdf.value = `/recibidos/${c.id}/pdf?t=${Date.now()}`;
    cargandoPdf.value = true;
    modalPdf.value = true;
}
const modalTraza = ref(false);
const traza = ref<Cfdi | null>(null);
function historial(c: Cfdi) {
    traza.value = c;
    modalTraza.value = true;
}
function quitar(c: Cfdi) {
    eliminar(`/recibidos/${c.id}`, `el CFDI ${c.folio} de ${c.emisor_nombre}`, 'Se quita de la lista; su registro queda en la bitácora y lo puedes volver a cargar con su XML.', () => (modalDet.value = false));
}

// Visor de XML
const enVisor = ref<{ tipo: 'recibido'; id: number } | null>(null);
const verXml = (c: { id: number }) => (enVisor.value = { tipo: 'recibido', id: c.id });
</script>

<template>
    <div class="page">
        <PageHeader titulo="CFDI recibidos" :desc="`Facturas de proveedores de ${empresa.nombre_corto} (${empresa.rfc}). Carga los XML sueltos o el ZIP de la descarga masiva del SAT.`" :icono="FileInput">
            <Button severity="secondary" outlined @click="verCargas"><History :size="16" /> Historial de cargas</Button>
            <a :href="`/recibidos/exportar?periodo=${periodo}`"><Button severity="secondary" outlined :disabled="!cfdis.length"><Download :size="16" /> Excel</Button></a>
            <Button class="btn-nuevo" @click="abrirCarga"><Upload :size="16" /> Cargar XML</Button>
        </PageHeader>

        <div class="barra-periodo anim">
            <CalendarDays :size="17" />
            <span>Periodo</span>
            <Select :model-value="periodo" :options="opcionesPeriodo" option-label="label" option-value="value" class="sel-periodo" @update:model-value="cambiarPeriodo" />
            <small class="muted">Por fecha de emisión del CFDI · {{ cfdis.length }} comprobante(s)</small>
        </div>

        <div class="kpis anim">
            <div class="kpi c1"><span>Gasto del periodo</span><b>{{ dinero(gasto) }}</b><small>ingresos menos notas de crédito · {{ proveedores }} proveedor(es)<template v-if="extranjeras"> · {{ extranjeras }} en otra moneda convertida(s) a pesos</template><template v-if="sinTc"> · {{ sinTc }} sin tipo de cambio</template></small><i class="k-ico"><Receipt :size="19" /></i></div>
            <div class="kpi c2"><span>IVA acreditable</span><b>{{ dinero(ivaAcreditable) }}</b><small>retenciones {{ dinero(retenciones) }}</small><i class="k-ico"><Landmark :size="19" /></i></div>
            <div class="kpi c3"><span>Por pagar (PPD)</span><b>{{ dinero(porPagar.reduce((a, c) => a + c.saldo, 0)) }}</b><small>{{ porPagar.length }} factura(s) sin complemento completo</small><i class="k-ico"><Wallet :size="19" /></i></div>
            <div class="kpi c4"><span>Complementos de pago</span><b>{{ pagos.length }}</b><small>{{ dinero(pagos.reduce((a, c) => a + (c.pago_monto ?? 0), 0)) }} pagados</small><i class="k-ico"><Banknote :size="19" /></i></div>
        </div>

        <div v-if="deLaCarga" class="banda nueva anim"><Sparkles :size="15" /> Se resaltan los {{ deLaCarga }} CFDI que agregó tu última carga en este periodo. Los que ya estaban registrados se conservaron con su clasificación.</div>

        <section class="panel tabla">
            <TablaApp :filas="cfdis" :columnas="columnas" fila-clic @fila="ver" :clase-fila="(c: Cfdi) => (ultimaCarga && c.carga_id === ultimaCarga ? 'recien' : '')"
                :vacio="`No hay CFDI recibidos en ${nombrePeriodo(periodo).toLowerCase()}. Usa «Cargar XML» para registrar las facturas de tus proveedores.`">
                <template #folio="{ fila }"><span class="folio" v-tooltip.top="fila.uuid">{{ fila.folio }}</span><span v-if="ultimaCarga && fila.carga_id === ultimaCarga" class="pill ok mini">Nuevo</span></template>
                <template #emisor_nombre="{ fila }">
                    <div class="cli"><b>{{ fila.emisor_nombre }}</b><small class="mono">{{ fila.emisor_rfc }}</small></div>
                </template>
                <template #tipo_txt="{ fila }"><span class="tipo" :class="TIPO[fila.tipo]">{{ fila.tipo_txt }}</span></template>
                <template #concepto="{ fila }">
                    <span class="conc" v-tooltip.top="fila.concepto">{{ fila.concepto ?? '—' }}</span>
                    <small v-if="fila.n_conceptos > 1" class="muted"> +{{ fila.n_conceptos - 1 }}</small>
                </template>
                <template #iva="{ fila }"><span class="num" :class="{ neg: fila.signo < 0 }">{{ fila.signo ? dinero(fila.signo * fila.iva, fila.moneda) : '—' }}</span></template>
                <template #total="{ fila }">
                    <b class="num" :class="{ neg: fila.signo < 0 }">{{ dinero(fila.tipo === 'P' ? fila.pago_monto ?? 0 : (fila.signo || 1) * fila.total, fila.moneda) }}</b><small v-if="fila.moneda !== 'MXN'" class="muted"> {{ fila.moneda }}</small>
                </template>
                <template #pago_estado="{ fila }">
                    <span class="pill" :class="PAGO[fila.pago_estado]" v-tooltip.top="fila.saldo > 0 && fila.pagado ? `Pagado ${dinero(fila.pagado)} · saldo ${dinero(fila.saldo)}` : ''">{{ fila.pago_estado }}</span>
                    <Landmark v-if="fila.banco" :size="14" class="ico-banco" v-tooltip.top="`En conciliación: ${fila.banco.n} retiro(s) por ${dinero(fila.banco.monto)} · último ${fecha(fila.banco.fecha)}`" />
                </template>
                <template #marcador_id="{ fila }">
                    <span v-if="fila.marcador" class="marca" :style="{ '--c': fila.marcador.color }"><i />{{ fila.marcador.nombre }}</span>
                    <span v-else class="muted">—</span>
                </template>
                <template #acciones="{ fila }">
                    <div class="acc">
                        <button type="button" class="ver" v-tooltip.top="'Ver PDF'" aria-label="Ver PDF" @click.stop="verPdf(fila)"><FileText :size="16" /></button>
                        <button type="button" class="ver" v-tooltip.top="'Ver XML'" aria-label="Ver XML" @click.stop="verXml(fila)"><FileSearch :size="16" /></button>
                        <a :href="`/recibidos/${fila.id}/xml`" class="xml" v-tooltip.top="'Descargar XML'" aria-label="Descargar XML" @click.stop><FileCode2 :size="16" /></a>
                        <button type="button" class="his" v-tooltip.top="'Historial'" aria-label="Historial" @click.stop="historial(fila)"><History :size="16" /></button>
                        <button v-if="puedeEliminar" type="button" class="eliminar" v-tooltip.top="'Quitar'" aria-label="Quitar" @click.stop="quitar(fila)"><Trash2 :size="16" /></button>
                    </div>
                </template>
            </TablaApp>
        </section>
    </div>

    <!-- Carga -->
    <Modal v-model="modalCarga" titulo="Cargar CFDI recibidos" :sub="`Se registran en la empresa del RFC receptor (${empresa.nombre_corto} u otra de tus empresas). Los repetidos se omiten.`" :icono="Upload" ancho="xl">
        <div class="carga">
            <label class="drop" :class="{ on: arrastrando, listo: archivos.length }" @dragover.prevent="arrastrando = true" @dragleave.prevent="arrastrando = false"
                @drop.prevent="arrastrando = false; elegir($event.dataTransfer?.files)">
                <input ref="inputArchivos" type="file" accept=".xml,.zip" multiple hidden @change="elegir(($event.target as HTMLInputElement).files); ($event.target as HTMLInputElement).value = ''" />
                <template v-if="archivos.length">
                    <span class="drop-ok"><FolderArchive :size="22" /></span>
                    <b>{{ archivos.length === 1 ? archivos[0].name : `${archivos.length} archivos` }}</b>
                    <small>{{ peso(pesoTotal) }} · haz clic para cambiar la selección</small>
                </template>
                <template v-else>
                    <CloudUpload :size="28" class="drop-ico" />
                    <b>Arrastra aquí los XML o el ZIP</b>
                    <small>o haz clic para seleccionarlos · hasta 200 archivos, ZIP con hasta 1,000 XML</small>
                </template>
            </label>
            <div v-if="!vista" class="banda info"><RotateCcw :size="15" /> La carga es acumulativa: puedes subir la misma descarga del SAT cada vez; solo se agregan los CFDI que faltan y los ya registrados conservan su marcador y observaciones.</div>
            <div v-if="errorCarga" class="banda bad"><AlertTriangle :size="15" /> {{ errorCarga }}</div>

            <template v-if="vista">
                <div class="resumen">
                    <button type="button" :class="{ on: verSituacion === 'todas' }" @click="verSituacion = 'todas'"><b>{{ vista.resumen.leidos }}</b> leídos</button>
                    <button type="button" class="ok" :class="{ on: verSituacion === 'nuevo' }" @click="verSituacion = 'nuevo'"><b>{{ vista.resumen.nuevos }}</b> nuevos</button>
                    <button type="button" class="borde" :class="{ on: verSituacion === 'duplicado' }" @click="verSituacion = 'duplicado'"><b>{{ vista.resumen.duplicados }}</b> ya registrados</button>
                    <button type="button" class="warn" :class="{ on: verSituacion === 'omitido' }" @click="verSituacion = 'omitido'"><b>{{ vista.resumen.omitidos }}</b> omitidos</button>
                    <button type="button" class="bad" :class="{ on: verSituacion === 'error' }" @click="verSituacion = 'error'"><b>{{ vista.resumen.errores }}</b> con error</button>
                    <span style="flex: 1" />
                    <span class="muted">Nuevos por <b>{{ dinero(vista.resumen.total) }}</b></span>
                </div>
                <div class="vista">
                    <table>
                        <thead><tr><th>Situación</th><th>Archivo</th><th>Fecha</th><th>Tipo</th><th>Folio</th><th>Proveedor</th><th class="der">Total</th></tr></thead>
                        <tbody>
                            <tr v-for="f in filasVista" :key="f.n">
                                <td><span class="pill" :class="SITUACION[f.situacion].clase"><component :is="SITUACION[f.situacion].icono" :size="12" /> {{ SITUACION[f.situacion].txt }}</span></td>
                                <td class="arch"><span>{{ f.archivo }}</span><small v-if="f.mensaje" :class="f.situacion">{{ f.mensaje }}</small></td>
                                <td>{{ f.fecha ? fecha(f.fecha) : '' }}</td>
                                <td>{{ f.tipo ?? '' }}</td>
                                <td class="mono">{{ f.uuid ? [f.serie, f.folio].filter(Boolean).join('-') || f.uuid.slice(0, 8) : '' }}</td>
                                <td><template v-if="f.emisor_rfc">{{ f.emisor_nombre || f.emisor_rfc }} <small class="muted mono">{{ f.emisor_rfc }}</small></template></td>
                                <td class="der num">{{ f.total !== undefined ? dinero(f.total, f.moneda) : '' }}</td>
                            </tr>
                            <tr v-if="!filasVista.length"><td colspan="7" class="muted vacio">Nada en esta situación.</td></tr>
                        </tbody>
                    </table>
                </div>
            </template>
        </div>
        <template #pie>
            <Button severity="secondary" text @click="modalCarga = false">Cancelar</Button>
            <Button v-if="!vista" :loading="validando" :disabled="!archivos.length" @click="validar"><ListChecks :size="16" /> Leer y validar</Button>
            <Button v-else :loading="importando" :disabled="!vista.resumen.nuevos" @click="importar"><Upload :size="16" /> Agregar {{ vista.resumen.nuevos }} CFDI nuevo(s)</Button>
        </template>
    </Modal>

    <!-- Detalle -->
    <Modal v-model="modalDet" :titulo="det ? `${det.tipo_txt} ${det.folio} · ${det.emisor_nombre}` : 'CFDI recibido'" :sub="det ? `UUID ${det.uuid}` : 'Cargando…'" :icono="FileInput" ancho="xl">
        <div v-if="cargandoDet" class="cargando"><LoaderCircle :size="24" class="gira" /> Leyendo el CFDI…</div>
        <div v-else-if="det" class="det">
            <div class="cajas">
                <div class="caja">
                    <h4>Emisor (proveedor)</h4>
                    <b>{{ det.emisor_nombre }}</b>
                    <span class="mono">{{ det.emisor_rfc }}</span>
                    <small class="muted">{{ det.emisor_regimen ?? 'Régimen no indicado' }}</small>
                </div>
                <div class="caja">
                    <h4>Receptor</h4>
                    <b>{{ det.receptor_nombre }}</b>
                    <span class="mono">{{ det.receptor_rfc }}</span>
                    <small class="muted">Uso {{ det.uso_txt ?? '—' }}</small>
                </div>
                <div class="caja">
                    <h4>Comprobante</h4>
                    <span>CFDI {{ det.version }} · {{ det.tipo_txt }} · emitido {{ fecha(det.fecha) }}</span>
                    <span v-if="det.metodo_pago">{{ det.metodo_pago }} · {{ det.forma_txt ?? 'sin forma' }}</span>
                    <small class="muted">Timbrado {{ det.fecha_timbrado ? fecha(det.fecha_timbrado) : '—' }} · {{ det.moneda }}<template v-if="det.tipo_cambio && det.moneda !== 'MXN'"> · TC {{ det.tipo_cambio }}</template></small>
                </div>
            </div>

            <div class="vista">
                <table>
                    <thead><tr><th>Clave</th><th class="der">Cant.</th><th>Unidad</th><th>Descripción</th><th class="der">Valor unit.</th><th class="der">Importe</th><th>IVA</th></tr></thead>
                    <tbody>
                        <tr v-for="(k, i) in det.conceptos" :key="i">
                            <td class="mono">{{ k.clave }}</td><td class="der">{{ k.cantidad }}</td><td>{{ k.clave_unidad }}</td>
                            <td>{{ k.descripcion }}<small v-if="k.no_identificacion" class="muted"> · {{ k.no_identificacion }}</small></td>
                            <td class="der num">{{ dinero(k.valor_unitario, det.moneda) }}</td><td class="der num">{{ dinero(k.importe, det.moneda) }}</td>
                            <td>{{ k.iva === null ? '—' : k.iva === 'exento' ? 'Exento' : `${k.iva} %` }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <div class="fila2">
                <div class="lado">
                    <div v-if="det.tipo === 'I' && det.metodo_pago === 'PPD'" class="bloque">
                        <h4><Wallet :size="14" /> Pagos de esta factura</h4>
                        <div v-if="!det.complementos.length" class="muted">Sin complementos de pago registrados. Saldo {{ dinero(det.saldo, det.moneda) }}.</div>
                        <div v-for="p in det.complementos" :key="`${p.id}-${p.parcialidad}`" class="lin">
                            <span>Parcialidad {{ p.parcialidad }} · {{ fecha(p.fecha) }} · <span class="mono">{{ p.folio }}</span></span><b class="num">{{ dinero(p.pagado) }}</b>
                        </div>
                        <div v-if="det.complementos.length" class="lin tot"><span>Saldo</span><b class="num">{{ dinero(det.saldo, det.moneda) }}</b></div>
                    </div>
                    <div v-if="det.pagos_complemento.length" class="bloque">
                        <h4><Banknote :size="14" /> Complemento de pago</h4>
                        <template v-for="(p, i) in det.pagos_complemento" :key="i">
                            <div v-for="d in p.documentos" :key="d.uuid + d.parcialidad" class="lin">
                                <span>{{ fecha(p.fecha) }} · forma {{ p.forma }} · {{ [d.serie, d.folio].filter(Boolean).join('-') || d.uuid.slice(0, 8) }} (parc. {{ d.parcialidad }})</span><b class="num">{{ dinero(d.pagado, p.moneda) }}</b>
                            </div>
                        </template>
                    </div>
                    <div v-if="det.relacionados.length" class="bloque">
                        <h4><Link2 :size="14" /> CFDI relacionados</h4>
                        <div v-for="r in det.relacionados" :key="r.uuid" class="lin">
                            <span>Relación {{ r.tipo_relacion }} · <span class="mono">{{ r.folio ?? r.uuid }}</span></span>
                            <small class="muted">{{ r.id ? 'registrado' : 'no está cargado' }}</small>
                        </div>
                    </div>
                    <div v-if="det.banco" class="bloque">
                        <h4><Landmark :size="14" /> En la conciliación bancaria</h4>
                        <div class="lin"><span>{{ det.banco.n }} retiro(s) con esta factura · último {{ fecha(det.banco.fecha) }}</span><b class="num">{{ dinero(det.banco.monto) }}</b></div>
                    </div>
                    <div class="bloque">
                        <h4><Tag :size="14" /> Clasificación</h4>
                        <Campo label="Marcador">
                            <Select v-model="fMarcador" :options="marcadores" option-label="nombre" option-value="id" show-clear placeholder="Sin marcador" filter>
                                <template #option="{ option }"><span class="marca" :style="{ '--c': option.color }"><i />{{ option.nombre }}</span></template>
                            </Select>
                        </Campo>
                        <Campo label="Observaciones"><Textarea v-model="fObs" rows="2" maxlength="2000" auto-resize placeholder="Ej. Gasto de mantenimiento del plantel" /></Campo>
                        <div class="der"><Button size="small" :disabled="!cambioClasif" :loading="guardando" @click="guardarClasif"><Save :size="14" /> Guardar</Button></div>
                    </div>
                </div>
                <div class="totales">
                    <div><span>Subtotal</span><b>{{ dinero(det.subtotal, det.moneda) }}</b></div>
                    <div v-if="det.descuento"><span>Descuento</span><b>−{{ dinero(det.descuento, det.moneda) }}</b></div>
                    <div v-if="det.iva_16"><span>IVA 16 %</span><b>{{ dinero(det.iva_16, det.moneda) }}</b></div>
                    <div v-if="det.iva_8"><span>IVA 8 %</span><b>{{ dinero(det.iva_8, det.moneda) }}</b></div>
                    <div v-if="det.base_iva_0"><span>Base IVA 0 %</span><b>{{ dinero(det.base_iva_0, det.moneda) }}</b></div>
                    <div v-if="det.base_exenta"><span>Base exenta</span><b>{{ dinero(det.base_exenta, det.moneda) }}</b></div>
                    <div v-if="det.ieps"><span>IEPS</span><b>{{ dinero(det.ieps, det.moneda) }}</b></div>
                    <div v-if="det.ret_isr"><span>Retención ISR</span><b>−{{ dinero(det.ret_isr, det.moneda) }}</b></div>
                    <div v-if="det.ret_iva"><span>Retención IVA</span><b>−{{ dinero(det.ret_iva, det.moneda) }}</b></div>
                    <div class="final"><span>Total</span><b>{{ dinero(det.total, det.moneda) }}</b></div>
                    <span class="pill" :class="PAGO[det.pago_estado]">{{ det.pago_estado }}</span>
                </div>
            </div>
        </div>
        <template #pie>
            <Button v-if="det && puedeEliminar" severity="danger" text @click="quitar(det)"><Trash2 :size="16" /> Quitar</Button>
            <span style="flex: 1" />
            <a v-if="det" :href="`/recibidos/${det.id}/xml`"><Button severity="secondary" outlined><FileCode2 :size="16" /> XML</Button></a>
            <Button v-if="det" severity="secondary" outlined @click="verPdf(det)"><FileText :size="16" /> PDF</Button>
            <Button v-if="det" severity="secondary" outlined @click="verXml(det)"><FileSearch :size="16" /> Ver XML</Button>
            <Button @click="modalDet = false"><X :size="16" /> Cerrar</Button>
        </template>
    </Modal>

    <!-- PDF -->
    <Modal v-model="modalPdf" :titulo="pdfDe ? `${pdfDe.tipo_txt} ${pdfDe.folio}` : 'CFDI'" :sub="pdfDe ? `${pdfDe.emisor_nombre} · representación impresa del XML` : ''" :icono="FileText" ancho="lg">
        <div class="pdf-caja">
            <div v-if="cargandoPdf" class="pdf-cargando"><LoaderCircle :size="26" class="gira" /> Generando PDF…</div>
            <iframe v-if="modalPdf" :src="urlPdf" title="CFDI en PDF" @load="cargandoPdf = false" />
        </div>
        <template #pie>
            <Button severity="secondary" text @click="modalPdf = false">Cerrar</Button>
            <a :href="`${urlPdf}&descargar=1`"><Button><Download :size="16" /> Descargar PDF</Button></a>
        </template>
    </Modal>

    <!-- Historial de cargas -->
    <Modal v-model="modalCargas" titulo="Historial de cargas" :sub="`Cargas acumulativas de CFDI recibidos en ${empresa.nombre_corto}: cada una agregó solo lo que faltaba`" :icono="History" ancho="lg">
        <div v-if="!cargas" class="cargando"><LoaderCircle :size="22" class="gira" /> Cargando…</div>
        <div v-else-if="!cargas.length" class="muted vacio">Aún no se han cargado XML en esta empresa.</div>
        <div v-else class="vista">
            <table>
                <thead><tr><th>Fecha y hora</th><th>Usuario</th><th>Archivos</th><th class="der">Agregados</th><th class="der">Ya estaban</th><th>Periodos</th><th></th></tr></thead>
                <tbody>
                    <tr v-for="c in cargas" :key="c.id" :class="{ deshecha: c.deshecha_at }">
                        <td>{{ fecha(c.fecha) }}</td><td>{{ c.usuario ?? '—' }}</td>
                        <td class="arch"><span v-tooltip.top="c.archivos">{{ c.archivos }}</span><small v-if="c.deshecha_at" class="error">Deshecha por {{ c.deshecha_por }} el {{ fecha(c.deshecha_at) }}</small></td>
                        <td class="der"><b>{{ c.nuevos + c.restaurados }}</b><small v-if="c.restaurados" class="muted" v-tooltip.top="'Se habían quitado y volvieron'"> ({{ c.restaurados }} rest.)</small></td>
                        <td class="der">{{ c.duplicados }}</td>
                        <td><button v-for="p in c.periodos" :key="p" type="button" class="per" @click="modalCargas = false; cambiarPeriodo(p)">{{ nombrePeriodo(p) }}</button></td>
                        <td class="der"><Button v-if="puedeEliminar && !c.deshecha_at && c.vigentes" size="small" severity="danger" text @click="deshacer(c)"><Undo2 :size="14" /> Deshacer</Button></td>
                    </tr>
                </tbody>
            </table>
        </div>
        <template #pie><Button @click="modalCargas = false">Cerrar</Button></template>
    </Modal>

    <VisorModal :cfdi="enVisor" @cerrar="enVisor = null" />
    <TrazaModal v-model="modalTraza" :sub="traza ? `${traza.folio} · ${traza.emisor_nombre}` : ''" :url="traza ? `/recibidos/${traza.id}/historial` : null"
        :registro="traza ? { creado: traza.creado, creado_por: traza.creado_por, modificado: traza.modificado, modificado_por: traza.modificado_por } : null" />
</template>

<style scoped>
.barra-periodo { display: flex; align-items: center; gap: 10px; margin-bottom: 14px; color: var(--ink-2); font-size: 13px; font-weight: 600; }
.sel-periodo { min-width: 200px; text-transform: capitalize; }
.folio { font-weight: 700; }
.cli { display: flex; flex-direction: column; line-height: 1.25; min-width: 0; }
.cli b { font-weight: 600; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.cli small { color: var(--ink-3); font-size: 11px; }
.conc { display: inline-block; max-width: 190px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; vertical-align: bottom; }
.num { font-variant-numeric: tabular-nums; }
.neg { color: var(--bad); }
.tipo { display: inline-block; padding: 1px 8px; border-radius: 6px; font-size: 11.5px; font-weight: 700; }
.tipo.ing { background: #e0f2fe; color: #0369a1; }
.tipo.egr { background: var(--bad-soft); color: var(--bad); }
.tipo.pag { background: var(--ok-soft); color: var(--ok); }
.tipo.nom, .tipo.tra { background: var(--surface-3); color: var(--ink-2); }
.ico-banco { margin-left: 6px; color: var(--violeta); vertical-align: middle; }
.marca { display: inline-flex; align-items: center; gap: 6px; font-size: 12.5px; }
.marca i { width: 9px; height: 9px; border-radius: 50%; background: var(--c); }
.acc { display: flex; gap: 6px; }
.acc button, .acc a { display: inline-grid; place-items: center; width: 30px; height: 30px; border-radius: 9px; border: 0; cursor: pointer; }
.acc .ver { background: var(--violeta-soft); color: var(--violeta); }
.acc .xml { background: #e0f2fe; color: #0369a1; }
.acc .his { background: var(--surface-3); color: var(--ink-2); }
.acc .eliminar { background: var(--bad-soft); color: var(--bad); }

.carga { display: flex; flex-direction: column; gap: 12px; }
.drop { display: flex; flex-direction: column; align-items: center; gap: 4px; padding: 22px; border: 1.5px dashed color-mix(in srgb, var(--violeta) 45%, var(--line-2)); border-radius: 14px; background: color-mix(in srgb, var(--violeta-soft) 45%, var(--surface)); cursor: pointer; text-align: center; transition: .15s; }
.drop:hover, .drop.on { background: var(--violeta-soft); border-color: var(--violeta); }
.drop.listo { border-style: solid; }
.drop b { color: var(--violeta); font-size: 14px; }
.drop small { color: var(--ink-3); font-size: 12px; }
.drop-ico { color: var(--violeta); }
.drop-ok { display: grid; place-items: center; width: 40px; height: 40px; border-radius: 11px; background: #e8f7ee; color: #16a34a; }
.banda { display: flex; align-items: center; gap: 8px; padding: 9px 12px; border-radius: 10px; font-size: 12.5px; }
.banda.bad { background: var(--bad-soft); color: var(--bad); }
.banda.info { background: var(--violeta-soft); color: var(--violeta); }
.banda.nueva { background: var(--ok-soft); color: var(--ok); margin-bottom: 12px; }
:deep(tr.recien) td { background: color-mix(in srgb, var(--ok-soft) 55%, transparent); }
.mini { margin-left: 6px; font-size: 10px; padding: 0 6px; }
.per { border: 1px solid var(--line); background: var(--surface); border-radius: 999px; padding: 1px 8px; margin: 0 4px 2px 0; font-size: 11.5px; cursor: pointer; color: var(--ink-2); text-transform: capitalize; }
.per:hover { border-color: var(--violeta); color: var(--violeta); }
tr.deshecha td { opacity: .6; }
.resumen { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; font-size: 12.5px; }
.resumen button { border: 1px solid var(--line); background: var(--surface); border-radius: 999px; padding: 4px 12px; cursor: pointer; color: var(--ink-2); font-size: 12.5px; }
.resumen button.on { border-color: var(--violeta); background: var(--violeta-soft); color: var(--violeta); }
.resumen button.ok b { color: var(--ok); }
.resumen button.warn b { color: var(--warn); }
.resumen button.bad b { color: var(--bad); }
.vista { max-height: 46vh; overflow: auto; border: 1px solid var(--line); border-radius: 12px; }
.vista table { width: 100%; border-collapse: collapse; font-size: 12.5px; }
.vista th { position: sticky; top: 0; background: var(--surface-2, #f7f7fa); text-align: left; padding: 8px 10px; font-size: 11px; text-transform: uppercase; letter-spacing: .04em; color: var(--ink-3); z-index: 1; }
.vista td { padding: 7px 10px; border-top: 1px solid var(--line); vertical-align: top; }
.der { text-align: right; }
.arch { max-width: 280px; }
.arch span { display: block; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.arch small { display: block; font-size: 11.5px; color: var(--ink-3); }
.arch small.error { color: var(--bad); }
.arch small.omitido { color: var(--warn); }
.vacio { text-align: center; padding: 18px; }

.cargando { display: flex; align-items: center; justify-content: center; gap: 10px; min-height: 220px; color: var(--ink-3); font-size: 14px; }
.gira { animation: gira 1s linear infinite; }
@keyframes gira { to { transform: rotate(360deg); } }
.det { display: flex; flex-direction: column; gap: 14px; }
.cajas { display: grid; grid-template-columns: repeat(3, 1fr); gap: 10px; }
.caja { display: flex; flex-direction: column; gap: 2px; border: 1px solid var(--line); border-radius: 12px; padding: 10px 12px; font-size: 13px; min-width: 0; }
.caja h4, .bloque h4 { margin: 0 0 4px; font-size: 11px; letter-spacing: .06em; text-transform: uppercase; color: var(--violeta); display: flex; align-items: center; gap: 6px; }
.caja small { font-size: 12px; }
.fila2 { display: grid; grid-template-columns: 1fr 300px; gap: 14px; align-items: start; }
.lado { display: flex; flex-direction: column; gap: 10px; }
.bloque { border: 1px solid var(--line); border-radius: 12px; padding: 10px 12px; font-size: 13px; display: flex; flex-direction: column; gap: 6px; }
.bloque :deep(.p-select), .bloque :deep(textarea) { width: 100%; }
.lin { display: flex; justify-content: space-between; gap: 10px; }
.lin.tot { border-top: 1px dashed var(--line-2); padding-top: 5px; font-weight: 600; }
.totales { display: flex; flex-direction: column; gap: 6px; border: 1px solid var(--line); border-radius: 12px; padding: 12px 14px; font-size: 13px; background: var(--surface-2, #fafafc); }
.totales div { display: flex; justify-content: space-between; }
.totales div span { color: var(--ink-3); }
.totales .final { border-top: 1.5px solid var(--ink); padding-top: 6px; font-size: 16px; }
.totales .pill { align-self: flex-end; margin-top: 4px; }
.pdf-caja { position: relative; height: 66vh; border-radius: 12px; overflow: hidden; border: 1px solid var(--line); background: #525659; }
.pdf-caja iframe { width: 100%; height: 100%; border: 0; display: block; }
.pdf-cargando { position: absolute; inset: 0; display: flex; align-items: center; justify-content: center; gap: 10px; color: #fff; font-size: 14px; }
@media (max-width: 900px) { .cajas, .fila2 { grid-template-columns: 1fr; } }
</style>
