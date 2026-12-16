<script setup lang="ts">
import { router, useForm } from '@inertiajs/vue3';
import { computed, onMounted, ref, watch } from 'vue';
import Button from 'primevue/button';
import InputText from 'primevue/inputtext';
import InputNumber from 'primevue/inputnumber';
import Select from 'primevue/select';
import Textarea from 'primevue/textarea';
import {
    Building2, Eye, FileText, Hash, History, ImagePlus, Landmark, Layers, MapPin, Plus, Power, Search, Star, Store, Trash2, X,
} from '@lucide/vue';
import PageHeader from '@/Components/PageHeader.vue';
import Campo from '@/Components/Campo.vue';
import TrazaModal from '@/Components/TrazaModal.vue';
import Pestanas from '@/Components/Pestanas.vue';
import { alerta } from '@/alerta';
import { confirmarYEnviar, eliminar, enviar } from '@/acciones';
import { useCodigoPostal } from '@/cp';
import { normal } from '@/utils';

interface Cuenta { id: number | null; banco: string | null; alias: string; cuenta: string; clabe: string; moneda: string }
interface Giro {
    id: number | null; nombre: string; serie: string; folio_siguiente: number; digitos: number; color: string;
    nombre_comercial: string; telefono: string; correo: string; domicilio: string; leyenda: string;
    logo_url?: string | null; logo: File | null; quitar_logo: boolean; vista?: string | null;
}
interface Serie { id: number | null; tipo: string; serie: string; folio_siguiente: number; digitos: number; predeterminada: boolean }
interface Empresa {
    id: number; activo: boolean; nombre_corto: string; razon_social: string; rfc: string; regimen_fiscal: string; regimen_nombre: string | null; persona: string;
    calle: string | null; num_exterior: string | null; num_interior: string | null; colonia: string | null; codigo_postal: string | null; municipio: string | null; estado: string | null; pais: string;
    telefono: string | null; correo: string | null; color: string; logo_url: string | null;
    cuentas: Cuenta[]; giros: (Giro & { siguiente: string })[]; series: Serie[]; usuarios: { id: number; name: string }[];
    creado: string; creado_por: string | null; modificado: string; modificado_por: string | null;
}
interface Opcion { value: string; label: string; fisica?: boolean; moral?: boolean; nombre?: string; color?: string; descripcion?: string }

const props = defineProps<{
    empresas: Empresa[]; seleccion: number | null; regimenes: Opcion[]; tipos: Opcion[]; bancos: string[]; clavesBanco: Record<string, string>; estados: string[];
}>();

const COLORES = ['#6d5dfc', '#ec4899', '#f59e0b', '#0d9488', '#2563eb', '#16a34a', '#dc2626', '#ea580c', '#7c3aed', '#0f172a'];

// ===== Lista de empresas =====
const q = ref('');
const lista = computed(() => props.empresas.filter((e) => !q.value || normal(`${e.nombre_corto} ${e.razon_social} ${e.rfc}`).includes(normal(q.value))));
const actualId = ref<number | null>(null);
const actual = computed(() => props.empresas.find((e) => e.id === actualId.value) ?? null);

// ===== Formulario =====
const vacia = () => ({
    nombre_corto: '', razon_social: '', rfc: '', regimen_fiscal: '' as string | null,
    calle: '', num_exterior: '', num_interior: '', colonia: '', codigo_postal: '', municipio: '', estado: null as string | null, pais: 'México',
    telefono: '', correo: '', color: '#6d5dfc', logo: null as File | null, quitar_logo: false,
    cuentas: [] as Cuenta[], giros: [] as Giro[], series: [] as Serie[],
});
const form = useForm(vacia());
const cp = useCodigoPostal(form as any);
const logoVista = ref<string | null>(null);

const giroDe = (g?: Partial<Giro>): Giro => ({
    id: null, nombre: '', serie: '', folio_siguiente: 1, digitos: 5, color: form.color, nombre_comercial: '', telefono: '', correo: '', domicilio: '', leyenda: '',
    logo_url: null, logo: null, quitar_logo: false, vista: null, ...g,
});

function cargar(e: Empresa | null) {
    actualId.value = e?.id ?? null;
    const d = vacia();
    if (e) {
        Object.assign(d, {
            nombre_corto: e.nombre_corto, razon_social: e.razon_social, rfc: e.rfc, regimen_fiscal: e.regimen_fiscal,
            calle: e.calle ?? '', num_exterior: e.num_exterior ?? '', num_interior: e.num_interior ?? '', colonia: e.colonia ?? '', codigo_postal: e.codigo_postal ?? '',
            municipio: e.municipio ?? '', estado: e.estado, pais: e.pais || 'México', telefono: e.telefono ?? '', correo: e.correo ?? '', color: e.color,
            cuentas: e.cuentas.map((c) => ({ ...c, alias: c.alias ?? '', cuenta: c.cuenta ?? '', clabe: c.clabe ?? '' })),
            giros: e.giros.map((g) => giroDe({ ...g, nombre_comercial: g.nombre_comercial ?? '', telefono: g.telefono ?? '', correo: g.correo ?? '', domicilio: g.domicilio ?? '', leyenda: g.leyenda ?? '' })),
            series: e.series.map((s) => ({ ...s })),
        });
    } else {
        // Empresa nueva: un giro y las series de facturación listas para ajustar
        d.giros = [giroDe({ nombre: 'General', serie: 'A', color: d.color })];
        d.series = ['factura', 'publico', 'prefactura'].map((tipo, i) => ({ id: null, tipo, serie: ['F', 'PG', 'PF'][i], folio_siguiente: 1, digitos: 6, predeterminada: true }));
    }
    form.defaults(d);
    form.reset();
    form.clearErrors();
    logoVista.value = null;
    giroActivo.value = 0;
    tab.value = 'fiscal';
    const url = new URL(window.location.href);
    if (e) url.searchParams.set('empresa', String(e.id));
    else url.searchParams.delete('empresa');
    window.history.replaceState(window.history.state, '', url);
}

async function seleccionar(e: Empresa | null) {
    if (form.isDirty && !(await alerta.confirmar('¿Descartar los cambios?', 'Hay cambios sin guardar en la empresa actual.', { aceptar: 'Sí, descartar', peligro: true }))) return;
    cargar(e);
}

onMounted(() => cargar(props.empresas.find((e) => e.id === props.seleccion) ?? props.empresas[0] ?? null));
// Después de guardar llegan los datos nuevos: se recarga la empresa
watch(() => props.empresas, () => {
    const id = props.seleccion && !props.empresas.some((e) => e.id === actualId.value) ? props.seleccion : actualId.value;
    if (!form.processing) cargar(props.empresas.find((e) => e.id === id) ?? props.empresas[0] ?? null);
});
watch(() => props.seleccion, (id) => id && cargar(props.empresas.find((e) => e.id === id) ?? null));

// ===== Pestañas del formulario =====
const tab = ref('fiscal');
const pestanas = computed(() => [
    { id: 'fiscal', label: 'Datos fiscales y logotipo', icono: FileText, campos: ['nombre_corto', 'razon_social', 'rfc', 'regimen_fiscal', 'logo', 'color'] },
    { id: 'domicilio', label: 'Domicilio y contacto', icono: MapPin, campos: ['calle', 'num_exterior', 'num_interior', 'colonia', 'codigo_postal', 'municipio', 'estado', 'pais', 'telefono', 'correo'] },
    { id: 'cuentas', label: 'Cuentas bancarias', icono: Landmark, campos: ['cuentas'], n: form.cuentas.length },
    { id: 'giros', label: 'Giros y notas de venta', icono: Store, campos: ['giros'], n: form.giros.length },
    { id: 'series', label: 'Series de facturación', icono: Hash, campos: ['series'], n: form.series.length },
]);

// ===== Datos fiscales =====
const persona = computed(() => (form.rfc.trim().length === 12 ? 'moral' : form.rfc.trim().length === 13 ? 'fisica' : null));
const regimenesRfc = computed(() => props.regimenes.filter((r) => !persona.value || (persona.value === 'moral' ? r.moral : r.fisica)));
watch(persona, () => {
    if (form.regimen_fiscal && !regimenesRfc.value.some((r) => r.value === form.regimen_fiscal)) form.regimen_fiscal = null;
});

// ===== Logotipos (vista previa antes de subir) =====
function elegirLogo(ev: Event, destino: { logo: File | null; quitar_logo: boolean }, setVista: (u: string | null) => void) {
    const f = (ev.target as HTMLInputElement).files?.[0];
    (ev.target as HTMLInputElement).value = '';
    if (!f) return;
    if (!['image/png', 'image/jpeg', 'image/webp'].includes(f.type)) return alerta.error('Formato no válido', 'El logotipo debe ser PNG, JPG o WEBP.');
    if (f.size > 2 * 1024 * 1024) return alerta.error('Archivo muy pesado', 'El logotipo debe pesar máximo 2 MB.');
    destino.logo = f;
    destino.quitar_logo = false;
    setVista(URL.createObjectURL(f));
}
const logoEmpresa = computed(() => (form.quitar_logo ? null : logoVista.value ?? actual.value?.logo_url ?? null));
function quitarLogo() {
    form.logo = null;
    form.quitar_logo = true;
    logoVista.value = null;
}
const logoGiro = (g: Giro) => (g.quitar_logo ? null : g.vista ?? g.logo_url ?? null);
function quitarLogoGiro(g: Giro) {
    g.logo = null;
    g.vista = null;
    g.quitar_logo = true;
}

// ===== Cuentas bancarias =====
function agregarCuenta() {
    form.cuentas.push({ id: null, banco: null, alias: '', cuenta: '', clabe: '', moneda: 'MXN' });
}
function alCambiarClabe(c: Cuenta) {
    c.clabe = c.clabe.replace(/\D/g, '').slice(0, 18);
    const banco = props.clavesBanco[c.clabe.slice(0, 3)];
    if (c.clabe.length >= 3 && banco) c.banco = banco;
}
function clabeValida(clabe: string) {
    if (!/^\d{18}$/.test(clabe)) return false;
    const p = [3, 7, 1];
    const suma = [...clabe.slice(0, 17)].reduce((s, d, i) => s + ((Number(d) * p[i % 3]) % 10), 0);
    return (10 - (suma % 10)) % 10 === Number(clabe[17]);
}
const estadoClabe = (c: Cuenta) => (!c.clabe ? '' : c.clabe.length < 18 ? `${c.clabe.length}/18` : clabeValida(c.clabe) ? 'ok' : 'mal');
const bancosPorCuenta = computed(() => {
    const n: Record<string, number> = {};
    form.cuentas.forEach((c) => c.banco && (n[c.banco] = (n[c.banco] ?? 0) + 1));
    return Object.entries(n).map(([b, k]) => `${k} de ${b}`).join(' · ');
});

// ===== Giros (una pestaña por giro) =====
const giroActivo = ref(0);
const conError = (i: number) => Object.keys(form.errors).some((k) => k.startsWith(`giros.${i}.`));
watch(() => form.errors, (e) => {
    const i = form.giros.findIndex((_, k) => conError(k));
    if (i >= 0 && Object.keys(e).length) giroActivo.value = i;
});
function agregarGiro() {
    const usadas = new Set([...form.giros.map((g) => g.serie), ...form.series.map((s) => s.serie)]);
    let serie = 'A';
    for (let i = 0; i < 26 && usadas.has(serie); i++) serie = String.fromCharCode(65 + i + 1);
    form.giros.push(giroDe({ serie, color: COLORES[form.giros.length % COLORES.length] }));
    giroActivo.value = form.giros.length - 1;
}
async function quitarGiro(i: number) {
    const g = form.giros[i];
    if (g.id && !(await alerta.confirmar(`¿Quitar el giro «${g.nombre || g.serie}»?`, 'Se aplicará al guardar. Las notas ya emitidas de este giro se conservan.', { aceptar: 'Sí, quitar', peligro: true }))) return;
    form.giros.splice(i, 1);
    giroActivo.value = Math.min(giroActivo.value, Math.max(0, form.giros.length - 1));
}
const folioDe = (serie: string, n: number, d: number) => `${serie || '—'}-${String(n || 1).padStart(d || 1, '0')}`;
const DIGITOS = [3, 4, 5, 6, 7, 8, 9, 10];
// Vista previa del formato impreso en su propia pantalla
async function vistaPrevia(g: Giro) {
    if (!g.id || !actual.value) return;
    if (form.isDirty && !(await alerta.confirmar('¿Salir sin guardar?', 'Hay cambios sin guardar en la empresa. La vista previa muestra lo último que guardaste.', { aceptar: 'Ver vista previa', peligro: true }))) return;
    router.visit(`/empresas/${actual.value.id}/giros/${g.id}/formato`);
}

// ===== Series de facturación =====
const seriesDe = (tipo: string) => form.series.map((s, i) => ({ s, i })).filter((x) => x.s.tipo === tipo);
function agregarSerie(tipo: string) {
    form.series.push({ id: null, tipo, serie: '', folio_siguiente: 1, digitos: 6, predeterminada: !seriesDe(tipo).length });
}
function predeterminar(tipo: string, i: number) {
    form.series.forEach((s, k) => s.tipo === tipo && (s.predeterminada = k === i));
}
function quitarSerie(i: number) {
    const s = form.series[i];
    form.series.splice(i, 1);
    if (s.predeterminada) {
        const otra = form.series.find((x) => x.tipo === s.tipo);
        if (otra) otra.predeterminada = true;
    }
}

// ===== Guardar =====
function guardar() {
    const transformar = (d: any) => ({
        ...d,
        ...(actual.value ? { _method: 'put' } : {}),
        telefono: d.telefono?.replace(/\D/g, '') || null,
        giros: d.giros.map(({ vista, logo_url, siguiente, ...g }: any) => ({ ...g, telefono: g.telefono?.replace(/\D/g, '') || null })),
    });
    enviar(form, 'post', actual.value ? `/empresas/${actual.value.id}` : '/empresas', { archivos: true, transformar, exito: () => (logoVista.value = null) });
}

// ===== Acciones =====
function cambiarEstado() {
    const e = actual.value!;
    confirmarYEnviar(
        e.activo ? `¿Desactivar ${e.nombre_corto}?` : `¿Activar ${e.nombre_corto}?`,
        e.activo ? 'Dejará de aparecer para facturar y en la franja de empresas. Sus datos se conservan.' : 'Volverá a estar disponible para facturar.',
        'put', `/empresas/${e.id}/estado`, {}, { aceptar: e.activo ? 'Sí, desactivar' : 'Sí, activar', peligro: e.activo },
    );
}
function borrar() {
    const e = actual.value!;
    eliminar(`/empresas/${e.id}`, e.nombre_corto, `${e.usuarios.length} usuario(s) perderán el acceso. La empresa se conserva en la bitácora de auditoría.`);
}
const modalTraza = ref(false);
</script>

<template>
    <div class="page">
        <PageHeader titulo="Empresas" desc="Datos fiscales, domicilio, cuentas bancarias, giros y series de cada empresa." :icono="Building2">
            <Button class="btn-nuevo" @click="seleccionar(null)"><Plus :size="16" /> Nueva empresa</Button>
        </PageHeader>

        <div class="emp-layout">
            <!-- ===== Empresas registradas ===== -->
            <aside class="panel lista">
                <h2>Empresas registradas</h2>
                <label class="buscar"><Search :size="15" /><input v-model="q" type="search" placeholder="Buscar empresa…" /></label>
                <div class="items">
                    <button v-if="!actualId" type="button" class="item on nueva"><span class="i-ico"><Plus :size="16" /></span><span class="i-txt"><b>{{ form.nombre_corto || 'Nueva empresa' }}</b><small>Sin guardar</small></span></button>
                    <button v-for="e in lista" :key="e.id" type="button" class="item" :class="{ on: e.id === actualId, off: !e.activo }" @click="e.id !== actualId && seleccionar(e)">
                        <span class="i-ico" :style="{ background: e.logo_url ? '#fff' : e.color + '1a', color: e.color }">
                            <img v-if="e.logo_url" :src="e.logo_url" alt="" />
                            <Building2 v-else :size="16" />
                        </span>
                        <span class="i-txt">
                            <b>{{ e.nombre_corto }}</b>
                            <small class="mono">{{ e.rfc }}</small>
                        </span>
                        <span v-if="!e.activo" class="pill bad mini">Inactiva</span>
                        <span v-else class="i-n" v-tooltip.top="'Giros'">{{ e.giros.length }}</span>
                    </button>
                    <p v-if="!lista.length" class="vacio">{{ q ? 'Sin coincidencias.' : 'Aún no hay empresas.' }}</p>
                </div>
            </aside>

            <!-- ===== Datos de la empresa ===== -->
            <section class="panel datos">
                <header class="d-h">
                    <div>
                        <h2>{{ actual ? 'Datos de la empresa' : 'Nueva empresa' }}</h2>
                        <small v-if="actual">{{ actual.razon_social }}</small>
                    </div>
                    <div v-if="actual" class="d-acc">
                        <Button severity="secondary" text size="small" @click="modalTraza = true"><History :size="15" /> Historial</Button>
                        <Button severity="secondary" text size="small" @click="cambiarEstado"><Power :size="15" /> {{ actual.activo ? 'Desactivar' : 'Activar' }}</Button>
                        <Button severity="danger" text size="small" @click="borrar"><Trash2 :size="15" /> Eliminar</Button>
                    </div>
                </header>

                <Pestanas v-model="tab" :pestanas="pestanas" :errores="form.errors" />
                <form class="d-cuerpo" @submit.prevent="guardar">
                    <!-- Información fiscal -->
                    <div v-show="tab === 'fiscal'" class="sec">
                        <h3><FileText :size="16" /> Información fiscal</h3>
                        <div class="form-grid g2">
                            <Campo label="Nombre comercial" req :error="form.errors.nombre_corto"><InputText v-model="form.nombre_corto" maxlength="60" /></Campo>
                            <Campo label="Razón social o nombre fiscal" req info="Tal como aparece en la constancia de situación fiscal." :error="form.errors.razon_social"><InputText v-model="form.razon_social" maxlength="255" style="text-transform: uppercase" /></Campo>
                            <Campo label="RFC" req :error="form.errors.rfc">
                                <span class="con-tag">
                                    <InputText v-model="form.rfc" maxlength="13" class="mono" style="text-transform: uppercase" @input="form.rfc = form.rfc.toUpperCase().replace(/\s/g, '')" />
                                    <em v-if="persona" class="tag">{{ persona === 'moral' ? 'Persona moral' : 'Persona física' }}</em>
                                </span>
                            </Campo>
                            <Campo label="Régimen fiscal" req :error="form.errors.regimen_fiscal">
                                <Select v-model="form.regimen_fiscal" :options="regimenesRfc" option-label="label" option-value="value" placeholder="Selecciona" filter :empty-message="persona ? 'Sin regímenes' : 'Escribe el RFC'" />
                            </Campo>
                        </div>
                        <div class="identidad">
                            <div class="logo-box">
                                <span class="lb-img">
                                    <img v-if="logoEmpresa" :src="logoEmpresa" alt="Logotipo" />
                                    <ImagePlus v-else :size="26" />
                                </span>
                                <div>
                                    <b>Logotipo general</b>
                                    <small>PNG, JPG o WEBP · máx. 2 MB. Se usa en los giros que no tengan logotipo propio.</small>
                                    <div class="lb-acc">
                                        <label class="btn-sec"><ImagePlus :size="14" /> {{ logoEmpresa ? 'Cambiar' : 'Seleccionar archivo' }}<input type="file" accept="image/png,image/jpeg,image/webp" hidden @change="elegirLogo($event, form, (u) => (logoVista = u))" /></label>
                                        <button v-if="logoEmpresa" type="button" class="btn-sec gris" @click="quitarLogo"><X :size="14" /> Quitar</button>
                                    </div>
                                    <small v-if="form.errors.logo" class="err">{{ form.errors.logo }}</small>
                                </div>
                            </div>
                            <div class="color-box">
                                <b>Color de la empresa</b>
                                <small>Para identificarla en el sistema.</small>
                                <div class="swatches">
                                    <button v-for="c in COLORES" :key="c" type="button" class="sw" :class="{ on: form.color === c }" :style="{ background: c }" :aria-label="c" @click="form.color = c" />
                                    <input v-model="form.color" type="color" class="sw-libre" aria-label="Otro color" />
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- Domicilio y contacto -->
                    <div v-show="tab === 'domicilio'" class="sec">
                        <h3><MapPin :size="16" /> Domicilio y contacto</h3>
                        <div class="form-grid dom">
                            <Campo label="Calle" class="s2"><InputText v-model="form.calle" maxlength="120" /></Campo>
                            <div class="nums">
                                <Campo label="Número exterior"><InputText v-model="form.num_exterior" maxlength="15" /></Campo>
                                <Campo label="Número interior"><InputText v-model="form.num_interior" maxlength="15" /></Campo>
                            </div>
                            <Campo label="Código postal" req info="Es el lugar de expedición de los CFDI. Al escribirlo se completa el domicilio." :error="form.errors.codigo_postal">
                                <InputText v-model="form.codigo_postal" inputmode="numeric" maxlength="5" @input="cp.alEscribir(); form.codigo_postal = form.codigo_postal.replace(/\D/g, '')" />
                                <small v-if="cp.mensaje()" class="cp-msg" :class="cp.estadoCp.value">{{ cp.mensaje() }}</small>
                            </Campo>
                            <Campo label="Colonia">
                                <Select v-if="cp.colonias.value.length > 1" v-model="form.colonia" :options="cp.colonias.value" editable filter placeholder="Elige o escribe" />
                                <InputText v-else v-model="form.colonia" maxlength="100" />
                            </Campo>
                            <Campo label="Municipio o ciudad"><InputText v-model="form.municipio" maxlength="100" /></Campo>
                            <Campo label="Estado"><Select v-model="form.estado" :options="estados" placeholder="Selecciona" filter show-clear /></Campo>
                            <Campo label="País"><Select v-model="form.pais" :options="['México']" /></Campo>
                            <Campo label="Teléfono" :error="form.errors.telefono"><InputText v-model="form.telefono" inputmode="numeric" maxlength="10" placeholder="10 dígitos" @input="form.telefono = form.telefono.replace(/\D/g, '')" /></Campo>
                            <Campo label="Correo electrónico" :error="form.errors.correo"><InputText v-model="form.correo" type="email" maxlength="150" /></Campo>
                        </div>
                    </div>

                    <!-- Cuentas bancarias -->
                    <div v-show="tab === 'cuentas'" class="sec">
                        <h3><Landmark :size="16" /> Cuentas bancarias <small v-if="bancosPorCuenta">· {{ bancosPorCuenta }}</small></h3>
                        <p v-if="bancosPorCuenta" class="ayuda">{{ form.cuentas.length }} cuenta(s): {{ bancosPorCuenta }}</p>
                        <div v-if="form.cuentas.length" class="cuentas">
                            <div class="c-cab"><span>Banco</span><span>Alias</span><span>Número de cuenta</span><span>CLABE interbancaria</span><span>Moneda</span><span /></div>
                            <div v-for="(c, i) in form.cuentas" :key="i" class="c-fila">
                                <Select v-model="c.banco" :options="bancos" placeholder="Banco" filter :invalid="!!form.errors[`cuentas.${i}.banco`]" aria-label="Banco" />
                                <InputText v-model="c.alias" maxlength="80" placeholder="Ej. Operación" aria-label="Alias" />
                                <InputText v-model="c.cuenta" inputmode="numeric" maxlength="20" class="mono" aria-label="Número de cuenta" :invalid="!!form.errors[`cuentas.${i}.cuenta`]" @input="c.cuenta = c.cuenta.replace(/\D/g, '')" />
                                <span class="clabe">
                                    <InputText v-model="c.clabe" inputmode="numeric" maxlength="18" class="mono" aria-label="CLABE" :invalid="estadoClabe(c) === 'mal' || !!form.errors[`cuentas.${i}.clabe`]" @input="alCambiarClabe(c)" />
                                    <em v-if="estadoClabe(c)" :class="estadoClabe(c)">{{ estadoClabe(c) === 'ok' ? '✓ válida' : estadoClabe(c) === 'mal' ? 'No válida' : estadoClabe(c) }}</em>
                                </span>
                                <Select v-model="c.moneda" :options="['MXN', 'USD', 'EUR']" aria-label="Moneda" />
                                <button type="button" class="ico-quitar" aria-label="Quitar cuenta" @click="form.cuentas.splice(i, 1)"><Trash2 :size="15" /></button>
                            </div>
                        </div>
                        <p v-else class="ayuda">Sin cuentas registradas. Al escribir la CLABE se detecta el banco.</p>
                        <button type="button" class="btn-add" @click="agregarCuenta"><Plus :size="14" /> Agregar cuenta bancaria</button>
                    </div>

                    <!-- Giros -->
                    <div v-show="tab === 'giros'" class="sec">
                        <h3><Store :size="16" /> Giros y notas de venta <small>· cada giro tiene su serie, consecutivo, logotipo y formato impreso</small></h3>
                        <div class="g-tabs" role="tablist">
                            <button v-for="(g, i) in form.giros" :key="g.id ?? 'n' + i" type="button" role="tab" class="g-tab" :class="{ on: i === giroActivo, err: conError(i) }" :style="{ '--g': g.color }" :aria-selected="i === giroActivo" @click="giroActivo = i">
                                <span class="gt-dot" />
                                <b>{{ g.nombre || 'Giro nuevo' }}</b>
                                <small class="mono">{{ g.serie || '—' }}</small>
                            </button>
                            <button type="button" class="g-tab nuevo" @click="agregarGiro"><Plus :size="14" /> Agregar giro</button>
                        </div>
                        <p v-if="!form.giros.length" class="ayuda">Sin giros. Agrega uno para emitir notas de venta con su propia serie y formato.</p>
                        <div class="giros">
                            <article v-for="(g, i) in form.giros" v-show="i === giroActivo" :key="g.id ?? 'n' + i" class="giro" :style="{ '--g': g.color }">
                                <div class="g-cuerpo">
                                    <div class="g-logo">
                                        <span class="gl-img">
                                            <img v-if="logoGiro(g)" :src="logoGiro(g)!" alt="" />
                                            <img v-else-if="logoEmpresa" :src="logoEmpresa" alt="" class="heredado" />
                                            <ImagePlus v-else :size="20" />
                                        </span>
                                        <small v-if="!logoGiro(g)">{{ logoEmpresa ? 'Usa el logotipo de la empresa' : 'Sin logotipo' }}</small>
                                        <label class="btn-sec"><ImagePlus :size="13" /> {{ logoGiro(g) ? 'Cambiar' : 'Logotipo propio' }}<input type="file" accept="image/png,image/jpeg,image/webp" hidden @change="elegirLogo($event, g, (u) => (g.vista = u))" /></label>
                                        <button v-if="logoGiro(g)" type="button" class="btn-sec gris" @click="quitarLogoGiro(g)"><X :size="13" /> Quitar</button>
                                        <small v-if="form.errors[`giros.${i}.logo`]" class="err">{{ form.errors[`giros.${i}.logo`] }}</small>
                                    </div>
                                    <div class="form-grid g-campos">
                                        <Campo label="Nombre del giro" req :error="form.errors[`giros.${i}.nombre`]"><InputText v-model="g.nombre" maxlength="80" placeholder="Ej. Farmacia, Laboratorio" /></Campo>
                                        <Campo label="Serie" req :error="form.errors[`giros.${i}.serie`]"><InputText v-model="g.serie" maxlength="10" class="mono" style="text-transform: uppercase" @input="g.serie = g.serie.toUpperCase().replace(/[^A-Z0-9]/g, '')" /></Campo>
                                        <div class="nums">
                                            <Campo label="Consecutivo" info="Número de la próxima nota." :error="form.errors[`giros.${i}.folio_siguiente`]"><InputNumber v-model="g.folio_siguiente" :min="1" :max="99999999" :use-grouping="false" /></Campo>
                                            <Campo label="Dígitos"><Select v-model="g.digitos" :options="DIGITOS" /></Campo>
                                        </div>
                                        <Campo label="Color del formato impreso">
                                            <div class="swatches chicos">
                                                <button v-for="c in COLORES" :key="c" type="button" class="sw" :class="{ on: g.color === c }" :style="{ background: c }" :aria-label="c" @click="g.color = c" />
                                                <input v-model="g.color" type="color" class="sw-libre" aria-label="Otro color" />
                                            </div>
                                        </Campo>
                                        <Campo label="Nombre comercial en la nota" info="Si lo dejas vacío se usa el nombre comercial de la empresa."><InputText v-model="g.nombre_comercial" maxlength="120" :placeholder="form.nombre_corto" /></Campo>
                                        <Campo label="Teléfono" :error="form.errors[`giros.${i}.telefono`]"><InputText v-model="g.telefono" inputmode="numeric" maxlength="10" :placeholder="form.telefono || '10 dígitos'" @input="g.telefono = g.telefono.replace(/\D/g, '')" /></Campo>
                                        <Campo label="Correo" :error="form.errors[`giros.${i}.correo`]"><InputText v-model="g.correo" type="email" maxlength="150" :placeholder="form.correo" /></Campo>
                                        <Campo label="Domicilio del giro" info="Si lo dejas vacío se imprime el domicilio de la empresa."><InputText v-model="g.domicilio" maxlength="255" placeholder="Igual que la empresa" /></Campo>
                                        <Campo label="Leyenda al pie de la nota" class="full"><Textarea v-model="g.leyenda" rows="1" maxlength="500" auto-resize placeholder="Ej. Gracias por su compra. No se aceptan devoluciones después de 30 días." /></Campo>
                                    </div>
                                </div>
                                <footer class="g-pie">
                                    <Button severity="secondary" outlined size="small" :disabled="!g.id" v-tooltip.top="g.id ? 'Muestra el formato impreso para revisarlo o descargarlo en PDF' : 'Guarda la empresa para ver la vista previa'" @click="vistaPrevia(g)"><Eye :size="14" /> Vista previa e impresión</Button>
                                    <span class="g-folio">Próxima nota <b class="mono">{{ folioDe(g.serie, g.folio_siguiente, g.digitos) }}</b></span>
                                    <span v-if="g.id && form.isDirty" class="ayuda">La vista previa muestra lo último que guardaste.</span>
                                    <span style="flex: 1" />
                                    <Button severity="danger" text size="small" @click="quitarGiro(i)"><Trash2 :size="14" /> Quitar giro</Button>
                                </footer>
                            </article>
                        </div>
                    </div>

                    <!-- Series de facturación -->
                    <div v-show="tab === 'series'" class="sec">
                        <h3><Hash :size="16" /> Series de facturación <small>· prefijo y folio consecutivo de los CFDI</small></h3>
                        <div class="tipos">
                            <div v-for="t in tipos" :key="t.value" class="tipo">
                                <div class="t-h"><span class="dot" :style="{ background: t.color }" /><b>{{ t.label }}</b><small>{{ t.descripcion }}</small></div>
                                <div v-for="{ s, i } in seriesDe(t.value)" :key="i" class="serie">
                                    <button type="button" class="estrella" :class="{ on: s.predeterminada }" v-tooltip.top="s.predeterminada ? 'Serie predeterminada' : 'Usar como predeterminada'" @click="predeterminar(t.value, i)"><Star :size="15" /></button>
                                    <InputText v-model="s.serie" maxlength="10" class="mono" placeholder="Serie" aria-label="Serie" :invalid="!!form.errors[`series.${i}.serie`]" @input="s.serie = s.serie.toUpperCase().replace(/[^A-Z0-9]/g, '')" />
                                    <InputNumber v-model="s.folio_siguiente" :min="1" :max="99999999" :use-grouping="false" aria-label="Folio siguiente" />
                                    <Select v-model="s.digitos" :options="DIGITOS" aria-label="Dígitos" />
                                    <span class="prev mono">{{ folioDe(s.serie, s.folio_siguiente, s.digitos) }}</span>
                                    <button type="button" class="ico-quitar" aria-label="Quitar serie" @click="quitarSerie(i)"><Trash2 :size="15" /></button>
                                </div>
                                <button type="button" class="btn-add chico" @click="agregarSerie(t.value)"><Plus :size="13" /> Serie</button>
                            </div>
                        </div>
                    </div>
                </form>

                <footer class="d-pie">
                    <small v-if="actual" class="traza"><History :size="13" /> Registrada por {{ actual.creado_por ?? '—' }} · Última modificación: {{ actual.modificado_por ?? '—' }}, {{ actual.modificado }}</small>
                    <small v-else class="traza"><History :size="13" /> Se registrará el usuario que realiza el alta, fecha y hora.</small>
                    <span style="flex: 1" />
                    <Button v-if="form.isDirty" label="Descartar" severity="secondary" text @click="cargar(actual)" />
                    <Button :label="actual ? 'Guardar cambios' : 'Registrar empresa'" :loading="form.processing" @click="guardar"><template #icon><Layers :size="15" /></template></Button>
                </footer>
            </section>
        </div>
    </div>

    <TrazaModal v-model="modalTraza" :sub="actual?.nombre_corto" :url="actual ? `/empresas/${actual.id}` : null" :registro="actual" />

</template>

<style scoped>

.btn-nuevo { display: inline-flex; gap: 7px; padding-inline: 16px; }
.emp-layout { flex: 1; min-height: 0; display: grid; grid-template-columns: 290px minmax(0, 1fr); grid-template-rows: minmax(0, 1fr); gap: 16px; }
.emp-layout > .panel { height: 100%; }
.panel { background: #fff; border: 1px solid var(--line); border-radius: 18px; box-shadow: var(--shadow); min-height: 0; display: flex; flex-direction: column; }

/* Lista */
.lista { padding: 16px 12px; gap: 12px; }
.lista h2, .d-h h2 { font-size: 16px; font-weight: 700; padding: 0 4px; }
.buscar { display: flex; align-items: center; gap: 8px; height: 38px; padding: 0 12px; border: 1px solid var(--line-2); border-radius: 11px; color: var(--ink-3); }
.buscar:focus-within { border-color: #6d5dfc; box-shadow: 0 0 0 3px rgba(109, 93, 252, .12); }
.buscar input { flex: 1; border: 0; outline: 0; font: inherit; font-size: 13.5px; background: none; min-width: 0; }
.items { display: flex; flex-direction: column; gap: 3px; overflow-y: auto; }
.item { display: flex; align-items: center; gap: 10px; padding: 9px 10px; border: 0; border-radius: 12px; background: none; text-align: left; font: inherit; cursor: pointer; transition: background .15s; }
.item:hover { background: var(--surface-2); }
.item.on { background: #efebff; }
.item.on b { color: #3b2bb8; }
.item.off { opacity: .6; }
.i-ico { width: 34px; height: 34px; border-radius: 10px; display: grid; place-items: center; flex-shrink: 0; overflow: hidden; border: 1px solid var(--line); }
.i-ico img { width: 100%; height: 100%; object-fit: contain; }
.item.nueva .i-ico { background: #6d5dfc; color: #fff; border: 0; }
.i-txt { display: flex; flex-direction: column; min-width: 0; flex: 1; }
.i-txt b { font-size: 13.5px; font-weight: 600; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.i-txt small { font-size: 11px; color: var(--ink-3); }
.i-n { font-size: 11px; font-weight: 700; color: var(--ink-3); background: var(--surface-3); border-radius: 99px; padding: 1px 7px; }
.pill.mini { font-size: 10px; padding: 1px 7px; }
.vacio { text-align: center; color: var(--ink-3); font-size: 13px; padding: 16px; }

/* Formulario */
.datos { overflow: hidden; }
.d-h { display: flex; align-items: center; gap: 12px; padding: 14px 18px 10px; border-bottom: 1px solid var(--line); }
.d-h small { padding: 0 4px; font-size: 12px; color: var(--ink-3); }
.d-acc { margin-left: auto; display: flex; gap: 2px; }
.d-acc :deep(.p-button) { gap: 6px; }
.d-cuerpo { flex: 1; overflow-y: auto; padding: 16px 18px; display: flex; flex-direction: column; gap: 18px; }
.sec { display: flex; flex-direction: column; gap: 12px; }
.sec h3 { display: none; }
.form-grid.dom { grid-template-columns: repeat(3, minmax(0, 1fr)); }
.nums { display: grid; grid-template-columns: 1fr 1fr; gap: 10px; }
.con-tag { position: relative; display: block; }
.con-tag .tag { position: absolute; right: 8px; top: 50%; transform: translateY(-50%); font-style: normal; font-size: 10.5px; font-weight: 700; color: #5b47e0; background: #efebff; border-radius: 99px; padding: 2px 8px; }
.cp-msg { font-size: 12px; color: var(--ink-3); }
.cp-msg.ok { color: var(--ok); font-weight: 600; }
.cp-msg.no, .cp-msg.sin-catalogo, .cp-msg.error { color: #b45309; }
.identidad { display: grid; grid-template-columns: minmax(0, 1.4fr) minmax(0, 1fr); gap: 12px; }
.logo-box, .color-box { display: flex; gap: 12px; padding: 12px; border: 1px dashed var(--line-2); border-radius: 14px; }
.color-box { flex-direction: column; gap: 4px; border-style: solid; border-color: var(--line); }
.logo-box b, .color-box b { font-size: 13px; display: block; }
.logo-box small, .color-box small { font-size: 12px; color: var(--ink-3); display: block; }
.lb-img { width: 76px; height: 76px; border-radius: 14px; background: var(--surface-2); display: grid; place-items: center; color: var(--ink-3); overflow: hidden; flex-shrink: 0; border: 1px solid var(--line); }
.lb-img img { width: 100%; height: 100%; object-fit: contain; background: #fff; }
.lb-acc { display: flex; gap: 6px; margin-top: 8px; flex-wrap: wrap; }
.btn-sec { display: inline-flex; align-items: center; gap: 5px; height: 30px; padding: 0 11px; border-radius: 9px; border: 1px solid #d9d2ff; background: #f6f3ff; color: #4c3fd6; font: inherit; font-size: 12px; font-weight: 650; cursor: pointer; white-space: nowrap; }
.btn-sec:hover { background: #efebff; }
.btn-sec.gris { border-color: var(--line-2); background: #fff; color: var(--ink-2); }
.swatches { display: flex; flex-wrap: wrap; gap: 6px; margin-top: 6px; align-items: center; }
.sw { width: 24px; height: 24px; border-radius: 50%; border: 2px solid #fff; box-shadow: 0 0 0 1px var(--line-2); cursor: pointer; transition: transform .12s; }
.sw:hover { transform: scale(1.1); }
.sw.on { box-shadow: 0 0 0 2px var(--ink); }
.sw-libre { width: 28px; height: 28px; border: 0; padding: 0; background: none; cursor: pointer; }
.swatches.chicos .sw { width: 20px; height: 20px; }
.ayuda { margin: 0; font-size: 12.5px; color: var(--ink-3); }
.err { color: var(--bad); font-size: 12px; font-weight: 600; }
.btn-add { align-self: flex-start; display: inline-flex; align-items: center; gap: 6px; height: 34px; padding: 0 14px; border-radius: 10px; border: 1px dashed #b9adff; background: #faf9ff; color: #4c3fd6; font: inherit; font-size: 13px; font-weight: 650; cursor: pointer; }
.btn-add:hover { background: #f1eeff; }
.btn-add.chico { height: 28px; font-size: 12px; padding: 0 10px; }
.ico-quitar { width: 32px; height: 32px; border-radius: 9px; border: 0; background: var(--bad-soft); color: var(--bad); display: grid; place-items: center; cursor: pointer; flex-shrink: 0; }

/* Cuentas */
.cuentas { display: flex; flex-direction: column; gap: 6px; }
.c-cab, .c-fila { display: grid; grid-template-columns: 1.1fr 0.9fr 1fr 1.4fr 108px 32px; gap: 8px; align-items: center; }
.c-cab span { font-size: 11.5px; font-weight: 600; color: var(--ink-3); }
.c-fila :deep(.p-select), .c-fila :deep(.p-inputtext) { width: 100%; }
.clabe { position: relative; display: block; }
.clabe em { position: absolute; right: 8px; top: 50%; transform: translateY(-50%); font-style: normal; font-size: 10.5px; font-weight: 700; color: var(--ink-3); }
.clabe em.ok { color: var(--ok); }
.clabe em.mal { color: var(--bad); }

/* Giros */
.g-tabs { display: flex; flex-wrap: wrap; gap: 6px; padding-bottom: 2px; }
.g-tab { display: inline-flex; align-items: center; gap: 7px; height: 36px; padding: 0 13px; border-radius: 11px; border: 1px solid var(--line); background: #fff; font: inherit; font-size: 13px; cursor: pointer; color: var(--ink-2); transition: all .15s; }
.g-tab:hover { border-color: var(--g, #b9adff); }
.g-tab b { font-weight: 600; max-width: 160px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.g-tab small { font-size: 11px; color: var(--ink-3); background: var(--surface-3); border-radius: 6px; padding: 1px 6px; }
.gt-dot { width: 9px; height: 9px; border-radius: 50%; background: var(--g); }
.g-tab.on { background: color-mix(in srgb, var(--g) 10%, #fff); border-color: var(--g); color: var(--ink); box-shadow: inset 0 -3px 0 var(--g); }
.g-tab.err { border-color: var(--bad); }
.g-tab.err b::after { content: ' •'; color: var(--bad); }
.g-tab.nuevo { border-style: dashed; border-color: #b9adff; background: #faf9ff; color: #4c3fd6; font-weight: 650; }
.giros { display: flex; flex-direction: column; gap: 12px; }
.giro { border-top: 4px solid var(--g) !important; border: 1px solid var(--line); border-radius: 16px; overflow: hidden; background: #fff; }
.g-muestra { display: flex; align-items: center; gap: 10px; padding: 10px 14px; border-bottom: 4px solid var(--g); background: color-mix(in srgb, var(--g) 7%, #fff); }
.gm-logo { width: 38px; height: 38px; border-radius: 10px; background: var(--g); color: #fff; display: grid; place-items: center; overflow: hidden; flex-shrink: 0; }
.gm-logo img { width: 100%; height: 100%; object-fit: contain; background: #fff; }
.gm-txt { display: flex; flex-direction: column; min-width: 0; }
.gm-txt b { color: var(--g); font-size: 14px; }
.gm-txt small { font-size: 11.5px; color: var(--ink-3); }
.gm-folio { margin-left: auto; text-align: right; display: flex; flex-direction: column; }
.gm-folio small { font-size: 10px; text-transform: uppercase; letter-spacing: .05em; color: #fff; background: var(--g); border-radius: 6px; padding: 2px 7px; }
.gm-folio b { font-size: 15px; margin-top: 2px; }
.g-cuerpo { display: grid; grid-template-columns: 130px minmax(0, 1fr); gap: 14px; padding: 14px; }
.g-logo { display: flex; flex-direction: column; align-items: center; gap: 6px; text-align: center; }
.g-logo small { font-size: 11px; color: var(--ink-3); }
.gl-img { width: 96px; height: 96px; border-radius: 14px; border: 1px solid var(--line); background: var(--surface-2); display: grid; place-items: center; overflow: hidden; color: var(--ink-3); }
.gl-img img { width: 100%; height: 100%; object-fit: contain; background: #fff; }
.gl-img img.heredado { opacity: .45; filter: grayscale(.4); }
.g-campos { grid-template-columns: repeat(4, minmax(0, 1fr)); }
.g-folio { font-size: 12.5px; color: var(--ink-3); }
.g-folio b { color: var(--g); font-size: 13.5px; margin-left: 4px; }
.g-pie { display: flex; align-items: center; gap: 10px; padding: 8px 14px; border-top: 1px solid var(--line); background: var(--surface-2); }
.g-pie :deep(.p-button) { gap: 6px; }

/* Series */
.tipos { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 10px; }
.tipo { border: 1px solid var(--line); border-radius: 14px; padding: 10px; display: flex; flex-direction: column; gap: 7px; }
.t-h { display: flex; flex-wrap: wrap; align-items: center; gap: 6px; }
.t-h b { font-size: 13px; }
.t-h small { width: 100%; font-size: 11.5px; color: var(--ink-3); }
.serie { display: grid; grid-template-columns: 26px minmax(0, 1fr) 82px 62px 32px; gap: 6px; align-items: center; }
.serie .prev { grid-column: 2 / 5; font-size: 11.5px; color: var(--ink-3); margin-top: -4px; }
.serie :deep(.p-inputtext), .serie :deep(.p-select), .serie :deep(.p-inputnumber) { width: 100%; min-width: 0; }
.serie :deep(.p-select-label) { padding-inline: 8px; }
.estrella { border: 0; background: none; color: #cfcfd8; cursor: pointer; display: grid; place-items: center; }
.estrella.on { color: #f59e0b; }
.estrella.on :deep(svg) { fill: #f59e0b; }

.d-pie { display: flex; align-items: center; gap: 10px; padding: 12px 18px; border-top: 1px solid var(--line); background: #fff; }
.traza { display: inline-flex; align-items: center; gap: 6px; font-size: 12px; color: var(--ink-3); }

@media (max-width: 1250px) { .tipos { grid-template-columns: minmax(0, 1fr); } .g-campos { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
@media (max-width: 980px) {
    .emp-layout { grid-template-columns: minmax(0, 1fr); }
    .lista .items { max-height: 220px; }
    .form-grid.dom, .identidad, .g-cuerpo { grid-template-columns: minmax(0, 1fr); }
    .c-cab { display: none; }
    .c-fila { grid-template-columns: 1fr 1fr; padding: 10px; border: 1px solid var(--line); border-radius: 12px; }
}
</style>
