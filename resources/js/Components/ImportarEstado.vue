<script setup lang="ts">
/**
 * Importación del archivo original del banco:
 * 1) empresa, banco y cuenta + archivo (XLS, XLSX o CSV, sin plantilla);
 * 2) vista previa: encabezados reconocidos (importación genérica, cualquier banco), validación y movimientos nuevos / ya importados / con error;
 * 3) confirmar: solo se agregan los nuevos; los ya importados conservan su conciliación.
 */
import { router } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import Button from 'primevue/button';
import Select from 'primevue/select';
import { AlertTriangle, ArrowLeft, Check, CheckCircle2, CloudUpload, FileSpreadsheet, Landmark, ScanSearch, Table2 } from '@lucide/vue';
import Modal from '@/Components/Modal.vue';
import Campo from '@/Components/Campo.vue';
import { alerta } from '@/alerta';
import { fecha } from '@/utils';

interface Cuenta { id: number; banco: string; etiqueta: string; moneda: string }
interface Empresa { id: number; nombre_corto: string; rfc: string; cuentas: Cuenta[] }
interface MovPrev { fila: number; fecha: string | null; movimiento: string | null; concepto: string; deposito: number; retiro: number; saldo: number | null; error: string | null; situacion: 'nuevo' | 'repetido' | 'diferencia' | 'error'; detalle?: string }
interface Vista {
    token: string; nombre: string; banco: string | null; fila_encabezado: number; mapeo: { campo: string; encabezado: string }[]; avisos: string[];
    resumen: { leidos: number; nuevos: number; repetidos: number; diferencias: number; errores: number; desde: string | null; hasta: string | null; depositos: number; retiros: number };
    movimientos: MovPrev[];
}

const props = defineProps<{ empresas: Empresa[]; empresa: number; cuenta: number | null }>();
const visible = defineModel<boolean>({ default: false });

const empresaId = ref(props.empresa);
const banco = ref<string | null>(null);
const cuentaId = ref<number | null>(props.cuenta);
const vista = ref<Vista | null>(null);
const leyendo = ref(false);
const importando = ref(false);
const arrastrando = ref(false);
const filtro = ref<'todos' | 'nuevos' | 'repetidos' | 'diferencias' | 'errores'>('todos');
const input = ref<HTMLInputElement>();

const empresaSel = computed(() => props.empresas.find((e) => e.id === empresaId.value));
const bancos = computed(() => [...new Set((empresaSel.value?.cuentas ?? []).map((c) => c.banco))]);
const cuentas = computed(() => (empresaSel.value?.cuentas ?? []).filter((c) => !banco.value || c.banco === banco.value));
const cuentaSel = computed(() => empresaSel.value?.cuentas.find((c) => c.id === cuentaId.value));

// Al abrir se parte de la empresa y la cuenta que se están viendo
watch(visible, (v) => {
    if (!v) return;
    empresaId.value = props.empresa;
    cuentaId.value = props.cuenta;
    banco.value = cuentaSel.value?.banco ?? null;
    vista.value = null;
});
watch(empresaId, () => {
    if (!empresaSel.value?.cuentas.some((c) => c.id === cuentaId.value)) {
        banco.value = bancos.value.length === 1 ? bancos.value[0] : null;
        cuentaId.value = cuentas.value.length === 1 ? cuentas.value[0].id : null;
    }
    vista.value = null;
});
watch(banco, () => {
    if (cuentaSel.value && cuentaSel.value.banco !== banco.value) cuentaId.value = cuentas.value.length === 1 ? cuentas.value[0].id : null;
});
watch(cuentaId, () => {
    if (cuentaSel.value) banco.value = cuentaSel.value.banco;
    if (vista.value) previsualizar(); // la vista previa depende de la cuenta (movimientos ya importados)
});

const dinero = (n: number) => n.toLocaleString('es-MX', { style: 'currency', currency: cuentaSel.value?.moneda ?? 'MXN' });

async function enviar(datos: FormData) {
    leyendo.value = true;
    try {
        const xsrf = decodeURIComponent(document.cookie.match(/XSRF-TOKEN=([^;]+)/)?.[1] ?? '');
        const r = await fetch('/conciliacion/previsualizar', { method: 'POST', body: datos, credentials: 'same-origin', headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-XSRF-TOKEN': xsrf } });
        const j = await r.json().catch(() => ({}));
        if (!r.ok) return alerta.error('No se pudo leer el archivo', Object.values(j.errors ?? {}).flat()[0] as string ?? j.message ?? `Error ${r.status}`);
        vista.value = j;
        filtro.value = j.resumen.diferencias ? 'diferencias' : j.resumen.errores ? 'errores' : 'todos';
    } catch {
        alerta.error('No se pudo leer el archivo', 'Revisa tu conexión e inténtalo de nuevo.');
    } finally {
        leyendo.value = false;
    }
}

function elegir(f?: File | null) {
    if (!f) return;
    if (!cuentaId.value) return alerta.aviso('Elige la cuenta', 'Antes de cargar el archivo selecciona la empresa, el banco y la cuenta bancaria.');
    if (!/\.(xls|xlsx|csv)$/i.test(f.name)) return alerta.error('Formato no válido', 'Carga el archivo XLS, XLSX o CSV tal como lo descargas del banco.');
    if (f.size > 10 * 1024 * 1024) return alerta.error('Archivo muy pesado', 'El archivo debe pesar máximo 10 MB.');
    const d = new FormData();
    d.append('archivo', f);
    d.append('cuenta_id', String(cuentaId.value));
    enviar(d);
}

/** Vuelve a leer el mismo archivo (otra cuenta) sin cargarlo de nuevo. */
function previsualizar() {
    if (!vista.value || !cuentaId.value) return;
    const d = new FormData();
    d.append('token', vista.value.token);
    d.append('nombre', vista.value.nombre);
    d.append('cuenta_id', String(cuentaId.value));
    enviar(d);
}

function soltar(e: DragEvent) {
    arrastrando.value = false;
    elegir(e.dataTransfer?.files?.[0]);
}

const filas = computed(() => {
    const m = vista.value?.movimientos ?? [];
    if (filtro.value === 'nuevos') return m.filter((x) => x.situacion === 'nuevo');
    if (filtro.value === 'repetidos') return m.filter((x) => x.situacion === 'repetido');
    if (filtro.value === 'diferencias') return m.filter((x) => x.situacion === 'diferencia');
    if (filtro.value === 'errores') return m.filter((x) => x.situacion === 'error');
    return m;
});

function importar() {
    if (!vista.value || !cuentaId.value) return;
    importando.value = true;
    router.post('/conciliacion/importar', { cuenta_id: cuentaId.value, token: vista.value.token, nombre: vista.value.nombre }, {
        preserveScroll: true,
        onSuccess: () => (visible.value = false),
        onError: (e: any) => alerta.errores(e),
        onFinish: () => (importando.value = false),
    });
}
</script>

<template>
    <Modal v-model="visible" titulo="Importar movimientos bancarios" sub="Carga el archivo original del banco, sin modificarlo ni usar plantilla." :icono="Table2" :ancho="vista ? 'xl' : 'md'">
        <!-- Empresa, banco y cuenta -->
        <div class="ie-sel" :class="{ compacto: vista }">
            <Campo label="Empresa" req class="ie-emp">
                <Select v-model="empresaId" :options="empresas" option-label="nombre_corto" option-value="id" :disabled="leyendo || importando">
                    <template #option="{ option }"><span>{{ option.nombre_corto }} <small class="muted mono">{{ option.rfc }}</small></span></template>
                </Select>
            </Campo>
            <Campo label="Banco" req>
                <Select v-model="banco" :options="bancos" placeholder="Elige el banco" :disabled="!bancos.length || leyendo || importando" />
            </Campo>
            <Campo label="Cuenta bancaria" req>
                <Select v-model="cuentaId" :options="cuentas" option-label="etiqueta" option-value="id" placeholder="Elige la cuenta" :disabled="!cuentas.length || leyendo || importando" />
            </Campo>
        </div>
        <div v-if="empresaSel && !empresaSel.cuentas.length" class="banda warn"><AlertTriangle :size="16" /> {{ empresaSel.nombre_corto }} no tiene cuentas bancarias registradas. Agrégalas en Empresas › Cuentas bancarias.</div>

        <!-- Paso 1: archivo -->
        <label v-if="!vista" class="ie-drop" :class="{ on: arrastrando, off: !cuentaId, cargando: leyendo }"
            @dragover.prevent="arrastrando = true" @dragleave.prevent="arrastrando = false" @drop.prevent="soltar">
            <input ref="input" type="file" accept=".xls,.xlsx,.csv" hidden :disabled="!cuentaId || leyendo" @change="elegir(($event.target as HTMLInputElement).files?.[0]); ($event.target as HTMLInputElement).value = ''" />
            <span class="ie-ico"><component :is="leyendo ? ScanSearch : CloudUpload" :size="30" /></span>
            <b>{{ leyendo ? 'Leyendo el archivo…' : cuentaId ? 'Cargar archivo bancario' : 'Primero elige la empresa, el banco y la cuenta' }}</b>
            <small>{{ cuentaId && !leyendo ? 'Arrástralo aquí o haz clic para elegirlo · ' : '' }}Formatos admitidos: XLS, XLSX y CSV</small>
        </label>
        <div v-if="!vista" class="ie-checks">
            <span class="ie-fmt"><CheckCircle2 :size="15" /> Formato de importación: {{ cuentaSel?.banco ?? 'se detecta al cargar el archivo' }}</span>
            <span class="ie-ck"><i><Check :size="13" :stroke-width="3" /></i> Detectar movimientos duplicados</span>
            <span class="ie-ck"><i><Check :size="13" :stroke-width="3" /></i> Conservar conciliaciones y observaciones anteriores</span>
            <small>Funciona con el archivo de cualquier banco: reconoce los encabezados aunque traiga logotipo, datos de la cuenta o renglones de totales. Máximo 10 MB.</small>
        </div>

        <!-- Paso 2: vista previa -->
        <div v-else class="ie-prev">
            <div class="ie-arch">
                <FileSpreadsheet :size="18" />
                <div class="ie-nom"><b>{{ vista.nombre }}</b><small>Encabezados en el renglón {{ vista.fila_encabezado }} · {{ cuentaSel?.etiqueta }}</small></div>
                <span v-if="vista.banco" class="pill borde"><Landmark :size="13" /> Archivo de {{ vista.banco }}</span>
            </div>
            <div class="ie-mapa">
                <span v-for="m in vista.mapeo" :key="m.campo" class="pill borde"><b>{{ m.campo }}</b> ← «{{ m.encabezado }}»</span>
            </div>
            <div v-for="a in vista.avisos" :key="a" class="banda warn"><AlertTriangle :size="16" /> {{ a }}</div>

            <div class="ie-res">
                <button type="button" :class="{ on: filtro === 'todos' }" @click="filtro = 'todos'"><span>Leídos</span><b>{{ vista.resumen.leidos }}</b><small>{{ fecha(vista.resumen.desde) }} – {{ fecha(vista.resumen.hasta) }}</small></button>
                <button type="button" class="ok" :class="{ on: filtro === 'nuevos' }" @click="filtro = 'nuevos'"><span>Nuevos</span><b>{{ vista.resumen.nuevos }}</b><small>se agregarán</small></button>
                <button type="button" class="info" :class="{ on: filtro === 'repetidos' }" @click="filtro = 'repetidos'"><span>Ya registrados</span><b>{{ vista.resumen.repetidos }}</b><small>conservan su conciliación</small></button>
                <button type="button" class="warn" :class="{ on: filtro === 'diferencias' }" @click="filtro = 'diferencias'"><span>Con diferencias</span><b>{{ vista.resumen.diferencias }}</b><small>a revisión, no se sobrescriben</small></button>
                <button type="button" class="bad" :class="{ on: filtro === 'errores' }" @click="filtro = 'errores'"><span>Con error</span><b>{{ vista.resumen.errores }}</b><small>no se importan</small></button>
                <div class="dep"><span>Abonos nuevos</span><b>{{ dinero(vista.resumen.depositos) }}</b></div>
                <div class="ret"><span>Cargos nuevos</span><b>{{ dinero(vista.resumen.retiros) }}</b></div>
            </div>

            <div class="ie-tabla">
                <table>
                    <thead><tr><th>Renglón</th><th>Fecha</th><th>Concepto bancario</th><th class="num">Abono</th><th class="num">Cargo</th><th class="num">Saldo</th><th>Estado</th></tr></thead>
                    <tbody>
                        <tr v-for="m in filas" :key="m.fila" :class="m.error ? 'err' : m.situacion === 'diferencia' ? 'difer' : m.deposito ? 'dep' : 'ret'">
                            <td class="mono muted">{{ m.fila }}</td>
                            <td class="mono">{{ fecha(m.fecha) || '—' }}<small v-if="m.movimiento" class="muted"> · {{ m.movimiento }}</small></td>
                            <td class="conc">{{ m.concepto }}</td>
                            <td class="num v-dep">{{ m.deposito ? dinero(m.deposito) : '' }}</td>
                            <td class="num v-ret">{{ m.retiro ? dinero(m.retiro) : '' }}</td>
                            <td class="num muted">{{ m.saldo !== null ? dinero(m.saldo) : '' }}</td>
                            <td>
                                <span v-if="m.error" class="pill bad" v-tooltip.top="m.error">{{ m.error }}</span>
                                <span v-else-if="m.situacion === 'diferencia'" class="pill warn" v-tooltip.left="m.detalle">Con diferencia</span>
                                <span v-else-if="m.situacion === 'repetido'" class="pill">Ya registrado</span>
                                <span v-else class="pill ok"><span class="dot" />Nuevo</span>
                            </td>
                        </tr>
                        <tr v-if="!filas.length"><td colspan="7" class="vacio">No hay movimientos en este grupo.</td></tr>
                    </tbody>
                </table>
            </div>
        </div>

        <template #pie>
            <Button v-if="vista" severity="secondary" outlined :disabled="importando" @click="vista = null"><ArrowLeft :size="16" /> Cambiar archivo</Button>
            <span style="flex: 1" />
            <Button severity="secondary" text :disabled="importando" @click="visible = false">Cancelar</Button>
            <Button v-if="vista" :loading="importando" :disabled="leyendo || (!vista.resumen.nuevos && !vista.resumen.diferencias)" @click="importar">
                <CheckCircle2 :size="16" /> {{ vista.resumen.nuevos || vista.resumen.diferencias ? `Importar ${vista.resumen.nuevos} nuevo(s)` + (vista.resumen.diferencias ? ` y enviar ${vista.resumen.diferencias} a revisión` : '') : 'Sin movimientos nuevos' }}
            </Button>
        </template>
    </Modal>
</template>

<style scoped>
.ie-sel { display: grid; grid-template-columns: 1fr 1fr; gap: 12px; margin-bottom: 14px; padding-top: 2px; }
.ie-sel .ie-emp { grid-column: 1 / -1; }
.ie-sel.compacto { grid-template-columns: 1fr 1fr 1.4fr; }
.ie-sel.compacto .ie-emp { grid-column: auto; }
.ie-checks { display: flex; flex-direction: column; gap: 9px; margin-top: 14px; font-size: 13.5px; }
.ie-fmt { display: inline-flex; align-items: center; gap: 7px; font-size: 12.5px; color: var(--ink-2); }
.ie-fmt svg { color: var(--ok); }
.ie-ck { display: inline-flex; align-items: center; gap: 9px; }
.ie-ck i { display: inline-grid; place-items: center; width: 20px; height: 20px; border-radius: 50%; background: var(--ink); color: #fff; }
.ie-checks small { color: var(--ink-3); font-size: 11.5px; margin-top: 2px; }
.banda { display: flex; align-items: center; gap: 8px; padding: 9px 12px; border-radius: 11px; font-size: 13px; margin-bottom: 10px; }
.banda.warn { background: var(--warn-soft); color: var(--warn); }
.ie-drop { display: flex; flex-direction: column; align-items: center; gap: 6px; padding: 26px 20px; border: 1.5px dashed color-mix(in srgb, var(--violeta) 45%, var(--line-2)); border-radius: 16px; cursor: pointer; text-align: center; background: var(--surface); transition: .2s; }
.ie-drop:hover, .ie-drop.on { border-color: var(--violeta); background: var(--violeta-soft); }
.ie-drop.off { cursor: not-allowed; opacity: .65; }
.ie-drop.cargando { cursor: progress; }
.ie-drop b { font-size: 14.5px; }
.ie-drop small { color: var(--ink-3); font-size: 12px; }
.ie-ico { display: grid; place-items: center; color: var(--violeta); margin-bottom: 2px; }
.cargando .ie-ico { animation: pulso 1s infinite alternate; }
@keyframes pulso { to { transform: scale(1.08); } }
.ie-prev { display: flex; flex-direction: column; gap: 10px; }
.ie-arch { display: flex; align-items: center; gap: 10px; padding: 8px 12px; border-radius: 12px; background: var(--surface-2); color: var(--violeta); }
.ie-nom { flex: 1; min-width: 0; display: flex; flex-direction: column; color: var(--ink); }
.ie-nom b { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; font-size: 13.5px; }
.ie-nom small { color: var(--ink-3); font-size: 12px; }
.ie-mapa { display: flex; flex-wrap: wrap; gap: 6px; }
.ie-mapa .pill { font-weight: 450; }
.ie-mapa .pill b { font-weight: 650; }
.ie-res { display: grid; grid-template-columns: repeat(7, minmax(0, 1fr)); gap: 8px; }
.ie-res > * { display: flex; flex-direction: column; align-items: flex-start; gap: 1px; padding: 8px 11px; border-radius: 12px; border: 1px solid var(--line); background: #fff; font: inherit; text-align: left; }
.ie-res button { cursor: pointer; }
.ie-res button.on { border-color: var(--violeta); box-shadow: 0 0 0 2px var(--violeta-soft); }
.ie-res span { font-size: 10.5px; letter-spacing: .08em; text-transform: uppercase; color: var(--ink-3); font-weight: 600; }
.ie-res b { font-size: 19px; font-weight: 750; font-variant-numeric: tabular-nums; }
.ie-res small { font-size: 11.5px; color: var(--ink-3); }
.ie-res .ok b { color: var(--ok); } .ie-res .warn b { color: #d97706; } .ie-res .info b { color: #2563eb; } .ie-res .bad b { color: var(--bad); }
.ie-res .dep { background: #ecfdf5; border-color: #bbf7d0; } .ie-res .dep b { color: #047857; font-size: 16px; }
.ie-res .ret { background: #fef2f2; border-color: #fecaca; } .ie-res .ret b { color: #b91c1c; font-size: 16px; }
.ie-tabla { max-height: 34vh; overflow: auto; border: 1px solid var(--line); border-radius: 12px; }
.ie-tabla table { width: 100%; border-collapse: collapse; font-size: 12.5px; }
.ie-tabla th { position: sticky; top: 0; background: var(--surface-2); color: var(--ink-3); font-size: 10.5px; letter-spacing: .08em; text-transform: uppercase; font-weight: 600; text-align: left; padding: 8px 10px; z-index: 1; }
.ie-tabla td { padding: 7px 10px; border-top: 1px solid var(--line); vertical-align: top; }
.ie-tabla .num { text-align: right; white-space: nowrap; font-variant-numeric: tabular-nums; }
.ie-tabla .conc { max-width: 460px; line-height: 1.35; }
.ie-tabla tr.dep td:first-child { box-shadow: inset 3px 0 #16a34a; }
.ie-tabla tr.ret td:first-child { box-shadow: inset 3px 0 #dc2626; }
.ie-tabla tr.err td { background: #fff7f7; }
.ie-tabla tr.difer td { background: #fffbeb; }
.ie-tabla tr.difer td:first-child { box-shadow: inset 3px 0 #d97706; }
.ie-tabla tr.err td:first-child { box-shadow: inset 3px 0 var(--bad); }
.v-dep { color: #047857; font-weight: 600; } .v-ret { color: #b91c1c; font-weight: 600; }
.ie-tabla .pill.bad { max-width: 220px; overflow: hidden; text-overflow: ellipsis; }
.vacio { text-align: center; color: var(--ink-3); padding: 18px !important; }
</style>
