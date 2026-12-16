<script setup lang="ts">
import { router, useForm } from '@inertiajs/vue3';
import { computed, reactive, ref, watch } from 'vue';
import Button from 'primevue/button';
import Select from 'primevue/select';
import InputText from 'primevue/inputtext';
import {
    AlertTriangle, ArrowDown, ArrowUpRight, Check, Coins, Download, FileSpreadsheet, FileText, History, Info, Landmark, LoaderCircle,
    Plus, RefreshCw, Save, Search, Sigma, Tag, Tags, Trash2, Undo2,
} from '@lucide/vue';
import PageHeader from '@/Components/PageHeader.vue';
import TablaApp, { type Col } from '@/Components/TablaApp.vue';
import Modal from '@/Components/Modal.vue';
import ImportarEstado from '@/Components/ImportarEstado.vue';
import HojaConciliacion, { type Mov } from '@/Components/HojaConciliacion.vue';
import TrazaModal from '@/Components/TrazaModal.vue';
import ObservacionesModal from '@/Components/ObservacionesModal.vue';
import { alerta } from '@/alerta';
import { confirmarYEnviar, eliminar, enviar } from '@/acciones';
import { fecha, normal } from '@/utils';

interface Cuenta { id: number; banco: string; etiqueta: string; moneda: string }
interface Empresa { id: number; nombre_corto: string; rfc: string; cuentas: Cuenta[] }
interface Marcador { id: number; nombre: string; color: string }
interface Importacion { id: number; archivo: string; desde: string | null; hasta: string | null; leidos: number; nuevos: number; repetidos: number; diferencias: number; usuario: string | null; fecha: string }

const props = defineProps<{
    empresas: Empresa[]; seleccion: { empresa: number; cuenta: number | null }; movimientos: Mov[]; importaciones: Importacion[];
    marcadores: Marcador[];
    series: { notas: { serie: string; nombre: string; color: string }[]; facturas: { serie: string; nombre: string; color: string }[] };
    estados: Record<string, string>; puedeAutorizar: boolean;
}>();

// ===== Empresa / banco / cuenta =====
const empresa = computed(() => props.empresas.find((e) => e.id === props.seleccion.empresa)!);
const cuenta = computed(() => empresa.value.cuentas.find((c) => c.id === props.seleccion.cuenta) ?? null);
const bancoSel = ref<string | null>(cuenta.value?.banco ?? null);
watch(cuenta, (c) => (bancoSel.value = c?.banco ?? null));
const bancosEmpresa = computed(() => [...new Set(empresa.value.cuentas.map((c) => c.banco))]);
const cuentasBanco = computed(() => empresa.value.cuentas.filter((c) => !bancoSel.value || c.banco === bancoSel.value));

function ir(empresaId: number, cuentaId?: number | null) {
    router.get('/conciliacion', { empresa: empresaId, ...(cuentaId ? { cuenta: cuentaId } : {}) }, { preserveScroll: true });
}
function cambiarBanco(b: string) {
    bancoSel.value = b;
    const c = empresa.value.cuentas.find((x) => x.banco === b);
    if (c && c.id !== cuenta.value?.id) ir(empresa.value.id, c.id);
}

// ===== Movimientos (copia local para conciliar sin recargar) =====
const movs = ref<Mov[]>([]);
watch(() => props.movimientos, (m) => (movs.value = m.map((x) => ({ ...x }))), { immediate: true });

const dinero = (n: number) => n.toLocaleString('es-MX', { style: 'currency', currency: cuenta.value?.moneda ?? 'MXN' });
const suma = (l: Mov[], k: 'deposito' | 'retiro') => l.reduce((a, m) => a + m[k], 0);
const abonos = computed(() => movs.value.filter((m) => m.deposito > 0));
const cargos = computed(() => movs.value.filter((m) => m.retiro > 0));
const porEstado = (e: string) => movs.value.filter((m) => m.estado === e).length;
const avance = computed(() => (movs.value.length ? Math.round((porEstado('autorizado') / movs.value.length) * 100) : 0));
const conDiferencias = computed(() => movs.value.filter((m) => m.diferencias.length));
const hojaRef = ref<InstanceType<typeof HojaConciliacion>>();

// ===== Filtros de la barra: periodo (mes), estado y marcador =====
const filtro = reactive({ periodo: '', estado: '', marcador: '' });
const MESES = ['Enero', 'Febrero', 'Marzo', 'Abril', 'Mayo', 'Junio', 'Julio', 'Agosto', 'Septiembre', 'Octubre', 'Noviembre', 'Diciembre'];
const periodos = computed(() => [{ v: '', l: 'Todos' }, ...[...new Set(movs.value.map((m) => m.fecha.slice(0, 7)))].sort().reverse()
    .map((p) => ({ v: p, l: `${MESES[Number(p.slice(5, 7)) - 1]} ${p.slice(0, 4)}` }))]);
const opEstados = computed(() => [{ v: '', l: 'Todos' }, ...Object.entries(props.estados).map(([v, l]) => ({ v, l })), { v: 'diferencias', l: 'Con diferencias' }]);
const opMarcadores = computed(() => [{ v: '', l: 'Todos' }, { v: 'sin', l: 'Sin marcador' }, ...props.marcadores.map((m) => ({ v: String(m.id), l: m.nombre }))]);
watch(() => props.seleccion.cuenta, () => Object.assign(filtro, { periodo: '', estado: '', marcador: '' }));
function limpiarFiltros() {
    Object.assign(filtro, { periodo: '', estado: '', marcador: '' });
}

// ===== Tarjetas: de los movimientos que se están viendo =====
const vistos = computed<Mov[]>(() => hojaRef.value?.filtradas ?? movs.value);
/** Último saldo: el del movimiento más reciente (si el banco lista varios el mismo día, el que no es saldo previo de otro). */
const ultimoSaldo = computed(() => {
    const l = vistos.value.filter((m) => m.saldo !== null);
    if (!l.length) return null;
    const dia = l.reduce((a, m) => (m.fecha > a ? m.fecha : a), l[0].fecha);
    const delDia = l.filter((m) => m.fecha === dia);
    const previos = l.map((m) => Math.round((m.saldo! - m.deposito + m.retiro) * 100));
    const ultimo = delDia.find((m) => !previos.some((p, k) => l[k] !== m && p === Math.round(m.saldo! * 100))) ?? delDia[delDia.length - 1];
    return { saldo: ultimo.saldo!, fecha: ultimo.fecha };
});

// ===== Guardar cambios / exportar =====
const guardando = ref(false);
async function guardarCambios() {
    guardando.value = true;
    await hojaRef.value?.guardarTodo();
    guardando.value = false;
    alerta.exito('Cambios guardados', 'Folios, facturas, marcadores, observaciones y estados de esta cuenta están al día. La hoja también guarda cada celda al salir de ella.');
}
const urlExcel = computed(() => {
    if (!cuenta.value) return '#';
    const q = new URLSearchParams({ cuenta: String(cuenta.value.id) });
    Object.entries(filtro).forEach(([k, v]) => v && q.set(k, v));
    return `/conciliacion/exportar?${q}`;
});

// ===== Modales de marcadores e historial de importaciones =====
const modalMarcadores = ref(false);
const modalHistorial = ref(false);

// ===== Observaciones ampliadas (se guardan solas) =====
const modalObs = ref(false);
const obsMov = ref<Mov | null>(null);
function observaciones(m: Mov) {
    obsMov.value = m;
    modalObs.value = true;
}

// ===== Historial de un movimiento =====
const traza = ref<Mov | null>(null);
const modalTraza = ref(false);
function historial(m: Mov) {
    traza.value = m;
    modalTraza.value = true;
}

// ===== Diferencias detectadas al reimportar (revisión manual) =====
const modalDif = ref(false);
const difSolo = ref<number | null>(null);
const listaDif = computed(() => (difSolo.value ? conDiferencias.value.filter((m) => m.id === difSolo.value) : conDiferencias.value));
function revisar(m?: Mov) {
    difSolo.value = m?.id ?? null;
    modalDif.value = true;
}
watch(conDiferencias, (l) => modalDif.value && !listaDif.value.length && (modalDif.value = false));
const resolviendo = ref<number | null>(null);
function resolver(id: number, accion: 'conservar' | 'aplicar') {
    resolviendo.value = id;
    router.put(`/conciliacion/diferencias/${id}`, { accion }, { preserveScroll: true, preserveState: true, onFinish: () => (resolviendo.value = null) });
}
const valorDif = (campo: string, v: any) => (v === null || v === '' || v === undefined ? '—' : ['deposito', 'retiro', 'saldo'].includes(campo) ? dinero(Number(v)) : String(v));

// ===== Marcadores =====
const COLORES = ['#6d5dfc', '#ec4899', '#f59e0b', '#0d9488', '#2563eb', '#16a34a', '#dc2626', '#ea580c', '#7c3aed', '#0f172a'];
const nuevoMk = useForm({ nombre: '', color: COLORES[0] });
watch(() => props.marcadores.length, (n) => (nuevoMk.color = COLORES[n % COLORES.length]), { immediate: true });
function crearMarcador() {
    enviar(nuevoMk, 'post', '/conciliacion/marcadores', { exito: () => nuevoMk.reset('nombre') });
}
const edicionMk = reactive<Record<number, { nombre: string; color: string }>>({});
watch(() => props.marcadores, (l) => l.forEach((m) => (edicionMk[m.id] = { nombre: m.nombre, color: m.color })), { immediate: true });
function guardarMarcador(m: Marcador) {
    const e = edicionMk[m.id];
    if (e.nombre.trim() === m.nombre && e.color === m.color) return;
    router.put(`/conciliacion/marcadores/${m.id}`, e, { preserveScroll: true, preserveState: true, onError: (x: any) => { alerta.errores(x); edicionMk[m.id] = { nombre: m.nombre, color: m.color }; } });
}
const usoMarcador = (id: number) => movs.value.filter((m) => m.marcador_id === id).length;
const buscarMk = ref('');
const paleta = ref<number | null>(null);
watch(modalMarcadores, () => { paleta.value = null; buscarMk.value = ''; });
/** Más usados primero; se filtran por nombre. */
const marcadoresVista = computed(() => props.marcadores
    .filter((m) => !buscarMk.value || normal(m.nombre).includes(normal(buscarMk.value)))
    .sort((a, b) => usoMarcador(b.id) - usoMarcador(a.id) || a.nombre.localeCompare(b.nombre)));
const masUsado = computed(() => [...props.marcadores].sort((a, b) => usoMarcador(b.id) - usoMarcador(a.id)).find((m) => usoMarcador(m.id)));
const statMk = (id: number | null) => {
    const l = movs.value.filter((m) => m.marcador_id === id);
    return { n: l.length, abonos: suma(l, 'deposito'), cargos: suma(l, 'retiro'), pct: movs.value.length ? Math.round((l.length / movs.value.length) * 100) : 0 };
};
function borrarMarcador(m: Marcador) {
    const n = usoMarcador(m.id);
    eliminar(`/conciliacion/marcadores/${m.id}`, `el marcador ${m.nombre}`, n ? `${n} movimiento(s) de esta cuenta quedarán sin marcador (y los de otras cuentas que lo usen).` : 'Ningún movimiento de esta cuenta lo usa.');
}

// ===== Importaciones =====
const modalImportar = ref(false);
const colImp: Col[] = [
    { key: 'fecha', label: 'Cargado', tipo: 'fechahora', ancho: '140px' },
    { key: 'archivo', label: 'Archivo', ancho: '340px' },
    { key: 'desde', label: 'Periodo', valor: (i) => `${fecha(i.desde)} ${fecha(i.hasta)}`, ancho: '190px' },
    { key: 'nuevos', label: 'Movimientos', filtro: false, ancho: '290px' },
    { key: 'usuario', label: 'Cargó', filtro: 'lista', ancho: '150px' },
];
function deshacer(i: Importacion) {
    confirmarYEnviar(`¿Deshacer la importación de ${i.archivo}?`, `Se quitarán los ${i.nuevos} movimiento(s) que agregó este archivo. Solo es posible si ninguno tiene folio, factura, marcador, observación o cambio de estado.`,
        'delete', `/conciliacion/importaciones/${i.id}`, {}, { aceptar: 'Sí, deshacer', peligro: true });
}

// ===== Resumen en PDF (modal) =====
const modalPdf = ref(false);
const urlPdf = ref('');
const cargandoPdf = ref(false);
const periodo = reactive({ desde: '', hasta: '', alcance: 'cuenta' as 'cuenta' | 'empresa' });
function generarResumen() {
    if (!cuenta.value) return;
    const q = new URLSearchParams({ cuenta: String(cuenta.value.id), alcance: periodo.alcance, t: String(Date.now()) });
    if (periodo.desde) q.set('desde', periodo.desde);
    if (periodo.hasta) q.set('hasta', periodo.hasta);
    urlPdf.value = `/conciliacion/resumen?${q}`;
    cargandoPdf.value = true;
}
/** Abre el resumen contable con el periodo de los movimientos de la cuenta. */
function verResumen() {
    if (!cuenta.value) return;
    const fechas = movs.value.map((m) => m.fecha).sort();
    periodo.desde = fechas[0] ?? '';
    periodo.hasta = fechas[fechas.length - 1] ?? '';
    generarResumen();
    modalPdf.value = true;
}
function mesActual() {
    const h = new Date();
    const z = (n: number) => String(n).padStart(2, '0');
    periodo.desde = `${h.getFullYear()}-${z(h.getMonth() + 1)}-01`;
    periodo.hasta = `${h.getFullYear()}-${z(h.getMonth() + 1)}-${z(new Date(h.getFullYear(), h.getMonth() + 1, 0).getDate())}`;
    generarResumen();
}

</script>

<template>
    <div class="page">
        <PageHeader titulo="Conciliación bancaria" desc="Importa el archivo del banco y concilia cada abono y cargo con su folio, factura, marcador y observaciones." :icono="Landmark">
            <template v-if="cuenta">
                <Button severity="secondary" outlined @click="verResumen"><FileText :size="16" /> Resumen contable</Button>
                <Button severity="secondary" outlined @click="modalMarcadores = true"><Tags :size="16" /> Marcadores</Button>
                <Button severity="secondary" outlined @click="modalHistorial = true"><History :size="16" /> Historial de importaciones</Button>
            </template>
            <Button class="btn-nuevo" :disabled="!empresas.some((e) => e.cuentas.length)" @click="modalImportar = true"><FileSpreadsheet :size="16" /> Importar movimientos</Button>
        </PageHeader>

        <!-- Empresa, banco, cuenta, periodo, estado y marcador -->
        <div class="sel-bar anim">
            <label class="sb-campo">Empresa:
                <Select :model-value="empresa.id" :options="empresas" option-label="nombre_corto" option-value="id" size="small" class="w-emp" @update:model-value="ir($event)" />
            </label>
            <label class="sb-campo">Banco:
                <Select :model-value="bancoSel" :options="bancosEmpresa" placeholder="Sin cuentas" size="small" class="w-ban" :disabled="!bancosEmpresa.length" @update:model-value="cambiarBanco($event)" />
            </label>
            <label class="sb-campo cta">Cuenta bancaria:
                <Select :model-value="cuenta?.id" :options="cuentasBanco" option-label="etiqueta" option-value="id" placeholder="Sin cuentas" size="small" class="w-cta" :disabled="!cuentasBanco.length" @update:model-value="ir(empresa.id, $event)" />
            </label>
            <template v-if="cuenta">
                <label class="sb-campo">Periodo:
                    <Select v-model="filtro.periodo" :options="periodos" option-label="l" option-value="v" size="small" class="w-per" placeholder="Todos" />
                </label>
                <label class="sb-campo">Estado:
                    <Select v-model="filtro.estado" :options="opEstados" option-label="l" option-value="v" size="small" class="w-est" placeholder="Todos" />
                </label>
                <label class="sb-campo">Marcador:
                    <Select v-model="filtro.marcador" :options="opMarcadores" option-label="l" option-value="v" size="small" class="w-mk" placeholder="Todos" filter />
                </label>
            </template>
        </div>

        <div v-if="!empresa.cuentas.length" class="panel vacio-c">
            <Landmark :size="30" />
            <b>{{ empresa.nombre_corto }} no tiene cuentas bancarias</b>
            <span>Regístralas en Empresas › Cuentas bancarias para poder importar sus movimientos.</span>
        </div>

        <template v-else>
            <div class="kpis anim">
                <div class="kc"><i class="kc-ico"><Landmark :size="20" /></i><div><span>Movimientos</span><b>{{ vistos.length }}</b>
                    <small><em class="e-aut">{{ vistos.filter((m) => m.estado === 'autorizado').length }} autorizados</em> · <em class="e-pro">{{ vistos.filter((m) => m.estado === 'proceso').length }} en proceso</em> · <em class="e-pen">{{ vistos.filter((m) => m.estado === 'pendiente').length }} pendientes</em></small></div></div>
                <div class="kc"><i class="kc-ico"><ArrowUpRight :size="20" /></i><div><span>Depósitos</span><b>{{ dinero(suma(vistos, 'deposito')) }}</b><small>{{ vistos.filter((m) => m.deposito > 0).length }} abono(s)</small></div></div>
                <div class="kc"><i class="kc-ico"><ArrowDown :size="20" /></i><div><span>Retiros</span><b>{{ dinero(suma(vistos, 'retiro')) }}</b><small>{{ vistos.filter((m) => m.retiro > 0).length }} cargo(s)</small></div></div>
                <div class="kc"><i class="kc-ico"><Coins :size="20" /></i><div><span>Último saldo</span><b>{{ ultimoSaldo ? dinero(ultimoSaldo.saldo) : '—' }}</b><small>{{ ultimoSaldo ? `al ${fecha(ultimoSaldo.fecha)}` : 'el archivo no trae saldos' }}</small></div></div>
            </div>

            <button v-if="conDiferencias.length" type="button" class="banda-dif anim" @click="revisar()">
                <AlertTriangle :size="17" /> <b>{{ conDiferencias.length }} movimiento(s) con diferencias por revisar</b>
                <span>Al reimportar, el banco envió datos distintos. No se sobrescribió nada.</span><u>Revisar</u>
            </button>

            <section class="panel cuerpo">
                <HojaConciliacion ref="hojaRef" :filas="movs" :marcadores="marcadores" :estados="estados" :series="series" :puede-autorizar="puedeAutorizar" :moneda="cuenta?.moneda ?? 'MXN'"
                    :externo="filtro" @historial="historial" @diferencias="revisar" @observaciones="observaciones" @limpiar="limpiarFiltros" />
            </section>

            <div class="banda-inc anim">
                <Info :size="17" /><b>Importación incremental activa</b>
                <span>Los movimientos existentes conservan sus folios, facturas, marcadores, observaciones y estados. Solo se agregan movimientos nuevos.</span>
            </div>

            <div class="pie-pag">
                <span><b>{{ vistos.length }}</b> de {{ movs.length }} movimiento(s) · {{ cuenta?.etiqueta }}</span>
                <span class="pie-acc">
                    <a :href="urlExcel"><Button severity="secondary" outlined><Download :size="16" /> Exportar Excel</Button></a>
                    <Button :loading="guardando" @click="guardarCambios"><Save :size="16" /> Guardar cambios</Button>
                </span>
            </div>
        </template>
    </div>

    <!-- Marcadores -->
    <Modal v-model="modalMarcadores" titulo="Marcadores" :sub="`Catálogo general · las cifras son de ${cuenta?.etiqueta ?? 'la cuenta seleccionada'}`" :icono="Tags" ancho="xl">
        <!-- Resumen del catálogo -->
        <div class="mk-res">
            <div><span class="mk-res-ico"><Tags :size="18" /></span><p><small>Marcadores</small><b>{{ marcadores.length }}</b></p></div>
            <div class="mk-res-av">
                <p><small>Movimientos clasificados</small><b>{{ movs.length - statMk(null).n }} <em>de {{ movs.length }}</em></b></p>
                <div class="mk-barra" style="--c: var(--violeta)"><span :style="{ width: (movs.length ? ((movs.length - statMk(null).n) / movs.length) * 100 : 0) + '%' }" /></div>
            </div>
            <div><span class="mk-res-ico gris"><Tag :size="18" /></span><p><small>Sin marcador</small><b>{{ statMk(null).n }}</b></p></div>
            <div><span class="mk-res-ico" :style="{ background: masUsado?.color ?? '#94a3b8' }"><Sigma :size="18" /></span><p><small>Más usado</small><b class="mk-elip">{{ masUsado?.nombre ?? '—' }}</b></p></div>
        </div>

        <div class="mk-tab">
            <!-- Alta -->
            <form class="mk-alta" @submit.prevent="crearMarcador">
                <div class="mk-alta-h"><b>Nuevo marcador</b><small>Clasifica abonos y cargos: Clip, Terminal, Público en general…</small></div>
                <div class="mk-prev" :style="{ '--c': nuevoMk.color }">
                    <span class="mk-prev-ico"><Tag :size="20" /></span>
                    <span class="chip"><i />{{ nuevoMk.nombre.trim() || 'Nombre del marcador' }}</span>
                    <small>Así se verá en la hoja</small>
                </div>
                <label class="lbl" for="mk-nombre">Nombre</label>
                <InputText id="mk-nombre" v-model="nuevoMk.nombre" placeholder="Ej. Transferencias, Efectivo" maxlength="60" :invalid="!!nuevoMk.errors.nombre" fluid />
                <small v-if="nuevoMk.errors.nombre" class="err">{{ nuevoMk.errors.nombre }}</small>
                <span class="lbl">Color</span>
                <div class="sws">
                    <button v-for="c in COLORES" :key="c" type="button" class="sw" :class="{ on: nuevoMk.color === c }" :style="{ background: c }" :aria-label="`Color ${c}`" @click="nuevoMk.color = c">
                        <Check v-if="nuevoMk.color === c" :size="13" :stroke-width="3" />
                    </button>
                </div>
                <Button type="submit" :loading="nuevoMk.processing" :disabled="!nuevoMk.nombre.trim()" fluid><Plus :size="16" /> Crear marcador</Button>
                <p class="nota">Son generales para todas las empresas y cuentas; las cifras son de {{ cuenta?.etiqueta ?? 'la cuenta seleccionada' }}.</p>
            </form>

            <!-- Lista -->
            <div class="mk-lista">
                <div class="mk-lista-bar">
                    <span class="mk-buscar"><Search :size="15" /><input v-model="buscarMk" placeholder="Buscar marcador" aria-label="Buscar marcador" /></span>
                    <small>Clic en el nombre para renombrarlo · clic en el color para cambiarlo</small>
                </div>
                <div class="mk-tabla">
                    <div class="mk-fila mk-enc"><span>Marcador</span><span class="num">Mov.</span><span class="num">Abonos</span><span class="num">Cargos</span><span>Participación</span><span /></div>
                    <div v-for="m in marcadoresVista" :key="m.id" class="mk-fila" :style="{ '--c': edicionMk[m.id]?.color ?? m.color }">
                        <span class="mk-nom">
                            <span class="mk-color">
                                <button type="button" class="mk-punto" v-tooltip.top="'Cambiar color'" aria-label="Cambiar color" @click="paleta = paleta === m.id ? null : m.id" />
                                <span v-if="paleta === m.id" class="mk-pop">
                                    <button v-for="c in COLORES" :key="c" type="button" class="sw" :class="{ on: edicionMk[m.id]?.color === c }" :style="{ background: c }" :aria-label="`Color ${c}`"
                                        @click="edicionMk[m.id].color = c; guardarMarcador(m); paleta = null"><Check v-if="edicionMk[m.id]?.color === c" :size="12" :stroke-width="3" /></button>
                                </span>
                            </span>
                            <InputText v-if="edicionMk[m.id]" v-model="edicionMk[m.id].nombre" class="mk-nombre" maxlength="60" aria-label="Nombre del marcador"
                                @blur="guardarMarcador(m)" @keydown.enter="($event.target as HTMLInputElement).blur()" />
                        </span>
                        <span class="num"><b>{{ statMk(m.id).n }}</b></span>
                        <span class="num dep">{{ statMk(m.id).abonos ? dinero(statMk(m.id).abonos) : '—' }}</span>
                        <span class="num ret">{{ statMk(m.id).cargos ? dinero(statMk(m.id).cargos) : '—' }}</span>
                        <span class="mk-uso"><span class="mk-barra"><span :style="{ width: statMk(m.id).pct + '%' }" /></span><small>{{ statMk(m.id).pct }}%</small></span>
                        <span><button type="button" class="mk-borrar" v-tooltip.left="'Eliminar marcador'" aria-label="Eliminar marcador" @click="borrarMarcador(m)"><Trash2 :size="15" /></button></span>
                    </div>
                    <div v-if="marcadores.length" class="mk-fila mk-sin" style="--c: #94a3b8">
                        <span class="mk-nom"><span class="mk-punto fijo" /><i>Sin marcador</i></span>
                        <span class="num"><b>{{ statMk(null).n }}</b></span>
                        <span class="num dep">{{ statMk(null).abonos ? dinero(statMk(null).abonos) : '—' }}</span>
                        <span class="num ret">{{ statMk(null).cargos ? dinero(statMk(null).cargos) : '—' }}</span>
                        <span class="mk-uso"><span class="mk-barra"><span :style="{ width: statMk(null).pct + '%' }" /></span><small>{{ statMk(null).pct }}%</small></span>
                        <span />
                    </div>
                    <div v-if="!marcadores.length" class="mk-vacio"><Tags :size="28" /><b>Aún no hay marcadores</b><span>Crea el primero con el formulario de la izquierda.</span></div>
                    <div v-else-if="!marcadoresVista.length" class="mk-vacio"><Search :size="24" /><b>Ningún marcador coincide con «{{ buscarMk }}»</b></div>
                </div>
            </div>
        </div>
        <div v-if="paleta !== null" class="mk-velo" @click="paleta = null" />
    </Modal>

    <!-- Historial de importaciones -->
    <Modal v-model="modalHistorial" titulo="Historial de importaciones" :sub="`Archivos cargados en ${cuenta?.etiqueta ?? 'la cuenta'}`" :icono="History" ancho="xl">
        <div class="hist">
                    <TablaApp :filas="importaciones" :columnas="colImp" vacio="Aún no se ha importado ningún archivo en esta cuenta.">
                        <template #archivo="{ fila }"><span class="arch"><FileSpreadsheet :size="15" /> {{ fila.archivo }}</span></template>
                        <template #desde="{ fila }"><span class="mono">{{ fecha(fila.desde) }} – {{ fecha(fila.hasta) }}</span></template>
                        <template #nuevos="{ fila }">
                            <span class="pill ok">{{ fila.nuevos }} nuevos</span> <span v-if="fila.repetidos" class="pill">{{ fila.repetidos }} ya estaban</span>
                            <span v-if="fila.diferencias" class="pill warn">{{ fila.diferencias }} con diferencias</span>
                        </template>
                        <template #acciones="{ fila }">
                            <div class="acc">
                                <a :href="`/conciliacion/importaciones/${fila.id}/archivo`" class="ic" v-tooltip.top="'Descargar el archivo original'" aria-label="Descargar el archivo original"><Download :size="16" /></a>
                                <button type="button" class="ic-bad" v-tooltip.top="'Deshacer importación'" aria-label="Deshacer importación" @click="deshacer(fila)"><Undo2 :size="16" /></button>
                            </div>
                        </template>
                    </TablaApp>
        </div>
    </Modal>

    <TrazaModal v-model="modalTraza" :sub="traza ? `${fecha(traza.fecha)} · ${traza.concepto.slice(0, 60)}` : ''" :url="traza ? `/conciliacion/movimientos/${traza.id}` : null"
        :registro="traza ? { creado: traza.creado, creado_por: 'Importación del banco', modificado: traza.modificado, modificado_por: traza.modificado_por } : null" />

    <ObservacionesModal v-model="modalObs" titulo="Observaciones del movimiento" :sub="obsMov ? `${fecha(obsMov.fecha)} · ${obsMov.concepto.slice(0, 70)}` : ''"
        :texto="obsMov?.observacion ?? null" :url="obsMov ? `/conciliacion/movimientos/${obsMov.id}` : null" campo="observacion"
        :bloqueado="obsMov?.estado === 'autorizado' ? 'El movimiento está autorizado. Para editar sus observaciones cámbialo a «En proceso».' : null"
        @guardado="(j) => obsMov && Object.assign(obsMov, j)" />

    <!-- Diferencias: revisión manual -->
    <Modal v-model="modalDif" titulo="Diferencias por revisar" sub="Al reimportar, el banco envió datos distintos para movimientos ya registrados. No se sobrescribió nada: decide qué hacer con cada uno." :icono="AlertTriangle" ancho="lg" color="#d97706">
        <div class="difs">
            <div v-for="m in listaDif" :key="m.id" class="dif">
                <div class="dif-h">
                    <span class="mono">{{ fecha(m.fecha) }}</span>
                    <span v-if="m.movimiento" class="mono muted">No. {{ m.movimiento }}</span>
                    <b>{{ m.concepto }}</b>
                    <span class="pill est-pill" :class="`st-${m.estado}`">{{ estados[m.estado] }}</span>
                </div>
                <div v-for="d in m.diferencias" :key="d.id" class="dif-b">
                    <small class="muted">Detectada el {{ fecha(d.fecha) }} al importar «{{ d.archivo ?? 'archivo' }}». La conciliación (folio, factura, marcador, observaciones y estado) se conserva en cualquier caso.</small>
                    <table>
                        <thead><tr><th>Dato</th><th>Registrado</th><th>En el archivo nuevo</th></tr></thead>
                        <tbody><tr v-for="c in d.campos" :key="c.campo"><td>{{ c.nombre }}</td><td>{{ valorDif(c.campo, c.registrado) }}</td><td class="nuevo">{{ valorDif(c.campo, c.archivo) }}</td></tr></tbody>
                    </table>
                    <div class="dif-acc">
                        <Button size="small" severity="secondary" outlined :loading="resolviendo === d.id" @click="resolver(d.id, 'conservar')"><Check :size="15" /> Conservar lo registrado</Button>
                        <Button size="small" :disabled="m.estado === 'autorizado'" :loading="resolviendo === d.id" v-tooltip.top="m.estado === 'autorizado' ? 'Está autorizado: cámbialo a «En proceso» para aplicar' : ''" @click="resolver(d.id, 'aplicar')"><Download :size="15" /> Aplicar lo del archivo</Button>
                    </div>
                </div>
            </div>
        </div>
    </Modal>

    <ImportarEstado v-model="modalImportar" :empresas="empresas" :empresa="empresa.id" :cuenta="cuenta?.id ?? null" />

    <!-- Resumen en PDF -->
    <Modal v-model="modalPdf" titulo="Resumen contable" :sub="`${empresa.nombre_corto} · resultados del periodo seleccionado`" :icono="FileText" ancho="xl">
        <form class="rc-bar" @submit.prevent="generarResumen">
            <label>Desde <InputText v-model="periodo.desde" type="date" size="small" /></label>
            <label>Hasta <InputText v-model="periodo.hasta" type="date" size="small" :min="periodo.desde" /></label>
            <label>Alcance
                <Select v-model="periodo.alcance" size="small" :options="[{ v: 'cuenta', l: cuenta ? `Solo ${cuenta.etiqueta}` : 'Esta cuenta' }, { v: 'empresa', l: `Todas las cuentas de ${empresa.nombre_corto}` }]" option-label="l" option-value="v" style="width: 290px" />
            </label>
            <Button type="button" size="small" severity="secondary" text @click="mesActual">Mes actual</Button>
            <Button type="submit" size="small" :loading="cargandoPdf"><RefreshCw :size="15" /> Actualizar</Button>
        </form>
        <div class="pdf-caja">
            <div v-if="cargandoPdf" class="pdf-cargando"><LoaderCircle :size="26" class="gira" /> Generando PDF…</div>
            <iframe v-if="modalPdf" :src="urlPdf" title="Resumen de conciliación en PDF" @load="cargandoPdf = false" />
        </div>
        <template #pie>
            <Button severity="secondary" text @click="modalPdf = false">Cerrar</Button>
            <a :href="`${urlPdf}&descargar=1`"><Button><Download :size="16" /> Descargar PDF</Button></a>
        </template>
    </Modal>
</template>

<style scoped>
.sel-bar { display: flex; align-items: center; gap: 14px; flex-wrap: nowrap; flex-shrink: 0; padding: 9px 14px; background: var(--surface); border: 1px solid var(--line); border-radius: 14px; box-shadow: var(--shadow); }
.sb-campo { display: inline-flex; align-items: center; gap: 7px; font-size: 12.5px; color: var(--ink-2); white-space: nowrap; }
.sb-campo { flex: 1 1 0; min-width: 0; }
.sb-campo :deep(.p-select) { flex: 1 1 auto; min-width: 0; width: 100%; }
.sb-campo.cta { flex-grow: 1.5; }
.kpis { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 12px; flex-shrink: 0; }
.kc { display: flex; align-items: center; gap: 14px; padding: 12px 16px; background: var(--surface); border: 1px solid var(--line); border-radius: 14px; box-shadow: var(--shadow); min-width: 0; }
.kc-ico { display: grid; place-items: center; width: 42px; height: 42px; border-radius: 12px; background: var(--violeta-soft); color: var(--violeta); flex-shrink: 0; }
.kc > div { display: flex; flex-direction: column; min-width: 0; }
.kc span { font-size: 13px; color: var(--ink-2); }
.kc b { font-size: 22px; font-weight: 750; letter-spacing: -.02em; line-height: 1.2; }
.kc small { font-size: 11.5px; color: var(--ink-3); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.banda-dif { display: flex; align-items: center; gap: 10px; flex-shrink: 0; padding: 8px 14px; border: 1px solid #fcd34d; background: #fffbeb; color: #92400e; border-radius: 12px; font: inherit; font-size: 13px; cursor: pointer; text-align: left; }
.banda-dif span { color: #a16207; flex: 1; } .banda-dif u { font-weight: 650; }
.banda-inc { display: flex; align-items: center; gap: 10px; flex-shrink: 0; padding: 9px 14px; border: 1px solid #bbf7d0; background: #f0fdf4; border-radius: 12px; font-size: 12.5px; color: #3f6212; }
.banda-inc svg { color: #15803d; } .banda-inc b { color: #166534; padding-right: 10px; border-right: 1px solid #bbf7d0; }
.banda-inc span { color: var(--ink-2); }
.pie-pag { display: flex; align-items: center; justify-content: space-between; flex-shrink: 0; font-size: 13px; color: var(--ink-2); }
.pie-acc { display: flex; gap: 10px; }
.hist { height: 60vh; display: flex; flex-direction: column; }
.vacio-c { align-items: center; justify-content: center; gap: 6px; padding: 40px; color: var(--ink-3); text-align: center; }
.vacio-c b { color: var(--ink); font-size: 15px; }
.cuerpo { flex: 1 1 auto; min-height: 0; overflow: hidden; }
.tab-tabla { flex: 1 1 auto; min-height: 0; display: flex; flex-direction: column; }
.tab-pad { flex: 1 1 auto; min-height: 0; overflow: auto; padding: 14px 16px; }
.pie-tab { flex-shrink: 0; padding: 7px 14px; font-size: 12px; color: var(--ink-3); border-top: 1px solid var(--line); }
.nota { margin: 0 0 12px; font-size: 12.5px; color: var(--ink-3); }

.kpi-btn { font: inherit; text-align: left; cursor: pointer; color: inherit; }
.kpi-btn:disabled { cursor: default; }
.kpi-btn.alerta { border-color: #fcd34d; background: #fffbeb; --k: #d97706; --k-suave: #fef3c7; }
.kpi-btn.alerta b { color: #b45309; }
.e-pen { color: #a16207; } .e-pro { color: #1d4ed8; } .e-aut { color: #15803d; }
.kpi em { font-style: normal; font-weight: 600; }
.est-pill.st-pendiente { background: #fef9c3; color: #a16207; } .est-pill.st-proceso { background: #dbeafe; color: #1d4ed8; } .est-pill.st-autorizado { background: #dcfce7; color: #15803d; }
td.dep { color: #047857; } td.ret { color: #b91c1c; }
.mk { display: inline-flex; align-items: center; gap: 7px; }
.mk i { width: 10px; height: 10px; border-radius: 50%; flex-shrink: 0; }
.difs { display: flex; flex-direction: column; gap: 12px; }
.dif { border: 1px solid #fcd34d; border-radius: 14px; overflow: hidden; }
.dif-h { display: flex; align-items: center; gap: 10px; padding: 9px 12px; background: #fffbeb; font-size: 13px; }
.dif-h b { flex: 1; min-width: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.dif-b { padding: 10px 12px; display: flex; flex-direction: column; gap: 8px; }
.dif-b table { width: 100%; border-collapse: collapse; font-size: 12.5px; }
.dif-b th { text-align: left; font-size: 10.5px; letter-spacing: .06em; text-transform: uppercase; color: var(--ink-3); padding: 5px 8px; background: var(--surface-2); }
.dif-b td { padding: 6px 8px; border-top: 1px solid var(--line); }
.dif-b td.nuevo { color: #b45309; font-weight: 600; }
.dif-acc { display: flex; gap: 8px; justify-content: flex-end; }
.t-sumas { width: 100%; border-collapse: collapse; font-size: 13px; }
.t-sumas th { background: var(--surface-2); color: var(--ink-3); font-size: 11px; letter-spacing: .08em; text-transform: uppercase; font-weight: 600; text-align: left; padding: 9px 12px; }
.t-sumas td { padding: 9px 12px; border-top: 1px solid var(--line); }
.t-sumas .num { text-align: right; font-variant-numeric: tabular-nums; white-space: nowrap; }
.t-sumas tfoot td { font-weight: 700; border-top: 2px solid var(--ink); }
.barra { display: flex; height: 9px; border-radius: 99px; background: var(--surface-3); overflow: hidden; }
.b-dep { background: #16a34a; } .b-ret { background: #dc2626; }

.mk-res { display: grid; grid-template-columns: .8fr 1.6fr .8fr 1fr; gap: 10px; margin-bottom: 14px; }
.mk-res > div { display: flex; align-items: center; gap: 11px; padding: 10px 14px; border: 1px solid var(--line); border-radius: 14px; background: var(--surface); min-width: 0; }
.mk-res p { margin: 0; display: flex; flex-direction: column; min-width: 0; }
.mk-res small { font-size: 11.5px; color: var(--ink-3); }
.mk-res b { font-size: 18px; font-weight: 750; letter-spacing: -.02em; }
.mk-res b em { font-style: normal; font-size: 12px; font-weight: 500; color: var(--ink-3); }
.mk-res-ico { display: grid; place-items: center; width: 36px; height: 36px; border-radius: 11px; background: var(--violeta); color: #fff; flex-shrink: 0; }
.mk-res-ico.gris { background: #94a3b8; }
.mk-res-av { flex-direction: column; align-items: stretch !important; justify-content: center; gap: 6px !important; }
.mk-elip { white-space: nowrap; overflow: hidden; text-overflow: ellipsis; font-size: 15px !important; }

.mk-tab { display: grid; grid-template-columns: 290px minmax(0, 1fr); gap: 16px; align-items: start; }
.mk-alta { position: sticky; top: 0; display: flex; flex-direction: column; gap: 7px; padding: 16px; border: 1px solid var(--line); border-radius: 16px; background: var(--surface-2); }
.mk-alta-h b { display: block; font-size: 14.5px; }
.mk-alta-h small { color: var(--ink-3); font-size: 11.5px; }
.mk-prev { display: flex; flex-direction: column; align-items: center; gap: 8px; padding: 16px 10px 12px; margin: 6px 0 2px; border-radius: 14px; background: color-mix(in srgb, var(--c) 9%, var(--surface)); border: 1px solid color-mix(in srgb, var(--c) 25%, transparent); transition: .2s; }
.mk-prev-ico { display: grid; place-items: center; width: 44px; height: 44px; border-radius: 14px; background: var(--c); color: #fff; box-shadow: 0 6px 16px color-mix(in srgb, var(--c) 40%, transparent); transition: .2s; }
.mk-prev small { color: var(--ink-3); font-size: 11px; }
.lbl { font-size: 11px; letter-spacing: .06em; text-transform: uppercase; color: var(--ink-3); font-weight: 600; margin-top: 4px; }
.mk-alta .p-button { margin-top: 8px; }
.mk-alta .nota { margin: 2px 0 0; font-size: 11.5px; }
.chip { display: inline-flex; align-items: center; gap: 7px; max-width: 100%; padding: 4px 12px 4px 10px; border-radius: 99px; font-size: 12.5px; font-weight: 600; background: color-mix(in srgb, var(--c) 14%, #fff); color: color-mix(in srgb, var(--c) 75%, #000); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.chip i { width: 9px; height: 9px; border-radius: 50%; background: var(--c); flex-shrink: 0; }
.sws { display: grid; grid-template-columns: repeat(5, 1fr); gap: 7px; }
.sw { display: grid; place-items: center; width: 100%; aspect-ratio: 1; max-width: 34px; border-radius: 10px; border: 0; color: #fff; cursor: pointer; padding: 0; transition: transform .12s; }
.sw:hover { transform: scale(1.08); }
.sw.on { box-shadow: 0 0 0 2px var(--surface), 0 0 0 4px var(--ink); }

.mk-lista { display: flex; flex-direction: column; gap: 10px; min-width: 0; }
.mk-lista-bar { display: flex; align-items: center; gap: 12px; }
.mk-lista-bar small { color: var(--ink-3); font-size: 11.5px; margin-left: auto; }
.mk-buscar { display: inline-flex; align-items: center; gap: 7px; height: 34px; padding: 0 11px; border: 1px solid var(--line-2); border-radius: 10px; background: var(--surface); color: var(--ink-3); width: 240px; }
.mk-buscar input { border: 0; outline: none; background: transparent; font: inherit; font-size: 13px; flex: 1; min-width: 0; color: var(--ink); }
.mk-tabla { border: 1px solid var(--line); border-radius: 14px; overflow: visible; background: var(--surface); }
.mk-fila { display: grid; grid-template-columns: minmax(180px, 1.6fr) 60px 120px 120px minmax(120px, 1fr) 40px; align-items: center; gap: 10px; padding: 6px 12px; border-bottom: 1px solid var(--line); font-size: 13px; }
.mk-fila:last-child { border-bottom: 0; }
.mk-fila:not(.mk-enc):hover { background: color-mix(in srgb, var(--c) 5%, var(--surface)); }
.mk-enc { font-size: 10.5px; letter-spacing: .06em; text-transform: uppercase; color: var(--ink-3); font-weight: 650; background: var(--surface-2); border-radius: 14px 14px 0 0; padding: 9px 12px; }
.mk-fila .num { text-align: right; font-variant-numeric: tabular-nums; white-space: nowrap; }
.mk-fila .dep { color: #047857; } .mk-fila .ret { color: #b91c1c; }
.mk-nom { display: flex; align-items: center; gap: 6px; min-width: 0; }
.mk-sin .mk-nom i { color: var(--ink-3); padding-left: 9px; }
.mk-sin { background: var(--surface-2); border-radius: 0 0 14px 14px; }
.mk-color { position: relative; }
.mk-punto { display: block; width: 22px; height: 22px; border-radius: 7px; border: 0; padding: 0; background: var(--c); cursor: pointer; box-shadow: 0 2px 8px color-mix(in srgb, var(--c) 45%, transparent); transition: transform .12s; }
.mk-punto:hover { transform: scale(1.1); }
.mk-punto.fijo { cursor: default; box-shadow: none; }
.mk-pop { position: absolute; z-index: 20; top: 30px; left: -6px; display: grid; grid-template-columns: repeat(5, 26px); gap: 6px; padding: 10px; background: var(--surface); border: 1px solid var(--line); border-radius: 12px; box-shadow: 0 12px 30px rgba(15, 23, 42, .18); }
.mk-pop .sw { width: 26px; max-width: none; border-radius: 8px; }
.mk-velo { position: fixed; inset: 0; z-index: 10; }
.mk-nombre { flex: 1; min-width: 0; font-weight: 650; font-size: 13.5px; border-color: transparent; background: transparent; box-shadow: none; padding: 5px 8px; }
.mk-nombre:hover { border-color: var(--line); background: var(--surface); }
.mk-nombre:focus { border-color: var(--c); background: var(--surface); }
.mk-uso { display: flex; align-items: center; gap: 8px; }
.mk-barra { flex: 1; height: 7px; border-radius: 99px; background: var(--surface-3); overflow: hidden; }
.mk-barra span { display: block; height: 100%; border-radius: 99px; background: var(--c); transition: width .3s; }
.mk-uso small { width: 34px; text-align: right; font-size: 11.5px; color: var(--ink-3); font-variant-numeric: tabular-nums; }
.mk-borrar { display: grid; place-items: center; width: 30px; height: 30px; border-radius: 9px; border: 0; background: transparent; color: var(--ink-3); cursor: pointer; opacity: .55; transition: .15s; }
.mk-fila:hover .mk-borrar { opacity: 1; }
.mk-borrar:hover { background: var(--bad-soft); color: var(--bad); }
.mk-vacio { display: flex; flex-direction: column; align-items: center; gap: 4px; padding: 40px; color: var(--ink-3); }
.mk-vacio b { color: var(--ink); }
.rc-bar { display: flex; align-items: flex-end; gap: 10px; margin-bottom: 10px; flex-wrap: wrap; }
.rc-bar label { display: flex; flex-direction: column; gap: 3px; font-size: 11px; letter-spacing: .05em; text-transform: uppercase; color: var(--ink-3); font-weight: 600; }
.rc-bar label > * { text-transform: none; letter-spacing: normal; font-weight: 400; color: var(--ink); }
.pdf-caja { position: relative; height: 60vh; border-radius: 12px; overflow: hidden; border: 1px solid var(--line); background: #525659; }
.pdf-caja iframe { width: 100%; height: 100%; border: 0; display: block; }
.pdf-cargando { position: absolute; inset: 0; display: flex; align-items: center; justify-content: center; gap: 10px; color: #fff; font-size: 14px; }
.gira { animation: gira 1s linear infinite; }
@keyframes gira { to { transform: rotate(360deg); } }
.ic, .ic-bad { display: inline-grid; place-items: center; width: 30px; height: 30px; border-radius: 9px; border: 0; cursor: pointer; background: var(--violeta-soft); color: var(--violeta); }
.ic-bad { background: var(--bad-soft); color: var(--bad); }
.acc { display: flex; gap: 6px; }
.arch { display: inline-flex; align-items: center; gap: 6px; }

.err { color: var(--bad); font-size: 12px; }
</style>
