<script setup lang="ts">
import { Link, router, useForm, usePage } from '@inertiajs/vue3';
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import Toast from 'primevue/toast';
import Password from 'primevue/password';
import Button from 'primevue/button';
import { useToast } from 'primevue/usetoast';
import { ArrowRight, Building2, Check, ChevronDown, FileText, KeyRound, LogOut, Menu as MenuIcon, Search, UserPen, X } from '@lucide/vue';
import InputText from 'primevue/inputtext';
import Select from 'primevue/select';
import AlertaDulce from '@/Components/AlertaDulce.vue';
import CargaArchivo from '@/Components/CargaArchivo.vue';
import Modal from '@/Components/Modal.vue';
import Campo from '@/Components/Campo.vue';
import Persona from '@/Components/Persona.vue';
import { ICONO_ROL, barraDe, menuDe, type ItemMenu } from '@/menu';
import { sinBase } from '@/base';
import { enviar } from '@/acciones';
import { alerta } from '@/alerta';
import { useCodigoPostal } from '@/cp';

const page = usePage<any>();
const toast = useToast();
const user = computed(() => page.props.auth.user);
const empresa = computed(() => page.props.auth.empresa);
const misEmpresas = computed<any[]>(() => page.props.auth.empresas ?? []);
const secciones = computed(() => menuDe(user.value?.rol));
const barra = computed(() => barraDe(user.value?.rol));

// ===== Página actual =====
const actual = computed(() => sinBase(page.url).split('?')[0]);
// Usuarios y clientes son catálogos generales; conciliación elige empresa, banco y cuenta en su propia pantalla
const verEmpresa = computed(() => !['/usuarios', '/clientes', '/conciliacion'].some((r) => actual.value.startsWith(r)));
const activo = (i: ItemMenu) => !!i.href && (i.href === '/' ? actual.value === '/' : actual.value.startsWith(i.href));
const grupoActivo = (items: ItemMenu[]) => items.some(activo);

// ===== Menús desplegables =====
const abierto = ref<string | null>(null);
const movil = ref(false);
let cierre: ReturnType<typeof setTimeout> | undefined;
function entrar(id: string) {
    clearTimeout(cierre);
    abierto.value = id;
}
// Un clic justo después de abrir con el mouse no debe cerrar el menú
let abiertoEn = 0;
function alternar(id: string) {
    if (abierto.value === id && Date.now() - abiertoEn > 400) abierto.value = null;
    else abierto.value = id;
}
watch(abierto, () => (abiertoEn = Date.now()));
function salir() {
    cierre = setTimeout(() => (abierto.value = null), 160);
}
function ir(i: ItemMenu) {
    abierto.value = null;
    movil.value = false;
    if (i.pronto) {
        toast.add({ severity: 'info', summary: i.label, detail: 'Este módulo está en construcción.', life: 3000 });
        return;
    }
    if (i.href) router.visit(i.href);
}
router.on('navigate', () => {
    abierto.value = null;
    movil.value = false;
});

const tecla = (e: KeyboardEvent) => {
    if (e.key === 'Escape') abierto.value = null;
};
const clicFuera = (e: MouseEvent) => {
    if (!(e.target as HTMLElement).closest('.nb-drop, .nb-cuenta')) abierto.value = null;
};
onMounted(() => {
    window.addEventListener('keydown', tecla);
    document.addEventListener('click', clicFuera);
});
onBeforeUnmount(() => {
    window.removeEventListener('keydown', tecla);
    document.removeEventListener('click', clicFuera);
});

// ===== Avisos del servidor (arriba a la derecha) =====
watch(
    () => page.props.flash,
    (f: any) => {
        if (f?.success) toast.add({ severity: 'success', summary: 'Listo', detail: f.success, life: 3500 });
        if (f?.error) toast.add({ severity: 'error', summary: 'Atención', detail: f.error, life: 5000 });
    },
    { immediate: true, deep: true },
);

// ===== Cuenta =====
const modalPass = ref(false);
const formPass = useForm({ actual: '', password: '', password_confirmation: '' });
function guardarPass() {
    enviar(formPass, 'put', '/cuenta/password', { exito: () => { modalPass.value = false; formPass.reset(); } });
}
function cambiarPass() {
    abierto.value = null;
    modalPass.value = true;
}
async function salirSesion() {
    abierto.value = null;
    movil.value = false;
    if (await alerta.confirmar('¿Cerrar sesión?', 'Tendrás que volver a escribir tu usuario y contraseña para entrar.', { aceptar: 'Sí, cerrar sesión' })) router.post('/logout');
}

// ===== Empresa de trabajo (sin cerrar sesión; se guarda en el usuario y sigue al cambiar de módulo) =====
const empMenu = ref<{ x: number; y: number; w: number } | null>(null);
const empQ = ref('');
const empMarca = ref(0);
const empBtn = ref<HTMLElement>();
const empBusca = ref<HTMLInputElement>();
const sinAcentos = (t: string) => t.normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase();
const empresasVista = computed(() => {
    const q = sinAcentos(empQ.value.trim());
    return misEmpresas.value.filter((e) => !q || sinAcentos(`${e.nombre_corto} ${e.razon_social} ${e.rfc}`).includes(q));
});
function abrirEmpresas() {
    if (empMenu.value) return (empMenu.value = null);
    const r = empBtn.value!.getBoundingClientRect();
    const w = Math.max(r.width, 340);
    empMenu.value = { x: Math.max(8, Math.min(r.right - w, window.innerWidth - w - 8)), y: r.bottom + 6, w };
    empQ.value = '';
    empMarca.value = Math.max(0, misEmpresas.value.findIndex((e) => e.id === empresa.value?.id));
    setTimeout(() => empBusca.value?.focus(), 30);
}
watch(empQ, () => (empMarca.value = 0));
function teclasEmpresa(e: KeyboardEvent) {
    const n = empresasVista.value.length;
    if (e.key === 'ArrowDown' && n) { e.preventDefault(); empMarca.value = (empMarca.value + 1) % n; }
    else if (e.key === 'ArrowUp' && n) { e.preventDefault(); empMarca.value = (empMarca.value - 1 + n) % n; }
    else if (e.key === 'Enter' && n) { e.preventDefault(); cambiarEmpresa(empresasVista.value[empMarca.value].id); }
    else if (e.key === 'Escape') { e.stopPropagation(); empMenu.value = null; }
}
function cambiarEmpresa(id: number) {
    abierto.value = null;
    empMenu.value = null;
    if (id === empresa.value?.id) return;
    // Dentro de un registro (p. ej. /prefacturas/12/editar) se vuelve a la lista del módulo: ese registro es de la otra empresa
    const raiz = actual.value.match(/^\/[^/?]+/)?.[0] ?? '/';
    const enRegistro = /^\/[^/]+\/(\d+|nueva)(\/|$)/.test(actual.value);
    router.put('/cuenta/empresa', { empresa_id: id }, { preserveScroll: true, onSuccess: () => { if (enRegistro) router.visit(raiz); } });
}
watch(actual, () => (empMenu.value = null));

// ===== Mis datos =====
const modalDatos = ref(false);
const formDatos = useForm({
    nombres: '', apellido_paterno: '', apellido_materno: '', fecha_nacimiento: '', telefono: '', email: '',
    calle: '', num_exterior: '', num_interior: '', codigo_postal: '', colonia: '', municipio: '', estado: null as string | null,
});
const cpDatos = useCodigoPostal(formDatos as any);
function misDatos() {
    abierto.value = null;
    const d = user.value?.datos ?? {};
    Object.keys(formDatos.data()).forEach((k) => ((formDatos as any)[k] = d[k] ?? (k === 'estado' ? null : '')));
    formDatos.clearErrors();
    modalDatos.value = true;
}
function guardarDatos() {
    enviar(formDatos, 'put', '/cuenta/datos', { exito: () => (modalDatos.value = false) });
}
</script>

<template>
    <div class="marco">
        <div class="shell">
            <!-- ===== Barra de navegación ===== -->
            <header class="nb">
                <Link href="/" class="logo">
                    <span class="marca"><FileText :size="17" /></span>
                    <span><b>SIFAC</b></span>
                </Link>

                <!-- Enlaces directos; solo los tipos de factura van en un desplegable -->
                <nav class="nb-links" aria-label="Menú principal">
                    <template v-for="e in barra" :key="e.tipo === 'link' ? e.item.id : e.id">
                        <button v-if="e.tipo === 'link'" type="button" class="nb-link" :class="{ on: activo(e.item), pronto: e.item.pronto }" v-tooltip.bottom="e.item.pronto ? 'Próximamente' : null" @click="ir(e.item)">
                            {{ e.item.corto ?? e.item.label }}
                        </button>
                        <div v-else class="nb-drop" @mouseenter="entrar(e.id)" @mouseleave="salir">
                            <button type="button" class="nb-link" :class="{ on: grupoActivo(e.items), abierto: abierto === e.id }" :aria-expanded="abierto === e.id" @click="alternar(e.id)">
                                {{ e.titulo }} <ChevronDown :size="14" class="chev" />
                            </button>
                            <Transition name="caer">
                                <div v-if="abierto === e.id" class="mega centro">
                                    <button v-for="i in e.items" :key="i.id" type="button" class="mega-item" :class="{ on: activo(i) }" @click="ir(i)">
                                        <span class="mi-ico"><component :is="i.icono" :size="17" /></span>
                                        <span class="mi-txt">
                                            <b>{{ i.label }} <em v-if="i.pronto" class="tag-pronto">Pronto</em></b>
                                            <small>{{ i.desc }}</small>
                                        </span>
                                    </button>
                                </div>
                            </Transition>
                        </div>
                    </template>
                </nav>

                <div class="nb-der">
                    <div class="nb-cuenta">
                        <button type="button" class="nb-yo" :aria-expanded="abierto === '_cuenta'" @click="abierto = abierto === '_cuenta' ? null : '_cuenta'">
                            <Persona :nombre="user?.nombre" :size="30" solo-avatar />
                            <span class="yo-txt"><b>{{ user?.nombre }}</b><small>{{ user?.rol_nombre }}</small></span>
                            <ChevronDown :size="14" class="chev" />
                        </button>
                        <Transition name="caer">
                            <div v-if="abierto === '_cuenta'" class="mega cuenta">
                                <div class="cuenta-h">
                                    <Persona :nombre="user?.nombre" :size="40" solo-avatar />
                                    <div style="min-width: 0">
                                        <b>{{ user?.nombre }}</b>
                                        <small>{{ user?.usuario ? '@' + user.usuario : user?.email }}</small>
                                        <span class="pill" :style="{ background: user?.rol_color + '14', color: user?.rol_color }"><component :is="ICONO_ROL[user?.rol]" :size="12" />{{ user?.rol_nombre }}</span>
                                    </div>
                                </div>
                                <button type="button" class="mega-item compacto" @click="misDatos"><span class="mi-ico"><UserPen :size="16" /></span><b>Mis datos</b></button>
                                <button type="button" class="mega-item compacto" @click="cambiarPass"><span class="mi-ico"><KeyRound :size="16" /></span><b>Cambiar contraseña</b></button>
                                <button type="button" class="mega-item compacto peligro" @click="salirSesion"><span class="mi-ico"><LogOut :size="16" /></span><b>Cerrar sesión</b></button>
                            </div>
                        </Transition>
                    </div>
                    <button type="button" class="btn-pill negro nb-salir" @click="salirSesion">Salir <ArrowRight :size="14" /></button>
                    <button type="button" class="ico-btn nb-ham" aria-label="Abrir menú" @click="movil = !movil"><X v-if="movil" :size="17" /><MenuIcon v-else :size="17" /></button>
                </div>
            </header>

            <!-- ===== Empresa de trabajo (en todas las pantallas menos Usuarios) ===== -->
            <div v-if="empresa && verEmpresa" class="emp-bar">
                <span class="eb-ico" :style="{ background: empresa.color }">{{ empresa.nombre_corto.slice(0, 2).toUpperCase() }}</span>
                <div class="eb-txt">
                    <small>Trabajando en</small>
                    <b>{{ empresa.razon_social }}</b>
                    <span class="mono">{{ empresa.rfc }}</span>
                </div>
                <div v-if="misEmpresas.length > 1" class="eb-cambiar">
                    <small>Cambiar de empresa</small>
                    <button ref="empBtn" type="button" class="eb-sel" :class="{ abierto: empMenu }" aria-haspopup="listbox" :aria-expanded="!!empMenu" @click.stop="abrirEmpresas">
                        <span class="dot" :style="{ background: empresa.color }" />
                        <b>{{ empresa.nombre_corto }}</b>
                        <span class="eb-n">{{ misEmpresas.length }} empresas</span>
                        <ChevronDown :size="15" class="eb-flecha" />
                    </button>
                </div>
            </div>

            <!-- ===== Menú en celular ===== -->
            <Transition name="caer">
                <nav v-if="movil" class="nb-movil" aria-label="Menú">
                    <template v-for="s in secciones" :key="s.id">
                        <p class="mega-t">{{ s.titulo }}</p>
                        <button v-for="i in s.items" :key="i.id" type="button" class="mega-item" :class="{ on: activo(i) }" @click="ir(i)">
                            <span class="mi-ico"><component :is="i.icono" :size="17" /></span>
                            <span class="mi-txt"><b>{{ i.label }} <em v-if="i.pronto" class="tag-pronto">Pronto</em></b><small>{{ i.desc }}</small></span>
                        </button>
                    </template>
                </nav>
            </Transition>

            <div class="main">
                <slot />
            </div>
        </div>
    </div>

    <Modal v-model="modalDatos" titulo="Mis datos" sub="Datos personales y domicilio" :icono="UserPen" ancho="lg">
        <form class="form-grid" @submit.prevent="guardarDatos">
            <Campo label="Nombre(s)" req :error="formDatos.errors.nombres"><InputText v-model="formDatos.nombres" maxlength="80" /></Campo>
            <Campo label="Apellido paterno" req :error="formDatos.errors.apellido_paterno"><InputText v-model="formDatos.apellido_paterno" maxlength="60" /></Campo>
            <Campo label="Apellido materno"><InputText v-model="formDatos.apellido_materno" maxlength="60" /></Campo>
            <Campo label="Fecha de nacimiento" req :error="formDatos.errors.fecha_nacimiento"><InputText v-model="formDatos.fecha_nacimiento" type="date" /></Campo>
            <Campo label="Teléfono" :error="formDatos.errors.telefono"><InputText v-model="formDatos.telefono" inputmode="numeric" maxlength="10" @input="formDatos.telefono = formDatos.telefono.replace(/\D/g, '')" /></Campo>
            <Campo label="Correo electrónico" req :error="formDatos.errors.email"><InputText v-model="formDatos.email" type="email" maxlength="150" /></Campo>
            <Campo label="Calle" :span="2"><InputText v-model="formDatos.calle" maxlength="120" /></Campo>
            <div class="form-grid g2" style="gap: 10px">
                <Campo label="Núm. exterior"><InputText v-model="formDatos.num_exterior" maxlength="15" /></Campo>
                <Campo label="Núm. interior"><InputText v-model="formDatos.num_interior" maxlength="15" /></Campo>
            </div>
            <Campo label="Código postal" :error="formDatos.errors.codigo_postal">
                <InputText v-model="formDatos.codigo_postal" inputmode="numeric" maxlength="5" placeholder="Autocompleta el domicilio" @input="cpDatos.alEscribir(); formDatos.codigo_postal = formDatos.codigo_postal.replace(/\D/g, '')" />
                <small v-if="cpDatos.mensaje()" class="cp-msg" :class="cpDatos.estadoCp.value">{{ cpDatos.mensaje() }}</small>
            </Campo>
            <Campo label="Colonia">
                <Select v-if="cpDatos.colonias.value.length > 1" v-model="formDatos.colonia" :options="cpDatos.colonias.value" editable filter placeholder="Elige o escribe" />
                <InputText v-else v-model="formDatos.colonia" maxlength="100" />
            </Campo>
            <Campo label="Municipio"><InputText v-model="formDatos.municipio" maxlength="100" /></Campo>
            <Campo label="Estado"><Select v-model="formDatos.estado" :options="page.props.estados" placeholder="Selecciona" filter show-clear /></Campo>
        </form>
        <template #pie>
            <small class="muted" style="margin-right: auto">Tu perfil, empresas y permisos los administra el súper usuario o el administrador.</small>
            <Button label="Cancelar" severity="secondary" text @click="modalDatos = false" />
            <Button label="Guardar mis datos" :loading="formDatos.processing" @click="guardarDatos" />
        </template>
    </Modal>

    <Modal v-model="modalPass" titulo="Cambiar mi contraseña" sub="Mínimo 8 caracteres con letras y números" :icono="KeyRound" ancho="sm">
        <form class="form-grid g2" @submit.prevent="guardarPass">
            <Campo label="Contraseña actual" req class="full" :error="formPass.errors.actual">
                <Password v-model="formPass.actual" :feedback="false" toggle-mask autocomplete="current-password" />
            </Campo>
            <Campo label="Nueva contraseña" req :error="formPass.errors.password">
                <Password v-model="formPass.password" toggle-mask autocomplete="new-password" />
            </Campo>
            <Campo label="Confirmar" req>
                <Password v-model="formPass.password_confirmation" :feedback="false" toggle-mask autocomplete="new-password" />
            </Campo>
        </form>
        <template #pie>
            <Button label="Cancelar" severity="secondary" text @click="modalPass = false" />
            <Button label="Guardar contraseña" :loading="formPass.processing" @click="guardarPass" />
        </template>
    </Modal>

    <Toast position="top-right" />
    <AlertaDulce />
    <CargaArchivo />
    <Teleport to="body">
        <div v-if="empMenu" class="eb-velo" @click="empMenu = null" />
        <div v-if="empMenu" class="eb-menu" :style="{ left: empMenu.x + 'px', top: empMenu.y + 'px', width: empMenu.w + 'px' }" role="listbox" aria-label="Empresa de trabajo" @keydown="teclasEmpresa">
            <label v-if="misEmpresas.length > 4" class="eb-busca"><Search :size="15" /><input ref="empBusca" v-model="empQ" placeholder="Buscar por nombre o RFC" aria-label="Buscar empresa" /></label>
            <input v-else ref="empBusca" class="eb-foco" aria-hidden="true" tabindex="-1" readonly />
            <div class="eb-lista">
                <button v-for="(e, k) in empresasVista" :key="e.id" type="button" role="option" :aria-selected="e.id === empresa?.id" class="eb-op" :class="{ on: e.id === empresa?.id, marca: k === empMarca }"
                    @click="cambiarEmpresa(e.id)" @mouseenter="empMarca = k">
                    <span class="eb-av" :style="{ background: e.color }">{{ e.nombre_corto.slice(0, 2).toUpperCase() }}</span>
                    <span class="eb-op-tx"><b>{{ e.nombre_corto }}</b><small>{{ e.razon_social }}</small><small class="mono">{{ e.rfc }}</small></span>
                    <Check v-if="e.id === empresa?.id" :size="16" class="eb-ok" />
                </button>
                <p v-if="!empresasVista.length" class="eb-vacio"><Building2 :size="16" /> Ninguna empresa coincide</p>
            </div>
            <small class="eb-pie">La empresa elegida se mantiene al cambiar de módulo.</small>
        </div>
    </Teleport>
</template>
