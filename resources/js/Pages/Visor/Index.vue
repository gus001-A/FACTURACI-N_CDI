<script setup lang="ts">
import { onMounted, ref } from 'vue';
import Button from 'primevue/button';
import { FileSearch, FileUp, Info, LoaderCircle, X } from '@lucide/vue';
import PageHeader from '@/Components/PageHeader.vue';
import VisorCfdi, { type DatosVisor } from '@/Components/VisorCfdi.vue';
import { alerta } from '@/alerta';
import { getJson } from '@/utils';

const props = defineProps<{ abrir: { tipo: 'emitido' | 'recibido'; id: number } | null }>();
interface Leido { datos: DatosVisor; pdf: string; descarga: string | null; nombre: string; estado?: string | null }
const leido = ref<Leido | null>(null);
const leyendo = ref(false);
const arrastrando = ref(false);
const input = ref<HTMLInputElement>();

async function leer(f?: File | null) {
    if (!f) return;
    if (!/\.xml$/i.test(f.name)) return alerta.aviso('No es un XML', `«${f.name}» no es un archivo .xml.`);
    leyendo.value = true;
    const fd = new FormData();
    fd.append('archivo', f);
    try {
        const r = await fetch('/visor/leer', {
            method: 'POST', body: fd, credentials: 'same-origin',
            headers: { Accept: 'application/json', 'X-XSRF-TOKEN': decodeURIComponent(document.cookie.match(/XSRF-TOKEN=([^;]+)/)?.[1] ?? '') },
        });
        const j = await r.json();
        if (!r.ok) return alerta.error('No se pudo leer el XML', j.errors?.archivo?.[0] ?? j.message ?? 'Revisa que sea un CFDI timbrado.');
        leido.value = j;
    } catch {
        alerta.error('No se pudo leer el XML', 'Revisa tu conexión e inténtalo de nuevo.');
    } finally {
        leyendo.value = false;
    }
}
function soltar(e: DragEvent) {
    arrastrando.value = false;
    leer(e.dataTransfer?.files?.[0]);
}
function elegir(e: Event) {
    const el = e.target as HTMLInputElement;
    leer(el.files?.[0]);
    el.value = '';
}

// Abierto desde un registro (?tipo=emitido&id=…)
onMounted(async () => {
    if (!props.abrir) return;
    leyendo.value = true;
    try {
        leido.value = await getJson(`/visor/cfdi/${props.abrir.tipo}/${props.abrir.id}`);
    } catch {
        alerta.error('No se pudo abrir el CFDI', 'No existe, no tienes acceso o su XML no está disponible.');
    } finally {
        leyendo.value = false;
    }
});
</script>

<template>
    <div class="page libre">
        <PageHeader titulo="Visor de XML" desc="Abre cualquier CFDI (3.3 o 4.0) y revísalo como factura, como XML o en PDF. El archivo no se guarda en el sistema." :icono="FileSearch">
            <Button v-if="leido" severity="secondary" outlined @click="input?.click()"><FileUp :size="16" /> Abrir otro XML</Button>
        </PageHeader>
        <input ref="input" type="file" accept=".xml,text/xml,application/xml" hidden @change="elegir" />

        <section v-if="!leido" class="panel anim">
            <div class="zona" :class="{ on: arrastrando }" role="button" tabindex="0" @click="input?.click()" @keydown.enter="input?.click()"
                @dragover.prevent="arrastrando = true" @dragleave.prevent="arrastrando = false" @drop.prevent="soltar">
                <LoaderCircle v-if="leyendo" :size="34" class="gira" />
                <FileUp v-else :size="34" />
                <b>{{ leyendo ? 'Leyendo el XML…' : 'Arrastra aquí el XML o haz clic para elegirlo' }}</b>
                <small class="muted">CFDI timbrado de ingreso, egreso, pago, nómina o traslado · máximo 5 MB</small>
            </div>
            <p class="muted ayuda"><Info :size="13" /> Verás emisor, receptor, conceptos con sus impuestos, totales, timbre fiscal y una revisión de que los importes cuadren. También puedes abrir el XML desde el Registro de CFDI o CFDI recibidos.</p>
        </section>

        <section v-else class="panel anim visor-panel" @dragover.prevent @drop.prevent="soltar">
            <div class="archivo"><FileSearch :size="14" /> {{ leido.nombre }} <button type="button" aria-label="Cerrar XML" @click="leido = null"><X :size="13" /></button></div>
            <VisorCfdi :key="leido.datos.uuid + leido.pdf" :datos="leido.datos" :pdf="leido.pdf" :descarga="leido.descarga" :nombre="leido.nombre" :estado="leido.estado" />
        </section>
    </div>
</template>

<style scoped>
.zona { display: flex; flex-direction: column; align-items: center; justify-content: center; gap: 8px; min-height: 260px; margin: 18px; border: 2px dashed var(--line); border-radius: 16px;
    color: var(--violeta); cursor: pointer; transition: background .15s, border-color .15s; text-align: center; padding: 20px; }
.zona b { color: var(--ink); font-size: 15px; }
.zona:hover, .zona.on { background: var(--violeta-soft, #efedff); border-color: var(--violeta); }
.ayuda { display: flex; align-items: center; gap: 6px; margin: 0 18px 18px; font-size: 12.5px; }
.visor-panel { padding: 16px 20px; }
.archivo { display: inline-flex; align-items: center; gap: 6px; font-size: 12px; color: var(--ink-3); margin-bottom: 10px; }
.archivo button { border: 0; background: none; cursor: pointer; color: var(--ink-3); display: inline-grid; }
.gira { animation: gira 1s linear infinite; }
@keyframes gira { to { transform: rotate(360deg); } }
</style>
