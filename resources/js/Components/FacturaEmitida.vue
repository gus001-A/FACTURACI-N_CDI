<script setup lang="ts">
import { router, usePage } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import Button from 'primevue/button';
import { AlertTriangle, BadgeCheck, Download, FileCode2, FileSearch, FileText, LoaderCircle, Plus } from '@lucide/vue';
import Modal from '@/Components/Modal.vue';
import { dinero } from '@/facturar';

/** Aviso con el PDF de la factura recién timbrada (flash «factura»). */
interface Factura { id: number; folio: string; uuid: string; total: number; receptor: string; rfc: string; prueba: boolean; tipo?: string }
const emit = defineEmits<{ otra: []; timbrada: [] }>();
const page = usePage<any>();
const factura = ref<Factura | null>(null);
const abierto = ref(false);
const cargando = ref(true);
const flash = computed<Factura | null>(() => page.props.flash?.factura ?? null);
watch(flash, (f) => {
    if (!f) return;
    factura.value = f;
    cargando.value = true;
    abierto.value = true;
    emit('timbrada'); // la pantalla limpia la captura para no timbrar dos veces lo mismo
});
const puedeRegistro = computed(() => ['super', 'admin'].includes(page.props.auth?.user?.rol));
function otra() {
    abierto.value = false;
    emit('otra');
}
</script>

<template>
    <Modal v-model="abierto" :titulo="factura ? `${factura.tipo === 'P' ? 'Complemento de pago' : 'Factura'} ${factura.folio} timbrado` : 'CFDI timbrado'" :sub="factura ? `${factura.receptor} · ${factura.rfc} · ${dinero(factura.total)}` : ''" :icono="BadgeCheck" ancho="lg">
        <div v-if="factura" class="fe">
            <div v-if="factura.prueba" class="banda warn"><AlertTriangle :size="16" /> Timbrado de pruebas: este CFDI no se envió al SAT y no tiene validez fiscal. Cuando se conecte el PAC, las facturas saldrán con timbre real.</div>
            <div class="uuid"><span>Folio fiscal (UUID)</span><b class="mono">{{ factura.uuid }}</b></div>
            <div class="pdf">
                <div v-if="cargando" class="cargando"><LoaderCircle :size="24" class="gira" /> Generando PDF…</div>
                <iframe v-if="abierto" :src="`/facturar/${factura.id}/pdf`" title="Factura en PDF" @load="cargando = false" />
            </div>
        </div>
        <template #pie>
            <Button v-if="factura" severity="secondary" outlined @click="router.visit(`/visor?tipo=emitido&id=${factura.id}`)"><FileSearch :size="16" /> Ver XML</Button>
            <a v-if="factura" :href="`/facturar/${factura.id}/xml`"><Button severity="secondary" outlined><FileCode2 :size="16" /> XML</Button></a>
            <a v-if="factura" :href="`/facturar/${factura.id}/pdf?descargar=1`"><Button severity="secondary" outlined><Download :size="16" /> PDF</Button></a>
            <Button v-if="factura && puedeRegistro" severity="secondary" text @click="router.visit(`/emitidos?buscar=${factura.uuid}`)"><FileText :size="16" /> Ver en el Registro</Button>
            <span style="flex: 1" />
            <Button @click="otra"><Plus :size="16" /> {{ factura?.tipo === 'P' ? 'Otro pago' : 'Otra factura' }}</Button>
        </template>
    </Modal>
</template>

<style scoped>
.fe { display: flex; flex-direction: column; gap: 12px; }
.banda { display: flex; align-items: center; gap: 8px; padding: 9px 12px; border-radius: 10px; font-size: 12.5px; }
.banda.warn { background: var(--warn-soft, #fff7e6); color: var(--warn, #b45309); }
.uuid { display: flex; justify-content: space-between; gap: 10px; border: 1px solid var(--line); border-radius: 10px; padding: 8px 12px; font-size: 13px; }
.uuid span { color: var(--ink-3); }
.pdf { position: relative; height: 58vh; border-radius: 12px; overflow: hidden; border: 1px solid var(--line); background: #525659; }
.pdf iframe { width: 100%; height: 100%; border: 0; display: block; }
.cargando { position: absolute; inset: 0; display: flex; align-items: center; justify-content: center; gap: 10px; color: #fff; font-size: 14px; }
.gira { animation: gira 1s linear infinite; }
@keyframes gira { to { transform: rotate(360deg); } }
</style>
