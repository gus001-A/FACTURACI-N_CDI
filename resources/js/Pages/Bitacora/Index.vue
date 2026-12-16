<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { computed, reactive } from 'vue';
import Button from 'primevue/button';
import Select from 'primevue/select';
import InputText from 'primevue/inputtext';
import { ChevronLeft, ChevronRight, Download, FilterX, History, KeyRound, LogIn, Search, ShieldAlert, Stamp, UsersRound } from '@lucide/vue';
import PageHeader from '@/Components/PageHeader.vue';
import { colorDe, iniciales } from '@/utils';

interface Op { value: string | number; label: string }
interface Mov {
    id: number; fecha: string; cuando: string; usuario: string; usuario_id: number | null; rol: string | null; frase: string; tipo: string;
    modulo: string; empresa: string | null; detalle: string | null; ip: string | null; accion: string;
}
const props = defineProps<{
    filtros: { desde: string; hasta: string; usuario: number | null; modulo: string | null; empresa: number | null; buscar: string };
    movimientos: Mov[];
    pagina: { actual: number; ultima: number; total: number; desde: number | null; hasta: number | null };
    resumen: { total: number; usuarios: number; accesos: number; fallidos: number; fiscal: number };
    usuarios: Op[];
    empresas: Op[];
    modulos: Op[];
    tipos: Record<string, string>;
}>();

const f = reactive({ ...props.filtros });
const hoy = new Date(Date.now() - new Date().getTimezoneOffset() * 60000).toISOString().slice(0, 10);
const consulta = (extra: Record<string, any> = {}) => Object.fromEntries(Object.entries({ ...f, ...extra }).filter(([, v]) => v !== null && v !== ''));
function aplicar(page = 1) {
    router.get('/bitacora', consulta(page > 1 ? { page } : {}), { preserveState: true, preserveScroll: false, replace: true });
}
function limpiar() {
    Object.assign(f, { desde: '', hasta: '', usuario: null, modulo: null, empresa: null, buscar: '' });
    aplicar();
}
function rango(dias: number) {
    const d = new Date(Date.now() - new Date().getTimezoneOffset() * 60000 - (dias - 1) * 86400000).toISOString().slice(0, 10);
    Object.assign(f, { desde: d, hasta: hoy });
    aplicar();
}
const exportar = computed(() => `/bitacora/exportar?${new URLSearchParams(consulta() as Record<string, string>).toString()}`);

// Agrupado por día para leerlo como una línea de tiempo
const dias = computed(() => {
    const g: { dia: string; titulo: string; items: Mov[] }[] = [];
    for (const m of props.movimientos) {
        const dia = m.fecha.slice(0, 10);
        let grupo = g.find((x) => x.dia === dia);
        if (!grupo) {
            const t = m.cuando.startsWith('hoy') ? 'Hoy' : m.cuando.startsWith('ayer') ? 'Ayer' : m.cuando.replace(/^el /, '').replace(/ a las .*$/, '');
            grupo = { dia, titulo: t.charAt(0).toUpperCase() + t.slice(1), items: [] };
            g.push(grupo);
        }
        grupo.items.push(m);
    }
    return g;
});
const COLOR: Record<string, string> = { alta: 'ok', cambio: 'info', baja: 'bad', fiscal: 'violeta', acceso: 'gris', archivo: 'warn' };
const hora = (m: Mov) => m.fecha.slice(11, 16);
</script>

<template>
    <div class="page">
        <PageHeader titulo="Bitácora" desc="Todo lo que hacen los usuarios en el sistema, contado en palabras sencillas: quién, qué, cuándo y dónde." :icono="History">
            <a :href="exportar"><Button severity="secondary" outlined><Download :size="16" /> Descargar Excel</Button></a>
        </PageHeader>

        <div class="kpis anim">
            <div class="kpi c1"><span>Movimientos</span><b>{{ resumen.total.toLocaleString('es-MX') }}</b><small>en el periodo filtrado</small><i class="k-ico"><History :size="19" /></i></div>
            <div class="kpi c2"><span>Usuarios con actividad</span><b>{{ resumen.usuarios }}</b><small>{{ resumen.accesos }} inicio(s) de sesión</small><i class="k-ico"><UsersRound :size="19" /></i></div>
            <div class="kpi c3"><span>Timbrados</span><b>{{ resumen.fiscal }}</b><small>facturas, prefacturas y complementos</small><i class="k-ico"><Stamp :size="19" /></i></div>
            <div class="kpi c4"><span>Accesos fallidos</span><b>{{ resumen.fallidos }}</b><small>contraseñas incorrectas</small><i class="k-ico"><ShieldAlert :size="19" /></i></div>
        </div>

        <section class="panel filtros anim">
            <form class="fila" @submit.prevent="aplicar()">
                <label class="buscar"><Search :size="15" /><InputText v-model="f.buscar" placeholder="Buscar: folio, cliente, usuario, acción…" maxlength="100" /></label>
                <input v-model="f.desde" class="p-inputtext p-component fecha" type="date" :max="hoy" aria-label="Desde" />
                <span class="muted">a</span>
                <input v-model="f.hasta" class="p-inputtext p-component fecha" type="date" :max="hoy" :min="f.desde || undefined" aria-label="Hasta" />
                <Select v-model="f.usuario" :options="usuarios" option-label="label" option-value="value" placeholder="Todos los usuarios" show-clear filter class="sel" />
                <Select v-model="f.modulo" :options="modulos" option-label="label" option-value="value" placeholder="Todos los módulos" show-clear class="sel" />
                <Select v-if="empresas.length > 1" v-model="f.empresa" :options="empresas" option-label="label" option-value="value" placeholder="Todas las empresas" show-clear class="sel s" />
                <Button type="submit"><Search :size="15" /> Filtrar</Button>
                <Button type="button" severity="secondary" text aria-label="Limpiar filtros" v-tooltip.top="'Limpiar filtros'" @click="limpiar"><FilterX :size="15" /></Button>
            </form>
            <div class="rapidos">
                <span class="muted">Rápido:</span>
                <button type="button" @click="rango(1)">Hoy</button>
                <button type="button" @click="rango(7)">7 días</button>
                <button type="button" @click="rango(30)">30 días</button>
                <button type="button" @click="rango(90)">3 meses</button>
                <span style="flex: 1" />
                <span v-for="(t, k) in tipos" :key="k" class="ley"><i :class="COLOR[k]" /> {{ t }}</span>
            </div>
        </section>

        <section class="panel linea anim">
            <div class="scroll">
                <div v-if="!movimientos.length" class="vacio"><History :size="28" /><b>No hay movimientos con estos filtros.</b><small class="muted">Prueba con otro periodo o quita filtros.</small></div>
                <div v-for="d in dias" :key="d.dia" class="dia">
                    <h4>{{ d.titulo }} <small class="muted">{{ d.items.length }} movimiento(s)</small></h4>
                    <article v-for="m in d.items" :key="m.id" class="mov" :class="COLOR[m.tipo]">
                        <span class="av" :style="{ background: colorDe(m.usuario) }" :title="m.usuario">{{ iniciales(m.usuario) }}</span>
                        <div class="txt">
                            <p class="frase">{{ m.frase }}</p>
                            <p v-if="m.detalle" class="det">{{ m.detalle }}</p>
                            <p class="meta">
                                <span>{{ m.cuando }}</span>
                                <span class="pill borde mini">{{ m.modulo }}</span>
                                <span v-if="m.empresa" class="pill borde mini">{{ m.empresa }}</span>
                                <span v-if="m.ip" class="ip" v-tooltip.top="'Dirección desde donde se hizo'">IP {{ m.ip }}</span>
                            </p>
                        </div>
                        <span class="hora">
                            <LogIn v-if="m.tipo === 'acceso' && m.accion !== 'Acceso fallido'" :size="14" />
                            <KeyRound v-else-if="m.accion === 'Acceso fallido'" :size="14" />
                            {{ hora(m) }}
                        </span>
                    </article>
                </div>
            </div>
            <footer v-if="pagina.total" class="pag">
                <span class="muted">{{ pagina.desde }}–{{ pagina.hasta }} de {{ pagina.total.toLocaleString('es-MX') }}</span>
                <span style="flex: 1" />
                <Button size="small" severity="secondary" text :disabled="pagina.actual <= 1" aria-label="Página anterior" @click="aplicar(pagina.actual - 1)"><ChevronLeft :size="16" /></Button>
                <span class="num">Página {{ pagina.actual }} de {{ pagina.ultima }}</span>
                <Button size="small" severity="secondary" text :disabled="pagina.actual >= pagina.ultima" aria-label="Página siguiente" @click="aplicar(pagina.actual + 1)"><ChevronRight :size="16" /></Button>
            </footer>
        </section>
    </div>
</template>

<style scoped>
.page { min-height: 560px; }
.kpis { margin-top: 4px; }
.filtros { padding: 10px 14px; margin: 10px 0; display: flex; flex-direction: column; gap: 8px; flex-shrink: 0; }
.fila { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; }
.buscar { display: inline-flex; align-items: center; gap: 6px; flex: 1 1 200px; color: var(--ink-3); }
.buscar :deep(.p-inputtext) { width: 100%; }
.fecha { width: 145px; }
.sel { min-width: 170px; }
.sel.s { min-width: 150px; }
.rapidos { display: flex; flex-wrap: wrap; align-items: center; gap: 6px; font-size: 12.5px; }
.rapidos button { border: 1px solid var(--line); background: var(--surface, #fff); border-radius: 999px; padding: 3px 11px; cursor: pointer; font: inherit; font-size: 12px; color: var(--ink-2); }
.rapidos button:hover { border-color: var(--violeta); color: var(--violeta); }
.ley { display: inline-flex; align-items: center; gap: 5px; color: var(--ink-3); font-size: 11.5px; margin-left: 6px; }
.ley i { width: 9px; height: 9px; border-radius: 50%; }
.linea { flex: 1; min-height: 0; display: flex; flex-direction: column; overflow: hidden; }
.scroll { flex: 1; overflow: auto; padding: 4px 18px 12px; }
.dia h4 { position: sticky; top: 0; z-index: 1; margin: 0; padding: 12px 0 8px; font-size: 13px; background: var(--surface, #fff); display: flex; gap: 8px; align-items: baseline; }
.dia h4 small { font-weight: 400; font-size: 11.5px; }
.mov { display: flex; gap: 12px; align-items: flex-start; padding: 10px 12px; border-radius: 12px; border-left: 3px solid var(--line); margin-bottom: 6px; background: var(--surface-2, #fafafc); }
.av { flex: 0 0 34px; height: 34px; border-radius: 50%; display: grid; place-items: center; color: #fff; font-size: 12px; font-weight: 700; }
.txt { flex: 1; min-width: 0; }
.frase { margin: 0; font-size: 14px; color: var(--ink); line-height: 1.45; }
.det { margin: 3px 0 0; font-size: 12.5px; color: var(--ink-2); overflow-wrap: anywhere; }
.meta { margin: 5px 0 0; display: flex; flex-wrap: wrap; align-items: center; gap: 6px; font-size: 11.5px; color: var(--ink-3); }
.mini { font-size: 10.5px; padding: 0 7px; }
.ip { font-family: ui-monospace, monospace; font-size: 10.5px; }
.hora { flex: 0 0 auto; display: inline-flex; align-items: center; gap: 4px; font-size: 12px; color: var(--ink-3); font-variant-numeric: tabular-nums; }
.ok { --c: var(--ok); } .info { --c: #2563eb; } .bad { --c: var(--bad); } .violeta { --c: var(--violeta); } .gris { --c: #94a3b8; } .warn { --c: var(--warn, #d97706); }
.mov.ok, .mov.info, .mov.bad, .mov.violeta, .mov.gris, .mov.warn { border-left-color: var(--c); }
.ley i.ok, .ley i.info, .ley i.bad, .ley i.violeta, .ley i.gris, .ley i.warn { background: var(--c); }
.vacio { display: flex; flex-direction: column; align-items: center; gap: 6px; padding: 60px 0; color: var(--ink-3); }
.pag { display: flex; align-items: center; gap: 6px; padding: 8px 16px; border-top: 1px solid var(--line); font-size: 12.5px; flex-shrink: 0; }
.num { font-variant-numeric: tabular-nums; }
</style>
