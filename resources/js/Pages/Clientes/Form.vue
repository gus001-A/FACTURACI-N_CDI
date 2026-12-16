<script setup lang="ts">
import { Link, router, useForm } from '@inertiajs/vue3';
import { computed, nextTick, onBeforeUnmount, ref, watch } from 'vue';
import Button from 'primevue/button';
import InputText from 'primevue/inputtext';
import Select from 'primevue/select';
import Textarea from 'primevue/textarea';
import { AlertTriangle, ArrowLeft, CheckCircle2, Circle, Eraser, FileScan, FileText, Globe, History, Loader2, MapPin, Phone, RefreshCw, Save, Store, UserPen, UserPlus } from '@lucide/vue';
import PageHeader from '@/Components/PageHeader.vue';
import Campo from '@/Components/Campo.vue';
import { alerta } from '@/alerta';
import { enviar } from '@/acciones';
import { useCodigoPostal } from '@/cp';
import { getJson } from '@/utils';

interface Opcion { value: string; label: string; fisica?: boolean; moral?: boolean; regimenes?: string[] }
const props = defineProps<{
    cliente: (Record<string, any> & { id: number; creado: string; creado_por: string | null; modificado: string; modificado_por: string | null }) | null;
    regimenes: Opcion[]; usos: Opcion[]; paises: Opcion[]; estados: string[]; genericos: { publico: string; extranjero: string };
}>();

const vacio = () => ({
    rfc: '', razon_social: '', nombre_comercial: '', uso_cfdi: null as string | null, regimen_fiscal: null as string | null,
    residencia_fiscal: null as string | null, num_reg_id_trib: '', telefono: '', telefono_ext: '', celular: '', correo: '', correo_alterno: '',
    pais: 'MEX', codigo_postal: '', estado: null as string | null, municipio: '', localidad: '', colonia: '', calle: '', num_exterior: '', num_interior: '', referencia: '',
});
const inicial = { ...vacio(), ...Object.fromEntries(Object.entries(props.cliente ?? {}).filter(([k]) => k in vacio()).map(([k, v]) => [k, v ?? (k in { uso_cfdi: 1, regimen_fiscal: 1, residencia_fiscal: 1, estado: 1 } ? null : '')])) };
const form = useForm(inicial);
const nacional = computed(() => form.pais === 'MEX');
const cp = useCodigoPostal(form as any, () => nacional.value);

// ===== RFC =====
const esPublico = computed(() => form.rfc === props.genericos.publico);
const esExtranjero = computed(() => form.rfc === props.genericos.extranjero);
const generico = computed(() => esPublico.value || esExtranjero.value);
const persona = computed(() => (generico.value ? null : form.rfc.length === 12 ? 'moral' : form.rfc.length === 13 ? 'fisica' : null));
const RFC_RE = /^([A-ZÑ&]{3,4})(\d{6})([A-Z\d]{3})$/u;

/** Dígito verificador de la homoclave (mismo cálculo que el servidor). */
function verificador(rfc: string) {
    const dic = '0123456789ABCDEFGHIJKLMN&OPQRSTUVWXYZ Ñ';
    const c = [...(rfc.length === 12 ? ' ' + rfc : rfc)];
    const suma = c.slice(0, 12).reduce((s, ch, i) => s + dic.indexOf(ch) * (13 - i), 0);
    const m = suma % 11;
    return m === 0 ? '0' : 11 - m === 10 ? 'A' : String(11 - m);
}
const estadoRfc = computed(() => {
    if (!form.rfc) return '';
    if (generico.value) return 'generico';
    if (!RFC_RE.test(form.rfc)) return form.rfc.length >= 12 ? 'formato' : 'incompleto';
    return verificador(form.rfc) === form.rfc.slice(-1) ? 'ok' : 'digito';
});

// Aviso de RFC ya registrado en el catálogo
const duplicado = ref<{ existe: { id: number; razon_social: string } | null }>({ existe: null });
let pedido = 0;
watch(() => form.rfc, async (rfc) => {
    duplicado.value = { existe: null };
    if (estadoRfc.value !== 'ok') return;
    const mio = ++pedido;
    try {
        const r = await getJson<typeof duplicado.value>(`/clientes/rfc?rfc=${encodeURIComponent(rfc)}${props.cliente ? `&ignorar=${props.cliente.id}` : ''}`);
        if (mio === pedido) duplicado.value = r;
    } catch { /* el servidor volverá a validar al guardar */ }
}, { immediate: true });


function usarGenerico(tipo: 'publico' | 'extranjero') {
    form.rfc = props.genericos[tipo];
    form.regimen_fiscal = '616';
    form.uso_cfdi = 'S01';
    if (tipo === 'publico') {
        form.razon_social = 'PUBLICO EN GENERAL';
        form.nombre_comercial ||= 'Público en general';
        form.pais = 'MEX';
    }
}
watch(esExtranjero, (si) => {
    if (si && form.pais === 'MEX') form.pais = form.residencia_fiscal ?? 'USA';
});
watch(() => form.residencia_fiscal, (p) => {
    if (esExtranjero.value && p && form.pais === 'MEX') form.pais = p;
});

// ===== Régimen y uso CFDI compatibles =====
const regimenesRfc = computed(() => {
    if (generico.value) return props.regimenes.filter((r) => r.value === '616');
    return props.regimenes.filter((r) => !persona.value || (persona.value === 'moral' ? r.moral : r.fisica));
});
const usosRfc = computed(() => {
    if (generico.value) return props.usos.filter((u) => u.value === 'S01');
    return props.usos.filter((u) => (!persona.value || (persona.value === 'moral' ? u.moral : u.fisica)) && (!form.regimen_fiscal || u.regimenes?.includes(form.regimen_fiscal)));
});
watch(regimenesRfc, (l) => {
    if (form.regimen_fiscal && !l.some((r) => r.value === form.regimen_fiscal)) form.regimen_fiscal = null;
});
watch(usosRfc, (l) => {
    if (form.uso_cfdi && !l.some((u) => u.value === form.uso_cfdi)) form.uso_cfdi = null;
    if (!form.uso_cfdi && l.length === 1) form.uso_cfdi = l[0].value;
});

// ===== Razón social sin régimen capital (CFDI 4.0) =====
const REGIMEN_CAPITAL = /[\s,]+(S\.?\s?A\.?\s?P\.?\s?I\.?|S\.?\s?A\.?\s?B\.?|S\.?\s?A\.?|S\.?\s?DE\s?R\.?\s?L\.?|S\.?\s?C\.?|A\.?\s?C\.?|S\.?\s?A\.?\s?S\.?|S\.?\s?C\.?\s?P\.?)(\s+DE\s+(C\.?\s?V\.?|R\.?\s?L\.?|I\.?\s?P\.?))*\.?$/u;
const conRegimenCapital = computed(() => persona.value === 'moral' && REGIMEN_CAPITAL.test(form.razon_social.trim().toUpperCase()));
function quitarRegimenCapital() {
    form.razon_social = form.razon_social.trim().toUpperCase().replace(REGIMEN_CAPITAL, '').trim();
}
function alSalirRazon() {
    form.razon_social = form.razon_social.toUpperCase().replace(/\s+/g, ' ').trim();
    if (!form.nombre_comercial && form.razon_social && !generico.value) {
        form.nombre_comercial = form.razon_social.replace(REGIMEN_CAPITAL, '').toLowerCase().replace(/(^|\s)\S/g, (l) => l.toUpperCase());
    }
}

// ===== Constancia de situación fiscal (PDF del SAT) =====
interface Constancia {
    rfc: string; persona: string; razon_social: string | null; nombre_comercial: string | null; regimen_fiscal: string | null; regimenes: string[];
    codigo_postal: string | null; calle: string | null; num_exterior: string | null; num_interior: string | null; colonia: string | null; localidad: string | null;
    municipio: string | null; estado: string | null; referencia: string | null; correo: string | null; id_cif: string | null; estatus: string | null;
    telefono: string | null; celular: string | null;
}
const leyendo = ref(false);
const arrastrando = ref(false);
const leida = ref<(Constancia & { archivo: string }) | null>(null);
// Vista previa del PDF que se subió (solo en el navegador; el archivo no se guarda)
const pdf = ref<{ url: string; nombre: string; peso: string } | null>(null);
function mostrarPdf(f: File) {
    if (pdf.value) URL.revokeObjectURL(pdf.value.url);
    pdf.value = { url: URL.createObjectURL(f), nombre: f.name, peso: f.size > 1024 * 1024 ? `${(f.size / 1024 / 1024).toFixed(1)} MB` : `${Math.max(1, Math.round(f.size / 1024))} KB` };
}
onBeforeUnmount(() => pdf.value && URL.revokeObjectURL(pdf.value.url));
const inputPdf = ref<HTMLInputElement>();
const MENORES = new Set(['de', 'del', 'la', 'las', 'los', 'el', 'y', 'e', 'en']);
const titulo = (t: string) => t.toLowerCase().split(' ').map((p, i) => (i > 0 && MENORES.has(p) ? p : p.charAt(0).toUpperCase() + p.slice(1))).join(' ');

async function leerConstancia(f?: File | null) {
    arrastrando.value = false;
    if (!f) return;
    if (f.type !== 'application/pdf' && !f.name.toLowerCase().endsWith('.pdf')) return alerta.error('Formato no válido', 'La constancia debe ser el PDF que descargas del portal del SAT.');
    if (f.size > 5 * 1024 * 1024) return alerta.error('Archivo muy pesado', 'La constancia debe pesar máximo 5 MB.');
    mostrarPdf(f);
    leyendo.value = true;
    try {
        const datos = new FormData();
        datos.append('archivo', f);
        const xsrf = decodeURIComponent(document.cookie.match(/XSRF-TOKEN=([^;]+)/)?.[1] ?? '');
        const r = await fetch('/clientes/constancia', { method: 'POST', body: datos, credentials: 'same-origin', headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-XSRF-TOKEN': xsrf } });
        const j = await r.json().catch(() => ({}));
        if (!r.ok) return alerta.error('No se pudo leer la constancia', j.errors?.archivo?.[0] ?? j.message ?? `Error ${r.status}`);
        leida.value = { ...(j as Constancia), archivo: f.name };
        await aplicarConstancia(j as Constancia);
    } catch {
        alerta.error('No se pudo leer la constancia', 'Revisa tu conexión e inténtalo de nuevo.');
    } finally {
        leyendo.value = false;
    }
}
async function aplicarConstancia(c: Constancia) {
    form.clearErrors();
    form.rfc = c.rfc;
    form.razon_social = c.razon_social ?? form.razon_social;
    form.nombre_comercial = c.nombre_comercial ? titulo(c.nombre_comercial) : form.nombre_comercial || (c.razon_social ? titulo(c.razon_social) : '');
    form.regimen_fiscal = c.regimen_fiscal;
    form.uso_cfdi = null;
    form.pais = 'MEX';
    form.residencia_fiscal = null;
    form.num_reg_id_trib = '';
    // Domicilio fiscal tal como está en el SAT
    for (const k of ['calle', 'num_exterior', 'num_interior', 'colonia', 'localidad', 'municipio', 'referencia'] as const) (form as any)[k] = c[k] ? titulo(c[k]!) : '';
    form.estado = c.estado;
    form.codigo_postal = c.codigo_postal ?? '';
    if (c.correo) form.correo = c.correo;
    if (c.telefono) form.telefono = c.telefono;
    if (c.celular) form.celular = c.celular;
    // Uso CFDI sugerido: «Gastos en general» si es válido para su régimen; si solo hay uno posible, ese
    await nextTick();
    form.uso_cfdi = usosRfc.value.find((u) => u.value === 'G03')?.value ?? (usosRfc.value.length === 1 ? usosRfc.value[0].value : null);
}
/** Lo que se llenó con la constancia, para la lista de comprobación. */
const tomados = computed(() => {
    if (!leida.value) return [];
    const c = leida.value;
    return [
        { txt: 'RFC', ok: !!c.rfc }, { txt: 'Razón social', ok: !!c.razon_social }, { txt: 'Régimen fiscal', ok: !!c.regimen_fiscal },
        { txt: 'Uso CFDI (sugerido)', ok: !!form.uso_cfdi }, { txt: 'Código postal fiscal', ok: !!c.codigo_postal },
        { txt: 'Calle y número', ok: !!(c.calle || c.num_exterior) }, { txt: 'Colonia', ok: !!c.colonia }, { txt: 'Municipio y estado', ok: !!(c.municipio && c.estado) },
        { txt: 'Correo', ok: !!c.correo }, { txt: 'Teléfono', ok: !!(c.telefono || c.celular) },
    ];
});
const nombreRegimen = (clave: string) => props.regimenes.find((r) => r.value === clave)?.label ?? clave;


// ===== Guardar / limpiar =====
function guardar() {
    enviar(form, props.cliente ? 'put' : 'post', props.cliente ? `/clientes/${props.cliente.id}` : '/clientes');
}
async function limpiar() {
    if (form.isDirty && !(await alerta.confirmar('¿Limpiar el formulario?', 'Se borrarán los datos que capturaste.', { aceptar: 'Sí, limpiar', peligro: true }))) return;
    Object.assign(form, vacio());
    form.clearErrors();
    leida.value = null;
    if (pdf.value) URL.revokeObjectURL(pdf.value.url);
    pdf.value = null;
}
async function volver() {
    if (form.isDirty && !(await alerta.confirmar('¿Salir sin guardar?', 'Hay cambios sin guardar.', { aceptar: 'Sí, salir', peligro: true }))) return;
    router.visit('/clientes');
}
const digitos = (k: 'telefono' | 'telefono_ext' | 'celular') => ((form as any)[k] = (form as any)[k].replace(/\D/g, ''));
</script>

<template>
    <div class="page">
        <PageHeader :titulo="cliente ? 'Editar cliente' : 'Agregar cliente'" desc="Catálogo general: cualquier empresa podrá facturarle. Los datos deben coincidir con la constancia de situación fiscal del cliente." :icono="cliente ? UserPen : UserPlus">
            <Button severity="secondary" outlined @click="volver"><ArrowLeft :size="16" /> Lista de clientes</Button>
        </PageHeader>

        <section class="panel cf">
            <form class="cf-cuerpo" @submit.prevent="guardar">
                <div class="principal">
                    <!-- ===== Datos fiscales ===== -->
                    <div class="sec">
                        <div class="sec-h">
                            <h3><FileText :size="16" /> Datos fiscales</h3>
                            <div class="atajos">
                                <span>Atajos:</span>
                                <button type="button" class="chip" :class="{ on: esPublico }" @click="usarGenerico('publico')"><Store :size="13" /> Público en general</button>
                                <button type="button" class="chip" :class="{ on: esExtranjero }" @click="usarGenerico('extranjero')"><Globe :size="13" /> Cliente extranjero</button>
                            </div>
                        </div>
                        <div class="form-grid g3">
                            <Campo label="RFC" req :error="form.errors.rfc">
                                <span class="con-tag">
                                    <InputText v-model="form.rfc" maxlength="13" class="mono" placeholder="AAAA010203AAA" style="text-transform: uppercase" :invalid="['digito', 'formato'].includes(estadoRfc)"
                                        @input="form.rfc = form.rfc.toUpperCase().replace(/[^A-ZÑ&0-9]/g, '')" />
                                    <em v-if="persona" class="tag">{{ persona === 'moral' ? 'Persona moral' : 'Persona física' }}</em>
                                    <em v-else-if="generico" class="tag azul">{{ esPublico ? 'Genérico nacional' : 'Genérico extranjero' }}</em>
                                </span>
                                <small v-if="estadoRfc === 'digito' && !form.errors.rfc" class="aviso mal">El último carácter no corresponde al dígito verificador; revisa el RFC.</small>
                                <small v-else-if="estadoRfc === 'formato' && !form.errors.rfc" class="aviso mal">Formato no válido: 4 letras (3 si es moral), 6 dígitos de fecha y 3 de homoclave.</small>
                                <small v-else-if="estadoRfc === 'ok'" class="aviso ok">✓ RFC con formato y dígito verificador correctos</small>
                            </Campo>
                            <Campo label="Razón social" req info="Tal como aparece en la constancia de situación fiscal, sin el régimen capital (S.A. de C.V., etc.)." :error="form.errors.razon_social">
                                <InputText v-model="form.razon_social" maxlength="255" placeholder="Razón social" style="text-transform: uppercase" :disabled="esPublico" @blur="alSalirRazon" />
                                <small v-if="conRegimenCapital && !form.errors.razon_social" class="aviso warn">
                                    <AlertTriangle :size="12" /> En CFDI 4.0 va sin el régimen capital.
                                    <button type="button" class="lnk" @click="quitarRegimenCapital">Quitarlo</button>
                                </small>
                            </Campo>
                            <Campo label="Nombre comercial" req :error="form.errors.nombre_comercial"><InputText v-model="form.nombre_comercial" maxlength="255" placeholder="Nombre comercial" /></Campo>

                            <Campo label="Régimen fiscal" req :error="form.errors.regimen_fiscal">
                                <Select v-model="form.regimen_fiscal" :options="regimenesRfc" option-label="label" option-value="value" placeholder="Sin selección" filter :empty-message="persona || generico ? 'Sin regímenes' : 'Escribe primero el RFC'" />
                            </Campo>
                            <Campo label="Uso CFDI" req info="Solo se muestran los usos válidos para el tipo de persona y el régimen elegidos." :error="form.errors.uso_cfdi">
                                <Select v-model="form.uso_cfdi" :options="usosRfc" option-label="label" option-value="value" placeholder="Sin selección" filter :empty-message="form.regimen_fiscal ? 'Sin usos para ese régimen' : 'Elige primero el régimen'" />
                            </Campo>
                            <Campo label="Código postal fiscal" :req="!generico && nacional" :info="nacional ? 'Es el domicilio fiscal del receptor en el CFDI. Al escribirlo se completan estado, municipio, localidad y colonias (catálogo SEPOMEX).' : undefined" :error="form.errors.codigo_postal">
                                <InputText v-model="form.codigo_postal" :inputmode="nacional ? 'numeric' : 'text'" :maxlength="nacional ? 5 : 10" placeholder="12345" @input="cp.alEscribir(); nacional && (form.codigo_postal = form.codigo_postal.replace(/\D/g, ''))" />
                                <small v-if="nacional && cp.mensaje()" class="cp-msg" :class="cp.estadoCp.value">{{ cp.mensaje() }}</small>
                                <small v-else-if="generico" class="cp-msg">Al facturar se usará el lugar de expedición de la empresa emisora.</small>
                            </Campo>
                            <template v-if="esExtranjero">
                                <Campo label="Residencia fiscal" req :error="form.errors.residencia_fiscal">
                                    <Select v-model="form.residencia_fiscal" :options="paises.filter((p) => p.value !== 'MEX')" option-label="label" option-value="value" placeholder="Sin selección" filter />
                                </Campo>
                                <Campo label="No. de registro tributario" req info="Tax ID del cliente en su país." :error="form.errors.num_reg_id_trib"><InputText v-model="form.num_reg_id_trib" maxlength="40" class="mono" placeholder="Número de registro tributario" /></Campo>
                            </template>
                        </div>
                        <div v-if="duplicado.existe" class="banda bad">
                            <AlertTriangle :size="16" /> Ya está registrado <b>{{ duplicado.existe.razon_social }}</b> con este RFC.
                            <Link :href="`/clientes/${duplicado.existe.id}/editar`" class="lnk">Abrir ese cliente</Link>
                        </div>
                    </div>

                    <!-- ===== Contacto ===== -->
                    <div class="sec">
                        <div class="sec-h"><h3><Phone :size="16" /> Contacto</h3></div>
                        <div class="form-grid g4">
                            <Campo label="Teléfono" :error="form.errors.telefono || form.errors.telefono_ext">
                                <div class="tel">
                                    <InputText v-model="form.telefono" inputmode="numeric" maxlength="10" placeholder="10 dígitos" @input="digitos('telefono')" />
                                    <InputText v-model="form.telefono_ext" inputmode="numeric" maxlength="6" placeholder="Ext." aria-label="Extensión" @input="digitos('telefono_ext')" />
                                </div>
                            </Campo>
                            <Campo label="Celular" :error="form.errors.celular"><InputText v-model="form.celular" inputmode="numeric" maxlength="10" placeholder="10 dígitos" @input="digitos('celular')" /></Campo>
                            <Campo label="Correo electrónico" info="Aquí se enviarán sus facturas." :error="form.errors.correo"><InputText v-model="form.correo" type="email" maxlength="150" placeholder="ejemplo@sucorreo.com" /></Campo>
                            <Campo label="Correo alterno" :error="form.errors.correo_alterno"><InputText v-model="form.correo_alterno" type="email" maxlength="150" placeholder="ejemplo@sucorreo.com" /></Campo>
                        </div>
                    </div>

                    <!-- ===== Domicilio fiscal ===== -->
                    <div class="sec">
                        <div class="sec-h"><h3><MapPin :size="16" /> Domicilio fiscal</h3></div>
                        <div class="form-grid g4">
                            <Campo label="País"><Select v-model="form.pais" :options="paises" option-label="label" option-value="value" filter /></Campo>
                            <Campo label="Estado" :error="form.errors.estado">
                                <Select v-if="nacional" v-model="form.estado" :options="estados" placeholder="Sin seleccionar" filter show-clear />
                                <InputText v-else v-model="form.estado" maxlength="60" placeholder="Estado o provincia" />
                            </Campo>
                            <Campo label="Municipio"><InputText v-model="form.municipio" maxlength="100" /></Campo>
                            <Campo label="Localidad"><InputText v-model="form.localidad" maxlength="100" /></Campo>
                            <Campo label="Colonia">
                                <Select v-if="nacional && cp.colonias.value.length > 1" v-model="form.colonia" :options="cp.colonias.value" editable filter placeholder="Sin seleccionar" />
                                <InputText v-else v-model="form.colonia" maxlength="100" />
                            </Campo>
                            <Campo label="Calle"><InputText v-model="form.calle" maxlength="120" placeholder="Nombre de la calle" /></Campo>
                            <div class="nums">
                                <Campo label="No. exterior"><InputText v-model="form.num_exterior" maxlength="15" placeholder="Exterior" /></Campo>
                                <Campo label="No. interior"><InputText v-model="form.num_interior" maxlength="15" placeholder="Interior" /></Campo>
                            </div>
                            <Campo label="Referencia"><Textarea v-model="form.referencia" rows="1" auto-resize maxlength="255" placeholder="Referencia del domicilio" /></Campo>
                        </div>
                    </div>
                </div>

                <!-- ===== Constancia de situación fiscal ===== -->
                <aside class="lado">
                    <input ref="inputPdf" type="file" accept="application/pdf,.pdf" hidden :disabled="leyendo" @change="leerConstancia(($event.target as HTMLInputElement).files?.[0]); ($event.target as HTMLInputElement).value = ''" />
                    <label v-if="!pdf" class="csf" :class="{ arrastrando }" @dragover.prevent="arrastrando = true" @dragleave.prevent="arrastrando = false" @drop.prevent="leerConstancia($event.dataTransfer?.files?.[0])" @click.prevent="inputPdf?.click()">
                        <span class="csf-ico"><FileScan :size="24" /></span>
                        <b>Llenar con la constancia de situación fiscal</b>
                        <small>Arrastra aquí el PDF que descarga el cliente del portal del SAT o haz clic para elegirlo. Se llenan RFC, nombre, régimen, uso CFDI sugerido, domicilio fiscal, correo y teléfonos.</small>
                        <span class="btn-sec">Elegir PDF</span>
                        <small class="nota">El archivo solo se lee; no se guarda.</small>
                    </label>
                    <div v-else class="csf-vista" @dragover.prevent="arrastrando = true" @dragleave.prevent="arrastrando = false" @drop.prevent="leerConstancia($event.dataTransfer?.files?.[0])">
                        <div class="csf-cab">
                            <span class="csf-ico chico"><Loader2 v-if="leyendo" :size="16" class="gira" /><FileScan v-else :size="16" /></span>
                            <span class="csf-nom"><b :title="pdf.nombre">{{ pdf.nombre }}</b><small>{{ leyendo ? 'Leyendo la constancia…' : `${pdf.peso} · vista previa` }}</small></span>
                            <button type="button" class="btn-sec" :disabled="leyendo" @click="inputPdf?.click()"><RefreshCw :size="13" /> Cambiar</button>
                        </div>
                        <iframe :src="`${pdf.url}#toolbar=0&navpanes=0&view=FitH`" title="Vista previa de la constancia" class="csf-pdf" :class="{ arrastrando }" />
                        <div v-if="leida" class="tomados">
                            <b><CheckCircle2 :size="14" /> Datos tomados de la constancia<template v-if="leida.id_cif"> · idCIF {{ leida.id_cif }}</template></b>
                            <ul>
                                <li v-for="t in tomados" :key="t.txt" :class="{ no: !t.ok }"><CheckCircle2 v-if="t.ok" :size="13" /><Circle v-else :size="13" /> {{ t.txt }}</li>
                            </ul>
                            <span v-if="leida.estatus && !/^activo$/i.test(leida.estatus)" class="pill warn"><AlertTriangle :size="12" /> Estatus en el padrón: {{ leida.estatus }}</span>
                            <span v-if="!leida.regimen_fiscal" class="pill warn">No se reconoció el régimen: elígelo a mano</span>
                            <div v-if="leida.regimenes.length > 1" class="regs">
                                Tiene {{ leida.regimenes.length }} regímenes; elige con cuál se le factura:
                                <button v-for="r in leida.regimenes" :key="r" type="button" class="chip" :class="{ on: form.regimen_fiscal === r }" @click="form.regimen_fiscal = r">{{ nombreRegimen(r) }}</button>
                            </div>
                            <small class="muted">Revisa los datos, completa lo que falte y guarda.</small>
                        </div>
                    </div>
                </aside>
            </form>

            <footer class="cf-pie">
                <small v-if="cliente" class="traza"><History :size="13" /> Registrado por {{ cliente.creado_por ?? '—' }} el {{ cliente.creado }} · Última modificación: {{ cliente.modificado_por ?? '—' }}, {{ cliente.modificado }}</small>
                <small v-else class="traza"><History :size="13" /> Se registrará el usuario que realiza el alta, fecha y hora.</small>
                <span style="flex: 1" />
                <Button severity="secondary" text @click="limpiar"><Eraser :size="15" /> Limpiar</Button>
                <Button severity="secondary" outlined label="Cancelar" @click="volver" />
                <Button :loading="form.processing" @click="guardar"><Save :size="15" /> {{ cliente ? 'Guardar cambios' : 'Registrar cliente' }}</Button>
            </footer>
        </section>
    </div>
</template>

<style scoped>
.cf { flex: 1; min-height: 0; display: flex; flex-direction: column; overflow: hidden; background: #fff; border: 1px solid var(--line); border-radius: 18px; box-shadow: var(--shadow); }
.cf-cuerpo { flex: 1; overflow-y: auto; padding: 18px 20px; display: grid; grid-template-columns: minmax(0, 1fr) 360px; gap: 22px; align-items: start; }
.principal { display: flex; flex-direction: column; gap: 18px; min-width: 0; }
.sec { display: flex; flex-direction: column; gap: 10px; }
.sec + .sec { border-top: 1px solid var(--line); padding-top: 16px; }
.sec-h { display: flex; align-items: center; justify-content: space-between; gap: 12px; flex-wrap: wrap; }
.sec-h h3 { margin: 0; display: flex; align-items: center; gap: 8px; font-size: 13px; text-transform: uppercase; letter-spacing: .05em; color: #4c3fd6; }
.form-grid.g3 { grid-template-columns: repeat(3, minmax(0, 1fr)); }
.form-grid.g4 { grid-template-columns: repeat(4, minmax(0, 1fr)); }
.atajos { display: flex; align-items: center; gap: 8px; flex-wrap: wrap; font-size: 12.5px; color: var(--ink-3); }
.chip { display: inline-flex; align-items: center; gap: 6px; height: 30px; padding: 0 12px; border-radius: 99px; border: 1px solid var(--line-2); background: #fff; font: inherit; font-size: 12.5px; font-weight: 600; color: var(--ink-2); cursor: pointer; }
.chip:hover { border-color: #b9adff; }
.chip.on { background: #efebff; border-color: #6d5dfc; color: #3b2bb8; }
.con-tag { position: relative; display: block; }
.con-tag .tag { position: absolute; right: 8px; top: 50%; transform: translateY(-50%); font-style: normal; font-size: 10.5px; font-weight: 700; color: #5b47e0; background: #efebff; border-radius: 99px; padding: 2px 8px; }
.con-tag .tag.azul { color: #1d4ed8; background: #dbeafe; }
.aviso { display: flex; align-items: center; gap: 5px; flex-wrap: wrap; font-size: 12px; }
.aviso.ok { color: var(--ok); font-weight: 600; }
.aviso.mal { color: var(--bad); font-weight: 600; }
.aviso.warn { color: #b45309; font-weight: 600; }
.lnk { border: 0; background: none; padding: 0; font: inherit; font-weight: 700; color: #4c3fd6; cursor: pointer; text-decoration: underline; display: inline-flex; align-items: center; gap: 4px; }
.tel { display: grid; grid-template-columns: minmax(0, 1fr) 70px; gap: 6px; }
.nums { display: grid; grid-template-columns: 1fr 1fr; gap: 10px; }
.banda { display: flex; align-items: center; gap: 8px; flex-wrap: wrap; padding: 10px 14px; border-radius: 12px; font-size: 13px; }
.banda.bad { background: var(--bad-soft); color: #991b1b; }
.regs { display: flex; flex-wrap: wrap; align-items: center; gap: 6px; font-size: 12.5px; }

.lado { position: sticky; top: 0; display: flex; flex-direction: column; gap: 10px; }
.csf { display: flex; flex-direction: column; align-items: center; text-align: center; gap: 8px; padding: 28px 20px; border: 2px dashed #c9bfff; border-radius: 16px; background: #faf9ff; cursor: pointer; transition: all .15s; }
.csf:hover, .csf.arrastrando { border-color: #6d5dfc; background: #f1eeff; }
.csf b { font-size: 14px; color: #2a1f7a; }
.csf small { font-size: 12px; color: var(--ink-3); line-height: 1.45; }
.csf .nota { font-size: 11.5px; }
.csf-ico { width: 52px; height: 52px; border-radius: 14px; background: linear-gradient(135deg, #6d5dfc, #ec4899); color: #fff; display: grid; place-items: center; flex-shrink: 0; }
.csf-ico.chico { width: 34px; height: 34px; border-radius: 10px; }
.csf-vista { display: flex; flex-direction: column; gap: 10px; border: 1px solid var(--line); border-radius: 16px; padding: 10px; background: #faf9ff; }
.csf-cab { display: flex; align-items: center; gap: 10px; }
.csf-nom { flex: 1; min-width: 0; display: flex; flex-direction: column; }
.csf-nom b { font-size: 13px; color: #2a1f7a; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.csf-nom small { font-size: 11.5px; color: var(--ink-3); }
.csf-pdf { width: 100%; height: 420px; border: 1px solid var(--line); border-radius: 10px; background: #525659; }
.csf-pdf.arrastrando { outline: 2px dashed #6d5dfc; }
.tomados { display: flex; flex-direction: column; gap: 8px; font-size: 12.5px; }
.tomados > b { display: flex; align-items: center; gap: 6px; color: #065f46; }
.tomados ul { list-style: none; margin: 0; padding: 0; display: grid; grid-template-columns: 1fr 1fr; gap: 4px 10px; }
.tomados li { display: flex; align-items: center; gap: 5px; color: #065f46; }
.tomados li.no { color: var(--ink-3); }
.btn-sec { display: inline-flex; align-items: center; gap: 5px; height: 32px; padding: 0 14px; border-radius: 9px; border: 1px solid #d9d2ff; background: #fff; color: #4c3fd6; font: inherit; font-size: 12.5px; font-weight: 650; white-space: nowrap; cursor: pointer; }
.gira { animation: gira 1s linear infinite; }
@keyframes gira { to { transform: rotate(360deg); } }
.cp-msg { font-size: 12px; color: var(--ink-3); }
.cp-msg.ok { color: var(--ok); font-weight: 600; }
.cp-msg.no, .cp-msg.sin-catalogo, .cp-msg.error { color: #b45309; }
.cf-pie { display: flex; align-items: center; gap: 10px; padding: 12px 20px; border-top: 1px solid var(--line); }
.cf-pie :deep(.p-button) { gap: 6px; }
.traza { display: inline-flex; align-items: center; gap: 6px; font-size: 12px; color: var(--ink-3); }
:deep(.page-h .p-button) { gap: 7px; }
@media (max-width: 1300px) { .form-grid.g4 { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
@media (max-width: 1100px) { .cf-cuerpo { grid-template-columns: minmax(0, 1fr); } .lado { position: static; } .form-grid.g3 { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
@media (max-width: 700px) { .form-grid.g3, .form-grid.g4 { grid-template-columns: minmax(0, 1fr); } .cf-pie { flex-wrap: wrap; } }
</style>
