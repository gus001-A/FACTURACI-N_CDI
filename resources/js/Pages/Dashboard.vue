<script setup lang="ts">
import { Head, Link, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import Select from 'primevue/select';
import { useToast } from 'primevue/usetoast';
import { Building2, Filter, FlaskConical, HeartHandshake, Hospital, Layers, Plus, Settings, Store } from '@lucide/vue';

interface Giro { id: number; giro: string; ultimo: string | null; proximo: string }
interface Empresa { id: number; rfc: string; nombre_corto: string; razon_social: string; color: string; logo_url: string | null; notas: boolean; giros: Giro[] }

const props = defineProps<{
    empresas: Empresa[];
    indicadores: { facturas: number; facturado: number; prefacturas: number; notas: number; ventas: number; ingresos: number; egresos: number; banco: boolean; empresa: string | null; mes: string };
    puedeConfigurar: boolean;
}>();

const toast = useToast();

// ===== Filtro de empresa =====
const filtro = ref<number | null>(null);
const opciones = computed(() => [{ label: 'Todas mis empresas', value: null }, ...props.empresas.map((e) => ({ label: e.nombre_corto, value: e.id }))]);
const page = usePage<any>();
const activaId = computed(() => page.props.auth.empresa?.id);
// La empresa en la que trabaja va primero
const visibles = computed(() => (filtro.value ? props.empresas.filter((e) => e.id === filtro.value) : [...props.empresas].sort((a, b) => Number(b.id === activaId.value) - Number(a.id === activaId.value))));
const nSeries = computed(() => visibles.value.reduce((n, e) => n + e.giros.length, 0));
const ICONOS = [FlaskConical, Hospital, HeartHandshake, Store, Building2];

function nuevaNota(e: Empresa, g: Giro) {
    toast.add({ severity: 'info', summary: `Nueva nota ${g.proximo}`, detail: `${e.nombre_corto} · ${g.giro}. El módulo de notas de venta está en construcción.`, life: 3500 });
}

// ===== Indicadores =====
const dinero = (n: number) => (n < 0 ? '-' : '') + '$' + Math.abs(n).toLocaleString('es-MX', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
const kpis = computed(() => {
    const i = props.indicadores;
    return [
        { valor: String(i.facturas), label: `Facturas emitidas · ${dinero(i.facturado)}` },
        { valor: String(i.prefacturas), label: 'Prefacturas pendientes' },
        { valor: String(i.notas), label: 'Notas sin facturar' },
        { valor: dinero(i.ventas), label: 'Ventas en notas del mes' },
        ...(i.banco ? [
            { valor: dinero(i.ingresos), label: 'Ingresos bancarios' },
            { valor: dinero(i.egresos), label: 'Egresos bancarios' },
            { valor: dinero(i.ingresos - i.egresos), label: 'Flujo neto', signo: i.ingresos - i.egresos },
        ] : []),
    ];
});
</script>

<template>
    <Head title="Resumen" />
    <div class="page libre">
        <h1 class="titulo">Resumen</h1>

        <!-- ===== Indicadores ===== -->
        <div class="indicadores">
            <div v-for="k in kpis" :key="k.label" class="ind" :class="{ neg: (k.signo ?? 0) < 0 }">
                <b>{{ k.valor }}</b>
                <span>{{ k.label }}</span>
            </div>
        </div>
        <p class="nota-ind">Indicadores de {{ indicadores.mes }} en {{ indicadores.empresa ?? 'tu empresa de trabajo' }} (las facturas canceladas no cuentan; «notas sin facturar» incluye meses anteriores).</p>

        <!-- ===== Mis empresas y próximos folios ===== -->
        <section class="banda">
            <span class="b-ico"><Layers :size="20" /></span>
            <h2>Mis empresas y próximos folios</h2>
            <span class="sep" />
            <span class="b-sub">{{ visibles.length }} empresa{{ visibles.length === 1 ? '' : 's' }} asignada{{ visibles.length === 1 ? '' : 's' }} · {{ nSeries }} serie{{ nSeries === 1 ? '' : 's' }} activa{{ nSeries === 1 ? '' : 's' }}</span>
            <div class="b-filtro">
                <Select v-model="filtro" :options="opciones" option-label="label" option-value="value" size="small" aria-label="Filtrar empresa">
                    <template #value="{ value }">
                        <span class="f-val"><Filter :size="14" /> {{ opciones.find((o) => o.value === value)?.label ?? 'Todas mis empresas' }}</span>
                    </template>
                </Select>
            </div>
        </section>

        <div class="empresas anim">
            <article v-for="(e, n) in visibles" :key="e.id" class="emp" :class="{ activa: e.id === activaId }">
                <header>
                    <span class="e-ico">
                        <img v-if="e.logo_url" :src="e.logo_url" alt="" />
                        <component :is="ICONOS[n % ICONOS.length]" v-else :size="20" />
                    </span>
                    <div style="min-width: 0">
                        <h3>{{ e.nombre_corto }}</h3>
                        <small class="mono">{{ e.rfc }}</small>
                    </div>
                    <span v-if="e.id === activaId" class="tag-activa">Empresa activa</span>
                </header>
                <table v-if="e.giros.length" class="folios">
                    <thead><tr><th>Giro</th><th>Último folio</th><th>Próximo folio</th><th /></tr></thead>
                    <tbody>
                        <tr v-for="g in e.giros" :key="g.id">
                            <td>{{ g.giro }}</td>
                            <td class="mono" :class="{ muted: !g.ultimo }">{{ g.ultimo ?? '—' }}</td>
                            <td><span class="prox mono">{{ g.proximo }}</span></td>
                            <td class="der"><button type="button" class="btn-nota" :disabled="!e.notas" v-tooltip.top="e.notas ? null : 'No tienes permiso de notas de venta en esta empresa'" @click="nuevaNota(e, g)"><Plus :size="13" /> Nueva nota</button></td>
                        </tr>
                    </tbody>
                </table>
                <div v-else class="sin-giros">
                    <p>Esta empresa aún no tiene series de notas de venta.</p>
                    <Link v-if="puedeConfigurar" :href="`/empresas?empresa=${e.id}`" class="btn-nota"><Settings :size="13" /> Configurar giros</Link>
                </div>
            </article>
            <div v-if="!visibles.length" class="emp vacio">
                <Building2 :size="28" />
                <p>No tienes empresas asignadas. Pide al administrador que te asigne una.</p>
            </div>
        </div>

    </div>
</template>

<style scoped>
.titulo { font-size: 26px; font-weight: 750; }

/* Banda morada */
.banda { display: flex; align-items: center; gap: 14px; flex-wrap: wrap; padding: 12px 14px 12px 12px; border-radius: 16px; border: 1px solid #e4dfff; background: linear-gradient(90deg, #efebff, #f6f3ff 60%, #faf8ff); flex-shrink: 0; }
.b-ico { width: 40px; height: 40px; border-radius: 12px; display: grid; place-items: center; background: #fff; color: #5b47e0; box-shadow: 0 2px 8px rgba(109, 93, 252, .16); }
.banda h2 { font-size: 19px; font-weight: 750; color: #2a1f7a; }
.sep { width: 1px; height: 20px; background: #cfc6ff; }
.b-sub { font-size: 13px; color: var(--ink-2); }
.b-filtro { margin-left: auto; }
.b-filtro :deep(.p-select) { min-width: 210px; border-radius: 10px; border-color: #ddd6ff; }
.f-val { display: inline-flex; align-items: center; gap: 7px; font-size: 13px; font-weight: 600; color: var(--ink); }
.f-val .lucide { color: #5b47e0; }

/* Tarjetas de empresa */
.empresas { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 14px; flex-shrink: 0; }
.emp { background: #fff; border: 1px solid var(--line); border-radius: 16px; padding: 14px; box-shadow: var(--shadow); display: flex; flex-direction: column; gap: 12px; transition: box-shadow .2s, transform .2s; }
.emp:hover { box-shadow: var(--shadow-up); transform: translateY(-1px); }
.emp header { display: flex; align-items: center; gap: 12px; }
.e-ico { width: 40px; height: 40px; border-radius: 12px; background: #efebff; color: #5b47e0; display: grid; place-items: center; flex-shrink: 0; overflow: hidden; }
.e-ico img { width: 100%; height: 100%; object-fit: contain; background: #fff; }
.emp h3 { font-size: 16.5px; font-weight: 700; line-height: 1.2; }
.emp header small { font-size: 11px; color: var(--ink-3); }
.folios { width: 100%; border-collapse: separate; border-spacing: 0; font-size: 13px; }
.folios th { white-space: nowrap; text-align: left; font-size: 12px; font-weight: 600; color: var(--ink-2); background: var(--surface-3); padding: 7px 8px; }
.folios th:first-child { border-radius: 9px 0 0 9px; }
.folios th:last-child { border-radius: 0 9px 9px 0; }
.folios td { padding: 8px 8px; border-bottom: 1px solid var(--line); white-space: nowrap; }
.folios tr:last-child td { border-bottom: 0; }
.folios td:first-child { white-space: normal; }
.der { text-align: right; }
.prox { display: inline-block; padding: 3px 10px; border-radius: 8px; background: #dcfce7; color: #15803d; font-weight: 700; font-size: 13.5px; }
.btn-nota { display: inline-flex; align-items: center; gap: 4px; height: 28px; padding: 0 10px; border-radius: 8px; border: 1px solid #d9d2ff; background: #fff; color: #5b47e0; font: inherit; font-size: 12px; font-weight: 600; cursor: pointer; text-decoration: none; transition: background .15s, border-color .15s; }
.btn-nota:hover:not(:disabled) { background: #f4f1ff; border-color: #b9adff; }
.btn-nota:disabled { opacity: .45; cursor: not-allowed; }
.emp.activa { border-color: #c9c0ff; box-shadow: 0 0 0 3px rgba(109, 93, 252, .1), var(--shadow); }
.tag-activa { margin-left: auto; align-self: flex-start; font-size: 11px; font-weight: 700; color: #5b47e0; background: #efebff; border-radius: 99px; padding: 3px 9px; white-space: nowrap; }
.sin-giros { display: flex; flex-direction: column; align-items: flex-start; gap: 8px; padding: 12px; border-radius: 12px; background: var(--surface-2); }
.sin-giros p { margin: 0; font-size: 13px; color: var(--ink-3); }
.emp.vacio { align-items: center; text-align: center; color: var(--ink-3); padding: 30px; }

/* Indicadores */
.indicadores { display: grid; grid-template-columns: repeat(7, minmax(0, 1fr)); gap: 10px; flex-shrink: 0; }
.ind { background: #fff; border: 1px solid var(--line); border-left: 4px solid #6d5dfc; border-radius: 12px; padding: 10px 12px; box-shadow: var(--shadow); min-width: 0; }
.ind b { display: block; font-size: 21px; font-weight: 750; letter-spacing: -.02em; font-variant-numeric: tabular-nums; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.ind span { font-size: 12px; color: var(--ink-2); }
.ind.neg b { color: var(--bad); }
.nota-ind { margin: -8px 0 4px; font-size: 12px; color: var(--ink-3); }

@media (max-width: 1250px) { .indicadores { grid-template-columns: repeat(4, minmax(0, 1fr)); } }
@media (max-width: 1100px) { .empresas { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
@media (max-width: 760px) {
    .indicadores { grid-template-columns: repeat(2, minmax(0, 1fr)); }
    .b-filtro { margin-left: 0; width: 100%; }
    .b-filtro :deep(.p-select) { width: 100%; }
    .sep { display: none; }
    .empresas { grid-template-columns: minmax(0, 1fr); }
}
</style>
