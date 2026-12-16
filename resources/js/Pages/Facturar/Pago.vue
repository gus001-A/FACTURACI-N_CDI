<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { computed, reactive, ref, watch } from 'vue';
import Button from 'primevue/button';
import Select from 'primevue/select';
import InputText from 'primevue/inputtext';
import { AlertTriangle, BadgeCheck, HandCoins, Info, Wand2 } from '@lucide/vue';
import PageHeader from '@/Components/PageHeader.vue';
import Campo from '@/Components/Campo.vue';
import Modal from '@/Components/Modal.vue';
import FacturaEmitida from '@/Components/FacturaEmitida.vue';
import { alerta } from '@/alerta';
import { fecha } from '@/utils';
import { dinero, hoy, r2 } from '@/facturar';

interface Op { value: string; label: string }
interface Factura { id: number; folio: string; uuid: string; fecha: string; total: number; saldo: number; parcialidad: number; prueba: boolean }
interface ClientePago { rfc: string; nombre: string; cliente_id: number | null; cp: string | null; regimen: string | null; saldo: number; facturas: Factura[] }
const props = defineProps<{
    empresa: { id: number; nombre_corto: string; rfc: string; razon_social: string; regimen: string | null; cp: string | null };
    series: { id: number; serie: string; tipo: string; siguiente: string; predeterminada: boolean }[];
    clientes: ClientePago[];
    factura: number | null;
    catalogos: { formas: Op[] };
}>();

const inicial = props.factura ? props.clientes.find((c) => c.facturas.some((f) => f.id === props.factura)) : null;
const datos = reactive({
    rfc: inicial?.rfc ?? null as string | null,
    serie_id: props.series[0]?.id ?? null as number | null,
    fecha_pago: hoy(),
    forma_pago: '03',
    monto: null as number | null,
    num_operacion: '',
    observaciones: '',
});
const opClientes = computed(() => props.clientes.map((c) => ({ ...c, label: `${c.nombre} · ${c.rfc} · saldo ${dinero(c.saldo)}` })));
const cliente = computed(() => props.clientes.find((c) => c.rfc === datos.rfc) ?? null);
const faltaDato = computed(() => !!cliente.value && (!cliente.value.cliente_id || !cliente.value.cp || !cliente.value.regimen));
const serieSel = computed(() => props.series.find((s) => s.id === datos.serie_id));

// Importe aplicado a cada factura
const aplicar = ref<Record<number, number | null>>({});
watch(cliente, (c) => {
    aplicar.value = {};
    if (c && props.factura && c.facturas.some((f) => f.id === props.factura)) {
        const f = c.facturas.find((x) => x.id === props.factura)!;
        aplicar.value[f.id] = f.saldo;
        datos.monto = f.saldo;
    } else datos.monto = null;
}, { immediate: true });
const aplicado = computed(() => r2(Object.values(aplicar.value).reduce<number>((s, v) => s + (Number(v) || 0), 0)));
const diferencia = computed(() => r2((Number(datos.monto) || 0) - aplicado.value));

/** Reparte el monto recibido de la factura más antigua a la más reciente. */
function repartir() {
    const c = cliente.value;
    if (!c) return;
    let resto = Number(datos.monto) || 0;
    if (resto <= 0) return alerta.aviso('Falta el monto', 'Captura primero el monto que recibiste.');
    const nuevo: Record<number, number | null> = {};
    for (const f of c.facturas) {
        const v = r2(Math.min(resto, f.saldo));
        if (v > 0) nuevo[f.id] = v;
        resto = r2(resto - v);
    }
    aplicar.value = nuevo;
    if (resto > 0) alerta.aviso('Sobra dinero', `El monto es mayor al saldo de todas las facturas por ${dinero(resto)}. Un complemento solo puede aplicar hasta el saldo.`);
}
function liquidar(f: Factura, on: boolean) {
    aplicar.value = { ...aplicar.value, [f.id]: on ? f.saldo : null };
    if (on && !datos.monto) datos.monto = f.saldo;
}

const errores = ref<Record<string, string>>({});
const modal = ref(false);
const timbrando = ref(false);
const docs = computed(() => (cliente.value?.facturas ?? []).filter((f) => (Number(aplicar.value[f.id]) || 0) > 0).map((f) => ({ f, pagado: r2(Number(aplicar.value[f.id])) })));
function revisar() {
    if (!cliente.value) return alerta.aviso('Falta el cliente', 'Elige el cliente que hizo el pago.');
    if (faltaDato.value) return alerta.aviso('Faltan datos del cliente', 'El cliente debe estar en el catálogo con código postal y régimen fiscal.');
    if (!(Number(datos.monto) > 0)) return alerta.aviso('Falta el monto', 'Captura el monto que recibiste.');
    if (!docs.value.length) return alerta.aviso('Sin facturas', 'Indica a qué factura(s) se aplica el pago.');
    const excede = docs.value.find((d) => d.pagado - d.f.saldo > 0.009);
    if (excede) return alerta.aviso('Importe mayor al saldo', `A ${excede.f.folio} le aplicas ${dinero(excede.pagado)} y su saldo es ${dinero(excede.f.saldo)}.`);
    if (Math.abs(diferencia.value) > 0.009) return alerta.aviso('No cuadra', `Lo aplicado (${dinero(aplicado.value)}) debe ser igual al monto recibido (${dinero(Number(datos.monto))}). Usa «Repartir».`);
    modal.value = true;
}
function timbrar() {
    timbrando.value = true;
    errores.value = {};
    router.post('/facturar/pago', { ...datos, documentos: docs.value.map((d) => ({ id: d.f.id, pagado: d.pagado })) }, {
        preserveScroll: true,
        onSuccess: (p: any) => {
            if (p.props.flash?.factura) {
                modal.value = false;
                datos.monto = null;
                datos.num_operacion = '';
                datos.observaciones = '';
                aplicar.value = {};
            }
        },
        onError: (e: any) => {
            errores.value = e;
            alerta.errores(e);
        },
        onFinish: () => (timbrando.value = false),
    });
}
</script>

<template>
    <div class="page libre">
        <PageHeader titulo="Complemento de pago" desc="Recibo electrónico de pago (CFDI tipo P) para las facturas PPD: indica qué cobraste y a qué facturas se aplica." :icono="HandCoins" />

        <section class="panel bloque anim">
            <h3><span class="paso">1</span> Pago recibido</h3>
            <div v-if="!clientes.length" class="banda info"><Info :size="15" /> No hay facturas PPD vigentes con saldo por cobrar en esta empresa.</div>
            <div class="g4">
                <Campo label="Cliente" req :span="2" :error="errores.rfc">
                    <Select v-model="datos.rfc" :options="opClientes" option-label="label" option-value="rfc" filter filter-placeholder="Buscar por nombre o RFC" placeholder="Clientes con saldo PPD" />
                </Campo>
                <Campo label="Serie" :error="errores.serie_id">
                    <Select v-model="datos.serie_id" :options="series" option-label="serie" option-value="id" placeholder="Sin serie" />
                </Campo>
                <Campo label="Fecha del pago" req :error="errores.fecha_pago"><InputText v-model="datos.fecha_pago" type="date" :max="hoy()" /></Campo>
                <Campo label="Forma de pago" req :error="errores.forma_pago"><Select v-model="datos.forma_pago" :options="catalogos.formas" option-label="label" option-value="value" filter /></Campo>
                <Campo label="Monto recibido" req :error="errores.monto"><input v-model.number="datos.monto" class="p-inputtext p-component num" type="number" min="0" step="0.01" placeholder="0.00" /></Campo>
                <Campo label="Número de operación" info="Folio o referencia de la transferencia (opcional)"><InputText v-model="datos.num_operacion" maxlength="100" /></Campo>
                <Campo label="Observaciones"><InputText v-model="datos.observaciones" maxlength="500" placeholder="Opcional (uso interno)" /></Campo>
            </div>
            <div v-if="!series.length" class="banda warn"><AlertTriangle :size="15" /> La empresa no tiene serie de complementos de pago: agrégala en Empresas › Series.</div>
            <div v-if="faltaDato" class="banda warn"><AlertTriangle :size="15" /> Este cliente no está completo en el catálogo (código postal y régimen fiscal): complétalo en Clientes.</div>
        </section>

        <section v-if="cliente" class="panel bloque anim">
            <div class="sec-h">
                <h3><span class="paso">2</span> Facturas a las que se aplica</h3>
                <span style="flex: 1" />
                <Button size="small" severity="secondary" outlined @click="repartir"><Wand2 :size="15" /> Repartir de la más antigua</Button>
            </div>
            <div class="vista">
                <table>
                    <thead><tr><th /><th>Factura</th><th>Fecha</th><th class="der">Total</th><th class="der">Saldo</th><th>Parcialidad</th><th class="der">Importe pagado</th><th class="der">Saldo nuevo</th></tr></thead>
                    <tbody>
                        <tr v-for="f in cliente.facturas" :key="f.id" :class="{ on: (aplicar[f.id] ?? 0) > 0 }">
                            <td><input type="checkbox" :checked="(aplicar[f.id] ?? 0) > 0" :aria-label="`Aplicar a ${f.folio}`" @change="liquidar(f, ($event.target as HTMLInputElement).checked)" /></td>
                            <td class="mono"><b>{{ f.folio }}</b> <span v-if="f.prueba" class="pill warn mini">Prueba</span></td>
                            <td>{{ fecha(f.fecha) }}</td>
                            <td class="der num">{{ dinero(f.total) }}</td>
                            <td class="der num"><b>{{ dinero(f.saldo) }}</b></td>
                            <td>{{ f.parcialidad }}ª</td>
                            <td class="der"><input v-model.number="aplicar[f.id]" class="p-inputtext p-component num w" type="number" min="0" :max="f.saldo" step="0.01" placeholder="0.00" /></td>
                            <td class="der num">{{ dinero(r2(f.saldo - (Number(aplicar[f.id]) || 0))) }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <div class="kpis">
                <div class="kpi c1"><span>Monto recibido</span><b>{{ dinero(Number(datos.monto) || 0) }}</b></div>
                <div class="kpi c2"><span>Aplicado a facturas</span><b>{{ dinero(aplicado) }}</b><small>{{ docs.length }} factura(s)</small></div>
                <div class="kpi" :class="Math.abs(diferencia) > 0.009 ? 'c4' : 'c3'"><span>Diferencia</span><b>{{ dinero(diferencia) }}</b><small>{{ Math.abs(diferencia) > 0.009 ? 'debe quedar en cero' : 'cuadra' }}</small></div>
                <div class="kpi c3"><span>Saldo del cliente después</span><b>{{ dinero(r2(cliente.saldo - aplicado)) }}</b></div>
            </div>
            <div v-if="errores.documentos" class="banda warn"><AlertTriangle :size="15" /> {{ errores.documentos }}</div>
            <div class="acciones">
                <span class="muted folio">Folio que se asignará: <b>{{ serieSel?.siguiente ?? '—' }}</b></span>
                <span style="flex: 1" />
                <Button @click="revisar"><BadgeCheck :size="16" /> Revisar y timbrar</Button>
            </div>
        </section>

        <Modal v-model="modal" titulo="Timbrar complemento de pago" :sub="cliente ? `${cliente.nombre} · ${cliente.rfc}` : ''" :icono="HandCoins" ancho="md">
            <div class="res">
                <div><span>Pago</span><b>{{ dinero(Number(datos.monto) || 0) }} · {{ fecha(datos.fecha_pago) }}</b></div>
                <div><span>Forma</span><b>{{ catalogos.formas.find((f) => f.value === datos.forma_pago)?.label }}</b></div>
                <div v-if="datos.num_operacion"><span>Operación</span><b>{{ datos.num_operacion }}</b></div>
                <div><span>Serie y folio</span><b>{{ serieSel?.siguiente }}</b></div>
            </div>
            <div class="vista">
                <table>
                    <thead><tr><th>Factura</th><th>Parc.</th><th class="der">Saldo anterior</th><th class="der">Pagado</th><th class="der">Saldo insoluto</th></tr></thead>
                    <tbody>
                        <tr v-for="d in docs" :key="d.f.id"><td class="mono">{{ d.f.folio }}</td><td>{{ d.f.parcialidad }}</td><td class="der num">{{ dinero(d.f.saldo) }}</td><td class="der num"><b>{{ dinero(d.pagado) }}</b></td><td class="der num">{{ dinero(r2(d.f.saldo - d.pagado)) }}</td></tr>
                    </tbody>
                </table>
            </div>
            <p class="muted nota"><Info :size="13" /> Los impuestos de cada factura se prorratean según lo pagado. El CFDI lleva uso CP01, moneda XXX y total 0, como pide el SAT.</p>
            <template #pie>
                <Button severity="secondary" text @click="modal = false">Seguir editando</Button>
                <Button :loading="timbrando" @click="timbrar"><BadgeCheck :size="16" /> Timbrar complemento</Button>
            </template>
        </Modal>

        <FacturaEmitida />
    </div>
</template>

<style scoped>
.bloque { padding: 16px 20px; margin-bottom: 14px; display: flex; flex-direction: column; gap: 10px; }
.bloque h3 { margin: 0; font-size: 16px; display: flex; align-items: center; gap: 8px; }
.paso { display: inline-grid; place-items: center; width: 22px; height: 22px; border-radius: 50%; background: var(--violeta); color: #fff; font-size: 12px; }
.g4 { display: grid; grid-template-columns: repeat(4, 1fr); gap: 10px; }
.g4 :deep(.p-select), .g4 :deep(.p-inputtext) { width: 100%; }
.sec-h { display: flex; align-items: center; gap: 10px; }
.banda { display: flex; align-items: center; gap: 8px; padding: 9px 12px; border-radius: 10px; font-size: 12.5px; }
.banda.warn { background: var(--warn-soft, #fff7e6); color: var(--warn, #b45309); }
.banda.info { background: var(--violeta-soft, #efedff); color: var(--violeta); }
.vista { max-height: 50vh; overflow: auto; border: 1px solid var(--line); border-radius: 12px; }
.vista table { width: 100%; border-collapse: collapse; font-size: 13px; }
.vista th { position: sticky; top: 0; background: var(--surface-2, #f7f7fa); text-align: left; padding: 8px 10px; font-size: 11px; text-transform: uppercase; letter-spacing: .04em; color: var(--ink-3); }
.vista td { padding: 7px 10px; border-top: 1px solid var(--line); vertical-align: middle; }
.vista tr.on td { background: color-mix(in srgb, var(--ok, #16a34a) 6%, transparent); }
.vista input[type='checkbox'] { accent-color: var(--violeta); width: 16px; height: 16px; }
.der { text-align: right; }
.num { text-align: right; font-variant-numeric: tabular-nums; }
.w { width: 130px; }
.mini { font-size: 10px; padding: 0 6px; }
.acciones { display: flex; align-items: center; gap: 8px; }
.folio { font-size: 12.5px; }
.res { display: grid; grid-template-columns: 1fr 1fr; gap: 8px; margin-bottom: 12px; }
.res div { display: flex; flex-direction: column; border: 1px solid var(--line); border-radius: 10px; padding: 8px 12px; font-size: 13px; }
.res span { font-size: 11px; text-transform: uppercase; letter-spacing: .05em; color: var(--violeta); font-weight: 700; }
.nota { display: flex; align-items: center; gap: 6px; font-size: 12px; margin: 10px 0 0; }
@media (max-width: 1100px) { .g4 { grid-template-columns: 1fr 1fr; } }
</style>
