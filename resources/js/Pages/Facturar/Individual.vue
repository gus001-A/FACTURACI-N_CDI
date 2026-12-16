<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import Button from 'primevue/button';
import { ArrowRight, BadgeCheck, Building2, CheckCircle2, CircleDashed, ClipboardList, FileText, FlaskConical, ReceiptText, UserRound } from '@lucide/vue';
import PageHeader from '@/Components/PageHeader.vue';
import PrefacturaForm, { type DatosPrefactura } from '@/Components/PrefacturaForm.vue';
import FacturaEmitida from '@/Components/FacturaEmitida.vue';
import { alerta } from '@/alerta';
import { fecha } from '@/utils';

const props = defineProps<DatosPrefactura & { pruebas?: boolean }>();
const formRef = ref<InstanceType<typeof PrefacturaForm>>();
const clave = ref(0); // al timbrar se vuelve a montar la captura en blanco

const dinero = (n: number) => (n ?? 0).toLocaleString('es-MX', { style: 'currency', currency: formRef.value?.resumen.moneda || 'MXN' });
const revision = computed(() => formRef.value?.revision ?? []);
const faltan = computed(() => revision.value.filter((r) => !r.ok));
const avance = computed(() => (revision.value.length ? Math.round(((revision.value.length - faltan.value.length) / revision.value.length) * 100) : 0));
const r = computed(() => formRef.value?.resumen);
const rec = computed(() => formRef.value?.receptor);

async function timbrar() {
    const f = formRef.value;
    if (!f) return;
    if (faltan.value.length) return alerta.aviso('Aún falta información', `Revisa: ${faltan.value.map((x) => x.txt.toLowerCase()).join(', ')}. En el panel de la derecha se explica cada punto.`);
    const ok = await alerta.confirmar('¿Timbrar la factura?',
        `Se emitirá la factura ${f.serieSel?.siguiente ?? ''} a ${rec.value?.nombre} (${rec.value?.rfc}) por ${dinero(f.total)}. Una vez timbrada ya no se puede modificar, solo cancelar.`,
        { aceptar: 'Sí, timbrar' });
    if (ok) f.guardar(false);
}
</script>

<template>
    <div class="page libre">
        <PageHeader titulo="Factura individual" desc="Emite un CFDI 4.0 de ingreso en tres pasos. A la derecha ves cómo va quedando y qué falta antes de timbrar." :icono="FileText">
            <Button severity="secondary" outlined @click="router.visit('/prefacturas')"><ClipboardList :size="16" /> Prefacturas</Button>
            <Button severity="secondary" outlined @click="router.visit('/emitidos')"><ReceiptText :size="16" /> Registro de CFDI</Button>
        </PageHeader>

        <div v-if="pruebas" class="aviso-pruebas anim"><FlaskConical :size="16" /> <span><b>Modo de pruebas.</b> El timbre es simulado: la factura queda en el registro marcada «Prueba» y <b>no tiene validez fiscal</b>.</span></div>

        <div class="lienzo">
            <div class="captura anim">
                <PrefacturaForm :key="clave" ref="formRef" v-bind="props" modo="factura" />
            </div>

            <aside class="lado anim">
                <div class="lado-cuerpo">
                <!-- Vista previa -->
                <section class="doc">
                    <header class="doc-h">
                        <div>
                            <small>Factura de ingreso · CFDI 4.0</small>
                            <b class="folio">{{ formRef?.serieSel?.siguiente ?? '—' }}</b>
                        </div>
                        <span class="fec">{{ r?.fecha ? fecha(r.fecha) : '' }}</span>
                    </header>
                    <div class="partes">
                        <div class="parte"><Building2 :size="15" /><span><small>De</small><b>{{ empresa.razon_social }}</b><em class="mono">{{ empresa.rfc }}</em></span></div>
                        <ArrowRight :size="14" class="flecha" />
                        <div class="parte" :class="{ vacia: !rec?.rfc }"><UserRound :size="15" /><span><small>Para</small><b>{{ rec?.nombre || 'Elige al cliente' }}</b><em class="mono">{{ rec?.rfc || '' }}</em></span></div>
                    </div>
                    <dl class="datos">
                        <div><dt>Uso</dt><dd>{{ r?.uso ?? '—' }}</dd></div>
                        <div><dt>Pago</dt><dd>{{ r?.metodo ?? '—' }}</dd></div>
                        <div><dt>Forma</dt><dd>{{ r?.forma ?? '—' }}</dd></div>
                    </dl>
                    <div class="conc">
                        <TransitionGroup name="lista">
                        <div v-for="(c, i) in (r?.conceptos ?? []).slice(0, 4)" :key="i" class="c"><span>{{ c.cantidad }} × {{ c.descripcion }}</span><b>{{ dinero(c.importe) }}</b></div>
                        </TransitionGroup>
                        <small v-if="(r?.conceptos.length ?? 0) > 4" class="muted">y {{ (r?.conceptos.length ?? 0) - 4 }} concepto(s) más</small>
                        <small v-if="!r?.conceptos.length" class="muted">Aún no hay conceptos.</small>
                    </div>
                    <div v-if="r" class="tot">
                        <div><span>Subtotal</span><b>{{ dinero(r.totales.subtotal) }}</b></div>
                        <div v-if="r.totales.descuento"><span>Descuento</span><b>−{{ dinero(r.totales.descuento) }}</b></div>
                        <div v-if="r.totales.iva16 || !r.totales.iva8"><span>IVA 16 %</span><b>{{ dinero(r.totales.iva16) }}</b></div>
                        <div v-if="r.totales.iva8"><span>IVA 8 %</span><b>{{ dinero(r.totales.iva8) }}</b></div>
                        <div v-if="r.totales.isr"><span>Retención ISR</span><b>−{{ dinero(r.totales.isr) }}</b></div>
                        <div v-if="r.totales.retIva"><span>Retención IVA</span><b>−{{ dinero(r.totales.retIva) }}</b></div>
                        <div class="final"><span>Total a pagar</span><Transition name="num" mode="out-in"><b :key="r.totales.total">{{ dinero(r.totales.total) }} <small>{{ r.moneda }}</small></b></Transition></div>
                    </div>
                </section>

                <!-- Revisión -->
                <section class="rev">
                    <div class="rev-h">
                        <b>{{ faltan.length ? `Faltan ${faltan.length} punto(s)` : 'Todo listo para timbrar' }}</b>
                        <span>{{ avance }} %</span>
                    </div>
                    <div class="barra"><i :style="{ width: `${avance}%` }" :class="{ lista: !faltan.length }" /></div>
                    <ul>
                        <li v-for="x in revision" :key="x.txt" :class="{ ok: x.ok }">
                            <Transition name="pop" mode="out-in"><CheckCircle2 v-if="x.ok" :size="15" /><CircleDashed v-else :size="15" /></Transition>
                            <span>{{ x.txt }}<small v-if="!x.ok && x.ayuda">{{ x.ayuda }}</small></span>
                        </li>
                    </ul>
                    <small class="nota">Al timbrar se asigna el folio, la factura queda en el Registro de CFDI y podrás descargar su PDF y XML o enviarla por correo.</small>
                </section>
                </div>
                <footer class="accion">
                    <div class="acc-tot"><small>Total</small><b>{{ dinero(r?.totales.total ?? 0) }}</b></div>
                    <Button class="timbrar" :class="{ listo: !faltan.length }" :loading="formRef?.procesando" :severity="faltan.length ? 'secondary' : undefined" @click="timbrar">
                        <BadgeCheck :size="17" /> Timbrar factura
                    </Button>
                </footer>
            </aside>
        </div>

        <FacturaEmitida @timbrada="clave++" />
    </div>
</template>

<style scoped>
.aviso-pruebas { display: flex; align-items: center; gap: 9px; padding: 9px 14px; border-radius: 12px; background: var(--warn-soft, #fff7e6); color: var(--warn, #b45309); font-size: 13px; flex-shrink: 0; }
.lienzo { display: grid; grid-template-columns: minmax(0, 1fr) 340px; gap: 18px; align-items: start; }
.lado { align-self: stretch; display: flex; flex-direction: column; gap: 10px; }
.lado-cuerpo { position: sticky; top: 0; display: flex; flex-direction: column; gap: 12px; }
.accion { position: sticky; bottom: 0; z-index: 3; margin-top: auto; flex-shrink: 0; display: flex; align-items: center; gap: 12px; padding: 10px 12px; border: 1px solid var(--line); border-radius: 16px; background: var(--surface, #fff); box-shadow: 0 -6px 20px rgba(20, 16, 50, .07); }
.acc-tot { display: flex; flex-direction: column; line-height: 1.15; }
.acc-tot small { font-size: 10.5px; text-transform: uppercase; letter-spacing: .06em; color: var(--ink-3); font-weight: 650; }
.acc-tot b { font-size: 17px; font-variant-numeric: tabular-nums; white-space: nowrap; }

.doc { border: 1px solid var(--line); border-radius: 16px; background: var(--surface, #fff); box-shadow: 0 10px 30px rgba(20, 16, 50, .06); overflow: hidden; }
.doc-h { display: flex; justify-content: space-between; align-items: flex-end; gap: 10px; padding: 14px 16px 12px; background: linear-gradient(135deg, #f4f2ff, #fdf2f8); border-bottom: 1px solid var(--line); }
.doc-h small { display: block; font-size: 10.5px; letter-spacing: .06em; text-transform: uppercase; color: var(--ink-3); font-weight: 650; }
.folio { font-size: 20px; font-family: ui-monospace, monospace; color: #2a1f7a; }
.fec { font-size: 12px; color: var(--ink-3); }
.partes { display: flex; flex-direction: column; gap: 6px; padding: 12px 14px 6px; }
.parte { display: flex; gap: 7px; align-items: flex-start; min-width: 0; color: var(--violeta); }
.parte > span { display: grid; grid-template-columns: 34px 1fr; column-gap: 6px; min-width: 0; line-height: 1.3; flex: 1; }
.parte > span small { grid-row: span 2; padding-top: 2px; }
.parte small { font-size: 10px; text-transform: uppercase; letter-spacing: .06em; color: var(--ink-3); font-weight: 650; }
.parte b { font-size: 12.5px; color: var(--ink); overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.parte em { font-style: normal; font-size: 10.5px; color: var(--ink-3); }
.parte.vacia b { color: var(--ink-3); font-weight: 500; }
.flecha { color: var(--ink-3); margin-left: 4px; transform: rotate(90deg); }
.datos { margin: 0; padding: 6px 14px 10px; display: flex; flex-direction: column; gap: 3px; font-size: 11.5px; }
.datos div { display: grid; grid-template-columns: 46px 1fr; gap: 6px; }
.datos dt { color: var(--ink-3); }
.datos dd { margin: 0; color: var(--ink-2); overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.conc { border-top: 1px dashed var(--line); padding: 8px 14px; display: flex; flex-direction: column; gap: 4px; font-size: 12px; }
.conc .c { display: flex; justify-content: space-between; gap: 10px; }
.conc .c span { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; color: var(--ink-2); }
.conc b, .tot b { font-variant-numeric: tabular-nums; white-space: nowrap; }
.tot { border-top: 1px solid var(--line); padding: 8px 14px 0; display: flex; flex-direction: column; gap: 3px; font-size: 12.5px; }
.tot div { display: flex; justify-content: space-between; }
.tot span { color: var(--ink-3); }
.tot .final { margin: 6px -14px 0; padding: 11px 14px; background: linear-gradient(135deg, var(--violeta), #ec4899); color: #fff; align-items: baseline; }
.tot .final span { color: #fff; font-weight: 600; }
.tot .final b { font-size: 20px; }
.tot .final small { font-size: 11px; opacity: .85; }

.rev { border: 1px solid var(--line); border-radius: 16px; background: var(--surface, #fff); padding: 14px 16px; display: flex; flex-direction: column; gap: 9px; }
.rev-h { display: flex; justify-content: space-between; font-size: 13.5px; }
.rev-h span { color: var(--ink-3); font-variant-numeric: tabular-nums; font-size: 12px; }
.barra { height: 6px; border-radius: 3px; background: var(--surface-3, #eee); overflow: hidden; }
.barra i { display: block; height: 100%; background: var(--violeta); border-radius: 3px; transition: width .3s; }
.barra i.lista { background: var(--ok); }
.rev ul { list-style: none; margin: 0; padding: 0; display: flex; flex-direction: column; gap: 6px; }
.rev li { display: flex; gap: 8px; align-items: flex-start; font-size: 12.5px; color: var(--ink); }
.rev li .lucide { flex-shrink: 0; margin-top: 1px; color: var(--warn, #d97706); }
.rev li.ok { color: var(--ink-3); }
.rev li.ok .lucide { color: var(--ok); }
.rev li span { display: flex; flex-direction: column; }
.rev li small { font-size: 11.5px; color: var(--ink-3); }
.timbrar { flex: 1; justify-content: center; height: 42px; font-size: 14px; }
.nota { font-size: 11.5px; color: var(--ink-3); line-height: 1.4; }
@media (max-width: 1200px) {
    .lienzo { grid-template-columns: 1fr; }
    .lado-cuerpo { position: static; display: grid; grid-template-columns: 1fr 1fr; }
}
@media (max-width: 760px) { .lado-cuerpo { grid-template-columns: 1fr; } }
/* ===== Color y movimiento ===== */
.aviso-pruebas { background: linear-gradient(90deg, #fff7e6, #fef3c7 60%, #fff7e6); background-size: 200% 100%; animation: brillo 6s linear infinite; border: 1px solid #fde68a; }
.lado { animation: entrar .5s .1s cubic-bezier(.2, .8, .2, 1) both; }
.doc-h { background: linear-gradient(120deg, #ede9fe, #fce7f3, #e0f2fe, #ede9fe); background-size: 300% 300%; animation: fondo 10s ease infinite; }
.doc { transition: transform .25s, box-shadow .25s; }
.doc:hover { transform: translateY(-2px); box-shadow: 0 18px 40px -16px rgba(109, 93, 252, .35); }
.parte:first-child { color: #0d9488; }
.parte:last-of-type { color: #db2777; }
.rev { background: linear-gradient(180deg, #f8fafc, var(--surface, #fff) 60px); }
.barra i { background: linear-gradient(90deg, var(--violeta), #ec4899, var(--violeta)); background-size: 200% 100%; animation: brillo 2.5s linear infinite; }
.barra i.lista { background: linear-gradient(90deg, #10b981, #22d3ee, #10b981); background-size: 200% 100%; }
.rev li { transition: color .3s, transform .3s; }
.rev li:not(.ok) { color: var(--ink); }
.rev li.ok span { text-decoration: line-through; text-decoration-color: color-mix(in srgb, var(--ok) 50%, transparent); }
.timbrar { transition: transform .2s, box-shadow .3s; }
.timbrar.listo { background: linear-gradient(135deg, var(--violeta), #ec4899); border: 0; box-shadow: 0 10px 24px -8px rgba(236, 72, 153, .6); animation: invita 2.2s ease-in-out infinite; }
.timbrar.listo:hover { transform: translateY(-1px) scale(1.01); }
.pop-enter-active { animation: pop .35s cubic-bezier(.3, 1.6, .5, 1); }
.pop-leave-active { transition: opacity .1s; }
.pop-leave-to { opacity: 0; }
.num-enter-active, .num-leave-active { transition: all .22s ease; }
.num-enter-from { opacity: 0; transform: translateY(8px); }
.num-leave-to { opacity: 0; transform: translateY(-8px); }
.lista-enter-active { transition: all .3s ease; }
.lista-enter-from { opacity: 0; transform: translateX(10px); }
@keyframes pop { 0% { transform: scale(.3); } 70% { transform: scale(1.25); } 100% { transform: scale(1); } }
@keyframes brillo { to { background-position: -200% 0; } }
@keyframes fondo { 0%, 100% { background-position: 0% 50%; } 50% { background-position: 100% 50%; } }
@keyframes entrar { from { opacity: 0; transform: translateX(18px); } to { opacity: 1; transform: none; } }
@keyframes invita { 0%, 100% { box-shadow: 0 10px 24px -8px rgba(236, 72, 153, .55); } 50% { box-shadow: 0 10px 30px -4px rgba(109, 93, 252, .65); } }
@media (prefers-reduced-motion: reduce) { *, *::before { animation: none !important; transition: none !important; } }
</style>
