<script setup lang="ts">
import { router, useForm } from '@inertiajs/vue3';
import { computed, nextTick, ref, watch } from 'vue';
import Button from 'primevue/button';
import Select from 'primevue/select';
import InputText from 'primevue/inputtext';
import Checkbox from 'primevue/checkbox';
import {
    AlertTriangle, Boxes, BriefcaseBusiness, CheckCircle2, CircleOff, CloudUpload, Download, FileSpreadsheet, History, Info, LoaderCircle, Package, PackagePlus, Pencil, Power, Receipt, Search, Tag, Trash2, X,
} from '@lucide/vue';
import PageHeader from '@/Components/PageHeader.vue';
import TablaApp, { type Col } from '@/Components/TablaApp.vue';
import Modal from '@/Components/Modal.vue';
import Campo from '@/Components/Campo.vue';
import TrazaModal from '@/Components/TrazaModal.vue';
import { enviar, confirmarYEnviar, eliminar } from '@/acciones';
import { alerta } from '@/alerta';
import { fecha, getJson } from '@/utils';

interface Articulo {
    id: number; codigo: string; descripcion: string; detalle: string | null; lote: string | null; caducidad: string | null; tipo: 'producto' | 'servicio'; tipo_txt: string; clave_prod_serv: string; producto_sat: string | null;
    clave_unidad: string; unidad: string | null; precio: number; precio_iva: number; objeto_imp: string; iva: string; iva_txt: string;
    giro_id: number | null; giro: string | null; color: string | null; activo: boolean; estado_txt: string; usos: number;
    creado: string | null; creado_por: string | null; modificado: string | null; modificado_por: string | null;
}
interface ClaveSat { clave: string; descripcion: string }
interface Unidad { clave: string; nombre: string; simbolo: string | null }
type Op = { value: string; label: string };

const props = defineProps<{
    empresa: { id: number; nombre_corto: string }; articulos: Articulo[]; giros: { id: number; nombre: string; serie: string; color: string }[];
    unidades: Unidad[]; comunes: ClaveSat[]; objetos: Op[]; ivas: Op[]; satCompleto: boolean; siguienteCodigo: string; puedeEliminar: boolean;
    empresas: { id: number; nombre_corto: string }[];
}>();

const dinero = (n: number) => n.toLocaleString('es-MX', { style: 'currency', currency: 'MXN' });

// ===== Indicadores =====
const activos = computed(() => props.articulos.filter((a) => a.activo));
const productos = computed(() => activos.value.filter((a) => a.tipo === 'producto').length);
const servicios = computed(() => activos.value.filter((a) => a.tipo === 'servicio').length);
const genericos = computed(() => activos.value.filter((a) => a.clave_prod_serv === '01010101').length);

// ===== Tabla =====
const columnas: Col[] = [
    { key: 'codigo', label: 'Código', tipo: 'mono', ancho: '105px' },
    { key: 'descripcion', label: 'Artículo', valor: (a: Articulo) => `${a.descripcion} ${a.tipo_txt} ${a.giro ?? ''}`, ancho: '250px' },
    { key: 'clave_prod_serv', label: 'Clave SAT', valor: (a: Articulo) => `${a.clave_prod_serv} ${a.producto_sat ?? ''}`, ancho: '210px' },
    { key: 'clave_unidad', label: 'Unidad', valor: (a: Articulo) => `${a.clave_unidad} ${a.unidad ?? ''}`, ancho: '125px' },
    { key: 'lote', label: 'Lote / caducidad', valor: (a: Articulo) => `${a.lote ?? ''} ${a.caducidad ? fecha(a.caducidad) : ''}`, ancho: '125px' },
    { key: 'iva_txt', label: 'Impuesto', filtro: 'lista', ancho: '125px' },
    { key: 'precio_iva', label: 'Con IVA', tipo: 'numero', alinear: 'right', filtro: false, ancho: '110px' },
    { key: 'estado_txt', label: 'Estado', filtro: 'lista', ancho: '95px' },
];

// ===== Alta y edición =====
const modal = ref(false);
const editando = ref<Articulo | null>(null);
const form = useForm({
    tipo: 'producto' as 'producto' | 'servicio', codigo: '', descripcion: '', giro_id: null as number | null,
    clave_prod_serv: '', clave_unidad: 'H87', unidad: 'Pieza', precio: null as number | null, precio_con_iva: true, objeto_imp: '02', iva: '0.16',
    detalle: '', lote: '', caducidad: '',
});
const hoy = new Date(Date.now() - new Date().getTimezoneOffset() * 60000).toISOString().slice(0, 10);
const claveSel = ref<ClaveSat | null>(null);

function nuevo() {
    editando.value = null;
    form.clearErrors();
    Object.assign(form, { tipo: 'producto', codigo: '', descripcion: '', giro_id: null, clave_prod_serv: '', clave_unidad: 'H87', unidad: 'Pieza', precio: null, precio_con_iva: true, objeto_imp: '02', iva: '0.16', detalle: '', lote: '', caducidad: '' });
    claveSel.value = null;
    buscar.value = '';
    modal.value = true;
}
function editar(a: Articulo) {
    editando.value = a;
    form.clearErrors();
    Object.assign(form, {
        tipo: a.tipo, codigo: a.codigo, descripcion: a.descripcion, giro_id: a.giro_id, clave_prod_serv: a.clave_prod_serv, clave_unidad: a.clave_unidad,
        unidad: a.unidad ?? '', detalle: a.detalle ?? '', lote: a.lote ?? '', caducidad: a.caducidad ?? '', precio: a.precio_iva, precio_con_iva: true, objeto_imp: a.objeto_imp, iva: a.objeto_imp === '02' ? a.iva : '0.16',
    });
    // Se edita el precio con IVA (lo que paga el cliente), salvo que no lleve IVA
    if (tasa.value === 0) Object.assign(form, { precio: a.precio, precio_con_iva: false });
    claveSel.value = { clave: a.clave_prod_serv, descripcion: a.producto_sat ?? 'Clave capturada' };
    buscar.value = '';
    modal.value = true;
}
/** Al cambiar entre producto y servicio se sugiere la unidad (pieza / unidad de servicio), si no se eligió otra. */
watch(() => form.tipo, (t) => {
    if (!modal.value) return;
    const sug = t === 'servicio' ? { clave: 'E48', nombre: 'Servicio' } : { clave: 'H87', nombre: 'Pieza' };
    if (['H87', 'E48', ''].includes(form.clave_unidad)) {
        form.clave_unidad = sug.clave;
        if (!form.unidad || ['Pieza', 'Servicio', 'Unidad de servicio'].includes(form.unidad)) form.unidad = sug.nombre;
    }
});
function elegirUnidad(clave: string) {
    const anterior = props.unidades.find((u) => u.clave === form.clave_unidad);
    form.clave_unidad = clave;
    const u = props.unidades.find((x) => x.clave === clave);
    if (u && (!form.unidad || form.unidad === anterior?.nombre || ['Pieza', 'Servicio'].includes(form.unidad))) form.unidad = u.nombre.replace(/\s*\[.*\]$/, '');
}

// ===== Clave de producto o servicio: búsqueda en el catálogo del SAT =====
const buscar = ref('');
const resultados = ref<ClaveSat[]>([]);
const buscando = ref(false);
const abierto = ref(false);
let espera: ReturnType<typeof setTimeout> | undefined;
watch(buscar, (q) => {
    clearTimeout(espera);
    const t = q.trim();
    if (t.length < 2) {
        resultados.value = [];
        buscando.value = false;
        return;
    }
    buscando.value = true;
    espera = setTimeout(async () => {
        try {
            const r = await fetch(`/articulos/sat/productos?q=${encodeURIComponent(t)}`, { headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'same-origin' });
            const j = await r.json();
            if (buscar.value.trim() === t) resultados.value = j.resultados ?? [];
        } finally {
            if (buscar.value.trim() === t) buscando.value = false;
        }
    }, 250);
});
const lista = computed<ClaveSat[]>(() => {
    if (buscar.value.trim().length >= 2) {
        const r = [...resultados.value];
        // Una clave de 8 dígitos que no está en el catálogo cargado también se puede usar
        if (/^\d{8}$/.test(buscar.value.trim()) && !r.some((x) => x.clave === buscar.value.trim()) && !props.satCompleto) r.push({ clave: buscar.value.trim(), descripcion: 'Usar esta clave (no está en las claves precargadas)' });
        return r;
    }
    return props.comunes;
});
function elegirClave(c: ClaveSat) {
    claveSel.value = c;
    form.clave_prod_serv = c.clave;
    buscar.value = '';
    abierto.value = false;
}
function quitarClave() {
    claveSel.value = null;
    form.clave_prod_serv = '';
    nextTick(() => document.getElementById('art-clave')?.focus());
}
function cerrarLista() {
    setTimeout(() => (abierto.value = false), 150);
}

// ===== Precio e impuestos =====
const tasa = computed(() => (form.objeto_imp === '02' && form.iva !== 'exento' ? Number(form.iva) : 0));
const base = computed(() => {
    const p = Number(form.precio) || 0;
    return form.precio_con_iva ? p / (1 + tasa.value) : p;
});
const desglose = computed(() => ({ base: base.value, iva: base.value * tasa.value, total: base.value * (1 + tasa.value) }));
const opUnidades = computed(() => props.unidades.map((u) => ({ value: u.clave, label: `${u.clave} · ${u.nombre}${u.simbolo ? ` (${u.simbolo})` : ''}` })));
const opGiros = computed(() => [{ id: null, nombre: 'Todos los giros', color: '#cbd5e1' }, ...props.giros]);

function guardar() {
    const a = editando.value;
    enviar(form, a ? 'put' : 'post', a ? `/articulos/${a.id}` : '/articulos', { exito: () => (modal.value = false) });
}

// ===== Carga masiva desde Excel =====
interface FilaImp {
    fila: number; descripcion: string; tipo: string; unidad: string | null; clave_unidad: string; clave_prod_serv: string; precio_iva: number | null; iva: string;
    lote: string | null; caducidad: string | null; detalle: string | null; codigo: string | null; errores: string[]; avisos: string[]; situacion: 'nuevo' | 'actualiza' | 'error';
}
interface VistaImp { token: string; nombre: string; empresa: string; resumen: { leidos: number; nuevos: number; actualiza: number; errores: number; avisos: number }; filas: FilaImp[] }
const modalImp = ref(false);
const impEmpresa = ref(props.empresa.id);
const archivo = ref<File | null>(null);
const vista = ref<VistaImp | null>(null);
const validando = ref(false);
const importando = ref(false);
const arrastrando = ref(false);
const errorImp = ref('');
const inputArchivo = ref<HTMLInputElement>();
const existentes = ref<'actualizar' | 'omitir'>('actualizar');
const IVA_TXT: Record<string, string> = { '0.16': '16%', '0.08': '8%', '0.00': '0%', exento: 'Exento' };
function abrirImportar() {
    impEmpresa.value = props.empresa.id;
    archivo.value = null;
    vista.value = null;
    errorImp.value = '';
    existentes.value = 'actualizar';
    modalImp.value = true;
}
function elegirArchivo(f?: File | null) {
    if (!f) return;
    if (!/\.(xlsx|xls|csv)$/i.test(f.name)) return (errorImp.value = 'El archivo debe ser .xlsx, .xls o .csv (usa la plantilla).');
    if (f.size > 10 * 1024 * 1024) return (errorImp.value = 'El archivo debe pesar máximo 10 MB.');
    archivo.value = f;
    vista.value = null;
    errorImp.value = '';
}
watch(impEmpresa, () => (vista.value = null));
async function validarArchivo() {
    if (!archivo.value) return inputArchivo.value?.click();
    validando.value = true;
    errorImp.value = '';
    try {
        const datos = new FormData();
        datos.append('archivo', archivo.value);
        datos.append('empresa_id', String(impEmpresa.value));
        const xsrf = decodeURIComponent(document.cookie.match(/XSRF-TOKEN=([^;]+)/)?.[1] ?? '');
        const r = await fetch('/articulos/importar/previsualizar', { method: 'POST', body: datos, credentials: 'same-origin', headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-XSRF-TOKEN': xsrf } });
        const j = await r.json().catch(() => ({}));
        if (!r.ok) return (errorImp.value = (Object.values(j.errors ?? {}).flat()[0] as string) ?? j.message ?? `Error ${r.status}`);
        vista.value = j;
    } catch {
        errorImp.value = 'No se pudo enviar el archivo. Revisa tu conexión e inténtalo de nuevo.';
    } finally {
        validando.value = false;
    }
}
const aImportar = computed(() => (vista.value ? vista.value.resumen.nuevos + (existentes.value === 'actualizar' ? vista.value.resumen.actualiza : 0) : 0));
function importar() {
    if (!vista.value || !aImportar.value) return;
    importando.value = true;
    router.post('/articulos/importar', { token: vista.value.token, empresa_id: impEmpresa.value, existentes: existentes.value }, {
        preserveScroll: true,
        onSuccess: () => (modalImp.value = false),
        onError: (e: any) => alerta.errores(e),
        onFinish: () => (importando.value = false),
    });
}

// ===== Bitácora de importaciones =====
interface Importacion { id: number; empresa: string; color: string; usuario: string | null; archivo: string; existentes: string; leidos: number; nuevos: number; actualizados: number; omitidos: number; errores: number; fecha: string }
const modalBitacora = ref(false);
const bitacora = ref<Importacion[] | null>(null);
async function verBitacora() {
    modalBitacora.value = true;
    bitacora.value = null;
    try {
        bitacora.value = (await getJson<{ importaciones: Importacion[] }>('/articulos/importaciones')).importaciones;
    } catch {
        bitacora.value = [];
        alerta.error('No se pudo cargar', 'Intenta de nuevo en un momento.');
    }
}
const fechaHora = (f: string) => new Date(f.replace(' ', 'T')).toLocaleString('es-MX', { day: '2-digit', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit' });

// ===== Estado, eliminación e historial =====
function cambiarEstado(a: Articulo) {
    if (!a.activo) return router.put(`/articulos/${a.id}/estado`, {}, { preserveScroll: true, preserveState: true });
    confirmarYEnviar(`¿Desactivar ${a.codigo}?`, 'Ya no se ofrecerá al capturar notas de venta. Se conserva en el catálogo y puedes volver a activarlo.', 'put', `/articulos/${a.id}/estado`, {}, { aceptar: 'Sí, desactivar' });
}
function borrar(a: Articulo) {
    eliminar(`/articulos/${a.id}`, `el artículo ${a.codigo}`, a.usos ? `Se usó en ${a.usos} concepto(s) de notas de venta; esas notas no cambian.` : 'No se ha usado en ninguna nota de venta.');
}
const modalTraza = ref(false);
const traza = ref<Articulo | null>(null);
function historial(a: Articulo) {
    traza.value = a;
    modalTraza.value = true;
}
</script>

<template>
    <div class="page">
        <PageHeader titulo="Catálogo de artículos" :desc="`Productos y servicios de ${empresa.nombre_corto} con su clave del SAT, unidad, precio e impuestos. Se usan al capturar notas de venta y facturas.`" :icono="Boxes">
            <Button severity="secondary" outlined @click="verBitacora"><History :size="16" /> Historial de importaciones</Button>
            <Button severity="secondary" outlined @click="abrirImportar"><FileSpreadsheet :size="16" /> Importar desde Excel</Button>
            <Button class="btn-nuevo" @click="nuevo"><PackagePlus :size="16" /> Nuevo artículo</Button>
        </PageHeader>

        <div class="kpis anim">
            <div class="kpi c1"><span>Artículos activos</span><b>{{ activos.length }}</b><small>{{ articulos.length - activos.length }} inactivo(s) en el catálogo</small><i class="k-ico"><Boxes :size="19" /></i></div>
            <div class="kpi c3"><span>Productos</span><b>{{ productos }}</b><small>bienes que se entregan</small><i class="k-ico"><Package :size="19" /></i></div>
            <div class="kpi c2"><span>Servicios</span><b>{{ servicios }}</b><small>consultas, cuotas, mano de obra…</small><i class="k-ico"><BriefcaseBusiness :size="19" /></i></div>
            <div class="kpi c4"><span>Con clave genérica</span><b>{{ genericos }}</b><small>01010101 · conviene asignar su clave real</small><i class="k-ico"><Tag :size="19" /></i></div>
        </div>

        <section class="panel tabla">
            <TablaApp :filas="articulos" :columnas="columnas" :clase-fila="(a: Articulo) => (a.activo ? '' : 'inactivo')"
                vacio="Aún no hay artículos en esta empresa. Usa «Nuevo artículo» para dar de alta el primero.">
                <template #descripcion="{ fila }">
                    <div class="art">
                        <span class="art-ico" :class="fila.tipo"><component :is="fila.tipo === 'servicio' ? BriefcaseBusiness : Package" :size="15" /></span>
                        <div class="art-tx">
                            <b :title="fila.descripcion">{{ fila.descripcion }}</b>
                            <small :title="fila.detalle ?? ''">{{ fila.detalle ? `${fila.detalle} · ` : '' }}{{ fila.tipo_txt }}<template v-if="fila.giro"> · <i :style="{ background: fila.color ?? '#cbd5e1' }" />{{ fila.giro }}</template><template v-if="fila.usos"> · en {{ fila.usos }} nota(s)</template></small>
                        </div>
                    </div>
                </template>
                <template #clave_prod_serv="{ fila }">
                    <div class="sat" :title="fila.producto_sat ?? ''">
                        <span class="mono" :class="{ gen: fila.clave_prod_serv === '01010101' }">{{ fila.clave_prod_serv }}</span>
                        <small>{{ fila.producto_sat ?? 'Clave sin descripción cargada' }}</small>
                    </div>
                </template>
                <template #clave_unidad="{ fila }"><span class="mono uni">{{ fila.clave_unidad }}</span> {{ fila.unidad }}</template>
                <template #lote="{ fila }">
                    <div v-if="fila.lote || fila.caducidad" class="lote">
                        <span v-if="fila.lote" class="mono">{{ fila.lote }}</span>
                        <small v-if="fila.caducidad" :class="{ vencido: fila.caducidad < hoy }">{{ fila.caducidad < hoy ? 'Caducó' : 'Cad.' }} {{ fecha(fila.caducidad) }}</small>
                    </div>
                    <span v-else class="muted">—</span>
                </template>
                <template #iva_txt="{ fila }">
                    <span class="pill" :class="fila.objeto_imp === '02' && fila.iva !== 'exento' && fila.iva !== '0.00' ? 'iva' : 'borde'">{{ fila.objeto_imp === '02' ? fila.iva_txt : `Objeto ${fila.objeto_imp}` }}</span>
                </template>
                <template #precio_iva="{ fila }"><b class="num" v-tooltip.top="`Sin IVA: ${dinero(fila.precio)}`">{{ dinero(fila.precio_iva) }}</b></template>
                <template #estado_txt="{ fila }"><span class="pill" :class="fila.activo ? 'ok' : ''">{{ fila.estado_txt }}</span></template>
                <template #acciones="{ fila }">
                    <div class="acc">
                        <button type="button" class="editar" v-tooltip.top="'Editar'" aria-label="Editar" @click.stop="editar(fila)"><Pencil :size="16" /></button>
                        <button type="button" class="his" v-tooltip.top="'Historial'" aria-label="Historial" @click.stop="historial(fila)"><History :size="16" /></button>
                        <button type="button" :class="fila.activo ? 'off' : 'on'" v-tooltip.top="fila.activo ? 'Desactivar' : 'Activar'" :aria-label="fila.activo ? 'Desactivar' : 'Activar'" @click.stop="cambiarEstado(fila)">
                            <component :is="fila.activo ? CircleOff : Power" :size="16" />
                        </button>
                        <button v-if="puedeEliminar" type="button" class="eliminar" v-tooltip.top="'Eliminar'" aria-label="Eliminar" @click.stop="borrar(fila)"><Trash2 :size="16" /></button>
                    </div>
                </template>
            </TablaApp>
        </section>
    </div>

    <!-- Alta / edición -->
    <Modal v-model="modal" :titulo="editando ? `Editar ${editando.codigo}` : 'Nuevo artículo'" :sub="editando ? editando.descripcion : `Se dará de alta en ${empresa.nombre_corto}`" :icono="editando ? Pencil : PackagePlus" ancho="lg">
        <form class="af" @submit.prevent="guardar">
            <div class="tipos" role="radiogroup" aria-label="Tipo de artículo">
                <button v-for="t in ([['producto', 'Producto', 'Bien que se entrega: medicamento, material, uniforme…', Package], ['servicio', 'Servicio', 'Consulta, colegiatura, mano de obra, renta…', BriefcaseBusiness]] as const)"
                    :key="t[0]" type="button" role="radio" :aria-checked="form.tipo === t[0]" class="tipo" :class="[t[0], { on: form.tipo === t[0] }]" @click="form.tipo = t[0]">
                    <span class="tipo-ico"><component :is="t[3]" :size="19" /></span>
                    <span><b>{{ t[1] }}</b><small>{{ t[2] }}</small></span>
                </button>
            </div>

            <div class="g3">
                <Campo label="Descripción" req :error="form.errors.descripcion" class="s2" info="Así aparece en la nota y en el concepto de la factura.">
                    <InputText v-model="form.descripcion" maxlength="500" placeholder="Ej. Consulta de medicina general" autofocus />
                </Campo>
                <Campo label="Código" :error="form.errors.codigo" info="Número de identificación interno (SKU). Si lo dejas vacío se asigna el consecutivo.">
                    <InputText v-model="form.codigo" maxlength="40" :placeholder="editando ? '' : siguienteCodigo" class="mono" />
                </Campo>
            </div>

            <fieldset class="sec">
                <legend><Receipt :size="15" /> Datos para el CFDI</legend>
                <Campo label="Clave de producto o servicio (SAT)" req :error="form.errors.clave_prod_serv"
                    :info="satCompleto ? 'Busca por clave o por palabras en el catálogo c_ClaveProdServ del SAT.' : 'Se precargaron las claves de uso común. Busca por palabras o escribe la clave de 8 dígitos del catálogo c_ClaveProdServ del SAT.'">
                    <div v-if="claveSel" class="clave-sel">
                        <span class="mono">{{ claveSel.clave }}</span><span class="cs-tx">{{ claveSel.descripcion }}</span>
                        <button type="button" aria-label="Cambiar clave" v-tooltip.top="'Cambiar clave'" @click="quitarClave"><X :size="15" /></button>
                    </div>
                    <div v-else class="buscador">
                        <span class="bus-in"><Search :size="15" /><input id="art-clave" v-model="buscar" autocomplete="off" placeholder="Busca «consulta», «colegiatura»… o escribe la clave" @focus="abierto = true" @blur="cerrarLista" @keydown.enter.prevent="lista[0] && elegirClave(lista[0])" />
                            <LoaderCircle v-if="buscando" :size="15" class="gira" /></span>
                        <div v-if="abierto" class="bus-lista">
                            <small class="bus-t">{{ buscar.trim().length >= 2 ? `${lista.length} resultado(s)` : 'Claves de uso común' }}</small>
                            <button v-for="c in lista" :key="c.clave" type="button" class="bus-op" @mousedown.prevent="elegirClave(c)">
                                <span class="mono">{{ c.clave }}</span><span>{{ c.descripcion }}</span>
                            </button>
                            <p v-if="!lista.length && !buscando" class="bus-vacio">Sin coincidencias. Prueba con otra palabra o escribe la clave de 8 dígitos.</p>
                        </div>
                    </div>
                </Campo>
                <div class="g3">
                    <Campo label="Clave de unidad (SAT)" req :error="form.errors.clave_unidad">
                        <Select :model-value="form.clave_unidad" :options="opUnidades" option-label="label" option-value="value" filter placeholder="Elige la unidad" @update:model-value="elegirUnidad($event)" />
                    </Campo>
                    <Campo label="Unidad (como se imprime)" :error="form.errors.unidad" info="Texto libre: pieza, consulta, mes, caja con 12…">
                        <InputText v-model="form.unidad" maxlength="40" placeholder="Pieza" />
                    </Campo>
                    <Campo label="Giro" :error="form.errors.giro_id" info="Opcional: si el artículo solo se vende en un giro, se sugiere primero en sus notas.">
                        <Select v-model="form.giro_id" :options="opGiros" option-label="nombre" option-value="id" placeholder="Todos los giros">
                            <template #option="{ option }"><span class="gopt"><i :style="{ background: option.color }" />{{ option.nombre }}</span></template>
                        </Select>
                    </Campo>
                </div>
            </fieldset>

            <fieldset class="sec">
                <legend><Tag :size="15" /> Precio e impuestos</legend>
                <div class="precio">
                    <div class="g-pre">
                        <Campo label="Objeto de impuesto" req :error="form.errors.objeto_imp">
                            <Select v-model="form.objeto_imp" :options="objetos" option-label="label" option-value="value" />
                        </Campo>
                        <Campo label="IVA trasladado" :req="form.objeto_imp === '02'" :error="form.errors.iva">
                            <Select v-model="form.iva" :options="ivas" option-label="label" option-value="value" :disabled="form.objeto_imp !== '02'" />
                        </Campo>
                        <Campo label="Precio unitario" req :error="form.errors.precio">
                            <span class="pre-in"><b>$</b><input v-model.number="form.precio" type="number" min="0" step="0.01" placeholder="0.00" aria-label="Precio unitario" /></span>
                        </Campo>
                        <label class="con-iva" :class="{ off: tasa === 0 }">
                            <Checkbox v-model="form.precio_con_iva" binary :disabled="tasa === 0" input-id="con-iva" />
                            <span>El precio que capturo <b>ya incluye IVA</b></span>
                        </label>
                    </div>
                    <div class="desglose">
                        <div><span>Precio sin IVA</span><b>{{ dinero(desglose.base) }}</b></div>
                        <div><span>IVA {{ tasa ? `${Math.round(tasa * 100)} %` : '' }}</span><b>{{ dinero(desglose.iva) }}</b></div>
                        <div class="tot"><span>Precio al cliente</span><b>{{ dinero(desglose.total) }}</b></div>
                    </div>
                </div>
            </fieldset>

            <fieldset class="sec">
                <legend><Info :size="15" /> Datos opcionales</legend>
                <div class="g3">
                    <Campo label="Descripción adicional" :error="form.errors.detalle" info="Categoría o detalle: analgésico, laboratorio, licencia…">
                        <InputText v-model="form.detalle" maxlength="255" placeholder="Ej. Analgésico" />
                    </Campo>
                    <Campo label="Lote" :error="form.errors.lote"><InputText v-model="form.lote" maxlength="40" placeholder="Ej. L2301" class="mono" /></Campo>
                    <Campo label="Caducidad" :error="form.errors.caducidad"><InputText v-model="form.caducidad" type="date" /></Campo>
                </div>
            </fieldset>
        </form>
        <template #pie>
            <Button severity="secondary" text @click="modal = false">Cancelar</Button>
            <Button :loading="form.processing" @click="guardar"><PackagePlus :size="16" /> {{ editando ? 'Guardar cambios' : 'Agregar al catálogo' }}</Button>
        </template>
    </Modal>

    <!-- Carga masiva -->
    <Modal v-model="modalImp" titulo="Importar artículos desde Excel" sub="Carga masiva de bienes y servicios" :icono="FileSpreadsheet" :ancho="vista ? 'xl' : 'lg'">
        <div class="imp">
            <Campo label="Empresa" req>
                <Select v-model="impEmpresa" :options="empresas" option-label="nombre_corto" option-value="id" :disabled="validando || importando" />
            </Campo>

            <section class="paso">
                <span class="paso-n">1</span>
                <div class="paso-c">
                    <b>Descargar plantilla</b><small>Obtén el archivo de Excel con el formato requerido para la carga masiva.</small>
                    <a href="/articulos/plantilla" class="btn-pl"><Download :size="15" /> Descargar plantilla Excel (.xlsx)</a>
                </div>
            </section>

            <section class="paso">
                <span class="paso-n">2</span>
                <div class="paso-c">
                    <b>Seleccionar archivo</b><small>Carga el archivo de Excel con los artículos a importar.</small>
                    <label class="drop" :class="{ on: arrastrando, listo: archivo }" @dragover.prevent="arrastrando = true" @dragleave.prevent="arrastrando = false"
                        @drop.prevent="arrastrando = false; elegirArchivo($event.dataTransfer?.files?.[0])">
                        <input ref="inputArchivo" type="file" accept=".xlsx,.xls,.csv" hidden @change="elegirArchivo(($event.target as HTMLInputElement).files?.[0]); ($event.target as HTMLInputElement).value = ''" />
                        <template v-if="archivo">
                            <span class="drop-ok"><FileSpreadsheet :size="22" /></span>
                            <b>{{ archivo.name }}</b><small>{{ (archivo.size / 1024).toFixed(0) }} KB · haz clic para elegir otro</small>
                        </template>
                        <template v-else>
                            <CloudUpload :size="28" class="drop-ico" />
                            <b>Seleccionar archivo Excel</b><small>Arrastra y suelta tu archivo aquí o haz clic para elegirlo</small>
                        </template>
                    </label>
                    <div v-if="errorImp" class="banda bad"><AlertTriangle :size="15" /> {{ errorImp }}</div>
                </div>
            </section>

            <section class="paso">
                <span class="paso-n">3</span>
                <div class="paso-c">
                    <b>Validar artículos antes de importar</b><small>Revisa la información detectada en tu archivo y valida que sea correcta antes de importar.</small>
                    <div v-if="vista" class="imp-res">
                        <span class="pill ok">{{ vista.resumen.nuevos }} nuevo(s)</span>
                        <span v-if="vista.resumen.actualiza" class="pill" :class="existentes === 'actualizar' ? 'iva' : 'borde'">{{ vista.resumen.actualiza }} {{ existentes === 'actualizar' ? 'se actualizan' : 'se omiten (ya existen)' }}</span>
                        <span v-if="vista.resumen.errores" class="pill bad">{{ vista.resumen.errores }} con error (se omiten)</span>
                        <span v-if="vista.resumen.avisos" class="pill warn">{{ vista.resumen.avisos }} con aviso</span>
                        <small class="muted">{{ vista.resumen.leidos }} renglón(es) leídos de {{ vista.nombre }}</small>
                    </div>
                    <div v-if="vista?.resumen.actualiza" class="exist">
                        <b>{{ vista.resumen.actualiza }} artículo(s) ya existen en {{ vista.empresa }}:</b>
                        <label :class="{ on: existentes === 'actualizar' }"><input v-model="existentes" type="radio" value="actualizar" /> Actualizarlos con los datos del archivo</label>
                        <label :class="{ on: existentes === 'omitir' }"><input v-model="existentes" type="radio" value="omitir" /> Omitirlos y dejarlos como están</label>
                    </div>
                    <div class="prev">
                        <table>
                            <thead><tr><th>Artículo</th><th>Tipo</th><th>Unidad</th><th class="num">Precio (IVA incl.)</th><th>IVA</th><th>Lote</th><th>Caducidad</th><th>Descripción</th><th v-if="vista" /></tr></thead>
                            <tbody v-if="vista">
                                <tr v-for="f in vista.filas" :key="f.fila" :class="f.situacion">
                                    <td><b>{{ f.descripcion || '—' }}</b><small v-if="f.codigo" class="mono"> {{ f.codigo }}</small></td>
                                    <td>{{ f.tipo === 'servicio' ? 'Servicio' : 'Bienes' }}</td>
                                    <td>{{ f.unidad ?? '—' }} <small class="mono muted">{{ f.clave_unidad }}</small></td>
                                    <td class="num">{{ f.precio_iva !== null ? dinero(f.precio_iva) : '—' }}</td>
                                    <td>{{ IVA_TXT[f.iva] ?? f.iva }}</td>
                                    <td class="mono">{{ f.lote ?? '' }}</td>
                                    <td>{{ f.caducidad ? fecha(f.caducidad) : '' }}</td>
                                    <td>{{ f.detalle ?? '' }}</td>
                                    <td class="sit">
                                        <span v-if="f.situacion === 'error'" class="pill bad" v-tooltip.left="f.errores.join(' · ')"><AlertTriangle :size="12" /> Error</span>
                                        <span v-else-if="f.situacion === 'actualiza'" class="pill" :class="existentes === 'actualizar' ? 'iva' : 'borde'" v-tooltip.left="[existentes === 'actualizar' ? 'Ya existe: se actualiza' : 'Ya existe: se omite', ...f.avisos].join(' · ')">{{ existentes === 'actualizar' ? 'Actualiza' : 'Se omite' }}</span>
                                        <span v-else class="pill ok" :class="{ warn: f.avisos.length }" v-tooltip.left="f.avisos.join(' · ')"><CheckCircle2 :size="12" /> Nuevo</span>
                                    </td>
                                </tr>
                            </tbody>
                            <tbody v-else>
                                <tr class="ej"><td>Paracetamol 500 mg caja</td><td>Bienes</td><td>caja</td><td class="num">$65.00</td><td>0%</td><td class="mono">L2301</td><td>30/06/2027</td><td>Analgésico</td></tr>
                                <tr class="ej"><td>Biometría hemática</td><td>Servicio</td><td>estudio</td><td class="num">$180.00</td><td>0%</td><td /><td /><td /></tr>
                            </tbody>
                        </table>
                    </div>
                </div>
            </section>

            <div class="banda-info"><Info :size="15" /> Lote y caducidad opcionales. No se requiere cantidad de inventario.</div>
        </div>
        <template #pie>
            <Button severity="secondary" outlined @click="modalImp = false">Cancelar</Button>
            <Button v-if="!vista" :loading="validando" @click="validarArchivo"><CheckCircle2 :size="16" /> Validar archivo</Button>
            <Button v-else :loading="importando" :disabled="!aImportar" @click="importar"><FileSpreadsheet :size="16" /> Importar {{ aImportar }} artículo(s)</Button>
        </template>
    </Modal>

    <!-- Bitácora de importaciones -->
    <Modal v-model="modalBitacora" titulo="Historial de importaciones" sub="Cada carga masiva con usuario, fecha y hora" :icono="History" ancho="lg">
        <div class="bit">
            <div v-if="bitacora === null" class="bit-vacio"><LoaderCircle :size="22" class="gira" /> Cargando…</div>
            <div v-else-if="!bitacora.length" class="bit-vacio">Todavía no se ha hecho ninguna carga masiva de artículos.</div>
            <table v-else>
                <thead><tr><th>Fecha y hora</th><th>Empresa</th><th>Archivo</th><th>Usuario</th><th class="num">Nuevos</th><th class="num">Actualizados</th><th class="num">Omitidos</th><th class="num">Con error</th></tr></thead>
                <tbody>
                    <tr v-for="b in bitacora" :key="b.id">
                        <td class="nw">{{ fechaHora(b.fecha) }}</td>
                        <td><span class="bit-emp"><i :style="{ background: b.color }" />{{ b.empresa }}</span></td>
                        <td class="bit-arch" :title="b.archivo">{{ b.archivo }}<small>{{ b.leidos }} renglón(es) · existentes: {{ b.existentes === 'omitir' ? 'se omitieron' : 'se actualizaron' }}</small></td>
                        <td>{{ b.usuario ?? '—' }}</td>
                        <td class="num"><b class="ok-t">{{ b.nuevos }}</b></td>
                        <td class="num">{{ b.actualizados }}</td>
                        <td class="num">{{ b.omitidos }}</td>
                        <td class="num"><span :class="{ 'bad-t': b.errores }">{{ b.errores }}</span></td>
                    </tr>
                </tbody>
            </table>
        </div>
        <template #pie><Button severity="secondary" text @click="modalBitacora = false">Cerrar</Button></template>
    </Modal>

    <TrazaModal v-model="modalTraza" :sub="traza ? `${traza.codigo} · ${traza.descripcion}` : ''" :url="traza ? `/articulos/${traza.id}` : null"
        :registro="traza ? { creado: traza.creado, creado_por: traza.creado_por, modificado: traza.modificado, modificado_por: traza.modificado_por } : null" />
</template>

<style scoped>
.num { font-variant-numeric: tabular-nums; }
.art { display: flex; align-items: center; gap: 9px; min-width: 0; }
.art-ico { display: grid; place-items: center; width: 30px; height: 30px; border-radius: 9px; flex-shrink: 0; background: #e8effe; color: #2563eb; }
.art-ico.servicio { background: #e8f7ee; color: #16a34a; }
.art-tx { display: flex; flex-direction: column; min-width: 0; line-height: 1.25; }
.art-tx b { font-weight: 600; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.art-tx small { color: var(--ink-3); font-size: 11px; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.art-tx small i { display: inline-block; width: 7px; height: 7px; border-radius: 50%; margin-right: 4px; }
.sat { display: flex; flex-direction: column; line-height: 1.25; min-width: 0; }
.sat .mono { font-weight: 650; font-size: 12.5px; }
.sat .gen { color: #c026d3; }
.sat small { color: var(--ink-3); font-size: 11px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.uni { font-weight: 650; color: var(--ink-2); }
.pill.iva { background: #f1efff; color: #5b47e0; }
.acc { display: flex; gap: 6px; }
.acc button { display: inline-grid; place-items: center; width: 30px; height: 30px; border-radius: 9px; border: 0; cursor: pointer; }
.acc .editar { background: #e0f2fe; color: #0369a1; }
.acc .his { background: var(--surface-3); color: var(--ink-2); }
.acc .off { background: #fef3c7; color: #b45309; }
.acc .on { background: var(--ok-soft); color: var(--ok); }
.acc .eliminar { background: var(--bad-soft); color: var(--bad); }

.af { display: flex; flex-direction: column; gap: 14px; }
.tipos { display: grid; grid-template-columns: 1fr 1fr; gap: 10px; }
.tipo { --t: #2563eb; --t-s: #e8effe; display: flex; align-items: center; gap: 12px; padding: 11px 14px; border: 1.5px solid var(--line); border-radius: 14px; background: var(--surface); cursor: pointer; text-align: left; font: inherit; color: var(--ink); transition: .15s; }
.tipo.servicio { --t: #16a34a; --t-s: #e8f7ee; }
.tipo:hover { border-color: color-mix(in srgb, var(--t) 40%, var(--line)); }
.tipo.on { border-color: var(--t); background: color-mix(in srgb, var(--t-s) 60%, var(--surface)); box-shadow: 0 0 0 3px color-mix(in srgb, var(--t) 14%, transparent); }
.tipo-ico { display: grid; place-items: center; width: 38px; height: 38px; border-radius: 11px; background: var(--t-s); color: var(--t); flex-shrink: 0; }
.tipo.on .tipo-ico { background: var(--t); color: #fff; }
.tipo b { display: block; font-size: 14px; }
.tipo small { color: var(--ink-3); font-size: 11.5px; }
.g3 { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 12px; }
.g3 .s2 { grid-column: span 2; }
.sec { border: 1px solid var(--line); border-radius: 14px; padding: 12px 14px 14px; margin: 0; display: flex; flex-direction: column; gap: 12px; min-width: 0; }
.sec legend { display: inline-flex; align-items: center; gap: 6px; padding: 0 6px; font-size: 12px; font-weight: 700; color: var(--violeta); text-transform: uppercase; letter-spacing: .05em; }
.mono { font-family: var(--mono, ui-monospace, monospace); }
.gopt { display: inline-flex; align-items: center; gap: 7px; }
.gopt i { width: 10px; height: 10px; border-radius: 50%; }

.clave-sel { display: flex; align-items: center; gap: 10px; min-height: 40px; padding: 4px 6px 4px 12px; border: 1px solid color-mix(in srgb, var(--violeta) 35%, var(--line)); border-radius: 10px; background: var(--violeta-soft); }
.clave-sel .mono { font-weight: 700; color: var(--violeta); }
.cs-tx { flex: 1; min-width: 0; font-size: 13px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.clave-sel button { display: grid; place-items: center; width: 28px; height: 28px; border: 0; border-radius: 8px; background: transparent; color: var(--ink-3); cursor: pointer; }
.clave-sel button:hover { background: var(--surface); color: var(--bad); }
.buscador { position: relative; }
.bus-in { display: flex; align-items: center; gap: 8px; height: 40px; padding: 0 12px; border: 1px solid var(--line-2); border-radius: 10px; background: var(--surface); color: var(--ink-3); }
.bus-in:focus-within { border-color: var(--violeta); box-shadow: 0 0 0 3px var(--violeta-soft); }
.bus-in input { flex: 1; min-width: 0; border: 0; outline: none; background: transparent; font: inherit; font-size: 13.5px; color: var(--ink); }
.bus-lista { position: absolute; z-index: 30; top: 44px; left: 0; right: 0; max-height: 260px; overflow: auto; padding: 6px; background: var(--surface); border: 1px solid var(--line); border-radius: 12px; box-shadow: 0 16px 36px rgba(15, 23, 42, .16); }
.bus-t { display: block; padding: 3px 8px 6px; font-size: 10.5px; letter-spacing: .06em; text-transform: uppercase; color: var(--ink-3); font-weight: 650; }
.bus-op { display: flex; gap: 12px; width: 100%; padding: 7px 8px; border: 0; border-radius: 8px; background: transparent; cursor: pointer; text-align: left; font: inherit; font-size: 13px; color: var(--ink); }
.bus-op:hover { background: var(--violeta-soft); }
.bus-op .mono { color: var(--violeta); font-weight: 650; flex-shrink: 0; }
.bus-vacio { margin: 6px 8px; font-size: 12.5px; color: var(--ink-3); }

.precio { display: grid; grid-template-columns: minmax(0, 1fr) 230px; gap: 14px; align-items: stretch; }
.g-pre { display: grid; grid-template-columns: 1.3fr 1fr; gap: 12px; align-items: end; }
.pre-in { display: flex; align-items: center; gap: 6px; height: 40px; padding: 0 12px; border: 1px solid var(--line-2); border-radius: 10px; background: var(--surface); }
.pre-in:focus-within { border-color: var(--violeta); box-shadow: 0 0 0 3px var(--violeta-soft); }
.pre-in b { color: var(--ink-3); }
.pre-in input { flex: 1; min-width: 0; border: 0; outline: none; background: transparent; font: inherit; font-size: 15px; font-weight: 650; text-align: right; font-variant-numeric: tabular-nums; }
.con-iva { display: flex; align-items: center; gap: 8px; height: 40px; font-size: 13px; color: var(--ink-2); cursor: pointer; }
.con-iva.off { opacity: .5; cursor: default; }
.desglose { display: flex; flex-direction: column; justify-content: center; gap: 6px; padding: 12px 16px; border-radius: 14px; background: var(--surface-2); border: 1px solid var(--line); }
.desglose div { display: flex; justify-content: space-between; align-items: baseline; font-size: 12.5px; color: var(--ink-2); }
.desglose b { font-variant-numeric: tabular-nums; color: var(--ink); }
.desglose .tot { margin-top: 4px; padding-top: 8px; border-top: 1px dashed var(--line-2); }
.desglose .tot span { font-weight: 650; color: var(--ink); }
.desglose .tot b { font-size: 20px; color: var(--violeta); }
.lote { display: flex; flex-direction: column; line-height: 1.25; }
.lote small { font-size: 11px; color: var(--ink-3); }
.lote small.vencido { color: var(--bad); font-weight: 600; }

.imp { display: flex; flex-direction: column; gap: 14px; }
.paso { display: flex; gap: 12px; padding-top: 14px; border-top: 1px solid var(--line); }
.paso-n { display: grid; place-items: center; width: 26px; height: 26px; border-radius: 50%; background: var(--violeta-soft); color: var(--violeta); font-weight: 700; font-size: 13px; flex-shrink: 0; }
.paso-c { flex: 1; min-width: 0; display: flex; flex-direction: column; gap: 3px; }
.paso-c > b { font-size: 14px; }
.paso-c > small { color: var(--ink-3); font-size: 12px; margin-bottom: 6px; }
.btn-pl { align-self: flex-start; display: inline-flex; align-items: center; gap: 7px; padding: 7px 14px; border: 1px solid color-mix(in srgb, var(--violeta) 45%, var(--line)); border-radius: 10px; color: var(--violeta); font-weight: 600; font-size: 13px; text-decoration: none; background: var(--surface); }
.btn-pl:hover { background: var(--violeta-soft); }
.drop { display: flex; flex-direction: column; align-items: center; gap: 4px; padding: 22px; border: 1.5px dashed color-mix(in srgb, var(--violeta) 45%, var(--line-2)); border-radius: 14px; background: color-mix(in srgb, var(--violeta-soft) 45%, var(--surface)); cursor: pointer; text-align: center; transition: .15s; }
.drop:hover, .drop.on { background: var(--violeta-soft); border-color: var(--violeta); }
.drop.listo { border-style: solid; }
.drop b { color: var(--violeta); font-size: 14px; }
.drop small { color: var(--ink-3); font-size: 12px; }
.drop-ico { color: var(--violeta); }
.drop-ok { display: grid; place-items: center; width: 40px; height: 40px; border-radius: 11px; background: #e8f7ee; color: #16a34a; }
.imp-res { display: flex; align-items: center; flex-wrap: wrap; gap: 6px; margin-bottom: 6px; }
.prev { border: 1px solid var(--line); border-radius: 12px; overflow: auto; max-height: 34vh; }
.prev table { width: 100%; border-collapse: collapse; font-size: 12.5px; }
.prev th { position: sticky; top: 0; background: var(--surface-2); text-align: left; font-size: 11px; font-weight: 650; color: var(--ink-2); padding: 7px 9px; border-bottom: 1px solid var(--line); white-space: nowrap; }
.prev td { padding: 6px 9px; border-bottom: 1px solid var(--line); white-space: nowrap; }
.prev .num { text-align: right; font-variant-numeric: tabular-nums; }
.prev tr.ej td { color: var(--ink-3); }
.prev tr.error td { background: #fff7f7; }
.prev td.sit { text-align: right; }
.pill.warn.ok { background: var(--warn-soft); color: var(--warn); }
.banda-info { display: flex; align-items: center; gap: 8px; padding: 9px 12px; border-radius: 10px; background: var(--violeta-soft); color: var(--violeta); font-size: 12.5px; }
.banda.bad { display: flex; align-items: center; gap: 7px; margin-top: 6px; padding: 8px 12px; border-radius: 10px; background: var(--bad-soft); color: var(--bad); font-size: 12.5px; }
.gira { animation: gira 1s linear infinite; color: var(--violeta); }
@keyframes gira { to { transform: rotate(360deg); } }

.exist { display: flex; align-items: center; flex-wrap: wrap; gap: 8px 14px; margin-top: 8px; padding: 9px 12px; border-radius: 11px; background: #eff6ff; border: 1px solid #bfdbfe; font-size: 12.5px; color: #1e3a8a; }
.exist label { display: inline-flex; align-items: center; gap: 6px; padding: 4px 10px; border-radius: 99px; border: 1px solid transparent; cursor: pointer; font-weight: 600; }
.exist label.on { background: #fff; border-color: #93c5fd; }
.bit { max-height: 60vh; overflow: auto; border: 1px solid var(--line); border-radius: 12px; }
.bit table { width: 100%; border-collapse: collapse; font-size: 12.5px; }
.bit th { position: sticky; top: 0; background: var(--surface-2); text-align: left; font-size: 10.5px; letter-spacing: .05em; text-transform: uppercase; color: var(--ink-3); padding: 8px 10px; border-bottom: 1px solid var(--line); }
.bit td { padding: 8px 10px; border-bottom: 1px solid var(--line); vertical-align: top; }
.bit .num { text-align: right; font-variant-numeric: tabular-nums; }
.bit .nw { white-space: nowrap; }
.bit-emp { display: inline-flex; align-items: center; gap: 6px; font-weight: 600; white-space: nowrap; }
.bit-emp i { width: 9px; height: 9px; border-radius: 50%; }
.bit-arch { max-width: 220px; overflow: hidden; text-overflow: ellipsis; }
.bit-arch small { display: block; color: var(--ink-3); font-size: 11px; }
.ok-t { color: #15803d; }
.bad-t { color: var(--bad); font-weight: 700; }
.bit-vacio { display: flex; align-items: center; justify-content: center; gap: 10px; padding: 40px; color: var(--ink-3); }
</style>
