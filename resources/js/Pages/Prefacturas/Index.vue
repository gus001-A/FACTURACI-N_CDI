<script setup lang="ts">
import { router, useForm, usePage } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import Button from 'primevue/button';
import Textarea from 'primevue/textarea';
import { BadgeCheck, Ban, ClipboardCheck, ClipboardList, Copy, Download, FilePlus2, FileText, History, LoaderCircle, Pencil, ReceiptText, Stamp, Undo2, XCircle } from '@lucide/vue';
import PageHeader from '@/Components/PageHeader.vue';
import TablaApp, { type Col } from '@/Components/TablaApp.vue';
import Modal from '@/Components/Modal.vue';
import Campo from '@/Components/Campo.vue';
import TrazaModal from '@/Components/TrazaModal.vue';
import { alerta } from '@/alerta';
import { confirmarYEnviar, enviar } from '@/acciones';
import { fecha } from '@/utils';

interface Prefactura {
    id: number; folio: string; fecha: string; receptor: string; rfc: string; metodo_pago: string; forma_pago: string; forma_txt: string; uso_cfdi: string; moneda: string;
    subtotal: number; iva: number; retenciones: number; total: number; n_conceptos: number; notas: string[]; observaciones: string | null;
    estado: 'borrador' | 'lista' | 'descartada' | 'timbrada'; cfdi: { id: number; folio: string; estado: string; prueba: boolean } | null; estado_txt: string; editable: boolean; revisada_por: string | null; revisada_at: string | null;
    motivo_descarte: string | null; descartada_por: string | null; descartada_at: string | null;
    creado: string | null; creado_por: string | null; modificado: string | null; modificado_por: string | null;
}
const props = defineProps<{ empresa: { id: number; nombre_corto: string }; prefacturas: Prefactura[]; soloPropias: boolean; haySerie: boolean; puedeFacturar: boolean }>();

const dinero = (n: number, m = 'MXN') => n.toLocaleString('es-MX', { style: 'currency', currency: m });
const mes = new Date(Date.now() - new Date().getTimezoneOffset() * 60000).toISOString().slice(0, 7);

// ===== Indicadores =====
const vigentes = computed(() => props.prefacturas.filter((p) => p.estado !== 'descartada'));
const borradores = computed(() => props.prefacturas.filter((p) => p.estado === 'borrador'));
const listas = computed(() => props.prefacturas.filter((p) => p.estado === 'lista'));
const delMes = computed(() => vigentes.value.filter((p) => p.fecha.startsWith(mes)));
const suma = (l: Prefactura[]) => l.reduce((a, p) => a + (p.moneda === 'MXN' ? p.total : 0), 0);

// ===== Tabla =====
const columnas = computed<Col[]>(() => [
    { key: 'folio', label: 'Folio', tipo: 'mono', ancho: '112px' },
    { key: 'fecha', label: 'Fecha', tipo: 'fecha', ancho: '98px' },
    { key: 'receptor', label: 'Receptor', valor: (p: Prefactura) => `${p.receptor} ${p.rfc}`, ancho: '220px' },
    { key: 'metodo_pago', label: 'Pago', valor: (p: Prefactura) => `${p.metodo_pago} · ${p.forma_txt}`, filtro: 'lista', ancho: '150px' },
    { key: 'n_conceptos', label: 'Conceptos', filtro: false, ancho: '110px' },
    { key: 'iva', label: 'Impuestos', tipo: 'numero', alinear: 'right', filtro: false, ancho: '105px' },
    { key: 'total', label: 'Total', tipo: 'numero', alinear: 'right', filtro: false, ancho: '120px' },
    { key: 'estado_txt', label: 'Estado', filtro: 'lista', ancho: '150px' },
    ...(props.soloPropias ? [] : [{ key: 'creado_por', label: 'Elaboró', filtro: 'lista' as const, ancho: '120px' }]),
]);
const ESTADO: Record<string, { clase: string; icono: any }> = {
    borrador: { clase: 'borde', icono: Pencil },
    lista: { clase: 'ok', icono: ClipboardCheck },
    descartada: { clase: 'bad', icono: Ban },
    timbrada: { clase: 'info', icono: BadgeCheck },
};

/** Timbra la prefactura lista: se emite el CFDI y queda en el Registro. */
function timbrar(p: Prefactura) {
    confirmarYEnviar(`¿Timbrar la prefactura ${p.folio}?`, `Se emite el CFDI a ${p.receptor} por ${dinero(p.total)} con la serie de facturas y queda en el Registro de CFDI. Ya no se podrá editar ni regresar a borrador.`,
        'post', `/prefacturas/${p.id}/timbrar`, {}, { aceptar: 'Sí, timbrar' });
}

// ===== Captura (pantalla aparte) =====
function nueva() {
    if (!props.haySerie) return alerta.aviso('Sin serie de prefacturas', `${props.empresa.nombre_corto} no tiene una serie activa de tipo «Prefactura». El súper usuario la configura en Empresas › Series y folios.`);
    router.visit('/prefacturas/nueva');
}
const editar = (p: Prefactura) => router.visit(`/prefacturas/${p.id}/editar`);
const duplicar = (p: Prefactura) => router.visit(`/prefacturas/${p.id}/duplicar`);

// ===== PDF =====
const modalPdf = ref(false);
const pdfPf = ref<Prefactura | null>(null);
const urlPdf = ref('');
const cargandoPdf = ref(false);
function verPdf(p: Prefactura) {
    pdfPf.value = p;
    urlPdf.value = `/prefacturas/${p.id}/pdf?t=${Date.now()}`;
    cargandoPdf.value = true;
    modalPdf.value = true;
}
const page = usePage<any>();
watch(() => page.props.flash?.prefactura, (id) => {
    const p = id && props.prefacturas.find((x) => x.id === id);
    if (p) verPdf(p);
}, { immediate: true });

// ===== Estado =====
function marcarLista(p: Prefactura) {
    confirmarYEnviar(`¿Marcar ${p.folio} como lista para timbrar?`, 'Confirma que revisaste receptor, conceptos, claves del SAT e impuestos. Ya no se podrá editar salvo que la regreses a borrador.',
        'put', `/prefacturas/${p.id}/estado`, { accion: 'lista' }, { aceptar: 'Sí, está lista' });
}
function regresar(p: Prefactura) {
    confirmarYEnviar(`¿Regresar ${p.folio} a borrador?`, 'Podrás corregirla y volver a marcarla como lista.', 'put', `/prefacturas/${p.id}/estado`, { accion: 'borrador' }, { aceptar: 'Sí, regresar' });
}

// ===== Descartar =====
const modalDescartar = ref(false);
const descartando = ref<Prefactura | null>(null);
const fDesc = useForm({ motivo: '' });
function descartar(p: Prefactura) {
    descartando.value = p;
    fDesc.reset();
    fDesc.clearErrors();
    modalDescartar.value = true;
}
function confirmarDescarte() {
    if (descartando.value) enviar(fDesc, 'put', `/prefacturas/${descartando.value.id}/descartar`, { exito: () => (modalDescartar.value = false) });
}

// ===== Historial =====
const modalTraza = ref(false);
const traza = ref<Prefactura | null>(null);
function historial(p: Prefactura) {
    traza.value = p;
    modalTraza.value = true;
}
</script>

<template>
    <div class="page">
        <PageHeader titulo="Prefacturas" :desc="`Borradores de CFDI de ${empresa.nombre_corto} para revisar receptor, conceptos e impuestos antes de timbrar. No tienen validez fiscal.`" :icono="ClipboardList">
            <Button class="btn-nuevo" @click="nueva"><FilePlus2 :size="16" /> Nueva prefactura</Button>
        </PageHeader>

        <div class="kpis anim">
            <div class="kpi c1"><span>En borrador</span><b>{{ borradores.length }}</b><small>{{ dinero(suma(borradores)) }} por revisar</small><i class="k-ico"><Pencil :size="19" /></i></div>
            <div class="kpi c2"><span>Listas para timbrar</span><b>{{ listas.length }}</b><small>{{ dinero(suma(listas)) }} revisadas</small><i class="k-ico"><Stamp :size="19" /></i></div>
            <div class="kpi c3"><span>Este mes</span><b>{{ dinero(suma(delMes)) }}</b><small>{{ delMes.length }} prefactura(s) vigentes</small><i class="k-ico"><ReceiptText :size="19" /></i></div>
            <div class="kpi c4"><span>Descartadas</span><b>{{ prefacturas.length - vigentes.length }}</b><small>sus notas de venta quedan libres</small><i class="k-ico"><Ban :size="19" /></i></div>
        </div>

        <section class="panel tabla">
            <TablaApp :filas="prefacturas" :columnas="columnas" :clase-fila="(p: Prefactura) => (p.estado === 'descartada' ? 'inactivo' : '')"
                :vacio="haySerie ? 'Aún no hay prefacturas en esta empresa. Usa «Nueva prefactura» para preparar la primera.' : 'Esta empresa no tiene una serie de prefacturas configurada.'">
                <template #folio="{ fila }"><span class="folio">{{ fila.folio }}</span></template>
                <template #receptor="{ fila }">
                    <div class="cli"><b>{{ fila.receptor }}</b><small class="mono">{{ fila.rfc }} · uso {{ fila.uso_cfdi }}</small></div>
                </template>
                <template #metodo_pago="{ fila }">
                    <span class="met" :class="fila.metodo_pago.toLowerCase()">{{ fila.metodo_pago }}</span> <span class="muted">{{ fila.forma_pago }}</span> {{ fila.forma_txt }}
                </template>
                <template #n_conceptos="{ fila }">
                    <span>{{ fila.n_conceptos }}</span>
                    <span v-if="fila.notas.length" class="pill borde nts" v-tooltip.top="`Notas de venta: ${fila.notas.join(', ')}`">{{ fila.notas.length }} nota(s)</span>
                </template>
                <template #iva="{ fila }">
                    <span class="num" v-tooltip.top="`Subtotal ${dinero(fila.subtotal, fila.moneda)} · IVA ${dinero(fila.iva, fila.moneda)}${fila.retenciones ? ` · Retenciones ${dinero(fila.retenciones, fila.moneda)}` : ''}`">{{ dinero(fila.iva - fila.retenciones, fila.moneda) }}</span>
                </template>
                <template #total="{ fila }"><b class="num">{{ dinero(fila.total, fila.moneda) }}</b><small v-if="fila.moneda !== 'MXN'" class="muted"> {{ fila.moneda }}</small></template>
                <template #estado_txt="{ fila }">
                    <span class="pill" :class="ESTADO[fila.estado].clase"
                        v-tooltip.top="fila.estado === 'lista' ? `Revisó ${fila.revisada_por} el ${fecha(fila.revisada_at)}` : fila.estado === 'descartada' ? `Descartó ${fila.descartada_por} el ${fecha(fila.descartada_at)}: ${fila.motivo_descarte}` : 'Se puede editar'">
                        <component :is="ESTADO[fila.estado].icono" :size="12" /> {{ fila.estado_txt }}
                    </span>
                </template>
                <template #acciones="{ fila }">
                    <div class="acc">
                        <button type="button" class="ver" v-tooltip.top="'Ver PDF'" aria-label="Ver PDF" @click.stop="verPdf(fila)"><FileText :size="16" /></button>
                        <button v-if="fila.editable" type="button" class="editar" v-tooltip.top="'Editar'" aria-label="Editar" @click.stop="editar(fila)"><Pencil :size="16" /></button>
                        <button v-if="fila.estado === 'borrador'" type="button" class="lista" v-tooltip.top="'Marcar lista para timbrar'" aria-label="Marcar lista para timbrar" @click.stop="marcarLista(fila)"><ClipboardCheck :size="16" /></button>
                        <button v-if="fila.estado === 'lista' && puedeFacturar" type="button" class="timbrar" v-tooltip.top="'Timbrar'" aria-label="Timbrar" @click.stop="timbrar(fila)"><BadgeCheck :size="16" /></button>
                        <a v-if="fila.cfdi" :href="`/facturar/${fila.cfdi.id}/pdf`" target="_blank" class="cfdi" v-tooltip.top="`CFDI ${fila.cfdi.folio}${fila.cfdi.prueba ? ' (pruebas)' : ''}`" aria-label="Ver CFDI" @click.stop><ReceiptText :size="16" /></a>
                        <button v-if="fila.estado === 'lista'" type="button" class="regresa" v-tooltip.top="'Regresar a borrador'" aria-label="Regresar a borrador" @click.stop="regresar(fila)"><Undo2 :size="16" /></button>
                        <button type="button" class="dup" v-tooltip.top="'Duplicar'" aria-label="Duplicar" @click.stop="duplicar(fila)"><Copy :size="16" /></button>
                        <button type="button" class="his" v-tooltip.top="'Historial'" aria-label="Historial" @click.stop="historial(fila)"><History :size="16" /></button>
                        <button v-if="fila.estado !== 'descartada' && fila.estado !== 'timbrada'" type="button" class="eliminar" v-tooltip.top="'Descartar'" aria-label="Descartar" @click.stop="descartar(fila)"><Ban :size="16" /></button>
                    </div>
                </template>
            </TablaApp>
        </section>
    </div>

    <!-- PDF -->
    <Modal v-model="modalPdf" :titulo="pdfPf ? `Prefactura ${pdfPf.folio}` : 'Prefactura'" :sub="pdfPf ? `${pdfPf.receptor} · ${dinero(pdfPf.total, pdfPf.moneda)}` : ''" :icono="FileText" ancho="lg">
        <div class="pdf-caja">
            <div v-if="cargandoPdf" class="pdf-cargando"><LoaderCircle :size="26" class="gira" /> Generando PDF…</div>
            <iframe v-if="modalPdf" :src="urlPdf" title="Prefactura en PDF" @load="cargandoPdf = false" />
        </div>
        <template #pie>
            <Button severity="secondary" text @click="modalPdf = false">Cerrar</Button>
            <a :href="`${urlPdf}&descargar=1`"><Button><Download :size="16" /> Descargar PDF</Button></a>
        </template>
    </Modal>

    <!-- Descartar -->
    <Modal v-model="modalDescartar" :titulo="descartando ? `Descartar prefactura ${descartando.folio}` : 'Descartar prefactura'" sub="Se conserva con la marca de descartada y su folio no se vuelve a usar." :icono="XCircle" color="#dc2626" ancho="sm">
        <div class="canc">
            <div v-if="descartando?.notas.length" class="banda warn">Incluye las notas de venta {{ descartando.notas.join(', ') }}; quedarán libres para otra prefactura.</div>
            <Campo label="Motivo" req :error="fDesc.errors.motivo"><Textarea v-model="fDesc.motivo" rows="3" maxlength="255" placeholder="Ej. El cliente pidió facturar a otra razón social." /></Campo>
        </div>
        <template #pie>
            <Button severity="secondary" text @click="modalDescartar = false">No descartar</Button>
            <Button severity="danger" :loading="fDesc.processing" :disabled="fDesc.motivo.trim().length < 5" @click="confirmarDescarte"><Ban :size="16" /> Descartar</Button>
        </template>
    </Modal>

    <TrazaModal v-model="modalTraza" :sub="traza ? `${traza.folio} · ${traza.receptor}` : ''" :url="traza ? `/prefacturas/${traza.id}` : null"
        :registro="traza ? { creado: traza.creado, creado_por: traza.creado_por, modificado: traza.modificado, modificado_por: traza.modificado_por } : null" />
</template>

<style scoped>
.folio { font-weight: 700; }
.cli { display: flex; flex-direction: column; line-height: 1.25; min-width: 0; }
.cli b { font-weight: 600; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.cli small { color: var(--ink-3); font-size: 11px; }
.num { font-variant-numeric: tabular-nums; }
.met { display: inline-block; padding: 0 6px; border-radius: 6px; font-size: 11px; font-weight: 700; background: #e0f2fe; color: #0369a1; }
.met.ppd { background: #fef3c7; color: #b45309; }
.nts { margin-left: 6px; font-size: 10.5px; }
.acc { display: flex; gap: 6px; }
.acc button, .acc a { display: inline-grid; place-items: center; width: 30px; height: 30px; border-radius: 9px; border: 0; cursor: pointer; }
.acc .ver { background: var(--violeta-soft); color: var(--violeta); }
.acc .editar { background: #e0f2fe; color: #0369a1; }
.acc .lista { background: var(--ok-soft); color: var(--ok); }
.acc .timbrar, .acc .cfdi { background: var(--violeta-soft, #efedff); color: var(--violeta); }
.acc .regresa { background: #fef3c7; color: #b45309; }
.acc .dup, .acc .his { background: var(--surface-3); color: var(--ink-2); }
.acc .eliminar { background: var(--bad-soft); color: var(--bad); }
.pdf-caja { position: relative; height: 66vh; border-radius: 12px; overflow: hidden; border: 1px solid var(--line); background: #525659; }
.pdf-caja iframe { width: 100%; height: 100%; border: 0; display: block; }
.pdf-cargando { position: absolute; inset: 0; display: flex; align-items: center; justify-content: center; gap: 10px; color: #fff; font-size: 14px; }
.gira { animation: gira 1s linear infinite; }
@keyframes gira { to { transform: rotate(360deg); } }
.canc { display: flex; flex-direction: column; gap: 10px; }
.canc :deep(textarea) { width: 100%; }
.banda.warn { padding: 9px 12px; border-radius: 10px; background: var(--warn-soft); color: var(--warn); font-size: 12.5px; }
</style>
