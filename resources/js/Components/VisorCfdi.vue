<script setup lang="ts">
import { computed, ref } from 'vue';
import Button from 'primevue/button';
import { AlertTriangle, CheckCircle2, Copy, Download, ExternalLink, FileCode2, FileText, LoaderCircle, ReceiptText, Search, XCircle } from '@lucide/vue';
import { alerta } from '@/alerta';
import { fecha } from '@/utils';

/** Muestra un CFDI leído por el servidor (App\Support\VisorCfdi): como factura, como XML y en PDF. */
export interface Impuesto { base: number | null; impuesto: string; factor: string | null; tasa: number | null; importe: number | null }
export interface DatosVisor {
    uuid: string; version: string; tipo: string; tipo_txt: string; serie: string | null; folio: string | null; fecha: string; fecha_timbrado: string | null;
    emisor_rfc: string; emisor_nombre: string | null; emisor_regimen_txt: string | null; lugar_expedicion: string | null;
    receptor_rfc: string; receptor_nombre: string | null; receptor_cp: string | null; receptor_regimen: string | null; receptor_extranjero: string | null; uso_txt: string | null;
    forma_txt: string | null; metodo_txt: string | null; moneda: string; tipo_cambio: number | null; exportacion: string | null; condiciones: string | null; no_certificado: string | null;
    subtotal: number; descuento: number; total: number;
    global: { periodicidad: string | null; meses: string | null; anio: string | null } | null;
    conceptos: { clave: string; no_identificacion: string | null; cantidad: number; clave_unidad: string; unidad: string | null; descripcion: string; valor_unitario: number; importe: number; descuento: number; objeto_imp: string | null; traslados: Impuesto[]; retenciones: Impuesto[] }[];
    impuestos: { traslados: Impuesto[]; retenciones: Impuesto[]; total_trasladados: number; total_retenidos: number };
    relacionados: { tipo: string | null; uuid: string }[];
    pagos: { fecha: string; forma: string; moneda: string; monto: number; documentos: { uuid: string; serie: string | null; folio: string | null; parcialidad: number; pagado: number; saldo: number }[] }[] | null;
    timbre: { uuid: string; fecha: string | null; rfc_prov: string | null; no_certificado_sat: string | null; sello_cfd: string | null; sello_sat: string | null; version: string | null };
    prueba: boolean;
    revisiones: { nivel: 'ok' | 'warn' | 'bad'; texto: string }[];
    verificar: string;
    xml: string;
}
const props = defineProps<{ datos: DatosVisor; pdf: string; descarga?: string | null; nombre?: string; estado?: string | null }>();

const pestana = ref<'factura' | 'xml' | 'pdf'>('factura');
const cargandoPdf = ref(true);
const d = computed(() => props.datos);
const m = (n: number | null | undefined) => (n ?? 0).toLocaleString('es-MX', { style: 'currency', currency: d.value.moneda && d.value.moneda.length === 3 && d.value.moneda !== 'XXX' ? d.value.moneda : 'MXN' });
const tasa = (i: Impuesto) => (i.factor === 'Exento' ? 'Exento' : i.tasa === null ? '' : `${+(i.tasa * 100).toFixed(4)} %`);
const folio = computed(() => [d.value.serie, d.value.folio].filter(Boolean).join('-') || 'Sin folio');

// ===== XML con colores =====
const buscar = ref('');
const esc = (t: string) => t.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
const lineas = computed(() => d.value.xml.split('\n'));
const xmlHtml = computed(() => {
    const q = buscar.value.trim().toLowerCase();
    return lineas.value.map((l, i) => {
        // Primero los atributos (sobre el texto ya escapado) y después las etiquetas, para no tocar las clases que se insertan
        const h = esc(l)
            .replace(/([\w:.-]+)=("[^"]*")/g, '<span class="a">$1</span>=<span class="v">$2</span>')
            .replace(/(&lt;\/?)([\w:.-]+)/g, '$1<span class="t">$2</span>')
            .replace(/(\/?&gt;)$/g, '<span class="p">$1</span>');
        const marca = q && l.toLowerCase().includes(q);
        return `<div class="ln${marca ? ' marca' : ''}"><i>${i + 1}</i><code>${h || ' '}</code></div>`;
    }).join('');
});
const coincidencias = computed(() => (buscar.value.trim() ? lineas.value.filter((l) => l.toLowerCase().includes(buscar.value.trim().toLowerCase())).length : 0));
async function copiar(t: string, que = 'XML') {
    try {
        await navigator.clipboard.writeText(t);
        alerta.exito(`${que} copiado`, 'Ya lo puedes pegar donde lo necesites.');
    } catch {
        alerta.error('No se pudo copiar', 'Tu navegador no permitió copiar al portapapeles.');
    }
}
function descargarXml() {
    if (props.descarga) return (window.location.href = props.descarga);
    const a = document.createElement('a');
    a.href = URL.createObjectURL(new Blob([d.value.xml], { type: 'application/xml' }));
    a.download = props.nombre || `${d.value.uuid}.xml`;
    a.click();
    setTimeout(() => URL.revokeObjectURL(a.href), 1000);
}
const corto = (s: string | null) => (s && s.length > 60 ? `${s.slice(0, 30)}…${s.slice(-24)}` : s || '—');
const ICONO = { ok: CheckCircle2, warn: AlertTriangle, bad: XCircle };
</script>

<template>
    <div class="visor">
        <div class="cab">
            <div class="tit">
                <span class="tipo" :class="d.tipo">{{ d.tipo }}</span>
                <div>
                    <b>{{ d.tipo_txt }} {{ folio }}</b>
                    <small class="muted">CFDI {{ d.version }} · {{ fecha(d.fecha) }} · <span class="mono">{{ d.uuid }}</span></small>
                </div>
            </div>
            <span v-if="estado === 'cancelado'" class="pill bad">Cancelado</span>
            <span v-else-if="d.prueba" class="pill warn">Prueba · sin validez</span>
            <span style="flex: 1" />
            <div class="tabs" role="tablist">
                <button v-for="t in ([['factura', 'Factura', ReceiptText], ['xml', 'XML', FileCode2], ['pdf', 'PDF', FileText]] as const)" :key="t[0]" type="button" role="tab"
                    :aria-selected="pestana === t[0]" :class="{ on: pestana === t[0] }" @click="pestana = t[0]"><component :is="t[2]" :size="15" /> {{ t[1] }}</button>
            </div>
        </div>

        <!-- ===== Factura ===== -->
        <div v-show="pestana === 'factura'" class="cuerpo">
            <div class="revs">
                <span v-for="(r, i) in d.revisiones" :key="i" class="rev" :class="r.nivel"><component :is="ICONO[r.nivel]" :size="13" /> {{ r.texto }}</span>
            </div>
            <div class="cajas">
                <div class="caja">
                    <span class="et">Emisor</span><b>{{ d.emisor_nombre || '—' }}</b>
                    <span class="mono">{{ d.emisor_rfc }}</span><small>{{ d.emisor_regimen_txt || '—' }}</small>
                    <small>Lugar de expedición: {{ d.lugar_expedicion || '—' }}</small>
                </div>
                <div class="caja">
                    <span class="et">Receptor</span><b>{{ d.receptor_nombre || '—' }}</b>
                    <span class="mono">{{ d.receptor_rfc }}</span><small>{{ d.receptor_regimen || '—' }}</small>
                    <small>CP {{ d.receptor_cp || '—' }} · Uso {{ d.uso_txt || '—' }}</small>
                    <small v-if="d.receptor_extranjero">Residencia fiscal: {{ d.receptor_extranjero }}</small>
                </div>
                <div class="caja">
                    <span class="et">Comprobante</span>
                    <small>Forma de pago: <b>{{ d.forma_txt || '—' }}</b></small>
                    <small>Método: <b>{{ d.metodo_txt || '—' }}</b></small>
                    <small>Moneda: <b>{{ d.moneda }}</b><template v-if="d.tipo_cambio"> · TC {{ d.tipo_cambio }}</template> · Exportación {{ d.exportacion || '—' }}</small>
                    <small v-if="d.condiciones">Condiciones: {{ d.condiciones }}</small>
                    <small v-if="d.global">Factura global: {{ d.global.periodicidad }} · {{ d.global.meses }} {{ d.global.anio }}</small>
                </div>
            </div>

            <div v-if="d.conceptos.length" class="tabla">
                <table>
                    <thead><tr><th>Clave</th><th>Cant.</th><th>Unidad</th><th>Descripción</th><th class="der">Valor unitario</th><th class="der">Importe</th><th>Impuestos</th></tr></thead>
                    <tbody>
                        <tr v-for="(c, i) in d.conceptos" :key="i">
                            <td class="mono">{{ c.clave }}<small v-if="c.no_identificacion" class="d muted">{{ c.no_identificacion }}</small></td>
                            <td class="num">{{ c.cantidad }}</td>
                            <td class="mono">{{ c.clave_unidad }}<small v-if="c.unidad" class="d muted">{{ c.unidad }}</small></td>
                            <td class="pre">{{ c.descripcion }}<small class="d muted">Objeto {{ c.objeto_imp || '—' }}</small></td>
                            <td class="der num">{{ m(c.valor_unitario) }}</td>
                            <td class="der num">{{ m(c.importe) }}<small v-if="c.descuento" class="d muted">desc. {{ m(c.descuento) }}</small></td>
                            <td class="imps">
                                <span v-for="(t, k) in c.traslados" :key="'t' + k">{{ t.impuesto }} {{ tasa(t) }}<template v-if="t.importe !== null"> · {{ m(t.importe) }}</template></span>
                                <span v-for="(r, k) in c.retenciones" :key="'r' + k" class="ret">Ret. {{ r.impuesto }} {{ tasa(r) }} · {{ m(r.importe) }}</span>
                                <span v-if="!c.traslados.length && !c.retenciones.length" class="muted">—</span>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <div v-if="d.pagos?.length" class="bloque">
                <span class="et">Complemento de pago</span>
                <div v-for="(p, i) in d.pagos" :key="i" class="pago">
                    <b>{{ fecha(p.fecha) }} · {{ m(p.monto) }} · forma {{ p.forma }}</b>
                    <small v-for="doc in p.documentos" :key="doc.uuid" class="mono">{{ [doc.serie, doc.folio].filter(Boolean).join('-') || doc.uuid }} · parcialidad {{ doc.parcialidad }} · pagado {{ m(doc.pagado) }} · saldo {{ m(doc.saldo) }}</small>
                </div>
            </div>

            <div class="pie">
                <div class="izq">
                    <div v-if="d.relacionados.length" class="bloque">
                        <span class="et">CFDI relacionados</span>
                        <small v-for="r in d.relacionados" :key="r.uuid"><span class="mono">{{ r.uuid }}</span> · {{ r.tipo }}</small>
                    </div>
                    <div class="bloque timbre">
                        <span class="et">Timbre fiscal digital {{ d.timbre.version }}</span>
                        <small>Folio fiscal: <b class="mono">{{ d.timbre.uuid }}</b> <button type="button" class="mini" aria-label="Copiar UUID" @click="copiar(d.timbre.uuid, 'UUID')"><Copy :size="12" /></button></small>
                        <small>Fecha de timbrado: {{ d.timbre.fecha ? fecha(d.timbre.fecha) + ' ' + d.timbre.fecha.slice(11, 16) : '—' }} · PAC {{ d.timbre.rfc_prov || '—' }}</small>
                        <small>Certificado emisor {{ d.no_certificado || '—' }} · SAT {{ d.timbre.no_certificado_sat || '—' }}</small>
                        <small class="mono sello">Sello SAT: {{ corto(d.timbre.sello_sat) }}</small>
                        <a v-if="!d.prueba" :href="d.verificar" target="_blank" rel="noopener noreferrer" class="verif"><ExternalLink :size="13" /> Verificar en el portal del SAT</a>
                    </div>
                </div>
                <div class="tot">
                    <div><span>Subtotal</span><b>{{ m(d.subtotal) }}</b></div>
                    <div v-if="d.descuento"><span>Descuento</span><b>−{{ m(d.descuento) }}</b></div>
                    <div v-for="(t, i) in d.impuestos.traslados" :key="'t' + i"><span>{{ t.impuesto }} {{ tasa(t) }}</span><b>{{ t.importe !== null ? m(t.importe) : 'base ' + m(t.base) }}</b></div>
                    <div v-for="(r, i) in d.impuestos.retenciones" :key="'r' + i"><span>Ret. {{ r.impuesto }}</span><b>−{{ m(r.importe) }}</b></div>
                    <div class="final"><span>Total {{ d.moneda }}</span><b>{{ m(d.total) }}</b></div>
                </div>
            </div>
        </div>

        <!-- ===== XML ===== -->
        <div v-show="pestana === 'xml'" class="cuerpo">
            <div class="barra-xml">
                <label class="buscar"><Search :size="14" /><input v-model="buscar" placeholder="Buscar en el XML (p. ej. Receptor, Traslado)" /></label>
                <small v-if="buscar.trim()" class="muted">{{ coincidencias }} línea(s)</small>
                <span style="flex: 1" />
                <Button size="small" severity="secondary" outlined @click="copiar(d.xml)"><Copy :size="14" /> Copiar</Button>
                <Button size="small" severity="secondary" outlined @click="descargarXml"><Download :size="14" /> Descargar XML</Button>
            </div>
            <div class="xml" v-html="xmlHtml" />
        </div>

        <!-- ===== PDF ===== -->
        <div v-if="pestana === 'pdf'" class="cuerpo">
            <div class="pdf">
                <div v-if="cargandoPdf" class="cargando"><LoaderCircle :size="24" class="gira" /> Generando PDF…</div>
                <iframe :src="pdf" title="CFDI en PDF" @load="cargandoPdf = false" />
            </div>
            <div class="barra-xml"><span style="flex: 1" /><a :href="`${pdf}${pdf.includes('?') ? '&' : '?'}descargar=1`"><Button size="small" severity="secondary" outlined><Download :size="14" /> Descargar PDF</Button></a></div>
        </div>
    </div>
</template>

<style scoped>
.visor { display: flex; flex-direction: column; gap: 12px; min-width: 0; }
.cab { display: flex; flex-wrap: wrap; align-items: center; gap: 10px; }
.tit { display: flex; align-items: center; gap: 10px; min-width: 0; }
.tit > div { display: flex; flex-direction: column; min-width: 0; }
.tit small { font-size: 12px; overflow-wrap: anywhere; }
.tipo { display: inline-grid; place-items: center; width: 34px; height: 34px; border-radius: 10px; font-weight: 800; background: var(--violeta-soft, #efedff); color: var(--violeta); }
.tipo.E { background: var(--bad-soft); color: var(--bad); }
.tipo.P { background: var(--ok-soft); color: var(--ok); }
.tabs { display: inline-flex; gap: 2px; padding: 3px; border-radius: 11px; background: var(--surface-2, #f3f3f7); }
.tabs button { display: inline-flex; align-items: center; gap: 6px; border: 0; background: none; padding: 6px 12px; border-radius: 9px; cursor: pointer; font: inherit; font-size: 13px; color: var(--ink-2); }
.tabs button.on { background: var(--surface, #fff); color: var(--violeta); font-weight: 600; box-shadow: 0 1px 4px rgba(20, 16, 50, .1); }
.cuerpo { display: flex; flex-direction: column; gap: 12px; }
.revs { display: flex; flex-wrap: wrap; gap: 6px; }
.rev { display: inline-flex; align-items: center; gap: 5px; font-size: 12px; padding: 3px 9px; border-radius: 999px; }
.rev.ok { background: var(--ok-soft); color: var(--ok); }
.rev.warn { background: var(--warn-soft, #fff7e6); color: var(--warn, #b45309); }
.rev.bad { background: var(--bad-soft); color: var(--bad); }
.cajas { display: grid; grid-template-columns: repeat(3, 1fr); gap: 10px; }
.caja, .bloque { display: flex; flex-direction: column; gap: 3px; border: 1px solid var(--line); border-radius: 12px; padding: 10px 12px; font-size: 13px; min-width: 0; overflow-wrap: anywhere; }
.et { font-size: 11px; text-transform: uppercase; letter-spacing: .06em; color: var(--violeta); font-weight: 700; }
.caja small, .bloque small { color: var(--ink-2); }
.tabla { max-height: 46vh; overflow: auto; border: 1px solid var(--line); border-radius: 12px; }
.tabla table { width: 100%; border-collapse: collapse; font-size: 12.5px; }
.tabla th { position: sticky; top: 0; background: var(--surface-2, #f7f7fa); text-align: left; padding: 8px 10px; font-size: 11px; text-transform: uppercase; letter-spacing: .04em; color: var(--ink-3); }
.tabla td { padding: 7px 10px; border-top: 1px solid var(--line); vertical-align: top; }
.der { text-align: right; }
.num { font-variant-numeric: tabular-nums; }
.d { display: block; font-size: 11px; }
.pre { white-space: pre-line; min-width: 260px; }
.imps { font-size: 11.5px; }
.imps span { display: block; white-space: nowrap; }
.imps .ret { color: var(--bad); }
.pago { display: flex; flex-direction: column; gap: 2px; padding-top: 4px; }
.pie { display: grid; grid-template-columns: 1fr 300px; gap: 14px; align-items: start; }
.izq { display: flex; flex-direction: column; gap: 10px; min-width: 0; }
.sello { font-size: 11px; }
.mini { border: 0; background: none; cursor: pointer; color: var(--violeta); padding: 0 2px; vertical-align: middle; }
.verif { display: inline-flex; align-items: center; gap: 5px; font-size: 12.5px; color: var(--violeta); margin-top: 3px; }
.tot { display: flex; flex-direction: column; gap: 5px; font-size: 13px; }
.tot div { display: flex; justify-content: space-between; gap: 10px; }
.tot .final { border-top: 1.5px solid var(--ink); padding-top: 6px; font-size: 16px; }
.barra-xml { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; }
.buscar { display: inline-flex; align-items: center; gap: 6px; border: 1px solid var(--line); border-radius: 10px; padding: 0 10px; height: 34px; min-width: 320px; color: var(--ink-3); }
.buscar input { border: 0; outline: 0; background: none; font: inherit; font-size: 13px; flex: 1; color: var(--ink); }
.xml { max-height: 60vh; overflow: auto; border-radius: 12px; background: #1e1b2e; color: #e4e2f0; font: 12px/1.55 ui-monospace, SFMono-Regular, Consolas, monospace; padding: 8px 0; }
.xml :deep(.ln) { display: flex; }
.xml :deep(.ln.marca) { background: rgba(250, 204, 21, .18); }
.xml :deep(.ln i) { flex: 0 0 46px; text-align: right; padding-right: 12px; color: #6b6785; font-style: normal; user-select: none; }
.xml :deep(code) { white-space: pre; padding-right: 16px; font: inherit; }
.xml :deep(.t) { color: #8fb5ff; }
.xml :deep(.a) { color: #f4b678; }
.xml :deep(.v) { color: #9ee6a8; }
.xml :deep(.p) { color: #8fb5ff; }
.pdf { position: relative; height: 64vh; border-radius: 12px; overflow: hidden; border: 1px solid var(--line); background: #525659; }
.pdf iframe { width: 100%; height: 100%; border: 0; display: block; }
.cargando { position: absolute; inset: 0; display: flex; align-items: center; justify-content: center; gap: 10px; color: #fff; font-size: 14px; }
.gira { animation: gira 1s linear infinite; }
@keyframes gira { to { transform: rotate(360deg); } }
@media (max-width: 900px) { .cajas, .pie { grid-template-columns: 1fr; } }
</style>
