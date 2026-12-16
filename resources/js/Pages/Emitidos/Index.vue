<script setup lang="ts">
import { subir } from '@/carga';
import { router, usePage } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import Button from 'primevue/button';
import Select from 'primevue/select';
import InputText from 'primevue/inputtext';
import Textarea from 'primevue/textarea';
import {
    AlertTriangle, FileSearch, HandCoins, Ban, Banknote, CalendarDays, CheckCircle2, CircleSlash, CloudUpload, Download, FileArchive, FileCode2, FileText, FolderArchive, History, Landmark, Link2, ListChecks,
    BadgeCheck, CircleDashed, FlaskConical, Layers, LoaderCircle, Mail, MailCheck, MailWarning, ReceiptText, RotateCcw, Save, Search, Send, Sparkles, Trash2, Undo2, Upload, Wallet, X, XCircle,
} from '@lucide/vue';
import PageHeader from '@/Components/PageHeader.vue';
import TablaApp, { type Col } from '@/Components/TablaApp.vue';
import Modal from '@/Components/Modal.vue';
import Campo from '@/Components/Campo.vue';
import TrazaModal from '@/Components/TrazaModal.vue';
import VisorModal from '@/Components/VisorModal.vue';
import { alerta } from '@/alerta';
import { confirmarYEnviar, eliminar } from '@/acciones';
import { fecha, getJson } from '@/utils';

interface Cfdi {
    id: number; uuid: string; tipo: 'I' | 'E' | 'P' | 'N' | 'T'; tipo_txt: string; folio: string; serie: string | null; fecha: string; receptor_rfc: string; receptor_nombre: string; cliente_id: number | null;
    uso_cfdi: string | null; metodo_pago: string | null; forma_pago: string | null; moneda: string; tc: number; subtotal: number; iva: number; retenciones: number; total: number; signo: number;
    n_conceptos: number; concepto: string | null; estado: 'vigente' | 'en_proceso' | 'cancelado'; estado_txt: string; prueba?: boolean; origen?: string; cobro_estado: string; pagado: number; saldo: number;
    banco: { monto: number; fecha: string; n: number } | null; pago_monto: number | null; correo: string | null; enviado_at: string | null; enviado_a: string | null;
    observaciones: string | null; carga_id: number | null; creado: string | null; creado_por: string | null; modificado: string | null; modificado_por: string | null;
}
interface Detalle extends Cfdi {
    version: string; fecha_timbrado: string | null; emisor_nombre: string; emisor_rfc: string; emisor_regimen: string | null; uso_txt: string | null; forma_txt: string | null; tipo_cambio: number | null;
    descuento: number; iva_16: number; iva_8: number; base_iva_0: number; base_exenta: number; ieps: number; ret_isr: number; ret_iva: number;
    conceptos: { clave: string; no_identificacion: string | null; cantidad: number; clave_unidad: string; descripcion: string; valor_unitario: number; importe: number; iva: string | null }[];
    relacionados: { tipo_relacion: string; uuid: string; id: number | null; folio: string | null }[];
    lo_relacionan: { id: number; folio: string; tipo_txt: string; tipo_relacion: string | null; estado: string }[];
    pagos_complemento: { fecha: string; forma: string; moneda: string; monto: number; documentos: { uuid: string; serie: string | null; folio: string | null; parcialidad: number; pagado: number; saldo: number }[] }[];
    complementos: { id: number; folio: string; fecha: string; parcialidad: number; pagado: number; saldo: number; estado: string }[];
    cliente: { id: number; nombre: string; correo: string | null; correo_alterno: string | null } | null;
    cancelacion: { motivo: string | null; sustitucion: string | null; nota: string | null; por: string | null; solicitada: string | null; cancelado: string | null } | null;
}
const props = defineProps<{
    empresa: { id: number; nombre_corto: string; rfc: string }; periodo: string; buscar: string; periodos: string[]; cfdis: Cfdi[];
    motivos: { value: string; label: string }[]; puedeEliminar: boolean;
}>();

const dinero = (n: number, m = 'MXN') => (n ?? 0).toLocaleString('es-MX', { style: 'currency', currency: m.length === 3 ? m : 'MXN' });
const MESES = ['enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre'];
const nombrePeriodo = (p: string) => (p === 'todos' ? 'Todos los periodos' : `${MESES[Number(p.slice(5, 7)) - 1]} ${p.slice(0, 4)}`);
const opcionesPeriodo = computed(() => [...props.periodos.map((p) => ({ label: nombrePeriodo(p), value: p })), { label: 'Todos los periodos', value: 'todos' }]);
function ir(datos: Record<string, string>) {
    router.get('/emitidos', datos, { preserveScroll: true });
}
const cambiarPeriodo = (p: string) => ir({ periodo: p });
const textoBuscar = ref(props.buscar);
const hacerBusqueda = () => (textoBuscar.value.trim() ? ir({ buscar: textoBuscar.value.trim() }) : ir({ periodo: props.periodo }));

// ===== Indicadores en pesos (los cancelados y los pagos no suman; las notas de crédito restan) =====
const enPesos = computed(() => props.cfdis.filter((c) => c.tc > 0));
const facturado = computed(() => enPesos.value.reduce((a, c) => a + c.signo * c.total * c.tc, 0));
const ivaTrasladado = computed(() => enPesos.value.reduce((a, c) => a + c.signo * c.iva * c.tc, 0));
const porCobrar = computed(() => props.cfdis.filter((c) => c.saldo > 0));
const cancelados = computed(() => props.cfdis.filter((c) => c.estado !== 'vigente'));
const clientes = computed(() => new Set(props.cfdis.filter((c) => c.estado !== 'cancelado').map((c) => c.receptor_rfc)).size);
const sinEnviar = computed(() => props.cfdis.filter((c) => c.estado === 'vigente' && !c.enviado_at).length);

const page = usePage<any>();
const ultimaCarga = computed<number | null>(() => page.props.flash?.carga_emitidos ?? null);
const deLaCarga = computed(() => props.cfdis.filter((c) => ultimaCarga.value && c.carga_id === ultimaCarga.value).length);

// ===== Vistas rápidas: qué quieres ver de un vistazo =====
type Vista = 'todas' | 'vigentes' | 'cobrar' | 'cobradas' | 'sin_enviar' | 'canceladas' | 'pruebas';
const vistaRapida = ref<Vista>('todas');
const VISTAS: { k: Vista; t: string; ayuda: string; icono: any; color: string; prueba: (c: Cfdi) => boolean }[] = [
    { k: 'todas', t: 'Todas', ayuda: 'Todos los CFDI del periodo', icono: Layers, color: 'v', prueba: () => true },
    { k: 'vigentes', t: 'Vigentes', ayuda: 'Válidos ante el SAT', icono: BadgeCheck, color: 'ok', prueba: (c) => c.estado === 'vigente' },
    { k: 'cobrar', t: 'Por cobrar', ayuda: 'Facturas a crédito (PPD) con saldo pendiente', icono: Wallet, color: 'bad', prueba: (c) => c.estado === 'vigente' && c.saldo > 0 },
    { k: 'cobradas', t: 'Pagadas', ayuda: 'Pagadas en una exhibición o ya cobradas con complemento', icono: HandCoins, color: 'teal', prueba: (c) => c.estado === 'vigente' && ['Pagada (PUE)', 'Cobrada'].includes(c.cobro_estado) },
    { k: 'sin_enviar', t: 'Sin enviar', ayuda: 'Vigentes que aún no se mandan al cliente por correo', icono: MailWarning, color: 'warn', prueba: (c) => c.estado === 'vigente' && !c.enviado_at },
    { k: 'canceladas', t: 'Canceladas', ayuda: 'Canceladas o en proceso de cancelación', icono: Ban, color: 'gris', prueba: (c) => c.estado !== 'vigente' },
    { k: 'pruebas', t: 'De prueba', ayuda: 'Timbradas en modo de pruebas, sin validez fiscal', icono: FlaskConical, color: 'rosa', prueba: (c) => !!c.prueba },
];
const cuentaVista = computed(() => Object.fromEntries(VISTAS.map((v) => [v.k, props.cfdis.filter(v.prueba).length])) as Record<Vista, number>);
const filasVistas = computed(() => props.cfdis.filter(VISTAS.find((v) => v.k === vistaRapida.value)!.prueba));
watch(() => props.cfdis, () => { if (!cuentaVista.value[vistaRapida.value]) vistaRapida.value = 'todas'; });

// ===== Tabla y selección =====
const columnas: Col[] = [
    { key: 'sel', label: '', filtro: false, ancho: '42px' },
    { key: 'folio', label: 'Folio', valor: (c: Cfdi) => `${c.folio} ${c.uuid}`, ancho: '112px' },
    { key: 'fecha', label: 'Emitida', tipo: 'fecha', ancho: '100px' },
    { key: 'receptor_nombre', label: 'Cliente', valor: (c: Cfdi) => `${c.receptor_nombre} ${c.receptor_rfc}`, ancho: '240px' },
    { key: 'tipo_txt', label: 'Tipo', filtro: 'lista', ancho: '96px' },
    { key: 'estado_txt', label: 'Estado', filtro: 'lista', ancho: '118px' },
    { key: 'metodo_pago', label: 'Pago', valor: (c: Cfdi) => (c.metodo_pago === 'PPD' ? 'A crédito (PPD)' : c.metodo_pago === 'PUE' ? 'De contado (PUE)' : '—'), filtro: 'lista', ancho: '112px' },
    { key: 'total', label: 'Total', tipo: 'numero', alinear: 'right', filtro: false, ancho: '112px' },
    { key: 'cobro_estado', label: 'Cobro', filtro: 'lista', ancho: '135px' },
];
const TIPO: Record<string, string> = { I: 'ing', E: 'egr', P: 'pag', N: 'nom', T: 'tra' };
const ESTADO: Record<string, string> = { vigente: 'ok', en_proceso: 'warn', cancelado: 'bad' };
const COBRO: Record<string, string> = { 'Pagada (PUE)': 'ok', Cobrada: 'ok', 'Cobro parcial': 'warn', 'Por cobrar': 'bad', 'No aplica': 'borde' };

const tabla = ref<InstanceType<typeof TablaApp> & { filtradas: Cfdi[] }>();
const seleccion = ref<Set<number>>(new Set());
watch(() => props.cfdis, () => (seleccion.value = new Set(), undefined));
const visibles = computed<Cfdi[]>(() => (tabla.value?.filtradas as Cfdi[] | undefined) ?? props.cfdis);
const todosVisibles = computed(() => visibles.value.length > 0 && visibles.value.every((c) => seleccion.value.has(c.id)));
function alternar(c: Cfdi) {
    const s = new Set(seleccion.value);
    s.has(c.id) ? s.delete(c.id) : s.add(c.id);
    seleccion.value = s;
}
function alternarVisibles() {
    seleccion.value = todosVisibles.value ? new Set() : new Set(visibles.value.map((c) => c.id));
}
const elegidos = computed(() => props.cfdis.filter((c) => seleccion.value.has(c.id)));

function descargar(que: 'xml' | 'pdf' | 'ambos', ids?: number[]) {
    const lista = ids ?? [...seleccion.value];
    if (!lista.length) return alerta.aviso('Selecciona CFDI', 'Marca los CFDI que quieres descargar o usa «Todo el mes».');
    if (que !== 'xml' && lista.length > 300) return alerta.aviso('Demasiados para PDF', 'Con PDF descarga máximo 300 a la vez; los XML no tienen límite práctico.');
    window.location.href = `/emitidos/descargar?que=${que}&ids=${lista.join(',')}`;
}
function descargarMes(que: 'xml' | 'ambos') {
    if (props.periodo === 'todos' || props.buscar) return alerta.aviso('Elige un mes', 'La descarga por mes toma el periodo seleccionado.');
    window.location.href = `/emitidos/descargar?que=${que}&periodo=${props.periodo}`;
}

// ===== Envío por correo =====
const modalCorreo = ref(false);
const correoIds = ref<number[]>([]);
const correos = ref('');
const mensaje = ref('');
const enviando = ref(false);
const deCorreo = computed(() => props.cfdis.filter((c) => correoIds.value.includes(c.id)));
function abrirCorreo(lista: Cfdi[]) {
    if (!lista.length) return alerta.aviso('Selecciona CFDI', 'Marca los CFDI que quieres enviar.');
    if (lista.length > 100) return alerta.aviso('Demasiados', 'Envía máximo 100 CFDI a la vez.');
    correoIds.value = lista.map((c) => c.id);
    correos.value = lista.length === 1 ? lista[0].correo ?? '' : '';
    mensaje.value = '';
    modalCorreo.value = true;
}
function enviar() {
    const lista = correos.value.split(/[,;\s]+/).map((x) => x.trim()).filter(Boolean);
    if (deCorreo.value.length === 1 && !lista.length) return alerta.aviso('Falta el correo', 'Escribe al menos un correo.');
    enviando.value = true;
    router.post('/emitidos/enviar', { ids: correoIds.value, correos: deCorreo.value.length === 1 ? lista : [], mensaje: mensaje.value }, {
        preserveScroll: true,
        onSuccess: () => {
            modalCorreo.value = false;
            if (det.value && correoIds.value.includes(det.value.id)) ver(det.value);
        },
        onError: (e: any) => alerta.errores(e),
        onFinish: () => (enviando.value = false),
    });
}

// ===== Carga de XML (acumulativa) =====
interface FilaCarga { n: number; archivo: string; situacion: 'nuevo' | 'duplicado' | 'omitido' | 'error'; mensaje: string | null; uuid?: string; tipo?: string; serie?: string | null; folio?: string | null; fecha?: string; receptor_rfc?: string; receptor_nombre?: string | null; total?: number; moneda?: string }
interface VistaCarga { token: string; resumen: { leidos: number; nuevos: number; duplicados: number; omitidos: number; errores: number; total: number }; filas: FilaCarga[] }
const modalCarga = ref(false);
const archivos = ref<File[]>([]);
const arrastrando = ref(false);
const validando = ref(false);
const importando = ref(false);
const vista = ref<VistaCarga | null>(null);
const errorCarga = ref('');
const verSituacion = ref<'todas' | FilaCarga['situacion']>('todas');
const inputArchivos = ref<HTMLInputElement>();
function abrirCarga() {
    archivos.value = [];
    vista.value = null;
    errorCarga.value = '';
    verSituacion.value = 'todas';
    modalCarga.value = true;
}
function elegir(lista?: FileList | null) {
    if (!lista?.length) return;
    const validos = [...lista].filter((f) => /\.(xml|zip)$/i.test(f.name));
    errorCarga.value = validos.length < lista.length ? 'Solo se aceptan archivos .xml o .zip; se ignoraron los demás.' : '';
    if (validos.length > 200) return (errorCarga.value = 'Selecciona máximo 200 archivos a la vez (o júntalos en un ZIP).');
    const grandes = validos.filter((f) => f.size > 50 * 1024 * 1024);
    if (grandes.length) return (errorCarga.value = `${grandes[0].name} pesa más de 50 MB.`);
    archivos.value = validos;
    vista.value = null;
}
const pesoTotal = computed(() => archivos.value.reduce((a, f) => a + f.size, 0));
const peso = (b: number) => (b > 1024 * 1024 ? `${(b / 1024 / 1024).toFixed(1)} MB` : `${Math.max(1, Math.round(b / 1024))} KB`);
const xsrf = () => decodeURIComponent(document.cookie.match(/XSRF-TOKEN=([^;]+)/)?.[1] ?? '');
async function validar() {
    if (!archivos.value.length) return inputArchivos.value?.click();
    validando.value = true;
    errorCarga.value = '';
    try {
        const datos = new FormData();
        archivos.value.forEach((f) => datos.append('archivos[]', f));
        const { ok, status, json: j } = await subir('/emitidos/previsualizar', datos);
        if ((j as any)?.cancelada) return;
        if (!ok) return (errorCarga.value = (Object.values(j.errors ?? {}).flat()[0] as string) ?? j.message ?? `Error ${status}`);
        vista.value = j;
        verSituacion.value = 'todas';
    } catch {
        errorCarga.value = 'No se pudieron enviar los archivos. Revisa tu conexión e inténtalo de nuevo.';
    } finally {
        validando.value = false;
    }
}
const filasVista = computed(() => (vista.value?.filas ?? []).filter((f) => verSituacion.value === 'todas' || f.situacion === verSituacion.value));
const SITUACION: Record<string, { txt: string; clase: string; icono: any }> = {
    nuevo: { txt: 'Nuevo', clase: 'ok', icono: CheckCircle2 },
    duplicado: { txt: 'Ya registrado', clase: 'borde', icono: Link2 },
    omitido: { txt: 'Omitido', clase: 'warn', icono: CircleSlash },
    error: { txt: 'Error', clase: 'bad', icono: AlertTriangle },
};
function importar() {
    if (!vista.value?.resumen.nuevos) return;
    importando.value = true;
    router.post('/emitidos/importar', { token: vista.value.token, periodo: props.periodo }, {
        preserveScroll: true,
        onSuccess: () => (modalCarga.value = false),
        onError: (e: any) => alerta.errores(e),
        onFinish: () => (importando.value = false),
    });
}

// ===== Bitácora de cargas =====
interface Carga { id: number; archivos: string; leidos: number; nuevos: number; restaurados: number; duplicados: number; vigentes: number; periodos: string[]; usuario: string | null; fecha: string; deshecha_at: string | null; deshecha_por: string | null }
const modalCargas = ref(false);
const cargas = ref<Carga[] | null>(null);
async function verCargas() {
    modalCargas.value = true;
    cargas.value = null;
    try {
        cargas.value = (await getJson<{ cargas: Carga[] }>('/emitidos/cargas')).cargas;
    } catch {
        modalCargas.value = false;
        alerta.error('No se pudo cargar el historial', 'Intenta de nuevo.');
    }
}
function deshacer(c: Carga) {
    confirmarYEnviar('¿Deshacer esta carga?', `Se quitarán los ${c.vigentes} CFDI que agregó (${c.archivos}). No se puede si alguno ya se envió, tiene observaciones o cancelación registrada.`,
        'delete', `/emitidos/cargas/${c.id}`, {}, { aceptar: 'Sí, deshacer', peligro: true, exito: () => verCargas() });
}

// ===== Detalle =====
const modalDet = ref(false);
const det = ref<Detalle | null>(null);
const cargandoDet = ref(false);
const fObs = ref('');
const guardando = ref(false);
async function ver(c: Cfdi) {
    cargandoDet.value = !det.value || det.value.id !== c.id;
    modalDet.value = true;
    try {
        det.value = await getJson<Detalle>(`/emitidos/${c.id}`);
        fObs.value = det.value.observaciones ?? '';
    } catch {
        modalDet.value = false;
        alerta.error('No se pudo abrir el CFDI', 'Intenta de nuevo.');
    } finally {
        cargandoDet.value = false;
    }
}
async function guardarObs() {
    if (!det.value) return;
    guardando.value = true;
    try {
        const r = await fetch(`/emitidos/${det.value.id}`, {
            method: 'PUT', credentials: 'same-origin', body: JSON.stringify({ observaciones: fObs.value }),
            headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-XSRF-TOKEN': xsrf() },
        });
        const j = await r.json().catch(() => ({}));
        if (!r.ok) throw new Error((Object.values(j.errors ?? {}).flat()[0] as string) ?? j.message ?? `Error ${r.status}`);
        Object.assign(det.value, j);
        const fila = props.cfdis.find((x) => x.id === det.value!.id);
        if (fila) Object.assign(fila, j);
        alerta.exito('Observaciones guardadas', '');
    } catch (e: any) {
        alerta.error('No se pudo guardar', e?.message ?? 'Intenta de nuevo.');
    } finally {
        guardando.value = false;
    }
}

// ===== Cancelación =====
const modalCancelar = ref(false);
const fCancel = ref({ motivo: '02', folio_sustitucion: '', resultado: 'cancelado' as 'cancelado' | 'en_proceso', nota: '' });
const cancelando = ref(false);
function abrirCancelar() {
    if (!det.value) return;
    const pagosVig = det.value.complementos.filter((p) => p.estado === 'vigente');
    if (pagosVig.length) return alerta.aviso('Tiene pagos vigentes', `Primero cancela los complementos de pago ${[...new Set(pagosVig.map((p) => p.folio))].join(', ')}.`);
    fCancel.value = { motivo: '02', folio_sustitucion: '', resultado: 'cancelado', nota: '' };
    modalCancelar.value = true;
}
function cancelar() {
    if (!det.value) return;
    cancelando.value = true;
    router.post(`/emitidos/${det.value.id}/cancelar`, { ...fCancel.value, folio_sustitucion: fCancel.value.motivo === '01' ? fCancel.value.folio_sustitucion.trim() : null }, {
        preserveScroll: true,
        onSuccess: () => {
            modalCancelar.value = false;
            ver(det.value!);
        },
        onError: (e: any) => alerta.errores(e),
        onFinish: () => (cancelando.value = false),
    });
}
function resolver(resultado: 'aceptada' | 'rechazada') {
    if (!det.value) return;
    const d = det.value;
    confirmarYEnviar(resultado === 'aceptada' ? '¿El receptor aceptó la cancelación?' : '¿El receptor rechazó la cancelación?',
        resultado === 'aceptada' ? `${d.folio} quedará como cancelado y dejará de sumar.` : `${d.folio} vuelve a quedar vigente.`,
        'post', `/emitidos/${d.id}/cancelacion`, { resultado }, { aceptar: resultado === 'aceptada' ? 'Sí, quedó cancelado' : 'Sí, sigue vigente', peligro: resultado === 'aceptada', exito: () => ver(d) });
}

// ===== PDF / historial / quitar =====
const modalPdf = ref(false);
const pdfDe = ref<Cfdi | null>(null);
const urlPdf = ref('');
const cargandoPdf = ref(false);
function verPdf(c: Cfdi) {
    pdfDe.value = c;
    urlPdf.value = `/emitidos/${c.id}/pdf?t=${Date.now()}`;
    cargandoPdf.value = true;
    modalPdf.value = true;
}
const modalTraza = ref(false);
const traza = ref<Cfdi | null>(null);
function historial(c: Cfdi) {
    traza.value = c;
    modalTraza.value = true;
}
/** Ciclo de vida de la factura, para leerlo de un vistazo en el detalle. */
const ciclo = computed(() => {
    const d = det.value;
    if (!d) return [];
    const cobro = d.tipo !== 'I' ? null : d.metodo_pago === 'PUE' ? { ok: true, sub: 'Pagada en una sola exhibición' }
        : d.saldo <= 0 ? { ok: true, sub: 'Cobrada con complemento de pago' } : { ok: false, sub: d.pagado ? `Saldo ${dinero(d.saldo, d.moneda)}` : 'Sin pagos registrados' };
    return [
        { t: 'Timbrada', ok: true, sub: d.fecha_timbrado ? fecha(d.fecha_timbrado) : fecha(d.fecha), icono: BadgeCheck },
        { t: d.estado === 'cancelado' ? 'Cancelada' : d.estado === 'en_proceso' ? 'Cancelación en proceso' : 'Vigente', ok: d.estado === 'vigente', mal: d.estado !== 'vigente', sub: d.estado === 'vigente' ? 'Válida ante el SAT' : d.cancelacion?.motivo ? `Motivo ${d.cancelacion.motivo}` : '', icono: d.estado === 'vigente' ? CheckCircle2 : XCircle },
        { t: 'Enviada al cliente', ok: !!d.enviado_at, sub: d.enviado_at ? fecha(d.enviado_at) : 'Pendiente de enviar', icono: d.enviado_at ? MailCheck : Mail },
        ...(cobro ? [{ t: cobro.ok ? 'Cobrada' : 'Por cobrar', ok: cobro.ok, sub: cobro.sub, icono: cobro.ok ? HandCoins : CircleDashed }] : []),
    ];
});
function quitar(c: Cfdi) {
    eliminar(`/emitidos/${c.id}`, `el CFDI ${c.folio} de ${c.receptor_nombre}`, 'Se quita del registro (no lo cancela ante el SAT); queda en la bitácora y lo puedes volver a cargar con su XML.', () => (modalDet.value = false));
}

// Visor de XML
const enVisor = ref<{ tipo: 'emitido'; id: number } | null>(null);
const verXml = (c: { id: number }) => (enVisor.value = { tipo: 'emitido', id: c.id });
</script>

<template>
    <div class="page libre">
        <PageHeader titulo="Registro de CFDI" :desc="`Todos los CFDI emitidos por ${empresa.nombre_corto} (${empresa.rfc}). Carga los XML timbrados o el ZIP de la descarga masiva del SAT.`" :icono="ReceiptText">
            <Button severity="secondary" outlined @click="verCargas"><History :size="16" /> Historial de cargas</Button>
            <a :href="`/emitidos/exportar?periodo=${periodo}&buscar=${encodeURIComponent(buscar)}`"><Button severity="secondary" outlined :disabled="!cfdis.length"><Download :size="16" /> Excel</Button></a>
            <Button class="btn-nuevo" @click="abrirCarga"><Upload :size="16" /> Cargar XML</Button>
        </PageHeader>

        <div class="filtros anim">
            <div class="grupo">
                <CalendarDays :size="17" />
                <span>Periodo</span>
                <Select :model-value="buscar ? null : periodo" :options="opcionesPeriodo" option-label="label" option-value="value" class="sel-periodo" placeholder="Búsqueda en todos" @update:model-value="cambiarPeriodo" />
            </div>
            <form class="grupo buscar" @submit.prevent="hacerBusqueda">
                <Search :size="16" />
                <InputText v-model="textoBuscar" placeholder="UUID, folio (A-123), RFC o cliente — busca en todos los periodos" />
                <Button type="submit" size="small">Buscar</Button>
                <Button v-if="buscar" type="button" size="small" severity="secondary" text @click="textoBuscar = ''; ir({ periodo })"><X :size="14" /> Quitar</Button>
            </form>
            <div class="grupo mes">
                <span class="muted">Todo el mes:</span>
                <Button size="small" severity="secondary" outlined :disabled="!cfdis.length || !!buscar || periodo === 'todos'" @click="descargarMes('xml')"><FileArchive :size="14" /> XML</Button>
                <Button size="small" severity="secondary" outlined :disabled="!cfdis.length || !!buscar || periodo === 'todos'" @click="descargarMes('ambos')"><FileArchive :size="14" /> XML y PDF</Button>
            </div>
        </div>
        <div v-if="buscar" class="banda info anim"><Search :size="15" /> {{ cfdis.length }} resultado(s) para «{{ buscar }}» en todos los periodos.</div>

        <div class="kpis anim">
            <div class="kpi c1"><span>Facturado</span><b>{{ dinero(facturado) }}</b><small>ingresos menos notas de crédito, sin cancelados · {{ clientes }} receptor(es)</small><i class="k-ico"><ReceiptText :size="19" /></i></div>
            <div class="kpi c2"><span>IVA trasladado</span><b>{{ dinero(ivaTrasladado) }}</b><small>{{ cfdis.length }} comprobante(s) en la vista</small><i class="k-ico"><Landmark :size="19" /></i></div>
            <div class="kpi c3"><span>Por cobrar (PPD)</span><b>{{ dinero(porCobrar.reduce((a, c) => a + c.saldo, 0)) }}</b><small>{{ porCobrar.length }} factura(s) sin complemento completo</small><i class="k-ico"><Wallet :size="19" /></i></div>
            <div class="kpi c4"><span>Cancelados</span><b>{{ cancelados.length }}</b><small>{{ cancelados.filter((c) => c.estado === 'en_proceso').length }} en proceso · {{ sinEnviar }} vigente(s) sin enviar</small><i class="k-ico"><Ban :size="19" /></i></div>
        </div>

        <div v-if="deLaCarga" class="banda nueva anim"><Sparkles :size="15" /> Se resaltan los {{ deLaCarga }} CFDI que agregó tu última carga en este periodo.</div>

        <div class="barra-t anim">
        <nav class="vistas" aria-label="Vistas rápidas">
            <button v-for="v in VISTAS" v-show="v.k === 'todas' || cuentaVista[v.k]" :key="v.k" type="button" class="vista-b" :class="[v.color, { on: vistaRapida === v.k }]"
                :aria-pressed="vistaRapida === v.k" v-tooltip.top="v.ayuda" @click="vistaRapida = v.k">
                <component :is="v.icono" :size="15" /> {{ v.t }} <span class="n">{{ cuentaVista[v.k] }}</span>
            </button>
        </nav>

        <div class="lote" :class="{ activo: seleccion.size }">
            <label class="todos" v-tooltip.top="'Marca facturas para descargarlas juntas o enviarlas por correo. Haz clic en una fila para ver su detalle.'"><input type="checkbox" :checked="todosVisibles" :disabled="!visibles.length" @change="alternarVisibles" />
                <Transition name="aparece" mode="out-in"><b v-if="seleccion.size" :key="seleccion.size" class="cuenta-sel">{{ seleccion.size }} seleccionada(s)</b><span v-else>Seleccionar {{ visibles.length }}</span></Transition></label>
            <Button size="small" severity="secondary" text :disabled="!seleccion.size" v-tooltip.top="'Descargar XML'" aria-label="Descargar XML" @click="descargar('xml')"><FileCode2 :size="15" /> XML</Button>
            <Button size="small" severity="secondary" text :disabled="!seleccion.size" v-tooltip.top="'Descargar PDF'" aria-label="Descargar PDF" @click="descargar('pdf')"><FileText :size="15" /> PDF</Button>
            <Button size="small" severity="secondary" text :disabled="!seleccion.size" v-tooltip.top="'XML y PDF en un ZIP'" aria-label="Descargar XML y PDF" @click="descargar('ambos')"><FolderArchive :size="15" /> Ambos</Button>
            <Button size="small" :disabled="!seleccion.size" @click="abrirCorreo(elegidos)"><Send :size="14" /> Enviar</Button>
            <Button v-if="seleccion.size" size="small" severity="secondary" text aria-label="Limpiar selección" @click="seleccion = new Set()"><X :size="14" /></Button>
        </div>
        </div>

        <section class="panel tabla">
            <TablaApp ref="tabla" :filas="filasVistas" :columnas="columnas" fila-clic @fila="ver"
                :clase-fila="(c: Cfdi) => [c.estado === 'cancelado' ? 'cancelado' : '', ultimaCarga && c.carga_id === ultimaCarga ? 'recien' : '', seleccion.has(c.id) ? 'elegido' : ''].join(' ')"
                :vacio="vistaRapida !== 'todas' ? 'Ningún CFDI en esta vista.' : buscar ? `No hay CFDI que coincidan con «${buscar}».` : `No hay CFDI emitidos en ${nombrePeriodo(periodo).toLowerCase()}. Usa «Cargar XML» para registrarlos.`">
                <template #sel="{ fila }"><input type="checkbox" class="chk" :checked="seleccion.has(fila.id)" :aria-label="`Seleccionar ${fila.folio}`" @click.stop @change="alternar(fila)" /></template>
                <template #folio="{ fila }">
                    <div class="fol" v-tooltip.top="`UUID ${fila.uuid}`"><span class="folio">{{ fila.folio }}</span><span v-if="ultimaCarga && fila.carga_id === ultimaCarga" class="pill ok mini">Nuevo</span></div>
                </template>
                <template #fecha="{ fila }"><div class="cli"><b class="f-d">{{ fecha(fila.fecha.slice(0, 10)) }}</b><small>{{ fila.fecha.slice(11, 16) }} h</small></div></template>
                <template #receptor_nombre="{ fila }">
                    <div class="cli con-av"><span class="av" :class="TIPO[fila.tipo]">{{ fila.receptor_nombre.trim().slice(0, 1) }}</span><span><b>{{ fila.receptor_nombre }}</b><small class="mono">{{ fila.receptor_rfc }}</small></span></div>
                </template>
                <template #metodo_pago="{ fila }"><span v-if="fila.metodo_pago" class="met" :class="fila.metodo_pago">{{ fila.metodo_pago === 'PPD' ? 'A crédito' : 'De contado' }}<small>{{ fila.metodo_pago }}</small></span><span v-else class="muted">—</span></template>
                <template #tipo_txt="{ fila }"><span class="tipo" :class="TIPO[fila.tipo]">{{ fila.tipo_txt }}</span></template>
                <template #estado_txt="{ fila }">
                    <span class="pill" :class="ESTADO[fila.estado]">{{ fila.estado === 'en_proceso' ? 'En proceso' : fila.estado_txt }}</span>
                    <span v-if="fila.prueba" class="pill warn mini-p" v-tooltip.top="'Timbrado de pruebas: sin validez fiscal'">Prueba</span>
                    <MailCheck v-if="fila.enviado_at" :size="14" class="ico-env" v-tooltip.top="`Enviado ${fecha(fila.enviado_at)} a ${fila.enviado_a}`" />
                </template>
                <template #total="{ fila }">
                    <b class="num" :class="{ neg: fila.signo < 0, tachado: fila.estado === 'cancelado' }">{{ dinero(fila.tipo === 'P' ? fila.pago_monto ?? 0 : (fila.tipo === 'E' ? -1 : 1) * fila.total, fila.moneda) }}</b><small v-if="fila.moneda !== 'MXN'" class="muted"> {{ fila.moneda }}</small>
                </template>
                <template #cobro_estado="{ fila }">
                    <span class="pill" :class="COBRO[fila.cobro_estado]" v-tooltip.top="fila.saldo > 0 && fila.pagado ? `Cobrado ${dinero(fila.pagado)} · saldo ${dinero(fila.saldo)}` : ''">{{ fila.cobro_estado }}</span>
                    <Landmark v-if="fila.banco" :size="14" class="ico-banco" v-tooltip.top="`En conciliación: ${fila.banco.n} depósito(s) por ${dinero(fila.banco.monto)} · último ${fecha(fila.banco.fecha)}`" />
                </template>
                <template #acciones="{ fila }">
                    <div class="acc">
                        <button type="button" class="ver" v-tooltip.top="'Ver PDF'" aria-label="Ver PDF" @click.stop="verPdf(fila)"><FileText :size="16" /></button>
                        <button v-if="fila.estado === 'vigente' && ['Por cobrar', 'Cobro parcial'].includes(fila.cobro_estado)" type="button" class="pagar" v-tooltip.top="'Registrar pago (complemento)'" aria-label="Registrar pago" @click.stop="router.visit(`/facturar/pago?factura=${fila.id}`)"><HandCoins :size="16" /></button>
                        <button type="button" class="ver" v-tooltip.top="'Ver XML'" aria-label="Ver XML" @click.stop="verXml(fila)"><FileSearch :size="16" /></button>
                        <a :href="`/emitidos/${fila.id}/xml`" class="xml" v-tooltip.top="'Descargar XML'" aria-label="Descargar XML" @click.stop><FileCode2 :size="16" /></a>
                        <button type="button" class="mail" v-tooltip.top="fila.correo ? `Enviar a ${fila.correo}` : 'Enviar por correo'" aria-label="Enviar por correo" @click.stop="abrirCorreo([fila])"><Mail :size="16" /></button>
                        <button type="button" class="his" v-tooltip.top="'Historial'" aria-label="Historial" @click.stop="historial(fila)"><History :size="16" /></button>
                    </div>
                </template>
            </TablaApp>
        </section>
    </div>

    <!-- Carga -->
    <Modal v-model="modalCarga" titulo="Cargar CFDI emitidos" :sub="`Se registran en la empresa del RFC emisor (${empresa.nombre_corto} u otra de tus empresas). Los repetidos se omiten.`" :icono="Upload" ancho="xl">
        <div class="carga">
            <label class="drop" :class="{ on: arrastrando, listo: archivos.length }" @dragover.prevent="arrastrando = true" @dragleave.prevent="arrastrando = false"
                @drop.prevent="arrastrando = false; elegir($event.dataTransfer?.files)">
                <input ref="inputArchivos" type="file" accept=".xml,.zip" multiple hidden @change="elegir(($event.target as HTMLInputElement).files); ($event.target as HTMLInputElement).value = ''" />
                <template v-if="archivos.length">
                    <span class="drop-ok"><FolderArchive :size="22" /></span>
                    <b>{{ archivos.length === 1 ? archivos[0].name : `${archivos.length} archivos` }}</b>
                    <small>{{ peso(pesoTotal) }} · haz clic para cambiar la selección</small>
                </template>
                <template v-else>
                    <CloudUpload :size="28" class="drop-ico" />
                    <b>Arrastra aquí los XML o el ZIP</b>
                    <small>o haz clic para seleccionarlos · hasta 200 archivos, ZIP con hasta 1,000 XML</small>
                </template>
            </label>
            <div v-if="!vista" class="banda info"><RotateCcw :size="15" /> La carga es acumulativa: solo se agregan los CFDI que faltan; los ya registrados conservan su estado, envíos y observaciones.</div>
            <div v-if="errorCarga" class="banda bad"><AlertTriangle :size="15" /> {{ errorCarga }}</div>

            <template v-if="vista">
                <div class="resumen">
                    <button type="button" :class="{ on: verSituacion === 'todas' }" @click="verSituacion = 'todas'"><b>{{ vista.resumen.leidos }}</b> leídos</button>
                    <button type="button" class="ok" :class="{ on: verSituacion === 'nuevo' }" @click="verSituacion = 'nuevo'"><b>{{ vista.resumen.nuevos }}</b> nuevos</button>
                    <button type="button" class="borde" :class="{ on: verSituacion === 'duplicado' }" @click="verSituacion = 'duplicado'"><b>{{ vista.resumen.duplicados }}</b> ya registrados</button>
                    <button type="button" class="warn" :class="{ on: verSituacion === 'omitido' }" @click="verSituacion = 'omitido'"><b>{{ vista.resumen.omitidos }}</b> omitidos</button>
                    <button type="button" class="bad" :class="{ on: verSituacion === 'error' }" @click="verSituacion = 'error'"><b>{{ vista.resumen.errores }}</b> con error</button>
                    <span style="flex: 1" />
                    <span class="muted">Nuevos por <b>{{ dinero(vista.resumen.total) }}</b></span>
                </div>
                <div class="vista">
                    <table>
                        <thead><tr><th>Situación</th><th>Archivo</th><th>Fecha</th><th>Tipo</th><th>Folio</th><th>Receptor</th><th class="der">Total</th></tr></thead>
                        <tbody>
                            <tr v-for="f in filasVista" :key="f.n">
                                <td><span class="pill" :class="SITUACION[f.situacion].clase"><component :is="SITUACION[f.situacion].icono" :size="12" /> {{ SITUACION[f.situacion].txt }}</span></td>
                                <td class="arch"><span>{{ f.archivo }}</span><small v-if="f.mensaje" :class="f.situacion">{{ f.mensaje }}</small></td>
                                <td>{{ f.fecha ? fecha(f.fecha) : '' }}</td>
                                <td>{{ f.tipo ?? '' }}</td>
                                <td class="mono">{{ f.uuid ? [f.serie, f.folio].filter(Boolean).join('-') || f.uuid.slice(0, 8) : '' }}</td>
                                <td><template v-if="f.receptor_rfc">{{ f.receptor_nombre || f.receptor_rfc }} <small class="muted mono">{{ f.receptor_rfc }}</small></template></td>
                                <td class="der num">{{ f.total !== undefined ? dinero(f.total, f.moneda) : '' }}</td>
                            </tr>
                            <tr v-if="!filasVista.length"><td colspan="7" class="muted vacio">Nada en esta situación.</td></tr>
                        </tbody>
                    </table>
                </div>
            </template>
        </div>
        <template #pie>
            <Button severity="secondary" text @click="modalCarga = false">Cancelar</Button>
            <Button v-if="!vista" :loading="validando" :disabled="!archivos.length" @click="validar"><ListChecks :size="16" /> Leer y validar</Button>
            <Button v-else :loading="importando" :disabled="!vista.resumen.nuevos" @click="importar"><Upload :size="16" /> Agregar {{ vista.resumen.nuevos }} CFDI nuevo(s)</Button>
        </template>
    </Modal>

    <!-- Detalle -->
    <Modal v-model="modalDet" :titulo="det ? `${det.tipo_txt} ${det.folio} · ${det.receptor_nombre}` : 'CFDI emitido'" :sub="det ? `UUID ${det.uuid}` : 'Cargando…'" :icono="ReceiptText" ancho="xl">
        <div v-if="cargandoDet" class="cargando"><LoaderCircle :size="24" class="gira" /> Leyendo el CFDI…</div>
        <div v-else-if="det" class="det">
            <div v-if="det.estado !== 'vigente'" class="banda" :class="det.estado === 'cancelado' ? 'bad' : 'warn'">
                <XCircle :size="16" />
                <span v-if="det.estado === 'cancelado'"><b>Cancelado</b> el {{ fecha(det.cancelacion?.cancelado ?? '') }} · motivo {{ det.cancelacion?.motivo }}<template v-if="det.cancelacion?.sustitucion"> · lo sustituye <span class="mono">{{ det.cancelacion.sustitucion }}</span></template><template v-if="det.cancelacion?.por"> · registró {{ det.cancelacion.por }}</template></span>
                <span v-else><b>Cancelación en proceso</b> desde el {{ fecha(det.cancelacion?.solicitada ?? '') }} · motivo {{ det.cancelacion?.motivo }} · el receptor tiene 3 días hábiles para aceptarla o rechazarla.</span>
            </div>
            <div class="heroe" :class="det.estado">
                <div class="h-izq">
                    <span class="tipo" :class="TIPO[det.tipo]">{{ det.tipo_txt }}</span>
                    <b class="h-folio">{{ det.folio }}</b>
                    <small class="mono">UUID {{ det.uuid }}</small>
                </div>
                <div class="h-der">
                    <small>{{ det.tipo === 'P' ? 'Monto pagado' : 'Total' }}</small>
                    <b :class="{ tachado: det.estado === 'cancelado' }">{{ dinero(det.tipo === 'P' ? det.pago_monto ?? 0 : det.total, det.moneda) }}</b>
                    <span v-if="det.prueba" class="pill warn mini-p"><FlaskConical :size="11" /> Prueba · sin validez fiscal</span>
                </div>
            </div>
            <ol class="ciclo">
                <li v-for="(p, i) in ciclo" :key="p.t" :class="{ ok: p.ok, mal: p.mal }" :style="{ animationDelay: `${i * 80}ms` }">
                    <span class="c-ico"><component :is="p.icono" :size="16" /></span>
                    <span class="c-tx"><b>{{ p.t }}</b><small>{{ p.sub }}</small></span>
                </li>
            </ol>
            <div class="cajas">
                <div class="caja">
                    <h4>Receptor (cliente)</h4>
                    <b>{{ det.receptor_nombre }}</b>
                    <span class="mono">{{ det.receptor_rfc }}</span>
                    <small class="muted">Uso {{ det.uso_txt ?? '—' }}</small>
                    <small v-if="det.cliente" class="muted">{{ det.cliente.correo ?? 'Sin correo en el catálogo' }}</small>
                    <small v-else class="muted">No está en el catálogo de clientes</small>
                </div>
                <div class="caja">
                    <h4>Comprobante</h4>
                    <span>CFDI {{ det.version }} · {{ det.tipo_txt }} · emitido {{ fecha(det.fecha) }}</span>
                    <span v-if="det.metodo_pago">{{ det.metodo_pago }} · {{ det.forma_txt ?? 'sin forma' }}</span>
                    <small class="muted">Timbrado {{ det.fecha_timbrado ? fecha(det.fecha_timbrado) : '—' }} · {{ det.moneda }}<template v-if="det.tipo_cambio && det.moneda !== 'MXN'"> · TC {{ det.tipo_cambio }}</template></small>
                </div>
                <div class="caja">
                    <h4>Envío al cliente</h4>
                    <template v-if="det.enviado_at"><span><MailCheck :size="14" class="ico-env" /> Enviado {{ fecha(det.enviado_at) }}</span><small class="muted">{{ det.enviado_a }}</small></template>
                    <span v-else class="muted">Aún no se envía por correo.</span>
                    <div><Button size="small" severity="secondary" outlined @click="abrirCorreo([det])"><Send :size="13" /> {{ det.enviado_at ? 'Reenviar' : 'Enviar' }}</Button></div>
                </div>
            </div>

            <div class="vista">
                <table>
                    <thead><tr><th>Clave</th><th class="der">Cant.</th><th>Unidad</th><th>Descripción</th><th class="der">Valor unit.</th><th class="der">Importe</th><th>IVA</th></tr></thead>
                    <tbody>
                        <tr v-for="(k, i) in det.conceptos" :key="i">
                            <td class="mono">{{ k.clave }}</td><td class="der">{{ k.cantidad }}</td><td>{{ k.clave_unidad }}</td>
                            <td>{{ k.descripcion }}<small v-if="k.no_identificacion" class="muted"> · {{ k.no_identificacion }}</small></td>
                            <td class="der num">{{ dinero(k.valor_unitario, det.moneda) }}</td><td class="der num">{{ dinero(k.importe, det.moneda) }}</td>
                            <td>{{ k.iva === null ? '—' : k.iva === 'exento' ? 'Exento' : `${k.iva} %` }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <div class="fila2">
                <div class="lado">
                    <div v-if="det.tipo === 'I' && det.metodo_pago === 'PPD'" class="bloque">
                        <h4><Wallet :size="14" /> Cobros de esta factura</h4>
                        <div v-if="!det.complementos.length" class="muted">Sin complementos de pago emitidos. Saldo {{ dinero(det.saldo || det.total, det.moneda) }}.</div>
                        <div v-for="p in det.complementos" :key="`${p.id}-${p.parcialidad}`" class="lin" :class="{ tachada: p.estado === 'cancelado' }">
                            <span>Parcialidad {{ p.parcialidad }} · {{ fecha(p.fecha) }} · <span class="mono">{{ p.folio }}</span><template v-if="p.estado !== 'vigente'"> ({{ p.estado === 'cancelado' ? 'cancelado' : 'en proceso' }})</template></span><b class="num">{{ dinero(p.pagado) }}</b>
                        </div>
                        <div v-if="det.complementos.length" class="lin tot"><span>Saldo</span><b class="num">{{ dinero(det.saldo, det.moneda) }}</b></div>
                    </div>
                    <div v-if="det.pagos_complemento.length" class="bloque">
                        <h4><Banknote :size="14" /> Complemento de pago</h4>
                        <template v-for="(p, i) in det.pagos_complemento" :key="i">
                            <div v-for="d in p.documentos" :key="d.uuid + d.parcialidad" class="lin">
                                <span>{{ fecha(p.fecha) }} · forma {{ p.forma }} · {{ [d.serie, d.folio].filter(Boolean).join('-') || d.uuid.slice(0, 8) }} (parc. {{ d.parcialidad }})</span><b class="num">{{ dinero(d.pagado, p.moneda) }}</b>
                            </div>
                        </template>
                    </div>
                    <div v-if="det.relacionados.length || det.lo_relacionan.length" class="bloque">
                        <h4><Link2 :size="14" /> CFDI relacionados</h4>
                        <div v-for="r in det.relacionados" :key="r.uuid" class="lin">
                            <span>Relaciona ({{ r.tipo_relacion }}) · <span class="mono">{{ r.folio ?? r.uuid }}</span></span>
                            <small class="muted">{{ r.id ? 'registrado' : 'no está cargado' }}</small>
                        </div>
                        <div v-for="r in det.lo_relacionan" :key="r.id" class="lin">
                            <span>Lo relaciona {{ r.tipo_txt.toLowerCase() }} <span class="mono">{{ r.folio }}</span> ({{ r.tipo_relacion }})</span>
                            <small class="muted">{{ r.estado === 'vigente' ? 'vigente' : r.estado === 'cancelado' ? 'cancelado' : 'en proceso' }}</small>
                        </div>
                    </div>
                    <div v-if="det.banco" class="bloque">
                        <h4><Landmark :size="14" /> En la conciliación bancaria</h4>
                        <div class="lin"><span>{{ det.banco.n }} depósito(s) con esta factura · último {{ fecha(det.banco.fecha) }}</span><b class="num">{{ dinero(det.banco.monto) }}</b></div>
                    </div>
                    <div class="bloque">
                        <h4>Observaciones</h4>
                        <Textarea v-model="fObs" rows="2" maxlength="2000" auto-resize placeholder="Notas internas sobre este CFDI" />
                        <div class="der"><Button size="small" :disabled="fObs.trim() === (det.observaciones ?? '')" :loading="guardando" @click="guardarObs"><Save :size="14" /> Guardar</Button></div>
                    </div>
                </div>
                <div class="totales">
                    <div><span>Subtotal</span><b>{{ dinero(det.subtotal, det.moneda) }}</b></div>
                    <div v-if="det.descuento"><span>Descuento</span><b>−{{ dinero(det.descuento, det.moneda) }}</b></div>
                    <div v-if="det.iva_16"><span>IVA 16 %</span><b>{{ dinero(det.iva_16, det.moneda) }}</b></div>
                    <div v-if="det.iva_8"><span>IVA 8 %</span><b>{{ dinero(det.iva_8, det.moneda) }}</b></div>
                    <div v-if="det.base_iva_0"><span>Base IVA 0 %</span><b>{{ dinero(det.base_iva_0, det.moneda) }}</b></div>
                    <div v-if="det.base_exenta"><span>Base exenta</span><b>{{ dinero(det.base_exenta, det.moneda) }}</b></div>
                    <div v-if="det.ieps"><span>IEPS</span><b>{{ dinero(det.ieps, det.moneda) }}</b></div>
                    <div v-if="det.ret_isr"><span>Retención ISR</span><b>−{{ dinero(det.ret_isr, det.moneda) }}</b></div>
                    <div v-if="det.ret_iva"><span>Retención IVA</span><b>−{{ dinero(det.ret_iva, det.moneda) }}</b></div>
                    <div class="final"><span>Total</span><b :class="{ tachado: det.estado === 'cancelado' }">{{ dinero(det.total, det.moneda) }}</b></div>
                    <span class="pill" :class="COBRO[det.cobro_estado]">{{ det.cobro_estado }}</span>
                </div>
            </div>
        </div>
        <template #pie>
            <Button v-if="det && puedeEliminar" severity="danger" text @click="quitar(det)"><Trash2 :size="16" /> Quitar del registro</Button>
            <template v-if="det && puedeEliminar">
                <Button v-if="det.estado === 'vigente'" severity="danger" outlined @click="abrirCancelar"><Ban :size="16" /> Registrar cancelación</Button>
                <template v-else-if="det.estado === 'en_proceso'">
                    <Button severity="danger" outlined @click="resolver('aceptada')"><CheckCircle2 :size="16" /> Aceptada</Button>
                    <Button severity="secondary" outlined @click="resolver('rechazada')"><Undo2 :size="16" /> Rechazada</Button>
                </template>
            </template>
            <span style="flex: 1" />
            <a v-if="det" :href="`/emitidos/${det.id}/xml`"><Button severity="secondary" outlined><FileCode2 :size="16" /> XML</Button></a>
            <Button v-if="det" severity="secondary" outlined @click="verPdf(det)"><FileText :size="16" /> PDF</Button>
            <Button v-if="det" severity="secondary" outlined @click="verXml(det)"><FileSearch :size="16" /> Ver XML</Button>
            <Button @click="modalDet = false"><X :size="16" /> Cerrar</Button>
        </template>
    </Modal>

    <!-- Cancelación -->
    <Modal v-model="modalCancelar" titulo="Registrar cancelación" :sub="det ? `${det.tipo_txt} ${det.folio} · ${det.receptor_nombre} · ${dinero(det.total, det.moneda)}` : ''" :icono="Ban" ancho="md">
        <div class="form-cancel">
            <div class="banda warn"><AlertTriangle :size="16" /> Registra aquí la cancelación que hiciste en el portal del SAT o con tu PAC. SIFAC aún no está conectado a un PAC, así que esto no la envía al SAT.</div>
            <Campo label="Motivo de cancelación"><Select v-model="fCancel.motivo" :options="motivos" option-label="label" option-value="value" /></Campo>
            <Campo v-if="fCancel.motivo === '01'" label="UUID del CFDI que lo sustituye" info="Con el motivo 01 primero se emite el CFDI correcto relacionado con tipo 04.">
                <InputText v-model="fCancel.folio_sustitucion" class="mono" placeholder="XXXXXXXX-XXXX-XXXX-XXXX-XXXXXXXXXXXX" maxlength="36" />
            </Campo>
            <Campo label="Respuesta del SAT">
                <div class="opciones">
                    <label :class="{ on: fCancel.resultado === 'cancelado' }"><input v-model="fCancel.resultado" type="radio" value="cancelado" /> <b>Cancelado</b><small>Se canceló de inmediato (sin aceptación o el receptor ya aceptó)</small></label>
                    <label :class="{ on: fCancel.resultado === 'en_proceso' }"><input v-model="fCancel.resultado" type="radio" value="en_proceso" /> <b>En proceso</b><small>Requiere aceptación del receptor; luego registras si la aceptó o rechazó</small></label>
                </div>
            </Campo>
            <Campo label="Nota (opcional)"><Textarea v-model="fCancel.nota" rows="2" maxlength="500" auto-resize placeholder="Ej. Se canceló por error en el RFC; se reexpidió con el folio A-120" /></Campo>
        </div>
        <template #pie>
            <Button severity="secondary" text @click="modalCancelar = false">Volver</Button>
            <Button severity="danger" :loading="cancelando" @click="cancelar"><Ban :size="16" /> Registrar cancelación</Button>
        </template>
    </Modal>

    <!-- Correo -->
    <Modal v-model="modalCorreo" titulo="Enviar por correo" :sub="deCorreo.length === 1 ? `${deCorreo[0].folio} · ${deCorreo[0].receptor_nombre}` : `${deCorreo.length} CFDI · cada uno a su cliente`" :icono="Send" ancho="md">
        <div class="form-cancel">
            <Campo v-if="deCorreo.length === 1" label="Para" info="Separa varios correos con coma (máximo 5). Se adjuntan el XML y el PDF.">
                <InputText v-model="correos" placeholder="cliente@empresa.com" />
            </Campo>
            <template v-else>
                <div class="banda info"><Mail :size="15" /> Cada CFDI se envía con su XML y PDF a los correos de su cliente en el catálogo.</div>
                <div class="lista-env">
                    <div v-for="c in deCorreo" :key="c.id" class="lin"><span><span class="mono">{{ c.folio }}</span> · {{ c.receptor_nombre }}</span><small :class="c.correo ? 'muted' : 'error'">{{ c.correo ?? 'sin correo: se omitirá' }}</small></div>
                </div>
            </template>
            <Campo label="Mensaje (opcional)"><Textarea v-model="mensaje" rows="3" maxlength="1000" auto-resize placeholder="Ej. Le enviamos la factura de noviembre. Quedamos atentos." /></Campo>
        </div>
        <template #pie>
            <Button severity="secondary" text @click="modalCorreo = false">Cancelar</Button>
            <Button :loading="enviando" :disabled="deCorreo.length > 1 && !deCorreo.some((c) => c.correo)" @click="enviar"><Send :size="16" /> Enviar</Button>
        </template>
    </Modal>

    <!-- PDF -->
    <Modal v-model="modalPdf" :titulo="pdfDe ? `${pdfDe.tipo_txt} ${pdfDe.folio}` : 'CFDI'" :sub="pdfDe ? `${pdfDe.receptor_nombre} · representación impresa del XML` : ''" :icono="FileText" ancho="lg">
        <div class="pdf-caja">
            <div v-if="cargandoPdf" class="pdf-cargando"><LoaderCircle :size="26" class="gira" /> Generando PDF…</div>
            <iframe v-if="modalPdf" :src="urlPdf" title="CFDI en PDF" @load="cargandoPdf = false" />
        </div>
        <template #pie>
            <Button severity="secondary" text @click="modalPdf = false">Cerrar</Button>
            <a :href="`${urlPdf}&descargar=1`"><Button><Download :size="16" /> Descargar PDF</Button></a>
        </template>
    </Modal>

    <!-- Historial de cargas -->
    <Modal v-model="modalCargas" titulo="Historial de cargas" :sub="`Cargas acumulativas de CFDI emitidos en ${empresa.nombre_corto}`" :icono="History" ancho="lg">
        <div v-if="!cargas" class="cargando"><LoaderCircle :size="22" class="gira" /> Cargando…</div>
        <div v-else-if="!cargas.length" class="muted vacio">Aún no se han cargado XML en esta empresa.</div>
        <div v-else class="vista">
            <table>
                <thead><tr><th>Fecha y hora</th><th>Usuario</th><th>Archivos</th><th class="der">Agregados</th><th class="der">Ya estaban</th><th>Periodos</th><th></th></tr></thead>
                <tbody>
                    <tr v-for="c in cargas" :key="c.id" :class="{ deshecha: c.deshecha_at }">
                        <td>{{ fecha(c.fecha) }}</td><td>{{ c.usuario ?? '—' }}</td>
                        <td class="arch"><span v-tooltip.top="c.archivos">{{ c.archivos }}</span><small v-if="c.deshecha_at" class="error">Deshecha por {{ c.deshecha_por }} el {{ fecha(c.deshecha_at) }}</small></td>
                        <td class="der"><b>{{ c.nuevos + c.restaurados }}</b><small v-if="c.restaurados" class="muted"> ({{ c.restaurados }} rest.)</small></td>
                        <td class="der">{{ c.duplicados }}</td>
                        <td><button v-for="p in c.periodos" :key="p" type="button" class="per" @click="modalCargas = false; cambiarPeriodo(p)">{{ nombrePeriodo(p) }}</button></td>
                        <td class="der"><Button v-if="puedeEliminar && !c.deshecha_at && c.vigentes" size="small" severity="danger" text @click="deshacer(c)"><Undo2 :size="14" /> Deshacer</Button></td>
                    </tr>
                </tbody>
            </table>
        </div>
        <template #pie><Button @click="modalCargas = false">Cerrar</Button></template>
    </Modal>

    <VisorModal :cfdi="enVisor" @cerrar="enVisor = null" />
    <TrazaModal v-model="modalTraza" :sub="traza ? `${traza.folio} · ${traza.receptor_nombre}` : ''" :url="traza ? `/emitidos/${traza.id}/historial` : null"
        :registro="traza ? { creado: traza.creado, creado_por: traza.creado_por, modificado: traza.modificado, modificado_por: traza.modificado_por } : null" />
</template>

<style scoped>
.filtros { display: flex; flex-wrap: wrap; align-items: center; gap: 10px 18px; margin-bottom: 12px; color: var(--ink-2); font-size: 13px; font-weight: 600; }
.grupo { display: flex; align-items: center; gap: 8px; }
.grupo.buscar { flex: 1; min-width: 360px; }
.grupo.buscar :deep(.p-inputtext) { flex: 1; }
.grupo.mes { font-weight: 500; }
.sel-periodo { min-width: 200px; text-transform: capitalize; }
.lote { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; padding: 8px 12px; margin-bottom: 10px; border: 1px solid var(--line); border-radius: 12px; background: var(--surface); font-size: 13px; }
.lote.activo { border-color: color-mix(in srgb, var(--violeta) 45%, var(--line)); background: color-mix(in srgb, var(--violeta-soft) 50%, var(--surface)); }
.lote b { color: var(--violeta); }
.todos { display: flex; align-items: center; gap: 7px; cursor: pointer; color: var(--ink-2); }
.todos input, .chk { width: 16px; height: 16px; accent-color: var(--violeta); cursor: pointer; }
.folio { font-weight: 700; }
.uuid { color: var(--ink-3); font-size: 12px; }
.cli { display: flex; flex-direction: column; line-height: 1.25; min-width: 0; }
.cli b { font-weight: 600; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.cli small { color: var(--ink-3); font-size: 11px; }
.num { font-variant-numeric: tabular-nums; }
.neg { color: var(--bad); }
.tachado { text-decoration: line-through; color: var(--ink-3); }
.tipo { display: inline-block; padding: 1px 8px; border-radius: 6px; font-size: 11.5px; font-weight: 700; }
.tipo.ing { background: #e0f2fe; color: #0369a1; }
.tipo.egr { background: var(--bad-soft); color: var(--bad); }
.tipo.pag { background: var(--ok-soft); color: var(--ok); }
.tipo.nom, .tipo.tra { background: var(--surface-3); color: var(--ink-2); }
.mini-p { margin-left: 6px; font-size: 10px; padding: 0 6px; }
.ico-banco, .ico-env { margin-left: 6px; color: var(--violeta); vertical-align: middle; }
.acc { display: flex; gap: 4px; }
.acc button, .acc a { display: inline-grid; place-items: center; width: 28px; height: 28px; border-radius: 9px; border: 0; cursor: pointer; }
.acc .ver { background: var(--violeta-soft); color: var(--violeta); }
.acc .pagar { background: var(--ok-soft); color: var(--ok); }
.acc .xml { background: #e0f2fe; color: #0369a1; }
.acc .mail { background: var(--ok-soft); color: var(--ok); }
.acc .his { background: var(--surface-3); color: var(--ink-2); }
:deep(tr.cancelado) td { opacity: .62; }
:deep(tr.elegido) td { background: color-mix(in srgb, var(--violeta-soft) 60%, transparent); }
:deep(tr.recien) td { background: color-mix(in srgb, var(--ok-soft) 55%, transparent); }
.mini { margin-left: 6px; font-size: 10px; padding: 0 6px; }

.carga, .form-cancel { display: flex; flex-direction: column; gap: 12px; }
.form-cancel :deep(.p-select), .form-cancel :deep(.p-inputtext), .form-cancel :deep(textarea) { width: 100%; }
.opciones { display: grid; grid-template-columns: 1fr 1fr; gap: 8px; }
.opciones label { display: grid; grid-template-columns: auto 1fr; gap: 2px 8px; align-items: center; border: 1px solid var(--line); border-radius: 10px; padding: 9px 11px; cursor: pointer; font-size: 13px; }
.opciones label.on { border-color: var(--violeta); background: var(--violeta-soft); }
.opciones small { grid-column: 2; color: var(--ink-3); font-size: 11.5px; }
.lista-env { max-height: 220px; overflow: auto; border: 1px solid var(--line); border-radius: 10px; padding: 6px 10px; display: flex; flex-direction: column; gap: 5px; font-size: 12.5px; }
.lista-env small.error { color: var(--bad); }
.drop { display: flex; flex-direction: column; align-items: center; gap: 4px; padding: 22px; border: 1.5px dashed color-mix(in srgb, var(--violeta) 45%, var(--line-2)); border-radius: 14px; background: color-mix(in srgb, var(--violeta-soft) 45%, var(--surface)); cursor: pointer; text-align: center; transition: .15s; }
.drop:hover, .drop.on { background: var(--violeta-soft); border-color: var(--violeta); }
.drop.listo { border-style: solid; }
.drop b { color: var(--violeta); font-size: 14px; }
.drop small { color: var(--ink-3); font-size: 12px; }
.drop-ico { color: var(--violeta); }
.drop-ok { display: grid; place-items: center; width: 40px; height: 40px; border-radius: 11px; background: #e8f7ee; color: #16a34a; }
.banda { display: flex; align-items: center; gap: 8px; padding: 9px 12px; border-radius: 10px; font-size: 12.5px; }
.banda.bad { background: var(--bad-soft); color: var(--bad); }
.banda.warn { background: var(--warn-soft, #fff7e6); color: var(--warn, #b45309); }
.banda.info { background: var(--violeta-soft); color: var(--violeta); margin-bottom: 0; }
.filtros + .banda.info { margin-bottom: 12px; }
.banda.nueva { background: var(--ok-soft); color: var(--ok); margin-bottom: 12px; }
.per { border: 1px solid var(--line); background: var(--surface); border-radius: 999px; padding: 1px 8px; margin: 0 4px 2px 0; font-size: 11.5px; cursor: pointer; color: var(--ink-2); text-transform: capitalize; }
.per:hover { border-color: var(--violeta); color: var(--violeta); }
tr.deshecha td { opacity: .6; }
.resumen { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; font-size: 12.5px; }
.resumen button { border: 1px solid var(--line); background: var(--surface); border-radius: 999px; padding: 4px 12px; cursor: pointer; color: var(--ink-2); font-size: 12.5px; }
.resumen button.on { border-color: var(--violeta); background: var(--violeta-soft); color: var(--violeta); }
.resumen button.ok b { color: var(--ok); }
.resumen button.warn b { color: var(--warn); }
.resumen button.bad b { color: var(--bad); }
.vista { max-height: 46vh; overflow: auto; border: 1px solid var(--line); border-radius: 12px; }
.vista table { width: 100%; border-collapse: collapse; font-size: 12.5px; }
.vista th { position: sticky; top: 0; background: var(--surface-2, #f7f7fa); text-align: left; padding: 8px 10px; font-size: 11px; text-transform: uppercase; letter-spacing: .04em; color: var(--ink-3); z-index: 1; }
.vista td { padding: 7px 10px; border-top: 1px solid var(--line); vertical-align: top; }
.der { text-align: right; }
.arch { max-width: 280px; }
.arch span { display: block; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.arch small { display: block; font-size: 11.5px; color: var(--ink-3); }
.arch small.error { color: var(--bad); }
.arch small.omitido { color: var(--warn); }
.vacio { text-align: center; padding: 18px; }

.cargando { display: flex; align-items: center; justify-content: center; gap: 10px; min-height: 220px; color: var(--ink-3); font-size: 14px; }
.gira { animation: gira 1s linear infinite; }
@keyframes gira { to { transform: rotate(360deg); } }
.det { display: flex; flex-direction: column; gap: 14px; }
.cajas { display: grid; grid-template-columns: repeat(3, 1fr); gap: 10px; }
.caja { display: flex; flex-direction: column; gap: 3px; border: 1px solid var(--line); border-radius: 12px; padding: 10px 12px; font-size: 13px; min-width: 0; }
.caja h4, .bloque h4 { margin: 0 0 4px; font-size: 11px; letter-spacing: .06em; text-transform: uppercase; color: var(--violeta); display: flex; align-items: center; gap: 6px; }
.caja small { font-size: 12px; }
.fila2 { display: grid; grid-template-columns: 1fr 300px; gap: 14px; align-items: start; }
.lado { display: flex; flex-direction: column; gap: 10px; }
.bloque { border: 1px solid var(--line); border-radius: 12px; padding: 10px 12px; font-size: 13px; display: flex; flex-direction: column; gap: 6px; }
.bloque :deep(textarea) { width: 100%; }
.lin { display: flex; justify-content: space-between; gap: 10px; }
.lin.tachada { text-decoration: line-through; color: var(--ink-3); }
.lin.tot { border-top: 1px dashed var(--line-2); padding-top: 5px; font-weight: 600; }
.totales { display: flex; flex-direction: column; gap: 6px; border: 1px solid var(--line); border-radius: 12px; padding: 12px 14px; font-size: 13px; background: var(--surface-2, #fafafc); }
.totales div { display: flex; justify-content: space-between; }
.totales div span { color: var(--ink-3); }
.totales .final { border-top: 1.5px solid var(--ink); padding-top: 6px; font-size: 16px; }
.totales .pill { align-self: flex-end; margin-top: 4px; }
.pdf-caja { position: relative; height: 66vh; border-radius: 12px; overflow: hidden; border: 1px solid var(--line); background: #525659; }
.pdf-caja iframe { width: 100%; height: 100%; border: 0; display: block; }
.pdf-cargando { position: absolute; inset: 0; display: flex; align-items: center; justify-content: center; gap: 10px; color: #fff; font-size: 14px; }
@media (max-width: 900px) { .cajas, .fila2, .opciones { grid-template-columns: 1fr; } }
/* ===== Vistas rápidas, color y movimiento ===== */
.barra-t { display: flex; flex-wrap: wrap; align-items: center; gap: 8px 14px; margin-bottom: 10px; }
.barra-t .lote { margin: 0 0 0 auto; padding: 4px 6px 4px 12px; }
.tabla { min-height: max(460px, calc(100vh - 260px)); display: flex; flex-direction: column; }
.vistas { display: flex; flex-wrap: wrap; gap: 6px; }
.vista-b { --c: var(--violeta); --s: var(--violeta-soft); display: inline-flex; align-items: center; gap: 6px; height: 34px; padding: 0 12px; border-radius: 11px; border: 1px solid var(--line);
    background: var(--surface); color: var(--ink-2); font: inherit; font-size: 13px; font-weight: 600; cursor: pointer; transition: all .2s; }
.vista-b .lucide { color: var(--c); }
.vista-b .n { min-width: 22px; height: 20px; padding: 0 6px; border-radius: 99px; background: var(--s); color: var(--c); font-size: 11.5px; display: inline-grid; place-items: center; font-variant-numeric: tabular-nums; }
.vista-b:hover { border-color: var(--c); transform: translateY(-1px); box-shadow: 0 6px 16px -8px var(--c); }
.vista-b.on { background: linear-gradient(135deg, var(--c), color-mix(in srgb, var(--c) 70%, #ec4899)); border-color: transparent; color: #fff; box-shadow: 0 8px 18px -8px var(--c); }
.vista-b.on .lucide { color: #fff; }
.vista-b.on .n { background: rgba(255, 255, 255, .25); color: #fff; }
.vista-b.ok { --c: #16a34a; --s: #e8f7ee; } .vista-b.bad { --c: #dc2626; --s: #fdecec; } .vista-b.teal { --c: #0d9488; --s: #e6f6f4; }
.vista-b.warn { --c: #d97706; --s: #fff4e0; } .vista-b.gris { --c: #64748b; --s: #eef2f6; } .vista-b.rosa { --c: #db2777; --s: #fce7f3; }
.pista { font-size: 12px; }
.cuenta-sel { padding: 2px 10px; border-radius: 99px; background: var(--violeta); color: #fff !important; font-size: 12px; }
.aparece-enter-active, .aparece-leave-active { transition: all .2s; }
.aparece-enter-from, .aparece-leave-to { opacity: 0; transform: scale(.8); }
.fol { display: flex; align-items: center; gap: 4px; }
.folio { font-family: ui-monospace, monospace; font-size: 13px; color: #2a1f7a; }
.f-d { font-weight: 600; }
.con-av { flex-direction: row; align-items: center; gap: 9px; }
.con-av > span:last-child { display: flex; flex-direction: column; min-width: 0; }
.av { flex: 0 0 28px; height: 28px; border-radius: 9px; display: grid; place-items: center; font-size: 12px; font-weight: 800; text-transform: uppercase; }
.av.ing { background: linear-gradient(135deg, #dbeafe, #e0e7ff); color: #3730a3; } .av.egr { background: var(--bad-soft); color: var(--bad); } .av.pag { background: var(--ok-soft); color: var(--ok); }
.av.nom, .av.tra { background: var(--surface-3); color: var(--ink-2); }
.met { display: inline-flex; flex-direction: column; line-height: 1.2; font-size: 12.5px; font-weight: 600; }
.met small { font-size: 10.5px; color: var(--ink-3); font-weight: 500; }
.met.PPD { color: #b45309; } .met.PUE { color: #0f766e; }
.tabla :deep(tbody tr) { animation: fila .35s ease both; }
.tabla :deep(tbody tr:nth-child(2)) { animation-delay: .03s; } .tabla :deep(tbody tr:nth-child(3)) { animation-delay: .06s; } .tabla :deep(tbody tr:nth-child(4)) { animation-delay: .09s; }
.tabla :deep(tbody tr:nth-child(5)) { animation-delay: .12s; } .tabla :deep(tbody tr:nth-child(n+6)) { animation-delay: .15s; }
.tabla :deep(tbody tr td:first-child) { box-shadow: inset 3px 0 0 transparent; transition: box-shadow .2s; }
.tabla :deep(tbody tr:hover td:first-child) { box-shadow: inset 3px 0 0 var(--violeta); }
.acc button, .acc a { transition: transform .15s, filter .15s; }
.acc button:hover, .acc a:hover { transform: translateY(-2px) scale(1.06); filter: saturate(1.4); }
.heroe { display: flex; justify-content: space-between; align-items: center; gap: 14px; padding: 16px 18px; border-radius: 16px; color: #fff;
    background: linear-gradient(120deg, #6d5dfc, #a855f7, #ec4899, #6d5dfc); background-size: 300% 300%; animation: fondo 12s ease infinite; }
.heroe.cancelado { background: linear-gradient(120deg, #64748b, #94a3b8); }
.heroe.en_proceso { background: linear-gradient(120deg, #d97706, #f59e0b, #d97706); background-size: 300% 300%; }
.h-izq, .h-der { display: flex; flex-direction: column; gap: 3px; min-width: 0; }
.h-der { align-items: flex-end; text-align: right; }
.h-izq .tipo { align-self: flex-start; background: rgba(255, 255, 255, .22) !important; color: #fff !important; }
.h-folio { font-size: 24px; font-family: ui-monospace, monospace; letter-spacing: -.02em; }
.heroe small { opacity: .85; font-size: 11.5px; overflow: hidden; text-overflow: ellipsis; }
.h-der b { font-size: 26px; font-variant-numeric: tabular-nums; }
.heroe .tachado { color: rgba(255, 255, 255, .75); }
.ciclo { list-style: none; margin: 0; padding: 0; display: grid; grid-auto-flow: column; grid-auto-columns: 1fr; gap: 8px; }
.ciclo li { position: relative; display: flex; gap: 9px; align-items: center; padding: 10px 12px; border-radius: 14px; border: 1px solid var(--line); background: var(--surface-2, #fafafc); animation: fila .4s ease both; }
.ciclo li.ok { border-color: #bbf7d0; background: #f0fdf4; }
.ciclo li.mal { border-color: #fecaca; background: #fef2f2; }
.c-ico { flex: 0 0 32px; height: 32px; border-radius: 50%; display: grid; place-items: center; background: #fff; color: #d97706; border: 2px dashed #fcd34d; }
.ciclo li.ok .c-ico { color: #fff; background: linear-gradient(135deg, #16a34a, #22c55e); border: 0; animation: pop .5s ease both; }
.ciclo li.mal .c-ico { color: #fff; background: linear-gradient(135deg, #dc2626, #f43f5e); border: 0; }
.c-tx { display: flex; flex-direction: column; line-height: 1.25; min-width: 0; }
.c-tx b { font-size: 13px; }
.c-tx small { font-size: 11.5px; color: var(--ink-3); overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.caja { transition: border-color .2s, box-shadow .2s; }
.caja:hover { border-color: color-mix(in srgb, var(--violeta) 40%, var(--line)); box-shadow: 0 8px 20px -12px rgba(109, 93, 252, .5); }
@keyframes fila { from { opacity: 0; transform: translateY(6px); } to { opacity: 1; transform: none; } }
@keyframes fondo { 0%, 100% { background-position: 0% 50%; } 50% { background-position: 100% 50%; } }
@keyframes pop { 0% { transform: scale(.4); } 70% { transform: scale(1.15); } 100% { transform: scale(1); } }
@media (max-width: 900px) { .ciclo { grid-auto-flow: row; } }
@media (prefers-reduced-motion: reduce) { .tabla :deep(tbody tr), .ciclo li, .heroe, .c-ico { animation: none !important; } }
</style>
