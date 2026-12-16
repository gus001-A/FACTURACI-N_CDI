<script setup lang="ts">
import { ref, watch } from 'vue';
import { History } from '@lucide/vue';
import Modal from './Modal.vue';
import { fecha, getJson } from '@/utils';

/** Trazabilidad de un registro: quién lo registró/modificó y su historial en la bitácora (se carga al abrir). */
const props = defineProps<{
    sub?: string;
    url: string | null;
    registro: { creado?: string | null; creado_por?: string | null; modificado?: string | null; modificado_por?: string | null } | null;
}>();
const visible = defineModel<boolean>({ default: false });

interface Mov { id: number; accion: string; detalle: string | null; usuario: string | null; fecha: string; ip: string | null }
const historial = ref<Mov[]>([]);
const cargando = ref(false);
const error = ref('');

watch(visible, async (v) => {
    if (!v || !props.url) return;
    cargando.value = true;
    error.value = '';
    try {
        historial.value = (await getJson<{ historial: Mov[] }>(props.url)).historial;
    } catch {
        error.value = 'No se pudo cargar el historial.';
    } finally {
        cargando.value = false;
    }
});
</script>

<template>
    <Modal v-model="visible" titulo="Trazabilidad" :sub="sub" :icono="History" ancho="sm">
        <template v-if="registro">
            <div class="sellos">
                <div><small>Registrado por</small><b>{{ registro.creado_por || 'Sistema' }}</b><span class="mono">{{ fecha(registro.creado) }}</span></div>
                <div><small>Última modificación</small><b>{{ registro.modificado_por || 'Sistema' }}</b><span class="mono">{{ fecha(registro.modificado) }}</span></div>
            </div>
            <h4 class="sub-t">Historial de la bitácora</h4>
            <p v-if="cargando" class="muted">Cargando…</p>
            <p v-else-if="error" class="pill bad">{{ error }}</p>
            <ul v-else class="linea-t">
                <li v-for="h in historial" :key="h.id">
                    <b>{{ h.accion }}</b>
                    <small v-if="h.detalle">{{ h.detalle }}</small>
                    <small>{{ h.usuario || 'Sistema' }} · <span class="mono">{{ fecha(h.fecha) }}:{{ h.fecha.slice(17, 19) }}</span><template v-if="h.ip"> · {{ h.ip }}</template></small>
                </li>
                <li v-if="!historial.length"><small>Sin movimientos registrados.</small></li>
            </ul>
        </template>
    </Modal>
</template>

<style scoped>
.sellos { display: grid; grid-template-columns: 1fr 1fr; gap: 10px; margin-bottom: 16px; }
.sellos > div { padding: 12px; border: 1px solid var(--line); border-radius: 12px; background: var(--surface-2); display: flex; flex-direction: column; gap: 2px; }
.sellos small { font-size: 11px; text-transform: uppercase; letter-spacing: .08em; color: var(--ink-3); }
.sub-t { font-size: 13px; margin: 0 0 12px; color: var(--ink-2); }
</style>
