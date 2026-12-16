<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import Button from 'primevue/button';
import { ArrowLeft, CheckCircle2, CircleDashed, Download, FileText, LoaderCircle, Printer, RefreshCw } from '@lucide/vue';
import PageHeader from '@/Components/PageHeader.vue';
import { conBase } from '@/base';

interface GiroFmt {
    id: number; nombre: string; serie: string; color: string; siguiente: string; nombre_comercial: string; telefono: string | null; correo: string | null;
    domicilio: string | null; leyenda: string | null; logo: boolean; logo_propio: boolean;
}
const props = defineProps<{ empresa: { id: number; nombre_corto: string; razon_social: string; rfc: string; color: string }; giroId: number; giros: GiroFmt[] }>();

const giroSel = ref(props.giroId);
const giro = computed(() => props.giros.find((g) => g.id === giroSel.value)!);
const marca = ref(Date.now());
const url = computed(() => conBase(`/empresas/${props.empresa.id}/giros/${giroSel.value}/formato?pdf=1&t=${marca.value}`));
const cargando = ref(true);
const marco = ref<HTMLIFrameElement>();
watch(giroSel, (id) => {
    cargando.value = true;
    // La dirección sigue al giro elegido para poder recargar o compartir la vista
    history.replaceState(history.state, '', conBase(`/empresas/${props.empresa.id}/giros/${id}/formato`));
});
function recargar() {
    cargando.value = true;
    marca.value = Date.now();
}
function imprimir() {
    try {
        marco.value?.contentWindow?.print();
    } catch {
        window.open(url.value, '_blank');
    }
}

/** Qué toma la plantilla de la empresa y del giro (y de dónde). */
const campos = computed(() => {
    const g = giro.value;
    return [
        { campo: 'Logotipo', valor: g.logo ? (g.logo_propio ? 'Del giro' : 'De la empresa') : 'Sin logotipo: se usa el nombre comercial', ok: g.logo },
        { campo: 'Datos comerciales', valor: [g.nombre_comercial, g.domicilio, g.telefono, g.correo].filter(Boolean).join(' · ') || 'Sin capturar', ok: !!(g.domicilio || g.telefono || g.correo) },
        { campo: 'Serie y folio', valor: `Serie ${g.serie} · sigue ${g.siguiente}`, ok: true },
        { campo: 'Fecha de la nota', valor: 'Editable al elaborar la nota', ok: true },
        { campo: 'Fecha de factura relacionada', valor: 'Independiente y editable (opcional)', ok: true },
        { campo: 'Cliente', valor: 'Del catálogo o público en general', ok: true },
        { campo: 'Artículos', valor: 'Del catálogo, según el giro', ok: true },
        { campo: 'Precios y cantidades', valor: 'Editables al elaborar la nota', ok: true },
        { campo: 'Pagos y saldo', valor: 'Calculados con el anticipo y la conciliación', ok: true },
        { campo: 'Observaciones', valor: g.leyenda ? `Leyenda del giro: «${g.leyenda}»` : 'Las que escribas en cada nota', ok: true },
    ];
});
</script>

<template>
    <div class="page">
        <PageHeader :titulo="`Formato de nota de venta · ${empresa.nombre_corto}`" desc="Plantilla general que se adapta sola a cada empresa y giro. La vista previa usa conceptos de ejemplo y el próximo folio del giro." :icono="FileText">
            <Button severity="secondary" outlined @click="router.visit(`/empresas?empresa=${empresa.id}`)"><ArrowLeft :size="16" /> Regresar a Empresas</Button>
        </PageHeader>

        <div v-if="giros.length > 1" class="giros" role="tablist" aria-label="Giro">
            <button v-for="g in giros" :key="g.id" type="button" role="tab" class="gt" :class="{ on: g.id === giroSel }" :aria-selected="g.id === giroSel" :style="{ '--g': g.color }" @click="giroSel = g.id">
                <i />{{ g.nombre }} <small>serie {{ g.serie }}</small>
            </button>
        </div>

        <div class="fn">
            <aside class="panel datos">
                <div class="panel-h">
                    <h2><span class="dot" :style="{ background: giro.color }" /> {{ giro.nombre }}</h2>
                    <span class="sub">{{ empresa.razon_social }} · {{ empresa.rfc }}</span>
                </div>
                <div class="lista">
                    <div v-for="c in campos" :key="c.campo" class="fila">
                        <CheckCircle2 v-if="c.ok" :size="16" class="ok" />
                        <CircleDashed v-else :size="16" class="pend" />
                        <div><b>{{ c.campo }}</b><small>{{ c.valor }}</small></div>
                    </div>
                </div>
                <p class="ayuda">El logotipo, los datos comerciales, el color y la leyenda se cambian en Empresas › Giros. Cada nota conserva los datos con que se emitió.</p>
            </aside>

            <section class="panel visor">
                <div class="panel-h">
                    <h2>Vista previa <small class="mono">{{ giro.siguiente }}</small></h2>
                    <div class="actions">
                        <Button severity="secondary" text size="small" v-tooltip.top="'Volver a generar'" aria-label="Volver a generar" @click="recargar"><RefreshCw :size="15" /></Button>
                        <Button severity="secondary" outlined size="small" @click="imprimir"><Printer :size="15" /> Imprimir</Button>
                        <a :href="`${url}&descargar=1`"><Button size="small"><Download :size="15" /> Descargar PDF</Button></a>
                    </div>
                </div>
                <div class="pdf">
                    <div v-if="cargando" class="cargando"><LoaderCircle :size="26" class="gira" /> Generando vista previa…</div>
                    <iframe ref="marco" :key="url" :src="`${url}#navpanes=0&view=FitH`" title="Vista previa del formato de nota" @load="cargando = false" />
                </div>
            </section>
        </div>
    </div>
</template>

<style scoped>
.giros { display: flex; gap: 6px; flex-wrap: wrap; flex-shrink: 0; padding: 4px; border-radius: 14px; background: var(--surface); border: 1px solid var(--line); box-shadow: var(--shadow); align-self: flex-start; }
.gt { display: inline-flex; align-items: center; gap: 7px; height: 34px; padding: 0 14px; border: 0; border-radius: 10px; background: transparent; font: inherit; font-size: 13px; font-weight: 600; color: var(--ink-2); cursor: pointer; }
.gt:hover { background: var(--surface-3); }
.gt i { width: 9px; height: 9px; border-radius: 50%; background: var(--g); }
.gt small { font-size: 11px; color: var(--ink-3); font-weight: 500; }
.gt.on { background: var(--g); color: #fff; }
.gt.on i { background: #fff; }
.gt.on small { color: rgba(255, 255, 255, .8); }
.fn { flex: 1; min-height: 0; display: grid; grid-template-columns: 340px minmax(0, 1fr); gap: 16px; }
.datos { overflow: hidden; }
.dot { width: 11px; height: 11px; border-radius: 50%; display: inline-block; }
.lista { flex: 1; overflow-y: auto; padding: 6px 8px; }
.fila { display: flex; gap: 10px; padding: 8px; border-radius: 10px; }
.fila:hover { background: var(--surface-2); }
.fila > div { display: flex; flex-direction: column; min-width: 0; line-height: 1.3; }
.fila b { font-size: 13px; font-weight: 600; }
.fila small { font-size: 11.5px; color: var(--ink-3); overflow-wrap: anywhere; }
.fila .ok { color: var(--ok); flex-shrink: 0; margin-top: 1px; }
.fila .pend { color: var(--warn); flex-shrink: 0; margin-top: 1px; }
.ayuda { margin: 0; padding: 10px 14px; border-top: 1px solid var(--line); font-size: 11.5px; color: var(--ink-3); background: var(--surface-2); }
.visor { overflow: hidden; }
.visor h2 small { font-size: 12px; color: var(--ink-3); font-weight: 500; }
.pdf { position: relative; flex: 1; min-height: 0; background: #525659; }
.pdf iframe { width: 100%; height: 100%; border: 0; display: block; }
.cargando { position: absolute; inset: 0; display: flex; align-items: center; justify-content: center; gap: 10px; color: #fff; font-size: 14px; }
.gira { animation: gira 1s linear infinite; }
@keyframes gira { to { transform: rotate(360deg); } }
@media (max-width: 1000px) { .fn { grid-template-columns: 1fr; } .visor { min-height: 70vh; } }
</style>
