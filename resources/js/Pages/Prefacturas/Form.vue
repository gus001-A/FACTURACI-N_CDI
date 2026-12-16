<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import Button from 'primevue/button';
import { ArrowLeft, ClipboardCheck, ClipboardList, Save } from '@lucide/vue';
import PageHeader from '@/Components/PageHeader.vue';
import PrefacturaForm, { type DatosPrefactura } from '@/Components/PrefacturaForm.vue';

const props = defineProps<DatosPrefactura>();
const formRef = ref<InstanceType<typeof PrefacturaForm>>();

const editando = computed(() => !!props.prefactura?.id && !props.prefactura?.origen);
const titulo = computed(() => (editando.value ? `Editar prefactura ${props.prefactura?.folio}` : props.prefactura?.origen ? `Nueva prefactura copiada de ${props.prefactura.origen}` : 'Nueva prefactura'));
const desc = computed(() =>
    editando.value
        ? 'Corrige receptor, conceptos o impuestos; el folio no cambia.'
        : props.prefactura?.origen
          ? 'Revisa la fecha y los conceptos. Las notas de venta no se copian porque solo pueden estar en una prefactura.'
          : 'CFDI 4.0 de ingreso. Se guarda como borrador para revisarla antes de timbrar.',
);
const regresar = () => router.visit('/prefacturas');
</script>

<template>
    <div class="page">
        <PageHeader :titulo="titulo" :desc="desc" :icono="ClipboardList">
            <Button severity="secondary" outlined @click="regresar"><ArrowLeft :size="16" /> Regresar a Prefacturas</Button>
        </PageHeader>

        <section class="panel pf-panel anim">
            <PrefacturaForm ref="formRef" v-bind="props" />
        </section>

        <div class="pf-pie">
            <span class="muted folio-sig">
                <template v-if="formRef?.editando">Folio {{ prefactura?.folio }}</template>
                <template v-else-if="formRef?.serieSel">Folio que se asignará: <b>{{ formRef.serieSel.siguiente }}</b></template>
            </span>
            <span style="flex: 1" />
            <Button severity="secondary" text @click="regresar">Cancelar</Button>
            <Button severity="secondary" outlined :loading="formRef?.procesando" @click="formRef?.guardar(false)"><Save :size="16" /> Guardar borrador</Button>
            <Button :loading="formRef?.procesando" @click="formRef?.guardar(true)"><ClipboardCheck :size="16" /> Guardar y marcar lista</Button>
        </div>
    </div>
</template>

<style scoped>
.pf-panel { padding: 18px 20px; }
.pf-pie { position: sticky; bottom: 0; z-index: 5; display: flex; align-items: center; gap: 10px; margin-top: 14px; padding: 12px 16px; border: 1px solid var(--line); border-radius: 14px;
    background: color-mix(in srgb, var(--surface) 92%, transparent); backdrop-filter: blur(8px); box-shadow: 0 -6px 20px rgba(20, 16, 50, .06); }
.folio-sig { font-size: 12.5px; }
</style>
