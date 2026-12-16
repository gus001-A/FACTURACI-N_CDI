<script setup lang="ts">
/**
 * Observaciones de texto libre que se guardan solas mientras se escribe (y al cerrar).
 * Botones rápidos para los datos habituales: concepto real, aclaraciones, cliente/proveedor, documentación pendiente,
 * referencias de pago y motivos de diferencias. Lo usan las notas de venta y la hoja de conciliación.
 */
import { computed, nextTick, ref, watch } from 'vue';
import Textarea from 'primevue/textarea';
import Button from 'primevue/button';
import { Check, CloudOff, LoaderCircle, Lock, MessageSquareText } from '@lucide/vue';
import Modal from './Modal.vue';

const props = withDefaults(defineProps<{ titulo?: string; sub?: string; texto: string | null; url: string | null; campo: string; bloqueado?: string | null; max?: number }>(), {
    titulo: 'Observaciones', max: 2000,
});
const emit = defineEmits<{ guardado: [any] }>();
const visible = defineModel<boolean>({ default: false });

const RAPIDAS = ['Concepto real', 'Aclaración', 'Cliente / proveedor', 'Documentación pendiente', 'Referencia de pago', 'Motivo de diferencia'];

const valor = ref('');
const guardadoComo = ref('');
const estado = ref<'' | 'guardando' | 'ok' | 'error'>('');
const hora = ref('');
const caja = ref();
let espera: ReturnType<typeof setTimeout> | null = null;

watch(visible, (v) => {
    if (v) {
        valor.value = props.texto ?? '';
        guardadoComo.value = valor.value;
        estado.value = '';
        nextTick(() => caja.value?.$el?.focus());
    } else {
        guardar(); // lo pendiente se guarda al cerrar
    }
});
watch(valor, () => {
    if (!visible.value || props.bloqueado) return;
    if (espera) clearTimeout(espera);
    espera = setTimeout(guardar, 800);
});

async function guardar() {
    if (espera) clearTimeout(espera);
    espera = null;
    const texto = valor.value.trim();
    if (!props.url || props.bloqueado || texto === guardadoComo.value.trim()) return;
    estado.value = 'guardando';
    try {
        const xsrf = decodeURIComponent(document.cookie.match(/XSRF-TOKEN=([^;]+)/)?.[1] ?? '');
        const r = await fetch(props.url, {
            method: 'PUT', credentials: 'same-origin',
            headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-XSRF-TOKEN': xsrf },
            body: JSON.stringify({ [props.campo]: texto || null }),
        });
        const j = await r.json().catch(() => ({}));
        if (!r.ok) throw new Error((Object.values(j.errors ?? {}).flat()[0] as string) ?? j.message ?? `Error ${r.status}`);
        guardadoComo.value = texto;
        estado.value = 'ok';
        hora.value = new Date().toLocaleTimeString('es-MX', { hour: '2-digit', minute: '2-digit', second: '2-digit' });
        emit('guardado', j);
    } catch (e: any) {
        estado.value = 'error';
        hora.value = e.message;
    }
}

/** Agrega un renglón «Etiqueta: » al final y deja el cursor ahí. */
function agregar(etiqueta: string) {
    const base = valor.value.replace(/\s+$/, '');
    valor.value = (base ? base + '\n' : '') + etiqueta + ': ';
    nextTick(() => {
        const el = caja.value?.$el as HTMLTextAreaElement | undefined;
        el?.focus();
        el?.setSelectionRange(valor.value.length, valor.value.length);
    });
}
const restantes = computed(() => props.max - valor.value.length);
</script>

<template>
    <Modal v-model="visible" :titulo="titulo" :sub="sub" :icono="MessageSquareText" ancho="md">
        <div class="obs">
            <div v-if="bloqueado" class="banda warn"><Lock :size="15" /> {{ bloqueado }}</div>
            <div v-else class="rapidas">
                <span>Agregar:</span>
                <button v-for="r in RAPIDAS" :key="r" type="button" @click="agregar(r)">+ {{ r }}</button>
            </div>
            <Textarea ref="caja" v-model="valor" :maxlength="max" rows="9" :readonly="!!bloqueado" placeholder="Concepto real del movimiento, aclaraciones, datos del cliente o proveedor, documentación pendiente, referencias de pago, motivos de diferencias…" @blur="guardar" />
            <div class="pie">
                <span v-if="estado === 'guardando'" class="st"><LoaderCircle :size="14" class="gira" /> Guardando…</span>
                <span v-else-if="estado === 'ok'" class="st ok"><Check :size="14" /> Guardado a las {{ hora }}</span>
                <span v-else-if="estado === 'error'" class="st bad"><CloudOff :size="14" /> No se guardó: {{ hora }}</span>
                <span v-else class="st muted">Se guarda solo mientras escribes y se conserva aunque cierres el sistema o reimportes el archivo.</span>
                <small :class="{ bad: restantes < 50 }">{{ restantes }}</small>
            </div>
        </div>
        <template #pie><Button @click="visible = false"><Check :size="16" /> Listo</Button></template>
    </Modal>
</template>

<style scoped>
.obs { display: flex; flex-direction: column; gap: 10px; }
.obs textarea { width: 100%; resize: vertical; font-size: 13.5px; line-height: 1.5; }
.rapidas { display: flex; flex-wrap: wrap; align-items: center; gap: 6px; font-size: 12px; color: var(--ink-3); }
.rapidas button { border: 1px solid var(--line-2); background: var(--surface); color: var(--ink-2); border-radius: 99px; padding: 4px 10px; font: inherit; font-size: 12px; cursor: pointer; }
.rapidas button:hover { border-color: var(--violeta); color: var(--violeta); background: var(--violeta-soft); }
.pie { display: flex; align-items: center; gap: 10px; font-size: 12px; }
.st { display: inline-flex; align-items: center; gap: 6px; flex: 1; }
.st.ok { color: var(--ok); } .st.bad, small.bad { color: var(--bad); }
.pie small { color: var(--ink-3); font-variant-numeric: tabular-nums; }
.gira { animation: gira 1s linear infinite; }
@keyframes gira { to { transform: rotate(360deg); } }
</style>
