<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { ref } from 'vue';
import Button from 'primevue/button';
import { BadgeCheck, ClipboardList, FileText } from '@lucide/vue';
import PageHeader from '@/Components/PageHeader.vue';
import PrefacturaForm, { type DatosPrefactura } from '@/Components/PrefacturaForm.vue';
import FacturaEmitida from '@/Components/FacturaEmitida.vue';
import { alerta } from '@/alerta';
import { dinero } from '@/facturar';

const props = defineProps<DatosPrefactura>();
const formRef = ref<InstanceType<typeof PrefacturaForm>>();
const clave = ref(0); // al timbrar se vuelve a montar la captura en blanco

async function timbrar() {
    const f = formRef.value;
    if (!f) return;
    if (!f.conceptosN) return alerta.aviso('Faltan conceptos', 'Agrega al menos un concepto con descripción e importe.');
    const r = f.receptor;
    if (!r.rfc) return alerta.aviso('Falta el receptor', 'Elige un cliente del catálogo o cambia a «Público en general».');
    const ok = await alerta.confirmar('¿Timbrar la factura?',
        `Receptor: ${r.nombre} (${r.rfc}) · ${f.conceptosN} concepto(s) · Total ${dinero(f.total)} · Serie ${f.serieSel?.serie ?? ''}. Se asigna el folio ${f.serieSel?.siguiente ?? ''} y queda en el Registro de CFDI.`,
        { aceptar: 'Sí, timbrar' });
    if (ok) f.guardar(false);
}
</script>

<template>
    <div class="page libre">
        <PageHeader titulo="Factura individual" desc="CFDI 4.0 de ingreso a un cliente: primero el receptor y la forma de pago, después los conceptos." :icono="FileText">
            <Button severity="secondary" outlined @click="router.visit('/prefacturas')"><ClipboardList :size="16" /> Prefacturas</Button>
        </PageHeader>

        <section class="panel pf-panel anim">
            <PrefacturaForm :key="clave" ref="formRef" v-bind="props" modo="factura" />
        </section>

        <div class="pf-pie">
            <span class="muted folio-sig"><template v-if="formRef?.serieSel">Folio que se asignará: <b>{{ formRef.serieSel.siguiente }}</b> · Total <b>{{ dinero(formRef.total ?? 0) }}</b></template></span>
            <span style="flex: 1" />
            <Button :loading="formRef?.procesando" @click="timbrar"><BadgeCheck :size="16" /> Timbrar factura</Button>
        </div>

        <FacturaEmitida @timbrada="clave++" />
    </div>
</template>

<style scoped>
.pf-panel { padding: 18px 20px; }
.pf-pie { position: sticky; bottom: 0; z-index: 5; display: flex; align-items: center; gap: 10px; margin-top: 14px; padding: 12px 16px; border: 1px solid var(--line); border-radius: 14px;
    background: color-mix(in srgb, var(--surface) 92%, transparent); backdrop-filter: blur(8px); box-shadow: 0 -6px 20px rgba(20, 16, 50, .06); }
.folio-sig { font-size: 12.5px; }
</style>
