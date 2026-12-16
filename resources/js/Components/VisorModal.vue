<script setup lang="ts">
import { ref, watch } from 'vue';
import { FileSearch, LoaderCircle } from '@lucide/vue';
import Modal from '@/Components/Modal.vue';
import VisorCfdi, { type DatosVisor } from '@/Components/VisorCfdi.vue';
import { getJson } from '@/utils';

/** Abre en el visor el XML de un CFDI de los registros. */
const props = defineProps<{ cfdi: { tipo: 'emitido' | 'recibido'; id: number } | null }>();
const emit = defineEmits<{ cerrar: [] }>();
const abierto = ref(false);
const cargando = ref(false);
const error = ref('');
const r = ref<{ datos: DatosVisor; pdf: string; descarga: string | null; nombre: string; estado: string | null } | null>(null);

watch(() => props.cfdi, async (c) => {
    if (!c) return;
    abierto.value = true;
    cargando.value = true;
    error.value = '';
    r.value = null;
    try {
        r.value = await getJson(`/visor/cfdi/${c.tipo}/${c.id}`);
    } catch (e: any) {
        error.value = String(e?.message ?? '').includes('404') ? 'No se encontró el XML de este CFDI.' : 'No se pudo leer el XML de este CFDI.';
    } finally {
        cargando.value = false;
    }
}, { immediate: true });
watch(abierto, (v) => !v && emit('cerrar'));
</script>

<template>
    <Modal v-model="abierto" titulo="Visor de XML" :sub="r?.nombre ?? ''" :icono="FileSearch" ancho="xl">
        <div v-if="cargando" class="esp"><LoaderCircle :size="22" class="gira" /> Leyendo el XML…</div>
        <div v-else-if="error" class="esp err">{{ error }}</div>
        <VisorCfdi v-else-if="r" :datos="r.datos" :pdf="r.pdf" :descarga="r.descarga" :nombre="r.nombre" :estado="r.estado" />
    </Modal>
</template>

<style scoped>
.esp { display: flex; align-items: center; justify-content: center; gap: 10px; padding: 50px; color: var(--ink-3); }
.err { color: var(--bad); }
.gira { animation: gira 1s linear infinite; }
@keyframes gira { to { transform: rotate(360deg); } }
</style>
