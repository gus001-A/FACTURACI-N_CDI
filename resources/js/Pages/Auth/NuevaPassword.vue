<script setup lang="ts">
import { Head, router, useForm } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import { Check, Eye, EyeOff, FileText, KeyRound, LoaderCircle, LogOut, ShieldCheck } from '@lucide/vue';

defineProps<{ nombre: string }>();

const form = useForm({ password: '', password_confirmation: '' });
const ver = ref(false);

// Requisitos que se revisan mientras escribe
const reglas = computed(() => [
    { ok: form.password.length >= 8, txt: 'Al menos 8 caracteres' },
    { ok: /[A-Z]/.test(form.password) && /[a-z]/.test(form.password), txt: 'Mayúsculas y minúsculas' },
    { ok: /\d/.test(form.password), txt: 'Al menos un número' },
    { ok: !!form.password && form.password === form.password_confirmation, txt: 'Ambas contraseñas coinciden' },
]);
const lista = computed(() => reglas.value.every((r) => r.ok));
const fuerza = computed(() => reglas.value.filter((r) => r.ok).length + (/[^A-Za-z0-9]/.test(form.password) ? 1 : 0) + (form.password.length >= 12 ? 1 : 0));

function guardar() {
    if (!lista.value) return;
    form.put('/cuenta/nueva-password', { onError: () => form.reset() });
}
</script>

<template>
    <Head title="Elige tu contraseña" />
    <div class="np">
        <div class="glow" />
        <form class="card" @submit.prevent="guardar">
            <div class="logo"><span class="marca"><FileText :size="17" /></span><b>SIFAC</b></div>
            <span class="ico"><KeyRound :size="26" /></span>
            <h1>Hola, {{ nombre }} 👋</h1>
            <p class="lead">Entraste con una <b>contraseña temporal</b>. Por seguridad, elige una propia antes de continuar.</p>

            <label class="campo">
                <span>Nueva contraseña</span>
                <span class="caja" :class="{ mal: !!form.errors.password }">
                    <input v-model="form.password" :type="ver ? 'text' : 'password'" autocomplete="new-password" autofocus @input="form.clearErrors()" />
                    <button type="button" :aria-label="ver ? 'Ocultar' : 'Mostrar'" @click="ver = !ver"><component :is="ver ? EyeOff : Eye" :size="17" /></button>
                </span>
            </label>
            <div class="barra"><i v-for="n in 6" :key="n" :class="{ on: n <= fuerza, fuerte: fuerza >= 5 }" /></div>

            <label class="campo">
                <span>Confirmar contraseña</span>
                <span class="caja">
                    <input v-model="form.password_confirmation" :type="ver ? 'text' : 'password'" autocomplete="new-password" />
                </span>
            </label>

            <ul class="reglas">
                <li v-for="r in reglas" :key="r.txt" :class="{ ok: r.ok }"><span><Check :size="11" /></span>{{ r.txt }}</li>
            </ul>
            <p v-if="form.errors.password" class="error">{{ form.errors.password }}</p>

            <button type="submit" class="entrar" :disabled="!lista || form.processing">
                <LoaderCircle v-if="form.processing" :size="17" class="gira" />
                <ShieldCheck v-else :size="17" /> Guardar y entrar
            </button>
            <button type="button" class="salir" @click="router.post('/logout')"><LogOut :size="14" /> Cerrar sesión</button>
        </form>
    </div>
</template>

<style scoped>
.np { min-height: 100dvh; display: grid; place-items: center; padding: 20px; background: #0d0d10; position: relative; overflow: hidden; font-family: 'Geist', system-ui, sans-serif; }
.glow { position: absolute; width: 640px; height: 640px; border-radius: 50%; background: radial-gradient(circle, rgba(139, 92, 246, .45), rgba(236, 72, 153, .18) 45%, transparent 70%); filter: blur(40px); top: -200px; right: -160px; }
.card { position: relative; width: 100%; max-width: 440px; background: #fff; border-radius: 24px; padding: 28px; display: flex; flex-direction: column; gap: 12px; box-shadow: 0 30px 80px rgba(0, 0, 0, .45); }
.logo { display: flex; align-items: center; gap: 8px; font-size: 15px; }
.marca { width: 30px; height: 30px; border-radius: 9px; display: grid; place-items: center; color: #fff; background: linear-gradient(135deg, #6d5dfc, #ec4899); }
.ico { width: 54px; height: 54px; border-radius: 16px; display: grid; place-items: center; background: #efebff; color: #5b47e0; margin-top: 8px; }
h1 { font-size: 24px; font-weight: 750; margin: 0; }
.lead { margin: 0; color: #55555f; font-size: 14px; line-height: 1.5; }
.campo { display: flex; flex-direction: column; gap: 6px; font-size: 13px; font-weight: 600; color: #3a3a44; }
.caja { display: flex; align-items: center; border: 1px solid #e4e4ea; border-radius: 12px; padding: 0 6px 0 12px; height: 44px; transition: border-color .15s, box-shadow .15s; }
.caja:focus-within { border-color: #6d5dfc; box-shadow: 0 0 0 4px rgba(109, 93, 252, .14); }
.caja.mal { border-color: #ef4444; }
.caja input { flex: 1; border: 0; outline: 0; font: inherit; font-size: 15px; font-weight: 500; background: none; min-width: 0; }
.caja button { border: 0; background: none; color: #8a8a96; cursor: pointer; display: grid; place-items: center; width: 34px; height: 34px; border-radius: 9px; }
.caja button:hover { background: #f4f4f7; }
.barra { display: grid; grid-template-columns: repeat(6, 1fr); gap: 4px; margin-top: -4px; }
.barra i { height: 4px; border-radius: 4px; background: #ececf1; transition: background .2s; }
.barra i.on { background: #f59e0b; }
.barra i.on.fuerte { background: #16a34a; }
.reglas { list-style: none; margin: 0; padding: 0; display: grid; grid-template-columns: 1fr 1fr; gap: 6px 10px; }
.reglas li { display: flex; align-items: center; gap: 7px; font-size: 12.5px; color: #8a8a96; transition: color .2s; }
.reglas li span { width: 18px; height: 18px; border-radius: 50%; display: grid; place-items: center; background: #ececf1; color: transparent; transition: all .2s; }
.reglas li.ok { color: #15803d; }
.reglas li.ok span { background: #16a34a; color: #fff; }
.error { margin: 0; color: #dc2626; font-size: 13px; font-weight: 600; }
.entrar { margin-top: 6px; height: 48px; border-radius: 99px; border: 0; background: #0d0d10; color: #fff; font: inherit; font-size: 15px; font-weight: 650; display: flex; align-items: center; justify-content: center; gap: 8px; cursor: pointer; transition: background .2s, opacity .2s; }
.entrar:hover:not(:disabled) { background: linear-gradient(90deg, #6d5dfc, #ec4899); }
.entrar:disabled { opacity: .4; cursor: not-allowed; }
.salir { align-self: center; border: 0; background: none; color: #8a8a96; font: inherit; font-size: 13px; display: inline-flex; align-items: center; gap: 6px; cursor: pointer; }
.salir:hover { color: #3a3a44; }
.gira { animation: gira 1s linear infinite; }
@keyframes gira { to { transform: rotate(360deg); } }
</style>
