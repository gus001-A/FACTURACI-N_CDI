<script setup lang="ts">
/**
 * Pestañas para formularios largos (así no hay que desplazarse).
 * Cada pestaña declara los campos que contiene (prefijos de las llaves de error): si alguno tiene error,
 * la pestaña se marca en rojo y, al llegar errores del servidor, se abre la primera pestaña con errores.
 */
import { watch } from 'vue';

export interface Pestana { id: string; label: string; icono?: any; campos?: string[]; n?: number | null }

const props = defineProps<{ pestanas: Pestana[]; errores?: Record<string, string> }>();
const activa = defineModel<string>({ required: true });

const tieneError = (p: Pestana) => !!props.errores && Object.keys(props.errores).some((k) => (p.campos ?? []).some((c) => k === c || k.startsWith(c + '.')));

watch(() => props.errores, (e) => {
    if (!e || !Object.keys(e).length) return;
    const actual = props.pestanas.find((p) => p.id === activa.value);
    if (actual && tieneError(actual)) return;
    const con = props.pestanas.find(tieneError);
    if (con) activa.value = con.id;
});
</script>

<template>
    <div class="pestanas" role="tablist">
        <button v-for="p in pestanas" :key="p.id" type="button" role="tab" class="pst" :class="{ on: p.id === activa, err: tieneError(p) }" :aria-selected="p.id === activa" @click="activa = p.id">
            <component :is="p.icono" v-if="p.icono" :size="15" />
            <span>{{ p.label }}</span>
            <em v-if="p.n !== undefined && p.n !== null" class="n">{{ p.n }}</em>
            <i v-if="tieneError(p)" class="punto" aria-label="Tiene datos por corregir" />
        </button>
    </div>
</template>

<style scoped>
.pestanas { display: flex; gap: 4px; padding: 0 4px; border-bottom: 1px solid var(--line); overflow-x: auto; scrollbar-width: none; flex-shrink: 0; }
.pst { position: relative; display: inline-flex; align-items: center; gap: 7px; height: 42px; padding: 0 14px; border: 0; background: none; font: inherit; font-size: 13.5px; font-weight: 600; color: var(--ink-3); cursor: pointer; white-space: nowrap; border-bottom: 2px solid transparent; margin-bottom: -1px; transition: color .15s; }
.pst:hover { color: var(--ink); }
.pst.on { color: #3b2bb8; border-bottom-color: #6d5dfc; }
.pst.err { color: var(--bad); }
.pst.err.on { border-bottom-color: var(--bad); }
.n { font-style: normal; font-size: 11px; font-weight: 700; background: var(--surface-3); color: var(--ink-3); border-radius: 99px; padding: 1px 7px; }
.pst.on .n { background: #efebff; color: #4c3fd6; }
.punto { width: 7px; height: 7px; border-radius: 50%; background: var(--bad); }
</style>
