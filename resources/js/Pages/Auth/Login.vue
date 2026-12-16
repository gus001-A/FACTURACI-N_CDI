<script setup lang="ts">
import { Head, useForm, usePage } from '@inertiajs/vue3';
import { computed, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue';
import Checkbox from 'primevue/checkbox';
import Toast from 'primevue/toast';
import { useToast } from 'primevue/usetoast';
import {
    ArrowRight, BadgeCheck, BookUser, CircleAlert, ClipboardList, Eye, EyeOff, FileInput, FileSpreadsheet, FileText, History, Landmark, LoaderCircle,
    Lock, NotebookPen, ReceiptText, ShieldCheck, Store, TrendingDown, TrendingUp, UserRound, UsersRound,
} from '@lucide/vue';
import AlertaDulce from '@/Components/AlertaDulce.vue';
import { alerta } from '@/alerta';
import { colorDe, iniciales } from '@/utils';

const props = defineProps<{ demo: { usuario: string; nombre: string; rol: string; color: string }[]; demoPassword: string | null }>();

const page = usePage<any>();
const toast = useToast();
watch(() => page.props.flash?.error, (e) => e && toast.add({ severity: 'error', summary: 'Sesión', detail: e, life: 5000 }), { immediate: true });

// ===== Formulario =====
const form = useForm({ usuario: '', password: '', remember: true });
const verPass = ref(false);
const mayus = ref(false);
const correo = ref<HTMLInputElement>();
const error = computed(() => form.errors.usuario || form.errors.password);
const usuarioValido = computed(() => /^[a-z0-9._-]{3,}$/i.test(form.usuario));
const esCorreo = computed(() => form.usuario.includes('@'));

function entrar() {
    if (form.processing) return;
    form.post('/login', { onFinish: () => form.reset('password') });
}
function usarDemo(d: { usuario: string }) {
    form.usuario = d.usuario;
    form.password = props.demoPassword ?? '';
    entrar();
}
const revisarMayus = (e: KeyboardEvent) => (mayus.value = !!e.getModifierState?.('CapsLock'));
function olvide() {
    alerta.aviso('¿Olvidaste tu contraseña?', 'Por seguridad, la contraseña la restablece el súper usuario o tu administrador desde el módulo de Usuarios. Pídeles una nueva y cámbiala al entrar.');
}

// ===== Escaparate: tarjetas con un leve efecto de profundidad al mover el mouse =====
const escena = ref<HTMLElement>();
const tilt = reactive({ x: 0, y: 0 });
function mover(e: MouseEvent) {
    const r = escena.value?.getBoundingClientRect();
    if (!r) return;
    tilt.x = ((e.clientX - r.left) / r.width - 0.5) * 2;
    tilt.y = ((e.clientY - r.top) / r.height - 0.5) * 2;
}
const capa = (f: number) => ({ transform: `translate3d(${tilt.x * f}px, ${tilt.y * f}px, 0)` });

// Avance animado de la facturación masiva (ilustrativo)
const avance = ref(62);
let reloj: ReturnType<typeof setInterval> | undefined;
onMounted(() => {
    correo.value?.focus();
    reloj = setInterval(() => (avance.value = avance.value >= 100 ? 38 : avance.value + 2), 900);
});
onBeforeUnmount(() => clearInterval(reloj));
const hechas = computed(() => Math.round((avance.value / 100) * 300));

const modulos = [
    { label: 'Facturación masiva', icono: FileSpreadsheet },
    { label: 'Factura individual', icono: FileText },
    { label: 'Público en general', icono: Store },
    { label: 'Notas de venta', icono: NotebookPen },
    { label: 'Prefacturas', icono: ClipboardList },
    { label: 'Clientes', icono: BookUser },
    { label: 'CFDI emitidos', icono: ReceiptText },
    { label: 'CFDI recibidos', icono: FileInput },
    { label: 'Conciliación bancaria', icono: Landmark },
];
const barras = [[62, 30], [48, 40], [75, 28], [55, 46], [88, 34], [70, 52], [96, 38]];
const anio = new Date().getFullYear();
</script>

<template>
    <Head title="Iniciar sesión" />
    <div class="login">
        <div class="ventana">
            <header class="barra">
                <div class="logo">
                    <span class="marca"><FileText :size="17" /></span>
                    <span><b>SIFAC</b><small>Sistema de Facturación</small></span>
                </div>
                <span class="insignia chica"><span class="punto" /> Servicio en línea</span>
                <span class="sat"><BadgeCheck :size="15" /> CFDI 4.0 · Catálogos del SAT</span>
            </header>

            <main class="cuerpo">
                <!-- ===== Acceso ===== -->
                <section class="acceso">
                    <span class="insignia"><span class="punto" /><b>Bienvenido</b> · ingresa a tu espacio de trabajo</span>
                    <h1>Factura, concilia y controla<br /><span class="texto-grad">en un solo lugar</span></h1>
                    <p class="lead">Facturación masiva, individual y a público en general para todas tus empresas, con el registro de CFDI y la conciliación bancaria a la mano.</p>

                    <form class="tarjeta" novalidate @submit.prevent="entrar">
                        <div class="t-h">
                            <h2>Inicia sesión</h2>
                            <p>Entra con tu nombre de usuario y la contraseña que te asignó tu administrador.</p>
                        </div>

                        <label class="campo-l" :class="{ mal: !!form.errors.usuario || esCorreo, ok: usuarioValido && !form.errors.usuario }">
                            <span class="et">Nombre de usuario</span>
                            <span class="caja">
                                <UserRound :size="17" />
                                <input ref="correo" v-model.trim="form.usuario" type="text" placeholder="nombre.apellido" autocomplete="username" autocapitalize="off" spellcheck="false" @input="form.clearErrors('usuario')" />
                                <BadgeCheck v-if="usuarioValido && !form.errors.usuario" :size="17" class="bien" />
                            </span>
                            <span v-if="esCorreo" class="aviso-mayus"><CircleAlert :size="13" /> Usa tu nombre de usuario, no tu correo</span>
                        </label>

                        <label class="campo-l" :class="{ mal: !!form.errors.password }">
                            <span class="et">
                                Contraseña
                                <button type="button" class="link" @click="olvide">¿La olvidaste?</button>
                            </span>
                            <span class="caja">
                                <Lock :size="17" />
                                <input v-model="form.password" :type="verPass ? 'text' : 'password'" placeholder="••••••••" autocomplete="current-password" @keyup="revisarMayus" @keydown="revisarMayus" @input="form.clearErrors('password')" />
                                <button type="button" class="ojo" :aria-label="verPass ? 'Ocultar contraseña' : 'Mostrar contraseña'" @click="verPass = !verPass">
                                    <EyeOff v-if="verPass" :size="17" /><Eye v-else :size="17" />
                                </button>
                            </span>
                            <span v-if="mayus" class="aviso-mayus"><CircleAlert :size="13" /> Bloq Mayús está activado</span>
                        </label>

                        <Transition name="sacudir">
                            <p v-if="error" class="error" role="alert"><CircleAlert :size="16" /> {{ error }}</p>
                        </Transition>

                        <div class="fila-op">
                            <label class="recordar"><Checkbox v-model="form.remember" binary /> <span>Mantener la sesión iniciada</span></label>
                        </div>

                        <button type="submit" class="entrar" :disabled="form.processing || !form.usuario || !form.password">
                            <LoaderCircle v-if="form.processing" :size="17" class="gira" />
                            <span>{{ form.processing ? 'Verificando…' : 'Entrar a SIFAC' }}</span>
                            <ArrowRight v-if="!form.processing" :size="17" class="flecha" />
                        </button>

                        <div v-if="demo.length" class="demo">
                            <p class="demo-t"><span>Accesos de demostración</span></p>
                            <div class="demo-l">
                                <button v-for="d in demo" :key="d.usuario" type="button" class="demo-b" :disabled="form.processing" @click="usarDemo(d)">
                                    <span class="av" :style="{ background: d.color || colorDe(d.nombre) }">{{ iniciales(d.nombre) }}</span>
                                    <span class="dt"><b>{{ d.rol }}</b><small>{{ d.usuario }}</small></span>
                                </button>
                            </div>
                        </div>
                    </form>

                    <ul class="confianza">
                        <li><ShieldCheck :size="15" /> Contraseñas cifradas</li>
                        <li><UsersRound :size="15" /> Acceso por perfil y empresa</li>
                        <li><History :size="15" /> Bitácora de auditoría</li>
                    </ul>
                </section>

                <!-- ===== Escaparate ilustrativo ===== -->
                <section ref="escena" class="escena" aria-hidden="true" @mousemove="mover" @mouseleave="tilt.x = tilt.y = 0">
                    <div class="rejilla-p" />
                    <div class="luz l1" /><div class="luz l2" />

                    <div class="esc-txt">
                        <span class="tag-esc">Todo tu flujo de facturación</span>
                        <h3>De la carga del Excel al CFDI timbrado, y de ahí al estado de cuenta.</h3>
                    </div>

                    <!-- Factura -->
                    <div class="capa" :style="capa(10)">
                        <article class="flot factura">
                            <header>
                                <span class="em">KE</span>
                                <div><b>Escuela Kemper Urgate</b><small>EKU9003173C9</small></div>
                                <span class="pill ok"><span class="dot" />Timbrada</span>
                            </header>
                            <div class="folio"><span>Folio</span><b class="mono">EKF-000125</b></div>
                            <ul class="conceptos">
                                <li><span>Colegiatura diciembre</span><b class="mono">$9,800.00</b></li>
                                <li><span>Inscripción</span><b class="mono">$1,200.00</b></li>
                            </ul>
                            <div class="totales">
                                <div><span>Subtotal</span><span class="mono">$11,000.00</span></div>
                                <div><span>IVA 16%</span><span class="mono">$1,760.00</span></div>
                                <div class="t"><span>Total</span><b class="mono">$12,760.00</b></div>
                            </div>
                            <footer class="mono">UUID 6F1A2C3D-…-9B8E</footer>
                        </article>
                    </div>

                    <!-- Conciliación -->
                    <div class="capa" :style="capa(-14)">
                        <article class="flot conc">
                            <header><Landmark :size="15" /><b>Conciliación · diciembre</b></header>
                            <div class="barras">
                                <div v-for="(b, i) in barras" :key="i" class="par">
                                    <span class="in" :style="{ height: b[0] + '%', animationDelay: i * 0.08 + 's' }" />
                                    <span class="eg" :style="{ height: b[1] + '%', animationDelay: i * 0.08 + 0.04 + 's' }" />
                                </div>
                            </div>
                            <div class="sumas">
                                <span class="sube"><TrendingUp :size="14" /> <b class="mono">$184,320</b> depósitos</span>
                                <span class="baja"><TrendingDown :size="14" /> <b class="mono">$92,450</b> retiros</span>
                            </div>
                        </article>
                    </div>

                    <!-- Masiva -->
                    <div class="capa" :style="capa(18)">
                        <article class="flot masiva">
                            <div class="mx"><FileSpreadsheet :size="18" /></div>
                            <div style="flex: 1; min-width: 0">
                                <b>Facturación masiva</b>
                                <small>ayuntamiento_dic.xlsx · {{ hechas }} de 300</small>
                                <div class="barra-p"><span :style="{ width: avance + '%' }" /></div>
                            </div>
                        </article>
                    </div>

                    <!-- Aviso -->
                    <div class="capa" :style="capa(-22)">
                        <div class="flot chip"><BadgeCheck :size="16" /> CFDI timbrado y enviado al cliente</div>
                    </div>

                    <div class="cinta">
                        <div class="pista">
                            <span v-for="(m, i) in [...modulos, ...modulos]" :key="i" class="mod"><component :is="m.icono" :size="14" />{{ m.label }}</span>
                        </div>
                    </div>
                </section>
            </main>

            <footer class="pie">© {{ anio }} SIFAC · Sistema de Facturación · Acceso exclusivo para usuarios autorizados</footer>
        </div>
        <Toast position="top-right" />
        <AlertaDulce />
    </div>
</template>

<style scoped>
.login { height: 100dvh; overflow: auto; padding: 10px; background: #0c0c0d; }
.ventana { min-height: 100%; background: #fff; border-radius: 16px; display: flex; flex-direction: column; position: relative; overflow: hidden; }
.ventana::before { content: ""; position: absolute; inset: 0 auto auto 0; width: 60%; height: 520px; pointer-events: none;
    background: radial-gradient(55% 70% at 30% 0%, rgba(167, 139, 250, .22), rgba(236, 72, 153, .07) 50%, transparent 75%); }
.ventana > * { position: relative; }

/* Barra */
.barra { display: flex; align-items: center; gap: 14px; padding: 14px 24px; border-bottom: 1px solid var(--line); }
.logo { display: flex; align-items: center; gap: 9px; }
.logo .marca { width: 32px; height: 32px; border-radius: 10px; background: var(--grad); display: grid; place-items: center; color: #fff; box-shadow: 0 6px 16px rgba(109, 93, 252, .35); }
.logo b { font-size: 19px; font-weight: 800; letter-spacing: -.04em; display: block; line-height: 1.1; }
.logo small { font-size: 10.5px; color: var(--ink-3); display: block; }
.insignia.chica { height: 26px; font-size: 12px; box-shadow: none; }
.sat { margin-left: auto; display: inline-flex; align-items: center; gap: 6px; font-size: 12.5px; color: var(--ink-2); font-weight: 500; }
.sat .lucide { color: var(--violeta); }

/* Cuerpo */
.cuerpo { flex: 1; display: grid; grid-template-columns: minmax(0, 1fr) minmax(0, 1.08fr); gap: 28px; padding: 26px; align-items: stretch; }
.acceso { display: flex; flex-direction: column; justify-content: center; padding: 10px 24px 10px 36px; max-width: 600px; width: 100%; justify-self: center; }
h1 { font-size: clamp(30px, 2.9vw, 44px); line-height: 1.04; font-weight: 750; letter-spacing: -.045em; margin-top: 16px; }
.lead { color: var(--ink-2); font-size: 15px; margin: 12px 0 0; max-width: 500px; }

.tarjeta { margin-top: 24px; background: #fff; border: 1px solid var(--line-2); border-radius: 22px; padding: 22px; box-shadow: 0 1px 2px rgba(0, 0, 0, .04), 0 24px 60px rgba(109, 93, 252, .1); display: flex; flex-direction: column; gap: 14px; }
.t-h h2 { font-size: 20px; }
.t-h p { margin: 3px 0 0; color: var(--ink-3); font-size: 13px; }
.campo-l { display: flex; flex-direction: column; gap: 6px; }
.et { display: flex; justify-content: space-between; align-items: center; font-size: 12.5px; font-weight: 600; color: var(--ink-2); }
.link { border: 0; background: none; padding: 0; font: inherit; font-size: 12.5px; font-weight: 600; color: var(--violeta); cursor: pointer; }
.link:hover { text-decoration: underline; }
.caja { display: flex; align-items: center; gap: 10px; height: 48px; padding: 0 12px 0 14px; border-radius: 13px; border: 1px solid var(--line-2); background: var(--surface-2); color: var(--ink-3); transition: border-color .15s, box-shadow .15s, background .15s; }
.caja:focus-within { border-color: var(--violeta); background: #fff; box-shadow: 0 0 0 4px var(--violeta-soft); color: var(--violeta); }
.caja input { flex: 1; min-width: 0; border: 0; outline: 0; background: transparent; font: inherit; font-size: 15px; color: var(--ink); }
.caja input::placeholder { color: #b4b4bd; }
.campo-l.mal .caja { border-color: var(--bad); background: var(--bad-soft); color: var(--bad); }
.bien { color: var(--ok); }
.ojo { border: 0; background: none; color: var(--ink-3); cursor: pointer; display: grid; place-items: center; padding: 4px; border-radius: 8px; }
.ojo:hover { background: var(--surface-3); color: var(--ink); }
.aviso-mayus { display: inline-flex; align-items: center; gap: 5px; font-size: 12px; font-weight: 600; color: var(--warn); }
.error { display: flex; align-items: center; gap: 8px; margin: 0; padding: 10px 12px; border-radius: 12px; background: var(--bad); color: #fff; font-size: 13px; font-weight: 600; }
.sacudir-enter-active { animation: sacudir .4s; }
@keyframes sacudir { 0%, 100% { transform: none; } 20%, 60% { transform: translateX(-6px); } 40%, 80% { transform: translateX(6px); } }
.fila-op { display: flex; align-items: center; justify-content: space-between; }
.recordar { display: flex; align-items: center; gap: 8px; font-size: 13px; color: var(--ink-2); cursor: pointer; }
.entrar { height: 50px; border-radius: 14px; border: 0; background: var(--ink); color: #fff; font: inherit; font-size: 15px; font-weight: 650; display: flex; align-items: center; justify-content: center; gap: 9px; cursor: pointer; position: relative; overflow: hidden; transition: transform .12s, box-shadow .2s, background .2s; box-shadow: 0 10px 24px rgba(10, 10, 11, .22); }
.entrar::before { content: ""; position: absolute; inset: 0; background: var(--grad); opacity: 0; transition: opacity .25s; }
.entrar > * { position: relative; }
.entrar:not(:disabled):hover::before { opacity: 1; }
.entrar:not(:disabled):hover .flecha { transform: translateX(3px); }
.flecha { transition: transform .2s; }
.entrar:active:not(:disabled) { transform: scale(.985); }
.entrar:disabled { opacity: .45; cursor: not-allowed; box-shadow: none; }
.gira { animation: girar .8s linear infinite; }
@keyframes girar { to { transform: rotate(360deg); } }

.demo-t { display: flex; align-items: center; gap: 10px; margin: 2px 0 8px; font-size: 11px; letter-spacing: .1em; text-transform: uppercase; color: var(--ink-3); font-weight: 600; }
.demo-t::before, .demo-t::after { content: ""; flex: 1; height: 1px; background: var(--line); }
.demo-l { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 8px; }
.demo-b { display: flex; align-items: center; gap: 8px; padding: 8px; border-radius: 12px; border: 1px solid var(--line); background: #fff; cursor: pointer; text-align: left; font: inherit; min-width: 0; transition: border-color .15s, background .15s, transform .12s; }
.demo-b:hover:not(:disabled) { border-color: #c9c3ff; background: #fdfcff; transform: translateY(-1px); }
.demo-b .av { width: 28px; height: 28px; border-radius: 50%; color: #fff; font-size: 10.5px; font-weight: 700; display: grid; place-items: center; flex-shrink: 0; }
.demo-b .dt { min-width: 0; line-height: 1.2; }
.demo-b b { display: block; font-size: 12.5px; }
.demo-b small { display: block; font-size: 10.5px; color: var(--ink-3); overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.confianza { list-style: none; margin: 18px 0 0; padding: 0; display: flex; flex-wrap: wrap; gap: 8px 18px; }
.confianza li { display: inline-flex; align-items: center; gap: 6px; font-size: 12.5px; color: var(--ink-3); }
.confianza .lucide { color: var(--violeta); }

/* ===== Escaparate ===== */
.escena { position: relative; border-radius: 24px; overflow: hidden; background: #0d0b16; min-height: 560px; isolation: isolate; }
.rejilla-p { position: absolute; inset: 0; background-image: radial-gradient(rgba(255, 255, 255, .09) 1px, transparent 1px); background-size: 22px 22px; mask-image: radial-gradient(80% 70% at 50% 40%, #000, transparent); }
.luz { position: absolute; border-radius: 50%; filter: blur(60px); z-index: -1; }
.luz.l1 { width: 420px; height: 420px; background: #6d5dfc; opacity: .55; top: -120px; right: -80px; animation: deriva 14s ease-in-out infinite alternate; }
.luz.l2 { width: 360px; height: 360px; background: #c026d3; opacity: .35; bottom: -120px; left: -60px; animation: deriva 18s ease-in-out infinite alternate-reverse; }
@keyframes deriva { to { transform: translate(-60px, 50px) scale(1.15); } }
.esc-txt { position: absolute; left: 32px; top: 30px; max-width: 360px; color: #fff; z-index: 2; }
.tag-esc { display: inline-block; font-family: var(--font-mono); font-size: 11px; letter-spacing: .14em; text-transform: uppercase; color: #c4b5fd; margin-bottom: 8px; }
.esc-txt h3 { color: #fff; font-size: 22px; line-height: 1.2; font-weight: 650; letter-spacing: -.03em; }
.capa { position: absolute; inset: 0; transition: transform .25s ease-out; pointer-events: none; }
.flot { position: absolute; background: #fff; border-radius: 18px; box-shadow: 0 30px 70px rgba(0, 0, 0, .4), 0 0 0 1px rgba(255, 255, 255, .08); animation: flotar 7s ease-in-out infinite; }
@keyframes flotar { 50% { translate: 0 -10px; } }

.factura { width: 300px; right: 6%; top: 36%; padding: 16px; animation-delay: -2s; }
.factura header { display: flex; align-items: center; gap: 10px; }
.factura .em { width: 34px; height: 34px; border-radius: 10px; background: #6d5dfc; color: #fff; font-size: 12px; font-weight: 700; display: grid; place-items: center; }
.factura header div { flex: 1; min-width: 0; line-height: 1.2; }
.factura header b { font-size: 12.5px; display: block; }
.factura header small { font-family: var(--font-mono); font-size: 10.5px; color: var(--ink-3); }
.folio { display: flex; justify-content: space-between; align-items: baseline; margin: 14px 0 8px; padding-bottom: 10px; border-bottom: 1px dashed var(--line-2); }
.folio span { font-size: 11px; color: var(--ink-3); text-transform: uppercase; letter-spacing: .08em; }
.folio b { font-size: 15px; }
.conceptos { list-style: none; margin: 0; padding: 0; display: flex; flex-direction: column; gap: 6px; font-size: 12px; }
.conceptos li { display: flex; justify-content: space-between; color: var(--ink-2); }
.conceptos b { font-size: 12px; font-weight: 500; }
.totales { margin-top: 10px; padding: 10px; border-radius: 11px; background: var(--surface-2); display: flex; flex-direction: column; gap: 3px; font-size: 11.5px; color: var(--ink-3); }
.totales div { display: flex; justify-content: space-between; }
.totales .t { color: var(--ink); font-size: 13px; margin-top: 3px; }
.factura footer { margin-top: 10px; font-size: 10px; color: var(--ink-3); }

.conc { width: 260px; left: 7%; bottom: 15%; padding: 14px; animation-delay: -4.5s; }
.conc header { display: flex; align-items: center; gap: 7px; font-size: 12.5px; }
.conc header .lucide { color: var(--violeta); }
.barras { display: flex; align-items: flex-end; gap: 8px; height: 90px; margin: 12px 0 10px; padding: 0 2px; border-bottom: 1px solid var(--line); }
.par { flex: 1; display: flex; align-items: flex-end; gap: 2px; height: 100%; }
.par span { flex: 1; border-radius: 4px 4px 0 0; transform-origin: bottom; animation: crecer .9s cubic-bezier(.2, .8, .2, 1) both; }
.par .in { background: linear-gradient(180deg, #4ade80, #16a34a); }
.par .eg { background: linear-gradient(180deg, #fca5a5, #dc2626); }
@keyframes crecer { from { transform: scaleY(0); } }
.sumas { display: flex; flex-direction: column; gap: 3px; font-size: 11.5px; color: var(--ink-3); }
.sumas span { display: inline-flex; align-items: center; gap: 5px; }
.sumas b { color: var(--ink); font-size: 12px; }
.sube .lucide { color: var(--ok); }
.baja .lucide { color: var(--bad); }

.masiva { width: 290px; left: 6%; top: 24%; padding: 12px 14px; display: flex; gap: 12px; align-items: center; animation-delay: -1s; }
.masiva .mx { width: 38px; height: 38px; border-radius: 11px; background: #e8f7ee; color: #16a34a; display: grid; place-items: center; flex-shrink: 0; }
.masiva b { display: block; font-size: 13px; }
.masiva small { display: block; font-size: 11px; color: var(--ink-3); font-family: var(--font-mono); }
.barra-p { height: 6px; border-radius: 999px; background: var(--surface-3); margin-top: 7px; overflow: hidden; }
.barra-p span { display: block; height: 100%; border-radius: inherit; background: var(--grad); transition: width .8s ease; }

.chip { right: 10%; bottom: 11%; padding: 10px 14px; border-radius: 999px; display: inline-flex; align-items: center; gap: 8px; font-size: 12.5px; font-weight: 600; animation-delay: -3s; }
.chip .lucide { color: var(--ok); }

.cinta { position: absolute; left: 0; right: 0; bottom: 18px; overflow: hidden; mask-image: linear-gradient(90deg, transparent, #000 12%, #000 88%, transparent); }
.pista { display: flex; gap: 26px; width: max-content; animation: correr 40s linear infinite; }
.mod { display: inline-flex; align-items: center; gap: 7px; font-size: 12.5px; color: rgba(255, 255, 255, .55); white-space: nowrap; }
@keyframes correr { to { transform: translateX(-50%); } }

.pie { text-align: center; font-size: 12px; color: var(--ink-3); padding: 12px; border-top: 1px solid var(--line); }

@media (max-width: 1180px) {
    .factura { right: 3%; }
    .masiva { left: 3%; }
    .conc { left: 3%; }
}
@media (max-width: 980px) {
    .cuerpo { grid-template-columns: minmax(0, 1fr); padding: 16px; }
    .escena { display: none; }
    .acceso { padding: 10px 0; }
}
@media (max-width: 560px) {
    .login { padding: 0; }
    .ventana { border-radius: 0; }
    .sat, .insignia.chica { display: none; }
    .demo-l { grid-template-columns: minmax(0, 1fr); }
    .tarjeta { padding: 18px; }
}
</style>
