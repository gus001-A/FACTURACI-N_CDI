<script setup lang="ts">
import { useForm, usePage } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import Button from 'primevue/button';
import InputText from 'primevue/inputtext';
import Password from 'primevue/password';
import Select from 'primevue/select';
import Checkbox from 'primevue/checkbox';
import {
    Building2, CalendarDays, Check, Copy, History, House, KeyRound, LoaderCircle, LogIn, MapPinCheck, Power, ShieldAlert, ShieldCheck, Sparkles, UserCheck, UserPen, UserPlus, UserRound, Users, UserX, Wand2,
} from '@lucide/vue';
import PageHeader from '@/Components/PageHeader.vue';
import TablaApp, { type Col } from '@/Components/TablaApp.vue';
import Acciones from '@/Components/Acciones.vue';
import Modal from '@/Components/Modal.vue';
import Persona from '@/Components/Persona.vue';
import TrazaModal from '@/Components/TrazaModal.vue';
import Pestanas from '@/Components/Pestanas.vue';
import { ICONO_ROL } from '@/menu';
import { confirmarYEnviar, eliminar, enviar } from '@/acciones';
import { fecha, getJson, hace, telefono } from '@/utils';
import { useCodigoPostal } from '@/cp';

interface EmpresaU { id: number; rfc?: string; nombre_corto: string; razon_social?: string; color: string; permisos?: string[] }
interface Usuario {
    id: number; name: string; usuario: string | null; nombres: string | null; apellido_paterno: string | null; apellido_materno: string | null; fecha_nacimiento: string | null;
    calle: string | null; num_exterior: string | null; num_interior: string | null; codigo_postal: string | null; colonia: string | null; municipio: string | null; estado: string | null;
    email: string; telefono: string | null; rol: string; rol_nombre: string; activo: boolean; estado_txt?: string; temporal: boolean;
    empresas: EmpresaU[]; ultimo_acceso: string | null; ultimo_acceso_ip: string | null;
    creado: string; creado_por: string | null; modificado: string; modificado_por: string | null; editable: boolean; yo: boolean;
}
interface Rol { value: string; label: string; nombre: string; color: string; descripcion: string }
interface Permiso { value: string; nombre: string; descripcion: string }
interface Log { id: number; modulo: string; registro: string | null; accion: string; detalle: string | null; usuario: string | null; fecha: string; ip: string | null }

const props = defineProps<{
    usuarios: Usuario[];
    roles: Rol[]; asignables: string[]; empresas: EmpresaU[]; permisos: Permiso[]; permitidos: Record<string, string[]>; estados: string[];
}>();
const page = usePage<any>();
const rolDe = (r: string) => props.roles.find((x) => x.value === r);
const permisoDe = (p: string) => props.permisos.find((x) => x.value === p);

// «estado» es el del domicilio; el de la cuenta llega en estado_txt
const filas = computed<Usuario[]>(() => props.usuarios);

// ===== KPIs =====
const total = computed(() => filas.value.length);
const activos = computed(() => filas.value.filter((u) => u.activo).length);
const porRol = (r: string) => filas.value.filter((u) => u.rol === r).length;
const temporales = computed(() => filas.value.filter((u) => u.temporal && u.activo).length);

// ===== Tabla =====
const columnas: Col[] = [
    { key: 'name', label: 'Usuario', valor: (u) => `${u.name} ${u.usuario ?? ''} ${u.email}`, ancho: '260px' },
    { key: 'rol_nombre', label: 'Perfil', filtro: 'lista', ancho: '150px' },
    { key: 'empresas', label: 'Empresas', valor: (u) => u.empresas.map((e: EmpresaU) => e.nombre_corto).join(' ') || 'Todas', ancho: '210px' },
    { key: 'ultimo_acceso', label: 'Último acceso', valor: (u) => hace(u.ultimo_acceso), ancho: '130px' },
    { key: 'estado_txt', label: 'Estado', filtro: 'lista', ancho: '150px' },
];

// ===== Formulario (alta / edición) =====
const tabForm = ref('datos');
const pestanasForm = computed(() => [
    { id: 'datos', label: 'Datos personales y domicilio', icono: UserRound, campos: ['nombres', 'apellido_paterno', 'apellido_materno', 'fecha_nacimiento', 'telefono', 'email', 'calle', 'num_exterior', 'num_interior', 'codigo_postal', 'colonia', 'municipio', 'estado'] },
    { id: 'acceso', label: 'Acceso, empresas y permisos', icono: ShieldCheck, campos: ['usuario', 'password', 'rol', 'empresas'], n: form.empresas.length || null },
]);
const modalForm = ref(false);
const editando = ref<Usuario | null>(null);
const vacio = {
    nombres: '', apellido_paterno: '', apellido_materno: '', fecha_nacimiento: '', telefono: '', email: '',
    calle: '', num_exterior: '', num_interior: '', codigo_postal: '', colonia: '', municipio: '', estado: null as string | null,
    usuario: '', password: '', debe_cambiar_password: true, rol: '',
    empresas: [] as number[], permisos: {} as Record<number, string[]>,
};
const form = useForm({ ...vacio });
const usuarioManual = ref(false);
const cp = useCodigoPostal(form as any);

function nuevo() {
    editando.value = null;
    form.defaults({ ...vacio, permisos: {} });
    form.reset();
    form.clearErrors();
    form.rol = props.asignables.includes('capturista') ? 'capturista' : props.asignables[0];
    if (props.empresas.length === 1) alternarEmpresa(props.empresas[0].id);
    usuarioManual.value = false;
    generarPassword(false);
    tabForm.value = 'datos';
    modalForm.value = true;
}

function editar(u: Usuario) {
    editando.value = u;
    form.clearErrors();
    Object.assign(form, {
        nombres: u.nombres ?? u.name, apellido_paterno: u.apellido_paterno ?? '', apellido_materno: u.apellido_materno ?? '', fecha_nacimiento: u.fecha_nacimiento ?? '',
        telefono: u.telefono ?? '', email: u.email, calle: u.calle ?? '', num_exterior: u.num_exterior ?? '', num_interior: u.num_interior ?? '',
        codigo_postal: u.codigo_postal ?? '', colonia: u.colonia ?? '', municipio: u.municipio ?? '', estado: u.estado,
        usuario: u.usuario ?? '', password: '', debe_cambiar_password: u.temporal, rol: u.rol,
        empresas: u.empresas.map((e) => e.id), permisos: Object.fromEntries(u.empresas.map((e) => [e.id, [...(e.permisos ?? [])]])),
    });
    usuarioManual.value = true;
    modalVer.value = false;
    tabForm.value = 'datos';
    modalForm.value = true;
}

const rolesForm = computed(() => props.roles.map((r) => ({ ...r, disabled: editando.value?.yo ? r.value !== editando.value.rol : !props.asignables.includes(r.value) })));
const pideEmpresas = computed(() => form.rol !== 'super');
const permitidosRol = computed(() => props.permitidos[form.rol] ?? []);
const hoy = new Date();
const maxNacimiento = `${hoy.getFullYear() - 15}-12-31`;

function alternarEmpresa(id: number) {
    if (form.empresas.includes(id)) {
        form.empresas = form.empresas.filter((e) => e !== id);
    } else {
        form.empresas = [...form.empresas, id];
        if (!form.permisos[id]?.length) form.permisos[id] = [...permitidosRol.value];
    }
}
function alternarPermiso(id: number, p: string) {
    const actual = form.permisos[id] ?? [];
    form.permisos[id] = actual.includes(p) ? actual.filter((x) => x !== p) : [...actual, p];
}
function todosPermisos(id: number) {
    form.permisos[id] = (form.permisos[id] ?? []).length === permitidosRol.value.length ? [] : [...permitidosRol.value];
}
// Al cambiar de perfil se quitan los permisos que ese perfil no admite
watch(() => form.rol, () => {
    for (const id of form.empresas) {
        const p = (form.permisos[id] ?? []).filter((x) => permitidosRol.value.includes(x));
        form.permisos[id] = p.length ? p : [...permitidosRol.value];
    }
});
const empresaDe = (id: number) => props.empresas.find((e) => e.id === id);

// Nombre de usuario único (lo propone el servidor a partir del nombre)
let espera: ReturnType<typeof setTimeout> | undefined;
async function generarUsuario() {
    if (!form.nombres.trim()) return;
    const q = new URLSearchParams({ nombres: form.nombres, paterno: form.apellido_paterno, ...(editando.value ? { ignorar: String(editando.value.id) } : {}) });
    const r = await getJson<{ usuario: string }>(`/usuarios/sugerir?${q}`);
    form.usuario = r.usuario;
    form.clearErrors('usuario');
}
watch(() => [form.nombres, form.apellido_paterno], () => {
    if (usuarioManual.value || !modalForm.value) return;
    clearTimeout(espera);
    espera = setTimeout(generarUsuario, 350);
});
function regenerarUsuario() {
    usuarioManual.value = false;
    generarUsuario();
}

// Contraseña temporal segura (crypto)
const copiado = ref(false);
function generarPassword(copiar = true) {
    const grupos = ['ABCDEFGHJKLMNPQRSTUVWXYZ', 'abcdefghijkmnpqrstuvwxyz', '23456789', '#$%*+?'];
    const todo = grupos.join('');
    const azar = (n: number) => crypto.getRandomValues(new Uint32Array(1))[0] % n;
    const c = grupos.map((g) => g[azar(g.length)]);
    while (c.length < 12) c.push(todo[azar(todo.length)]);
    for (let i = c.length - 1; i > 0; i--) {
        const j = azar(i + 1);
        [c[i], c[j]] = [c[j], c[i]];
    }
    form.password = c.join('');
    form.debe_cambiar_password = true;
    if (copiar) copiar_(form.password);
}
function copiar_(t: string) {
    navigator.clipboard?.writeText(t).then(() => {
        copiado.value = true;
        setTimeout(() => (copiado.value = false), 1600);
    }).catch(() => {});
}

function guardar() {
    const exito = () => (modalForm.value = false);
    const transformar = (d: any) => ({
        ...d,
        telefono: d.telefono?.replace(/\D/g, '') || null,
        empresas: d.rol === 'super' ? [] : d.empresas.map((id: number) => ({ id, permisos: d.permisos[id] ?? [] })),
        permisos: undefined,
    });
    if (editando.value) enviar(form, 'put', `/usuarios/${editando.value.id}`, { exito, transformar });
    else enviar(form, 'post', '/usuarios', { exito, transformar });
}

// ===== Detalle (show) e historial =====
const modalVer = ref(false);
const viendo = ref<Usuario | null>(null);
const modalTraza = ref(false);
const detalle = ref<{ movimientos: Log[]; accesos: { id: number; ok: boolean; fecha: string; ip: string | null }[] } | null>(null);
const pestana = ref<'datos' | 'actividad'>('datos');

async function ver(u: Usuario) {
    viendo.value = u;
    detalle.value = null;
    pestana.value = 'datos';
    modalVer.value = true;
    detalle.value = await getJson(`/usuarios/${u.id}`);
}
const domicilio = (u: Usuario) => {
    const l1 = [u.calle, u.num_exterior ? `#${u.num_exterior}` : null, u.num_interior ? `int. ${u.num_interior}` : null].filter(Boolean).join(' ');
    const l2 = [u.colonia, u.codigo_postal ? `C.P. ${u.codigo_postal}` : null].filter(Boolean).join(', ');
    const l3 = [u.municipio, u.estado].filter(Boolean).join(', ');
    return [l1, l2, l3].filter(Boolean);
};
const edad = (f: string | null) => {
    if (!f) return null;
    const n = new Date(f + 'T00:00');
    let a = hoy.getFullYear() - n.getFullYear();
    if (hoy < new Date(hoy.getFullYear(), n.getMonth(), n.getDate())) a--;
    return a;
};
const fechaCorta = (f: string | null) => (f ? new Date(f + 'T00:00').toLocaleDateString('es-MX', { day: '2-digit', month: 'long', year: 'numeric' }) : '—');

// ===== Acciones =====
function estado(u: Usuario) {
    confirmarYEnviar(
        u.activo ? `¿Desactivar a ${u.name}?` : `¿Activar a ${u.name}?`,
        u.activo ? 'No podrá iniciar sesión hasta que lo vuelvas a activar. Si está conectado, su sesión se cerrará.' : 'Podrá volver a iniciar sesión con su contraseña.',
        'put', `/usuarios/${u.id}/estado`, {}, { aceptar: u.activo ? 'Sí, desactivar' : 'Sí, activar', peligro: u.activo },
    );
}
function restablecer(u: Usuario) {
    confirmarYEnviar(
        `¿Restablecer la contraseña de ${u.name}?`,
        'Se generará una contraseña temporal segura. Al entrar, el sistema le pedirá elegir una nueva. Su contraseña actual dejará de funcionar.',
        'put', `/usuarios/${u.id}/password`, {}, { aceptar: 'Sí, restablecer' },
    );
}
function borrar(u: Usuario) {
    eliminar(`/usuarios/${u.id}`, `a ${u.name}`, 'Ya no podrá iniciar sesión. El registro se conserva en la bitácora de auditoría.', () => (modalVer.value = false));
}

// ===== Credenciales (se muestran una sola vez) =====
const credenciales = ref<{ nombre: string; usuario: string; email: string; password: string; motivo: string } | null>(null);
watch(() => page.props.flash?.credenciales, (c) => { if (c) credenciales.value = c; }, { immediate: true });
const textoCredenciales = computed(() => credenciales.value
    ? `Acceso a SIFAC\nUsuario (para entrar): ${credenciales.value.usuario}\nContraseña temporal: ${credenciales.value.password}\nAl entrar, el sistema te pedirá cambiarla.`
    : '');
</script>

<template>
    <div class="page">
        <PageHeader titulo="Usuarios" desc="Cuentas de acceso, perfiles, empresas y permisos de cada persona." :icono="Users">
            <Button class="btn-nuevo" @click="nuevo"><UserPlus :size="16" /> Nuevo usuario</Button>
        </PageHeader>

        <div class="kpis anim">
            <div class="kpi c1"><span>Usuarios</span><b>{{ total }}</b><small>{{ porRol('super') }} súper · {{ porRol('admin') }} admin · {{ porRol('capturista') }} capturistas</small><i class="k-ico"><Users :size="19" /></i></div>
            <div class="kpi c2"><span>Activos</span><b>{{ activos }}</b><small>pueden iniciar sesión</small><i class="k-ico"><UserCheck :size="19" /></i></div>
            <div class="kpi c3"><span>Contraseña temporal</span><b>{{ temporales }}</b><small>deben cambiarla al entrar</small><i class="k-ico"><KeyRound :size="19" /></i></div>
            <div class="kpi c4"><span>Inactivos</span><b>{{ total - activos }}</b><small>sin acceso</small><i class="k-ico"><UserX :size="19" /></i></div>
        </div>

        <section class="panel tabla">
            <TablaApp :filas="filas" :columnas="columnas" :clase-fila="(u: Usuario) => (u.activo ? '' : 'inactivo')" vacio="Aún no hay usuarios registrados.">
                <template #name="{ fila }">
                    <Persona :nombre="fila.name" :sub="fila.usuario ? '@' + fila.usuario : fila.email">
                        <template #tras><span v-if="fila.yo" class="pill" style="font-size: 10px; padding: 0 7px">Tú</span></template>
                    </Persona>
                </template>
                <template #rol_nombre="{ fila }">
                    <span class="pill" :style="{ background: rolDe(fila.rol)?.color + '14', color: rolDe(fila.rol)?.color }">
                        <component :is="ICONO_ROL[fila.rol]" :size="13" />{{ fila.rol_nombre }}
                    </span>
                </template>
                <template #empresas="{ fila }">
                    <div class="chips">
                        <span v-if="fila.rol === 'super'" class="pill borde"><Sparkles :size="12" /> Todas</span>
                        <span v-for="e in fila.empresas" :key="e.id" v-tooltip.top="e.permisos?.map((p: string) => permisoDe(p)?.nombre).join(' · ')" class="pill borde">
                            <span class="dot" :style="{ background: e.color }" />{{ e.nombre_corto }} <em class="n-perm">{{ e.permisos?.length }}</em>
                        </span>
                        <span v-if="fila.rol !== 'super' && !fila.empresas.length" class="pill warn">Sin asignar</span>
                    </div>
                </template>
                <template #ultimo_acceso="{ fila }">
                    <span v-tooltip.top="fila.ultimo_acceso ? fecha(fila.ultimo_acceso) + (fila.ultimo_acceso_ip ? ' · IP ' + fila.ultimo_acceso_ip : '') : null" :class="{ muted: !fila.ultimo_acceso }">{{ hace(fila.ultimo_acceso) }}</span>
                </template>
                <template #estado_txt="{ fila }">
                    <div class="chips">
                        <span class="pill" :class="fila.activo ? 'ok' : 'bad'"><span class="dot" />{{ fila.estado_txt }}</span>
                        <span v-if="fila.temporal && fila.activo" v-tooltip.top="'Debe cambiar su contraseña al iniciar sesión'" class="pill warn"><KeyRound :size="11" /></span>
                    </div>
                </template>
                <template #acciones="{ fila }">
                    <Acciones ver :editar="fila.editable" :eliminar="fila.editable && !fila.yo" @ver="ver(fila)" @editar="editar(fila)" @eliminar="borrar(fila)">
                        <button v-if="fila.editable && !fila.yo" type="button" class="ambar" v-tooltip.top="'Restablecer contraseña'" aria-label="Restablecer contraseña" @click.stop="restablecer(fila)">
                            <KeyRound :size="16" />
                        </button>
                        <button v-if="fila.editable && !fila.yo" type="button" :class="fila.activo ? 'violeta' : 'verde'" v-tooltip.top="fila.activo ? 'Desactivar acceso' : 'Activar acceso'" :aria-label="fila.activo ? 'Desactivar' : 'Activar'" @click.stop="estado(fila)">
                            <Power :size="16" />
                        </button>
                    </Acciones>
                </template>
            </TablaApp>
        </section>
    </div>

    <!-- ===== Alta / edición ===== -->
    <Modal v-model="modalForm" :titulo="editando ? 'Editar usuario' : 'Nuevo usuario'" :sub="editando ? editando.name : 'Datos personales, acceso, empresas y permisos'" :icono="editando ? UserPen : UserPlus" ancho="xl">
        <Pestanas v-model="tabForm" :pestanas="pestanasForm" :errores="form.errors" />
        <form class="uf-tabs" @submit.prevent="guardar">
            <div v-show="tabForm === 'datos'" class="uf">
                <div class="uf-col">
                    <!-- Datos personales -->
                    <section class="caja">
                        <h3><UserRound :size="17" /> Datos personales</h3>
                        <label class="fila"><span>Nombre(s) <i>*</i></span><div><InputText v-model="form.nombres" maxlength="80" autocomplete="off" :invalid="!!form.errors.nombres" /><small v-if="form.errors.nombres" class="err">{{ form.errors.nombres }}</small></div></label>
                        <label class="fila"><span>Apellido paterno <i>*</i></span><div><InputText v-model="form.apellido_paterno" maxlength="60" autocomplete="off" :invalid="!!form.errors.apellido_paterno" /><small v-if="form.errors.apellido_paterno" class="err">{{ form.errors.apellido_paterno }}</small></div></label>
                        <label class="fila"><span>Apellido materno</span><div><InputText v-model="form.apellido_materno" maxlength="60" autocomplete="off" /></div></label>
                        <label class="fila"><span>Fecha de nacimiento <i>*</i></span><div><InputText v-model="form.fecha_nacimiento" type="date" :max="maxNacimiento" min="1900-01-01" :invalid="!!form.errors.fecha_nacimiento" /><small v-if="form.errors.fecha_nacimiento" class="err">{{ form.errors.fecha_nacimiento }}</small></div></label>
                        <label class="fila"><span>Teléfono</span><div><InputText v-model="form.telefono" inputmode="numeric" maxlength="10" placeholder="10 dígitos" :invalid="!!form.errors.telefono" @input="form.telefono = form.telefono.replace(/\D/g, '')" /><small v-if="form.errors.telefono" class="err">{{ form.errors.telefono }}</small></div></label>
                        <label class="fila"><span>Correo electrónico <i>*</i></span><div><InputText v-model="form.email" type="email" maxlength="150" autocomplete="off" :invalid="!!form.errors.email" /><small v-if="form.errors.email" class="err">{{ form.errors.email }}</small></div></label>
                    </section>
                </div>
                <div class="uf-col">
                    <!-- Domicilio -->
                    <section class="caja">
                        <h3><House :size="17" /> Domicilio</h3>
                        <label class="fila"><span>Calle</span><div><InputText v-model="form.calle" maxlength="120" /></div></label>
                        <div class="fila"><span>Número exterior</span>
                            <div class="nums">
                                <InputText v-model="form.num_exterior" maxlength="15" aria-label="Número exterior" />
                                <span class="lbl">Número interior</span>
                                <InputText v-model="form.num_interior" maxlength="15" aria-label="Número interior" />
                            </div>
                        </div>
                        <label class="fila"><span>Código postal</span>
                            <div>
                                <span class="cp-caja">
                                    <InputText v-model="form.codigo_postal" inputmode="numeric" maxlength="5" placeholder="5 dígitos" :invalid="!!form.errors.codigo_postal" @input="cp.alEscribir(); form.codigo_postal = form.codigo_postal.replace(/\D/g, '')" />
                                    <LoaderCircle v-if="cp.estadoCp.value === 'buscando'" :size="15" class="cp-ico gira" />
                                    <MapPinCheck v-else-if="cp.estadoCp.value === 'ok'" :size="15" class="cp-ico ok" />
                                </span>
                                <small v-if="form.errors.codigo_postal" class="err">{{ form.errors.codigo_postal }}</small>
                                <small v-else-if="cp.mensaje()" class="cp-msg" :class="cp.estadoCp.value">{{ cp.mensaje() }}</small>
                            </div>
                        </label>
                        <label class="fila"><span>Colonia</span>
                            <div>
                                <Select v-if="cp.colonias.value.length > 1" v-model="form.colonia" :options="cp.colonias.value" editable filter placeholder="Elige o escribe la colonia" />
                                <InputText v-else v-model="form.colonia" maxlength="100" />
                            </div>
                        </label>
                        <label class="fila"><span>Municipio</span><div><InputText v-model="form.municipio" maxlength="100" /></div></label>
                        <label class="fila"><span>Estado</span><div><Select v-model="form.estado" :options="estados" placeholder="Selecciona" filter show-clear empty-filter-message="Sin coincidencias" /></div></label>
                    </section>
                </div>
            </div>
            <div v-show="tabForm === 'acceso'" class="uf">
                <div class="uf-col">
                    <!-- Credenciales -->
                    <section class="caja">
                        <h3><KeyRound :size="17" /> Credenciales de acceso</h3>
                        <label class="fila"><span>Nombre de usuario</span>
                            <div class="con-btn">
                                <InputText v-model="form.usuario" maxlength="40" autocomplete="off" placeholder="nombre.apellido" :invalid="!!form.errors.usuario" @input="usuarioManual = true; form.usuario = form.usuario.toLowerCase().replace(/[^a-z0-9._]/g, '')" />
                                <button type="button" class="btn-sec" @click="regenerarUsuario"><Wand2 :size="13" /> Generar usuario</button>
                            </div>
                        </label>
                        <small v-if="form.errors.usuario" class="err sangria">{{ form.errors.usuario }}</small>
                        <label class="fila"><span>{{ editando ? 'Nueva contraseña' : 'Contraseña temporal' }}</span>
                            <div class="con-btn">
                                <Password v-model="form.password" toggle-mask :feedback="false" autocomplete="new-password" :placeholder="editando ? 'Sin cambios' : ''" :invalid="!!form.errors.password" />
                                <button type="button" class="btn-sec" @click="generarPassword()"><component :is="copiado ? Check : KeyRound" :size="13" /> {{ copiado ? 'Copiada' : 'Generar contraseña' }}</button>
                            </div>
                        </label>
                        <small v-if="form.errors.password" class="err sangria">{{ form.errors.password }}</small>
                        <small v-else class="ayuda sangria">{{ editando ? 'Déjala vacía para conservar la actual. ' : '' }}Mínimo 8 caracteres con letras y números; al generarla se copia al portapapeles.</small>
                        <label class="check"><Checkbox v-model="form.debe_cambiar_password" binary /> Solicitar cambio de contraseña al iniciar sesión</label>
                    </section>
                    <!-- Empresas asignadas -->
                    <section class="caja">
                        <h3><Building2 :size="17" /> Empresas asignadas</h3>
                        <template v-if="pideEmpresas">
                            <p class="ayuda">Selecciona una o varias empresas</p>
                            <label v-for="e in empresas" :key="e.id" class="check">
                                <Checkbox :model-value="form.empresas.includes(e.id)" binary @update:model-value="alternarEmpresa(e.id)" />
                                <span class="dot" :style="{ background: e.color }" />
                                <b>{{ e.nombre_corto }}</b><small class="mono">{{ e.rfc }}</small>
                            </label>
                            <p v-if="!empresas.length" class="ayuda">No tienes empresas que asignar.</p>
                        </template>
                        <div v-else class="aviso-suave"><Sparkles :size="16" /> El súper usuario trabaja en todas las empresas.</div>
                        <small v-if="form.errors.empresas" class="err">{{ form.errors.empresas }}</small>
                    </section>
                </div>
                <div class="uf-col">
                    <!-- Rol y permisos -->
                    <section class="caja">
                        <h3><ShieldCheck :size="17" /> Rol y permisos</h3>
                        <label class="fila"><span>Rol del usuario</span>
                            <div>
                                <Select v-model="form.rol" :options="rolesForm" option-label="nombre" option-value="value" option-disabled="disabled" :invalid="!!form.errors.rol">
                                    <template #option="{ option }"><span class="op-rol"><component :is="ICONO_ROL[option.value]" :size="14" :style="{ color: option.color }" /><span><b>{{ option.nombre }}</b><small>{{ option.descripcion }}</small></span></span></template>
                                </Select>
                                <small v-if="form.errors.rol" class="err">{{ form.errors.rol }}</small>
                            </div>
                        </label>

                        <p class="sub-t">Configurar permisos por empresa</p>
                        <div v-if="!pideEmpresas" class="aviso-suave"><ShieldCheck :size="16" /> Acceso total a todos los módulos en todas las empresas.</div>
                        <p v-else-if="!form.empresas.length" class="ayuda">Marca una empresa en «Empresas asignadas» para configurar sus permisos.</p>
                        <div v-for="id in form.empresas" v-else :key="id" class="perm">
                            <div class="perm-h">
                                <span class="dot" :style="{ background: empresaDe(id)?.color }" />
                                <b>{{ empresaDe(id)?.nombre_corto }}</b>
                                <small>{{ (form.permisos[id] ?? []).length }} de {{ permitidosRol.length }}</small>
                                <button type="button" class="link" @click="todosPermisos(id)">{{ (form.permisos[id] ?? []).length === permitidosRol.length ? 'Quitar todos' : 'Todos' }}</button>
                            </div>
                            <div class="perm-ops">
                                <button v-for="p in permisos" :key="p.value" type="button" class="perm-op" :class="{ on: form.permisos[id]?.includes(p.value) }" :disabled="!permitidosRol.includes(p.value)"
                                    v-tooltip.top="permitidosRol.includes(p.value) ? p.descripcion : 'No disponible para este rol'" @click="alternarPermiso(id, p.value)">
                                    <Check v-if="form.permisos[id]?.includes(p.value)" :size="12" /> {{ p.nombre }}
                                </button>
                            </div>
                        </div>
                    </section>
                </div>
            </div>
        </form>
        <template #pie>
            <small class="pie-nota"><History :size="13" /> Se registrará el usuario que realiza el {{ editando ? 'cambio' : 'alta' }}, fecha y hora.</small>
            <span style="flex: 1" />
            <Button label="Cancelar" severity="secondary" outlined @click="modalForm = false" />
            <Button :label="editando ? 'Guardar cambios' : 'Guardar usuario'" :loading="form.processing" @click="guardar" />
        </template>
    </Modal>

    <!-- ===== Detalle ===== -->
    <Modal v-model="modalVer" titulo="Detalle del usuario" :sub="viendo?.usuario ? '@' + viendo.usuario : viendo?.email" :icono="UserRound" ancho="lg">
        <template v-if="viendo">
            <div class="ficha">
                <Persona :nombre="viendo.name" :size="58" solo-avatar />
                <div style="min-width: 0; flex: 1">
                    <h3>{{ viendo.name }}</h3>
                    <div class="chips" style="margin-top: 6px">
                        <span class="pill" :style="{ background: rolDe(viendo.rol)?.color + '14', color: rolDe(viendo.rol)?.color }"><component :is="ICONO_ROL[viendo.rol]" :size="13" />{{ viendo.rol_nombre }}</span>
                        <span class="pill" :class="viendo.activo ? 'ok' : 'bad'"><span class="dot" />{{ viendo.estado_txt }}</span>
                        <span v-if="viendo.temporal" class="pill warn"><KeyRound :size="12" /> Contraseña temporal</span>
                    </div>
                </div>
                <div class="ult">
                    <small>Último inicio de sesión</small>
                    <b>{{ viendo.ultimo_acceso ? fecha(viendo.ultimo_acceso) : 'Nunca' }}</b>
                    <small v-if="viendo.ultimo_acceso_ip" class="mono">IP {{ viendo.ultimo_acceso_ip }}</small>
                </div>
            </div>

            <div class="tabs">
                <button type="button" :class="{ on: pestana === 'datos' }" @click="pestana = 'datos'">Datos y permisos</button>
                <button type="button" :class="{ on: pestana === 'actividad' }" @click="pestana = 'actividad'">Accesos y movimientos</button>
            </div>

            <template v-if="pestana === 'datos'">
                <dl class="dl">
                    <div><dt>Usuario</dt><dd class="mono">{{ viendo.usuario || '—' }}</dd></div>
                    <div><dt>Correo</dt><dd>{{ viendo.email }}</dd></div>
                    <div><dt>Teléfono</dt><dd>{{ telefono(viendo.telefono) || '—' }}</dd></div>
                    <div><dt>Fecha de nacimiento</dt><dd>{{ fechaCorta(viendo.fecha_nacimiento) }}<small v-if="edad(viendo.fecha_nacimiento)" class="muted"> · {{ edad(viendo.fecha_nacimiento) }} años</small></dd></div>
                    <div><dt>Domicilio</dt><dd><template v-if="domicilio(viendo).length"><span v-for="l in domicilio(viendo)" :key="l" style="display: block">{{ l }}</span></template><span v-else class="muted">—</span></dd></div>
                </dl>
                <h4 class="sec-t"><ShieldCheck :size="15" /> Empresas y permisos</h4>
                <div v-if="viendo.rol === 'super'" class="aviso-suave"><Sparkles :size="16" /> Todas las empresas, con acceso total.</div>
                <div v-else class="perm-lista">
                    <div v-for="e in viendo.empresas" :key="e.id" class="perm-fila">
                        <span class="emp-n"><span class="dot" :style="{ background: e.color }" />{{ e.nombre_corto }}</span>
                        <div class="chips">
                            <span v-for="p in e.permisos" :key="p" class="pill borde">{{ permisoDe(p)?.nombre }}</span>
                            <span v-if="!e.permisos?.length" class="pill warn">Sin permisos</span>
                        </div>
                    </div>
                </div>
            </template>

            <template v-else>
                <div v-if="!detalle" class="cargando">Cargando historial…</div>
                <template v-else>
                    <h4 class="sec-t"><LogIn :size="15" /> Inicios de sesión recientes</h4>
                    <div class="accesos">
                        <div v-for="a in detalle.accesos" :key="a.id" class="acceso" :class="{ mal: !a.ok }">
                            <component :is="a.ok ? LogIn : ShieldAlert" :size="14" />
                            <b>{{ a.ok ? 'Entró' : 'Intento fallido' }}</b>
                            <span>{{ fecha(a.fecha) }}</span>
                            <small class="mono">{{ a.ip }}</small>
                        </div>
                        <p v-if="!detalle.accesos.length" class="ayuda">Aún no ha iniciado sesión.</p>
                    </div>
                    <h4 class="sec-t"><History :size="15" /> Movimientos realizados en el sistema</h4>
                    <ol class="linea">
                        <li v-for="m in detalle.movimientos" :key="m.id">
                            <span class="l-punto" />
                            <div>
                                <b>{{ m.accion }}</b> <span v-if="m.registro" class="muted">· {{ m.registro }}</span>
                                <p v-if="m.detalle">{{ m.detalle }}</p>
                                <small><CalendarDays :size="11" /> {{ fecha(m.fecha) }} · {{ hace(m.fecha) }} <template v-if="m.ip">· IP {{ m.ip }}</template></small>
                            </div>
                        </li>
                        <li v-if="!detalle.movimientos.length" class="ayuda">Sin movimientos registrados.</li>
                    </ol>
                </template>
            </template>
        </template>
        <template #pie>
            <Button severity="secondary" outlined @click="modalTraza = true"><History :size="15" /> Trazabilidad de la cuenta</Button>
            <span style="flex: 1" />
            <Button v-if="viendo?.editable && !viendo.yo" severity="secondary" text @click="restablecer(viendo!)"><KeyRound :size="15" /> Restablecer contraseña</Button>
            <Button v-if="viendo?.editable" @click="editar(viendo!)"><UserPen :size="15" /> Editar</Button>
        </template>
    </Modal>

    <TrazaModal v-model="modalTraza" :sub="viendo?.name" :url="viendo ? `/usuarios/${viendo.id}` : null" :registro="viendo" />

    <!-- ===== Credenciales para compartir (una sola vez) ===== -->
    <Modal :model-value="!!credenciales" titulo="Credenciales de acceso" :sub="credenciales ? `Contraseña ${credenciales.motivo} para ${credenciales.nombre}` : ''" :icono="KeyRound" ancho="sm" @update:model-value="(v: boolean) => !v && (credenciales = null)">
        <template v-if="credenciales">
            <div class="cred">
                <div><small>Usuario</small><b class="mono">{{ credenciales.usuario }}</b></div>
                <div><small>Correo</small><b>{{ credenciales.email }}</b></div>
                <div class="clave"><small>Contraseña temporal</small><b class="mono">{{ credenciales.password }}</b></div>
            </div>
            <p class="cred-aviso"><ShieldAlert :size="15" /> Compártela por un medio seguro. Por seguridad no se volverá a mostrar; si se pierde, restablécela.</p>
        </template>
        <template #pie>
            <Button severity="secondary" outlined @click="copiar_(textoCredenciales)"><component :is="copiado ? Check : Copy" :size="15" /> {{ copiado ? 'Copiado' : 'Copiar todo' }}</Button>
            <Button label="Listo" @click="credenciales = null" />
        </template>
    </Modal>
</template>

<style scoped>
.btn-nuevo { display: inline-flex; gap: 7px; padding-inline: 16px; }
.n-perm { font-style: normal; font-size: 10px; font-weight: 700; background: var(--surface-3); color: var(--ink-2); border-radius: 99px; padding: 0 5px; }

/* Formulario en dos columnas con cajas, como el diseño */
.uf-tabs { padding-top: 14px; }
.uf { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 16px; align-items: start; }
.uf-col { display: flex; flex-direction: column; gap: 16px; min-width: 0; }
.caja { border: 1px solid var(--line); border-radius: 14px; padding: 0 14px 14px; display: flex; flex-direction: column; gap: 9px; background: #fff; }
.caja h3 { margin: 0 -14px 4px; padding: 10px 14px; border-radius: 13px 13px 0 0; background: linear-gradient(90deg, #efebff, #f7f5ff); color: #2a1f7a; font-size: 15px; font-weight: 700; display: flex; align-items: center; gap: 8px; border-bottom: 1px solid #e4dfff; }
.caja h3 .lucide { color: #5b47e0; }
.fila { display: grid; grid-template-columns: 150px minmax(0, 1fr); align-items: center; gap: 10px; }
.fila > span { font-size: 13px; color: var(--ink-2); font-weight: 500; }
.fila > span i { color: var(--bad); font-style: normal; }
.fila > div { display: flex; flex-direction: column; gap: 3px; min-width: 0; }
.fila :deep(.p-inputtext), .fila :deep(.p-select), .fila :deep(.p-password) { width: 100%; }
.fila :deep(.p-inputtext) { height: 36px; }
.con-btn { flex-direction: row !important; align-items: center; gap: 8px !important; }
.con-btn > :first-child { flex: 1; min-width: 0; }
.btn-sec { flex-shrink: 0; display: inline-flex; align-items: center; gap: 5px; height: 34px; padding: 0 11px; border-radius: 9px; border: 1px solid #d9d2ff; background: #f6f3ff; color: #4c3fd6; font: inherit; font-size: 12px; font-weight: 650; cursor: pointer; white-space: nowrap; }
.btn-sec:hover { background: #efebff; border-color: #b9adff; }
.nums { flex-direction: row !important; align-items: center; gap: 10px !important; }
.nums :deep(.p-inputtext) { width: 90px; flex: 1; }
.nums .lbl { font-size: 13px; color: var(--ink-2); white-space: nowrap; }
.check { display: flex; align-items: center; gap: 9px; font-size: 13.5px; cursor: pointer; padding: 3px 0; }
.check b { font-weight: 600; }
.check small { margin-left: auto; font-size: 11px; color: var(--ink-3); }
.ayuda { margin: 0; font-size: 12px; color: var(--ink-3); }
.sangria { margin-left: 160px; margin-top: -4px; }
.err { color: var(--bad); font-size: 12px; font-weight: 600; }
.sub-t { margin: 6px 0 0; font-size: 13px; font-weight: 650; color: var(--ink); }
.aviso-suave { display: flex; gap: 8px; align-items: center; padding: 11px 13px; border-radius: 12px; background: var(--violeta-soft); color: #4c3fd6; font-weight: 550; font-size: 13px; }
.op-rol { display: flex; gap: 9px; align-items: flex-start; }
.op-rol .lucide { margin-top: 3px; }
.op-rol span { display: flex; flex-direction: column; }
.op-rol small { font-size: 11.5px; color: var(--ink-3); white-space: normal; max-width: 300px; }
.perm { border: 1px solid var(--line); border-radius: 12px; padding: 10px 12px; display: flex; flex-direction: column; gap: 8px; background: var(--surface-2); }
.perm-h { display: flex; align-items: center; gap: 8px; font-size: 13.5px; }
.perm-h small { color: var(--ink-3); font-size: 12px; }
.perm-h .link { margin-left: auto; background: none; border: 0; color: #5b47e0; font: inherit; font-size: 12px; font-weight: 650; cursor: pointer; }
.perm-ops { display: flex; flex-wrap: wrap; gap: 6px; }
.perm-op { display: inline-flex; align-items: center; gap: 4px; height: 28px; padding: 0 10px; border-radius: 99px; border: 1px solid var(--line-2); background: #fff; color: var(--ink-2); font: inherit; font-size: 12px; font-weight: 600; cursor: pointer; transition: all .15s; }
.perm-op.on { background: #5b47e0; border-color: #5b47e0; color: #fff; }
.perm-op:disabled { opacity: .4; cursor: not-allowed; text-decoration: line-through; }
.cp-caja { position: relative; display: block; }
.cp-ico { position: absolute; right: 11px; top: 50%; margin-top: -7.5px; color: var(--ink-3); }
.cp-ico.ok { color: var(--ok); }
.cp-msg { font-size: 12px; color: var(--ink-3); }
.cp-msg.ok { color: var(--ok); font-weight: 600; }
.cp-msg.no, .cp-msg.sin-catalogo, .cp-msg.error { color: #b45309; }
.gira { animation: gira 1s linear infinite; }
@keyframes gira { to { transform: rotate(360deg); } }
.pie-nota { display: inline-flex; align-items: center; gap: 6px; font-size: 12px; color: var(--ink-3); }

/* Detalle */
.ult { display: flex; flex-direction: column; align-items: flex-end; text-align: right; gap: 1px; padding: 8px 12px; border-radius: 12px; background: var(--surface-2); }
.ult small { font-size: 11px; color: var(--ink-3); }
.ult b { font-size: 13px; }
.tabs { display: flex; gap: 4px; border-bottom: 1px solid var(--line); margin: 14px 0 12px; }
.tabs button { background: none; border: 0; border-bottom: 2px solid transparent; padding: 8px 12px; font: inherit; font-size: 13px; font-weight: 600; color: var(--ink-3); cursor: pointer; margin-bottom: -1px; }
.tabs button.on { color: var(--ink); border-color: #6d5dfc; }
.sec-t { display: flex; align-items: center; gap: 7px; font-size: 13.5px; font-weight: 650; margin: 16px 0 8px; }
.sec-t .lucide { color: var(--violeta); }
.perm-lista { display: flex; flex-direction: column; gap: 8px; }
.perm-fila { display: grid; grid-template-columns: 150px minmax(0, 1fr); gap: 10px; align-items: center; padding: 8px 10px; border: 1px solid var(--line); border-radius: 10px; }
.emp-n { display: inline-flex; align-items: center; gap: 7px; font-weight: 600; font-size: 13px; }
.cargando { padding: 30px; text-align: center; color: var(--ink-3); }
.accesos { display: flex; flex-direction: column; gap: 6px; }
.acceso { display: grid; grid-template-columns: 18px 120px 1fr auto; align-items: center; gap: 8px; font-size: 13px; padding: 7px 10px; border-radius: 9px; background: var(--ok-soft); color: var(--ink); }
.acceso .lucide { color: var(--ok); }
.acceso.mal { background: var(--bad-soft); }
.acceso.mal .lucide { color: var(--bad); }
.acceso small { color: var(--ink-3); }
.linea { list-style: none; margin: 0; padding: 0 0 0 6px; display: flex; flex-direction: column; }
.linea li { position: relative; display: flex; gap: 12px; padding: 0 0 12px 14px; border-left: 2px solid var(--line); }
.linea li:last-child { border-left-color: transparent; }
.l-punto { position: absolute; left: -6px; top: 3px; width: 10px; height: 10px; border-radius: 50%; background: #fff; border: 2px solid #6d5dfc; }
.linea b { font-size: 13px; }
.linea p { margin: 2px 0; font-size: 12.5px; color: var(--ink-2); }
.linea small { display: inline-flex; align-items: center; gap: 4px; font-size: 11.5px; color: var(--ink-3); }

/* Credenciales */
.cred { display: flex; flex-direction: column; gap: 8px; }
.cred > div { display: flex; flex-direction: column; gap: 2px; padding: 10px 12px; border: 1px solid var(--line); border-radius: 12px; }
.cred small { font-size: 11px; color: var(--ink-3); text-transform: uppercase; letter-spacing: .04em; }
.cred b { font-size: 15px; }
.cred .clave { background: #f6f3ff; border-color: #d9d2ff; }
.cred .clave b { font-size: 20px; letter-spacing: .06em; color: #2a1f7a; }
.cred-aviso { display: flex; gap: 8px; align-items: flex-start; margin: 12px 0 0; font-size: 12.5px; color: #92400e; background: #fef3c7; border-radius: 10px; padding: 9px 11px; }

@media (max-width: 980px) {
    .uf { grid-template-columns: minmax(0, 1fr); }
    .fila { grid-template-columns: minmax(0, 1fr); gap: 4px; }
    .sangria { margin-left: 0; }
    .perm-fila { grid-template-columns: minmax(0, 1fr); }
}
</style>
