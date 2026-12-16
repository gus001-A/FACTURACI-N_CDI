<script setup lang="ts">
/**
 * Hoja de conciliación: se consulta y edita como hoja de cálculo.
 * - Datos del banco (fecha, número, concepto, abono, cargo, saldo) de solo lectura; conciliación editable en la celda.
 * - Flechas ↑ ↓ y Enter bajan/suben en la misma columna; ← → cambian de columna al llegar al borde del texto.
 * - Cada celda se guarda al salir de ella (o al elegir en una lista). Un movimiento autorizado queda bloqueado.
 * - Filtros al pie, uno por columna; se desplaza solo la hoja.
 */
import { computed, reactive, ref, watch } from 'vue';
import { AlertTriangle, Check, ChevronDown, ChevronLeft, ChevronRight, CircleDashed, Clock3, History, LoaderCircle, Lock, Maximize2, ShieldCheck } from '@lucide/vue';
import { alerta } from '@/alerta';
import { fecha, normal } from '@/utils';

export interface Mov {
    id: number; fecha: string; movimiento: string | null; concepto: string; referencia: string | null; deposito: number; retiro: number; saldo: number | null;
    folio: string | null; factura: string | null; marcador_id: number | null; observacion: string | null; estado: string;
    nota: { cliente: string; total: number; estado: string; fecha: string } | null;
    autorizado_por: string | null; autorizado: string | null; creado: string | null; modificado_por: string | null; modificado: string | null;
    diferencias: { id: number; archivo: string | null; fecha: string; campos: { campo: string; nombre: string; registrado: any; archivo: any }[] }[];
}
interface Serie { serie: string; nombre: string; color: string }

const props = defineProps<{
    filas: Mov[]; marcadores: { id: number; nombre: string; color: string }[]; estados: Record<string, string>;
    series: { notas: Serie[]; facturas: Serie[] }; puedeAutorizar: boolean; moneda: string;
    /** Filtros de la barra superior: periodo (aaaa-mm), estado y marcador. */
    externo?: { periodo: string; estado: string; marcador: string };
}>();
const emit = defineEmits<{ historial: [Mov]; diferencias: [Mov]; observaciones: [Mov]; limpiar: [] }>();

const dinero = (n: number) => n.toLocaleString('es-MX', { style: 'currency', currency: props.moneda || 'MXN' });
const marcadorDe = (id: number | null) => props.marcadores.find((m) => m.id === id);

// ===== Filtros (al pie) =====
const f = reactive({ fecha: '', movimiento: '', concepto: '', tipo: '', folio: '', factura: '', observacion: '' });
const hay = (v: string | null, q: string) => !q || normal(v).includes(normal(q));
const ext = computed(() => props.externo ?? { periodo: '', estado: '', marcador: '' });
const filtradas = computed(() => props.filas.filter((m) =>
    (!ext.value.periodo || m.fecha.startsWith(ext.value.periodo))
    && (!ext.value.marcador || (ext.value.marcador === 'sin' ? m.marcador_id === null : String(m.marcador_id) === ext.value.marcador))
    && (!ext.value.estado || (ext.value.estado === 'diferencias' ? m.diferencias.length > 0 : m.estado === ext.value.estado))
    && hay(fecha(m.fecha), f.fecha) && hay(m.movimiento, f.movimiento) && hay(`${m.concepto} ${m.referencia ?? ''}`, f.concepto) && hay(m.folio, f.folio)
    && hay(m.factura, f.factura) && hay(m.observacion, f.observacion)
    && (!f.tipo || (f.tipo === 'abono' ? m.deposito > 0 : m.retiro > 0))
));
const nFiltros = computed(() => Object.values(f).filter(Boolean).length + Object.values(ext.value).filter(Boolean).length);
function limpiar() {
    (Object.keys(f) as (keyof typeof f)[]).forEach((k) => (f[k] = ''));
    emit('limpiar');
}

// ===== Páginas de 50 renglones =====
const POR_PAGINA = 50;
const pagina = ref(1);
const paginas = computed(() => Math.max(1, Math.ceil(filtradas.value.length / POR_PAGINA)));
watch([f, ext], () => (pagina.value = 1), { deep: true });
watch(paginas, (p) => pagina.value > p && (pagina.value = p));
const visibles = computed(() => filtradas.value.slice((pagina.value - 1) * POR_PAGINA, pagina.value * POR_PAGINA));

// ===== Folios y facturas: se reconocen por la serie de la empresa =====
function reconocer(valor: string | null, lista: Serie[], que: string) {
    if (!valor) return null;
    const m = /^([A-ZÑ]+)[-\s]?0*(\d+)$/i.exec(valor.trim());
    if (!m) return { color: '#94a3b8', titulo: `${que} capturado como texto libre` };
    const s = lista.find((x) => x.serie.toUpperCase() === m[1].toUpperCase());
    return s ? { color: s.color, titulo: `${que} · ${s.nombre} · serie ${s.serie}, folio ${Number(m[2])}` } : { color: '#f59e0b', titulo: `La serie ${m[1].toUpperCase()} no está registrada en esta empresa` };
}

/** Folio de nota de venta: se liga con la nota real de la empresa (existe, está cancelada o el importe no coincide). */
function reconocerFolio(m: Mov) {
    if (!m.folio) return null;
    const n = m.nota;
    if (n) {
        if (n.estado === 'cancelada') return { color: '#dc2626', titulo: `La nota ${m.folio} está cancelada (${n.cliente})` };
        if (m.deposito > 0 && Math.abs(m.deposito - n.total) > 0.009) return { color: '#f59e0b', titulo: `Nota de ${n.cliente} por ${dinero(n.total)}; el abono es de ${dinero(m.deposito)}` };
        return { color: '#16a34a', titulo: `Nota de venta de ${n.cliente} · ${dinero(n.total)} · ${fecha(n.fecha)}` };
    }
    const r = reconocer(m.folio, props.series.notas, 'Nota de venta');
    return r && r.color !== '#94a3b8' && r.color !== '#f59e0b' ? { color: '#f59e0b', titulo: `No hay una nota de venta emitida con el folio ${m.folio}` } : r;
}

// ===== Guardado al momento =====
const estadoFila = reactive<Record<number, 'guardando' | 'ok' | undefined>>({});
const previo = new Map<string, any>();
const bloqueado = (m: Mov) => m.estado === 'autorizado';
function recordar(m: Mov, campo: keyof Mov) {
    previo.set(`${m.id}.${campo}`, m[campo] ?? null);
}
async function guardar(m: Mov, campo: keyof Mov) {
    if (campo === 'observacion') { clearTimeout(esperas.get(m.id)); esperas.delete(m.id); }
    const llave = `${m.id}.${campo}`;
    const antes = previo.has(llave) ? previo.get(llave) : undefined;
    const ahora = typeof m[campo] === 'string' ? ((m[campo] as string).trim() || null) : m[campo] ?? null;
    if (antes !== undefined && String(antes ?? '') === String(ahora ?? '')) return;
    estadoFila[m.id] = 'guardando';
    try {
        const xsrf = decodeURIComponent(document.cookie.match(/XSRF-TOKEN=([^;]+)/)?.[1] ?? '');
        const r = await fetch(`/conciliacion/movimientos/${m.id}`, {
            method: 'PUT', credentials: 'same-origin',
            headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-XSRF-TOKEN': xsrf },
            body: JSON.stringify({ [campo]: ahora }),
        });
        const j = await r.json().catch(() => ({}));
        if (!r.ok) throw new Error((Object.values(j.errors ?? {}).flat()[0] as string) ?? j.message ?? `Error ${r.status}`);
        Object.assign(m, j);
        previo.set(llave, m[campo] ?? null);
        estadoFila[m.id] = 'ok';
        setTimeout(() => estadoFila[m.id] === 'ok' && (estadoFila[m.id] = undefined), 1600);
    } catch (e: any) {
        estadoFila[m.id] = undefined;
        if (antes !== undefined) (m as any)[campo] = antes;
        alerta.error('No se guardó el cambio', e.message);
    }
}
/** Las observaciones también se guardan mientras se escribe (sin esperar a salir de la celda). */
const esperas = new Map<number, ReturnType<typeof setTimeout>>();
function escribiendo(m: Mov) {
    clearTimeout(esperas.get(m.id));
    esperas.set(m.id, setTimeout(() => guardar(m, 'observacion'), 1200));
}
const multilinea = (m: Mov) => !!m.observacion?.includes('\n');

function elegir(m: Mov, campo: 'marcador_id' | 'estado', valor: string) {
    recordar(m, campo);
    (m as any)[campo] = campo === 'marcador_id' ? (valor ? Number(valor) : null) : valor;
    guardar(m, campo);
}

// ===== Navegación como hoja de cálculo =====
const hoja = ref<HTMLElement>();
function enfocar(r: number, c: number) {
    const el = hoja.value?.querySelector<HTMLInputElement | HTMLSelectElement>(`[data-r="${r}"][data-c="${c}"]`);
    if (!el) return false;
    el.focus();
    if (el instanceof HTMLInputElement) el.select();
    return true;
}
function teclas(e: KeyboardEvent) {
    const el = e.target as HTMLElement;
    const r = Number(el.dataset.r);
    const c = Number(el.dataset.c);
    if (Number.isNaN(r) || Number.isNaN(c)) return;
    const esInput = el instanceof HTMLInputElement;
    let destino: [number, number] | null = null;
    if (e.key === 'ArrowDown' || (e.key === 'Enter' && !e.shiftKey)) destino = [r + 1, c];
    else if (e.key === 'ArrowUp' || (e.key === 'Enter' && e.shiftKey)) destino = [r - 1, c];
    else if (e.key === 'ArrowRight' && (!esInput || (el as HTMLInputElement).selectionEnd === (el as HTMLInputElement).value.length)) destino = [r, c + 1];
    else if (e.key === 'ArrowLeft' && (!esInput || (el as HTMLInputElement).selectionStart === 0)) destino = [r, c - 1];
    else if (e.key === 'Escape' && esInput) {
        const [id, campo] = [Number(el.dataset.id), el.dataset.campo as keyof Mov];
        const m = props.filas.find((x) => x.id === id);
        const k = `${id}.${campo}`;
        if (m && previo.has(k)) (m as any)[campo] = previo.get(k);
        (el as HTMLInputElement).blur();
        return;
    }
    if (!destino) return;
    e.preventDefault();
    // Si la celda de destino está bloqueada, se busca la siguiente disponible en esa dirección
    for (let i = 0; i < 4; i++) {
        if (enfocar(destino[0], destino[1])) return;
        destino = [destino[0] + (destino[0] - r === 0 ? 0 : Math.sign(destino[0] - r)), destino[1] + (destino[1] - c === 0 ? 0 : Math.sign(destino[1] - c))];
    }
}

const COLOR_ESTADO: Record<string, string> = { pendiente: 'e-pen', proceso: 'e-pro', autorizado: 'e-aut' };
const ICONO_ESTADO: Record<string, any> = { pendiente: CircleDashed, proceso: Clock3, autorizado: ShieldCheck };
const AYUDA_ESTADO: Record<string, string> = {
    pendiente: 'Recién importado, sin revisar',
    proceso: 'En revisión: ya tiene observación o vinculación',
    autorizado: 'Documentación completa y validada',
};

// ===== Menú de estado (se abre sobre la hoja para que no lo recorte la tabla) =====
const menu = ref<{ m: Mov; x: number; y: number; arriba: boolean } | null>(null);
const documentado = (m: Mov) => !!(m.folio || m.factura || m.marcador_id || m.observacion?.trim());
/** Por qué no se puede elegir un estado (null = disponible). */
function motivo(m: Mov, k: string): string | null {
    if (k === m.estado) return null;
    if (!props.puedeAutorizar && (k === 'autorizado' || m.estado === 'autorizado')) return 'Solo un usuario con permiso de autorización';
    if (k === 'autorizado' && !documentado(m)) return 'Primero registra folio, factura, marcador u observación';
    return null;
}
function abrirMenu(m: Mov, e: Event) {
    const r = (e.currentTarget as HTMLElement).getBoundingClientRect();
    const arriba = window.innerHeight - r.bottom < 250;
    menu.value = menu.value?.m === m ? null : { m, x: Math.min(r.right - 260, window.innerWidth - 272), y: arriba ? window.innerHeight - r.top + 6 : r.bottom + 6, arriba };
}
function cambiarEstado(k: string) {
    const m = menu.value?.m;
    menu.value = null;
    if (!m || k === m.estado || motivo(m, k)) return;
    elegir(m, 'estado', k);
}
function cerrarMenu() {
    menu.value = null;
}
const inicial = (n: string | null) => (n ?? '?').split(/\s+/).slice(0, 2).map((x) => x[0]).join('').toUpperCase();

/** «Guardar cambios»: guarda la celda que se está editando y las observaciones que esperan su guardado automático. */
async function guardarTodo() {
    const activo = document.activeElement as HTMLElement | null;
    if (activo && hoja.value?.contains(activo)) activo.blur();
    const pendientes = [...esperas.keys()].map((id) => props.filas.find((m) => m.id === id)).filter(Boolean) as Mov[];
    esperas.forEach((t) => clearTimeout(t));
    esperas.clear();
    await Promise.all(pendientes.map((m) => guardar(m, 'observacion')));
    for (let i = 0; i < 50 && Object.values(estadoFila).includes('guardando'); i++) await new Promise((r) => setTimeout(r, 100));
}
defineExpose({ limpiar, filtros: f, filtradas, guardarTodo });
</script>

<template>
    <div class="hoja-app">
        <div ref="hoja" class="hoja" @keydown="teclas">
            <table>
                <colgroup>
                    <col style="width: 96px" /><col style="width: 84px" /><col /><col style="width: 102px" /><col style="width: 98px" />
                    <col style="width: 104px" /><col style="width: 100px" /><col style="width: 96px" /><col style="width: 140px" /><col style="width: 150px" /><col style="width: 146px" /><col style="width: 58px" />
                </colgroup>
                <thead>
                    <tr>
                        <th>Fecha</th><th title="Número de movimiento bancario">Movimiento</th><th>Concepto bancario</th><th class="num">Abono</th><th class="num">Cargo</th><th class="num">Saldo</th>
                        <th class="ed" title="Folio de la nota de venta">Folio</th><th class="ed">Factura</th><th class="ed">Marcador</th><th class="ed">Observaciones</th><th class="ed">Estado</th><th />
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="(m, i) in visibles" :key="m.id" :class="[m.deposito > 0 ? 'abono' : 'cargo', { aut: bloqueado(m), dif: m.diferencias.length }]">
                        <td class="mono fch n">{{ fecha(m.fecha) }}</td>
                        <td class="mono muted">{{ m.movimiento ?? '' }}</td>
                        <td class="conc" :title="m.concepto + (m.referencia ? `\nReferencia: ${m.referencia}` : '')">{{ m.concepto }}</td>
                        <td class="num v-ab">{{ m.deposito ? dinero(m.deposito) : '' }}</td>
                        <td class="num v-ca">{{ m.retiro ? dinero(m.retiro) : '' }}</td>
                        <td class="num muted">{{ m.saldo !== null ? dinero(m.saldo) : '' }}</td>
                        <td class="ed">
                            <div class="cel">
                                <i v-if="reconocerFolio(m)" class="pt" :style="{ background: reconocerFolio(m)!.color }" v-tooltip.top="reconocerFolio(m)!.titulo" />
                                <input v-model="m.folio" :data-r="i" data-c="0" :data-id="m.id" data-campo="folio" maxlength="40" :readonly="bloqueado(m)" placeholder="Asignar" aria-label="Folio o nota de venta"
                                    @focus="recordar(m, 'folio')" @blur="guardar(m, 'folio')" />
                            </div>
                        </td>
                        <td class="ed">
                            <div class="cel">
                                <i v-if="reconocer(m.factura, series.facturas, 'Factura')" class="pt" :style="{ background: reconocer(m.factura, series.facturas, 'Factura')!.color }" :title="reconocer(m.factura, series.facturas, 'Factura')!.titulo" />
                                <input v-model="m.factura" :data-r="i" data-c="1" :data-id="m.id" data-campo="factura" maxlength="40" :readonly="bloqueado(m)" placeholder="Vincular" aria-label="Factura"
                                    @focus="recordar(m, 'factura')" @blur="guardar(m, 'factura')" />
                            </div>
                        </td>
                        <td class="ed">
                            <div class="cel" :style="{ '--mk': marcadorDe(m.marcador_id)?.color ?? 'transparent' }">
                                <i class="pt" :style="{ background: marcadorDe(m.marcador_id)?.color ?? 'transparent' }" />
                                <select :value="m.marcador_id ?? ''" :data-r="i" data-c="2" :disabled="bloqueado(m)" aria-label="Marcador" @change="elegir(m, 'marcador_id', ($event.target as HTMLSelectElement).value)">
                                    <option value="">Sin marcador</option>
                                    <option v-for="mk in marcadores" :key="mk.id" :value="mk.id">{{ mk.nombre }}</option>
                                </select>
                            </div>
                        </td>
                        <td class="ed">
                            <div class="cel obs-cel">
                                <input :value="multilinea(m) ? m.observacion!.replace(/\n+/g, ' · ') : m.observacion" :data-r="i" data-c="3" :data-id="m.id" data-campo="observacion" maxlength="2000"
                                    :readonly="bloqueado(m) || multilinea(m)" placeholder="Agregar nota" :title="m.observacion ?? ''" aria-label="Observaciones"
                                    @input="m.observacion = ($event.target as HTMLInputElement).value; escribiendo(m)" @focus="recordar(m, 'observacion')" @blur="guardar(m, 'observacion')"
                                    @click="multilinea(m) && emit('observaciones', m)" />
                                <button type="button" class="b-obs" tabindex="-1" v-tooltip.top="'Ampliar observaciones'" aria-label="Ampliar observaciones" @click="emit('observaciones', m)"><Maximize2 :size="12" /></button>
                            </div>
                        </td>
                        <td class="ed">
                            <div class="cel est-cel">
                                <button type="button" :data-r="i" data-c="4" class="est" :class="[COLOR_ESTADO[m.estado], { abierto: menu?.m === m }]" aria-haspopup="menu" :aria-label="`Estado: ${estados[m.estado]}`"
                                    v-tooltip.left="m.estado === 'autorizado' && m.autorizado_por ? `Autorizó ${m.autorizado_por}\n${fecha(m.autorizado)} h` : AYUDA_ESTADO[m.estado]"
                                    @click="abrirMenu(m, $event)" @keydown.space.prevent="abrirMenu(m, $event)">
                                    <component :is="ICONO_ESTADO[m.estado]" :size="13" :stroke-width="2.4" />
                                    <span>{{ estados[m.estado] }}</span>
                                    <i v-if="m.estado === 'autorizado' && m.autorizado_por" class="est-ini">{{ inicial(m.autorizado_por) }}</i>
                                    <ChevronDown v-else :size="12" class="est-flecha" />
                                </button>
                            </div>
                        </td>
                        <td class="acc"><div class="acc-i">
                            <LoaderCircle v-if="estadoFila[m.id] === 'guardando'" :size="15" class="gir" />
                            <Check v-else-if="estadoFila[m.id] === 'ok'" :size="15" class="ok-ic" />
                            <Lock v-else-if="bloqueado(m)" :size="14" class="lock" v-tooltip.left="`Autorizado por ${m.autorizado_por ?? '—'} el ${fecha(m.autorizado)} h. Para editarlo cámbialo a «En proceso».`" />
                            <button v-if="m.diferencias.length" type="button" class="b-dif" v-tooltip.left="'El banco envió datos distintos para este movimiento: revisar'" aria-label="Revisar diferencias" @click="emit('diferencias', m)"><AlertTriangle :size="15" /></button>
                            <button type="button" class="b-his" v-tooltip.left="m.modificado_por ? `Modificó ${m.modificado_por} el ${fecha(m.modificado)}` : 'Historial'" aria-label="Historial del movimiento" @click="emit('historial', m)"><History :size="15" /></button>
                        </div></td>
                    </tr>
                    <tr v-if="!visibles.length">
                        <td colspan="12" class="vacio">
                            <template v-if="nFiltros">Ningún movimiento coincide con los filtros. <button type="button" class="lnk" @click="limpiar">Limpiar filtros</button></template>
                            <template v-else>Esta cuenta aún no tiene movimientos. Usa «Importar movimientos» para cargar el archivo del banco.</template>
                        </td>
                    </tr>
                </tbody>
                <tfoot>
                    <tr>
                        <td><input v-model="f.fecha" placeholder="Fecha" aria-label="Filtrar fecha" /></td>
                        <td><input v-model="f.movimiento" placeholder="No." aria-label="Filtrar número" /></td>
                        <td><input v-model="f.concepto" placeholder="Buscar en el concepto o la referencia" aria-label="Filtrar concepto" /></td>
                        <td colspan="2">
                            <select v-model="f.tipo" aria-label="Filtrar abonos o cargos"><option value="">Abonos y cargos</option><option value="abono">Solo abonos</option><option value="cargo">Solo cargos</option></select>
                        </td>
                        <td />
                        <td><input v-model="f.folio" placeholder="Folio" aria-label="Filtrar folio" /></td>
                        <td><input v-model="f.factura" placeholder="Factura" aria-label="Filtrar factura" /></td>
                        <td />
                        <td><input v-model="f.observacion" placeholder="Observación" aria-label="Filtrar observación" /></td>
                        <td />
                        <td><button v-if="nFiltros" type="button" class="lnk" v-tooltip.top="'Quitar filtros'" @click="limpiar">✕ {{ nFiltros }}</button></td>
                    </tr>
                </tfoot>
            </table>
        </div>
        <div class="hoja-pie">
            <span>{{ filtradas.length }} de {{ filas.length }} movimiento(s)</span>
            <span class="muted">↑ ↓ Enter para moverte · Esc deshace la celda · se guarda al salir de la celda</span>
            <span style="flex: 1" />
            <template v-if="paginas > 1">
                <button type="button" class="pg" :disabled="pagina === 1" aria-label="Página anterior" @click="pagina--"><ChevronLeft :size="16" /></button>
                <span class="mono">{{ pagina }} / {{ paginas }}</span>
                <button type="button" class="pg" :disabled="pagina === paginas" aria-label="Página siguiente" @click="pagina++"><ChevronRight :size="16" /></button>
            </template>
        </div>
        <Teleport to="body">
            <div v-if="menu" class="est-velo" @click="cerrarMenu" @wheel.passive="cerrarMenu" @keydown.esc="cerrarMenu" />
            <div v-if="menu" class="est-menu" role="menu" :style="{ left: menu.x + 'px', [menu.arriba ? 'bottom' : 'top']: menu.y + 'px' }" @keydown.esc="cerrarMenu">
                <small class="est-menu-t">Estado de la conciliación</small>
                <button v-for="(label, k) in estados" :key="k" type="button" role="menuitem" class="est-op" :class="[COLOR_ESTADO[k], { actual: k === menu.m.estado }]" :disabled="!!motivo(menu.m, k)"
                    @click="cambiarEstado(k)">
                    <span class="est-op-ico"><component :is="ICONO_ESTADO[k]" :size="15" :stroke-width="2.4" /></span>
                    <span class="est-op-tx"><b>{{ label }}</b><small>{{ motivo(menu.m, k) ?? AYUDA_ESTADO[k] }}</small></span>
                    <Check v-if="k === menu.m.estado" :size="15" class="est-op-ok" />
                    <Lock v-else-if="motivo(menu.m, k)" :size="13" class="est-op-lock" />
                </button>
                <div v-if="menu.m.estado === 'autorizado' && menu.m.autorizado_por" class="est-menu-pie">
                    <ShieldCheck :size="14" /> Autorizó <b>{{ menu.m.autorizado_por }}</b> el {{ fecha(menu.m.autorizado) }} h
                </div>
            </div>
        </Teleport>
    </div>
</template>

<style scoped>
.hoja-app { flex: 1 1 auto; min-height: 0; display: flex; flex-direction: column; }
.hoja { flex: 1 1 auto; min-height: 0; overflow: auto; }
table { width: 100%; min-width: 1220px; border-collapse: separate; border-spacing: 0; table-layout: fixed; font-size: 12.5px; }
th { position: sticky; top: 0; z-index: 2; background: var(--surface-2); color: var(--ink-3); font-size: 10.5px; letter-spacing: .04em; text-transform: uppercase; font-weight: 650; text-align: left; padding: 8px 8px; border-bottom: 1px solid var(--line-2); border-right: 1px solid var(--line); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
th.ed { background: #f4f2ff; color: #5b47e0; }
td { padding: 0 7px; height: 31px; border-bottom: 1px solid var(--line); border-right: 1px solid var(--line); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; background: #fff; }
td.n { padding-left: 10px; }
tr.abono td.n { box-shadow: inset 3px 0 #16a34a; }
tr.cargo td.n { box-shadow: inset 3px 0 #dc2626; }
tr.abono td:not(.ed):not(.n):not(.acc) { background: #f7fdf9; }
tr.cargo td:not(.ed):not(.n):not(.acc) { background: #fffafa; }
tr:hover td { filter: brightness(.985); }
tr.aut td.ed { background: #f6fbf8; }
tr.dif td.n { background: #fef3c7 !important; }
.fch { font-size: 12px; letter-spacing: -.02em; }
.num { text-align: right; font-variant-numeric: tabular-nums; }
.v-ab { color: #047857; font-weight: 600; } .v-ca { color: #b91c1c; font-weight: 600; }
.conc { font-size: 12px; }
td.ed { padding: 0; }
td.ed:focus-within { box-shadow: inset 0 0 0 2px var(--violeta); position: relative; z-index: 1; }
.cel { display: flex; align-items: center; height: 100%; }
.pt { width: 8px; height: 8px; border-radius: 50%; flex-shrink: 0; margin-left: 8px; }
td.ed input, td.ed select { width: 100%; height: 30px; border: 0; background: transparent; padding: 0 8px; font: inherit; font-size: 12.5px; color: var(--ink); outline: none; min-width: 0; }
td.ed .cel .pt + input, td.ed .cel .pt + select { padding-left: 6px; }
td.ed input::placeholder { color: #b4b4bf; }
td.ed input:not([readonly]):placeholder-shown { background: var(--surface-2); border: 1px solid var(--line); border-radius: 7px; height: 22px; margin: 0 6px; width: calc(100% - 12px); }
td.ed input[readonly], td.ed select:disabled { color: var(--ink-2); cursor: not-allowed; opacity: 1; }
td.ed select { cursor: pointer; }
/* Estados: pendiente amarillo · en proceso azul · autorizado verde */
.e-pen { --e: #a16207; --e-bg: #fef9c3; --e-bd: #fde68a; } .e-pro { --e: #1d4ed8; --e-bg: #dbeafe; --e-bd: #bfdbfe; } .e-aut { --e: #15803d; --e-bg: #dcfce7; --e-bd: #bbf7d0; }
.est-cel { justify-content: center; padding: 0 6px; }
button.est { display: inline-flex; align-items: center; gap: 5px; width: 100%; height: 23px; padding: 0 7px 0 8px; border: 1px solid var(--e-bd); border-radius: 99px; background: var(--e-bg); color: var(--e);
    font: inherit; font-size: 11.5px; font-weight: 700; cursor: pointer; white-space: nowrap; transition: box-shadow .15s, transform .1s; }
button.est span { flex: 1; text-align: left; overflow: hidden; text-overflow: ellipsis; }
button.est:hover, button.est.abierto { box-shadow: 0 0 0 3px color-mix(in srgb, var(--e) 16%, transparent); }
button.est:active { transform: scale(.97); }
button.est:focus-visible { outline: 2px solid var(--violeta); outline-offset: 1px; }
.est-flecha { opacity: .6; flex-shrink: 0; }
.est-ini { display: grid; place-items: center; width: 17px; height: 17px; border-radius: 50%; background: var(--e); color: #fff; font-style: normal; font-size: 8.5px; font-weight: 800; letter-spacing: -.02em; flex-shrink: 0; }
tr.aut td.ed .est-cel { background: transparent; }
td.acc { padding: 0 6px; border-right: 0; }
.acc-i { display: flex; align-items: center; justify-content: flex-end; gap: 2px; }
.acc button { display: grid; place-items: center; width: 24px; height: 24px; border: 0; border-radius: 7px; background: transparent; cursor: pointer; color: var(--ink-3); }
.acc button:hover { background: var(--violeta-soft); color: var(--violeta); }
.acc .b-dif { color: #d97706; background: #fef3c7; }
.gir { animation: girar .8s linear infinite; color: var(--violeta); }
.ok-ic { color: var(--ok); } .lock { color: #047857; }
@keyframes girar { to { transform: rotate(360deg); } }
tfoot td { position: sticky; bottom: 0; z-index: 2; background: var(--surface-2); border-top: 1px solid var(--line-2); padding: 4px; height: auto; }
tfoot input, tfoot select { width: 100%; height: 28px; border: 1px solid var(--line-2); border-radius: 8px; padding: 0 7px; font: inherit; font-size: 12px; background: #fff; min-width: 0; }
.vacio { text-align: center; color: var(--ink-3); height: 70px; white-space: normal; }
.lnk { border: 0; background: none; color: var(--violeta); font-weight: 600; cursor: pointer; font: inherit; font-size: 12px; }
.hoja-pie { flex-shrink: 0; display: flex; align-items: center; gap: 16px; padding: 7px 14px; border-top: 1px solid var(--line); font-size: 12px; color: var(--ink-2); }
.pg { display: grid; place-items: center; width: 28px; height: 28px; border-radius: 8px; border: 1px solid var(--line); background: #fff; cursor: pointer; }
.pg:disabled { opacity: .4; cursor: default; }
.obs-cel { position: relative; }
.obs-cel input { padding-right: 22px; }
.b-obs { position: absolute; right: 2px; top: 50%; transform: translateY(-50%); display: none; place-items: center; width: 20px; height: 20px; border: 0; border-radius: 6px; background: var(--violeta-soft); color: var(--violeta); cursor: pointer; padding: 0; }
tr:hover .b-obs, .obs-cel:focus-within .b-obs { display: grid; }
</style>

<style>
/* Menú de estado (teletransportado al body) */
.est-velo { position: fixed; inset: 0; z-index: 1200; }
.est-menu { position: fixed; z-index: 1201; width: 260px; padding: 6px; background: var(--surface, #fff); border: 1px solid var(--line, #e5e5ea); border-radius: 14px; box-shadow: 0 18px 40px rgba(15, 23, 42, .18); animation: est-in .12s ease-out; }
@keyframes est-in { from { opacity: 0; transform: translateY(-4px); } }
.est-menu-t { display: block; padding: 4px 8px 6px; font-size: 10.5px; letter-spacing: .06em; text-transform: uppercase; color: var(--ink-3, #8a8a96); font-weight: 650; }
.est-op { display: flex; align-items: center; gap: 10px; width: 100%; padding: 7px 8px; border: 0; border-radius: 10px; background: transparent; cursor: pointer; text-align: left; font: inherit; color: var(--ink, #1d1d24); }
.est-op:hover:not(:disabled) { background: var(--e-bg); }
.est-op.actual { background: color-mix(in srgb, var(--e-bg) 70%, transparent); }
.est-op:disabled { cursor: not-allowed; opacity: .55; }
.est-op-ico { display: grid; place-items: center; width: 30px; height: 30px; border-radius: 9px; background: var(--e-bg); color: var(--e); border: 1px solid var(--e-bd); flex-shrink: 0; }
.est-op-tx { flex: 1; min-width: 0; display: flex; flex-direction: column; }
.est-op-tx b { font-size: 13px; color: var(--e); }
.est-op-tx small { font-size: 11px; color: var(--ink-3, #8a8a96); line-height: 1.3; }
.est-op-ok { color: var(--e); flex-shrink: 0; }
.est-op-lock { color: var(--ink-3, #8a8a96); flex-shrink: 0; }
.est-menu-pie { display: flex; align-items: center; gap: 6px; flex-wrap: wrap; margin-top: 4px; padding: 8px 8px 4px; border-top: 1px solid var(--line, #e5e5ea); font-size: 11.5px; color: var(--ink-2, #55555f); }
.est-menu-pie svg { color: #15803d; }
.est-op.e-pen, .est-menu .e-pen { --e: #a16207; --e-bg: #fef9c3; --e-bd: #fde68a; }
.est-op.e-pro { --e: #1d4ed8; --e-bg: #dbeafe; --e-bd: #bfdbfe; }
.est-op.e-aut { --e: #15803d; --e-bg: #dcfce7; --e-bd: #bbf7d0; }
</style>
