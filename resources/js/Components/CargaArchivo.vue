<script setup lang="ts">
import { computed } from 'vue';
import Button from 'primevue/button';
import { AlertTriangle, Check, FileSpreadsheet, FileText, FileCode2, FileImage, LoaderCircle, UploadCloud } from '@lucide/vue';
import { cargaEstado as c, cerrarCarga } from '@/carga';

const peso = (b: number) => (b > 1024 * 1024 ? `${(b / 1024 / 1024).toFixed(1)} MB` : `${Math.max(1, Math.round(b / 1024))} KB`);
const total = computed(() => c.archivos.reduce((a, f) => a + f.peso, 0));
const icono = (n: string) => (/\.(xlsx?|csv)$/i.test(n) ? FileSpreadsheet : /\.(xml|zip)$/i.test(n) ? FileCode2 : /\.(png|jpe?g|webp)$/i.test(n) ? FileImage : FileText);
const color = (n: string) => (/\.(xlsx?|csv)$/i.test(n) ? 'xl' : /\.(xml|zip)$/i.test(n) ? 'xm' : /\.pdf$/i.test(n) ? 'pd' : 'im');
</script>

<template>
    <Teleport to="body">
        <Transition name="cg">
            <div v-if="c.visible" class="cg-fondo" role="dialog" aria-modal="true" :aria-label="c.titulo">
                <div class="cg-caja" :class="c.fase">
                    <div class="cg-ico">
                        <span v-if="c.fase === 'listo'" key="l" class="ic ok salta"><Check :size="34" /></span>
                        <span v-else-if="c.fase === 'error'" key="e" class="ic bad salta"><AlertTriangle :size="32" /></span>
                        <span v-else key="s" class="ic sub"><UploadCloud :size="32" /><i class="onda" /><i class="onda d2" /></span>
                    </div>
                    <h3>{{ c.fase === 'listo' ? '¡Listo!' : c.fase === 'error' ? 'No se pudo cargar' : c.titulo }}</h3>
                    <p class="cg-paso">{{ c.fase === 'listo' || c.fase === 'error' ? c.mensaje : c.paso }}</p>

                    <ul class="cg-arch">
                        <li v-for="(a, i) in c.archivos.slice(0, 3)" :key="i">
                            <span class="fi" :class="color(a.nombre)"><component :is="icono(a.nombre)" :size="16" /></span>
                            <span class="nm">{{ a.nombre }}</span><small>{{ peso(a.peso) }}</small>
                        </li>
                        <li v-if="c.archivos.length > 3" class="mas">y {{ c.archivos.length - 3 }} archivo(s) más · {{ peso(total) }} en total</li>
                    </ul>

                    <div v-if="c.fase !== 'error'" class="cg-barra" :class="{ ind: c.fase === 'procesando' }" role="progressbar" :aria-valuenow="c.avance" aria-valuemin="0" aria-valuemax="100">
                        <i :style="{ width: c.fase === 'procesando' ? '100%' : `${c.avance}%` }" />
                    </div>
                    <div v-if="c.fase === 'subiendo' || c.fase === 'procesando'" class="cg-pie">
                        <span v-if="c.fase === 'subiendo'"><b>{{ c.avance }} %</b> subido</span>
                        <span v-else><LoaderCircle :size="14" class="gira" /> Procesando en el servidor…</span>
                        <Button v-if="c.cancelar && c.fase === 'subiendo'" size="small" severity="secondary" text @click="c.cancelar?.()">Cancelar</Button>
                    </div>
                    <Button v-if="c.fase === 'error'" class="cg-cerrar" @click="cerrarCarga">Entendido</Button>
                </div>
            </div>
        </Transition>
    </Teleport>
</template>

<style scoped>
.cg-fondo { position: fixed; inset: 0; z-index: 2000; display: grid; place-items: center; background: rgba(17, 12, 46, .45); backdrop-filter: blur(4px); }
.cg-caja { width: min(440px, calc(100vw - 32px)); background: var(--surface, #fff); border-radius: 22px; padding: 26px 26px 20px; text-align: center; box-shadow: 0 30px 80px -20px rgba(30, 20, 90, .45);
    display: flex; flex-direction: column; align-items: center; gap: 8px; border-top: 5px solid transparent;
    border-image: linear-gradient(90deg, #6d5dfc, #ec4899, #f59e0b) 1; border-image-slice: 1; }
.cg-ico { height: 74px; display: grid; place-items: center; }
.ic { position: relative; width: 68px; height: 68px; border-radius: 50%; display: grid; place-items: center; color: #fff; }
.ic.sub { background: linear-gradient(135deg, #6d5dfc, #a855f7); animation: flota 1.8s ease-in-out infinite; }
.ic.ok { background: linear-gradient(135deg, #16a34a, #22c55e); box-shadow: 0 10px 26px -8px #16a34a; }
.ic.bad { background: linear-gradient(135deg, #dc2626, #f97316); box-shadow: 0 10px 26px -8px #dc2626; }
.onda { position: absolute; inset: 0; border-radius: 50%; border: 2px solid #a78bfa; animation: onda 1.8s ease-out infinite; }
.onda.d2 { animation-delay: .9s; }
h3 { margin: 4px 0 0; font-size: 18px; }
.cg-paso { margin: 0; font-size: 13px; color: var(--ink-3); min-height: 18px; }
.error .cg-paso { color: var(--bad); font-weight: 600; }
.cg-arch { list-style: none; margin: 6px 0 4px; padding: 0; width: 100%; display: flex; flex-direction: column; gap: 6px; }
.cg-arch li { display: flex; align-items: center; gap: 9px; padding: 8px 10px; border: 1px solid var(--line); border-radius: 12px; font-size: 12.5px; text-align: left; animation: entra .3s ease both; }
.cg-arch li.mas { justify-content: center; color: var(--ink-3); border-style: dashed; }
.fi { flex: 0 0 30px; height: 30px; border-radius: 9px; display: grid; place-items: center; }
.fi.xl { background: #dcfce7; color: #15803d; } .fi.xm { background: #e0f2fe; color: #0369a1; } .fi.pd { background: #fee2e2; color: #b91c1c; } .fi.im { background: #f3e8ff; color: #7e22ce; }
.nm { flex: 1; min-width: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; font-weight: 600; }
.cg-arch small { color: var(--ink-3); font-variant-numeric: tabular-nums; }
.cg-barra { width: 100%; height: 10px; border-radius: 99px; background: var(--surface-3, #eef0f4); overflow: hidden; }
.cg-barra i { display: block; height: 100%; border-radius: 99px; background: linear-gradient(90deg, #6d5dfc, #ec4899, #f59e0b, #6d5dfc); background-size: 300% 100%; animation: brillo 1.6s linear infinite; transition: width .25s ease; }
.listo .cg-barra i { background: linear-gradient(90deg, #16a34a, #22c55e); animation: none; }
.cg-barra.ind i { opacity: .9; background-size: 200% 100%; animation-duration: .9s; }
.cg-pie { width: 100%; display: flex; align-items: center; justify-content: space-between; font-size: 12.5px; color: var(--ink-2); min-height: 30px; }
.cg-pie span { display: inline-flex; align-items: center; gap: 6px; }
.cg-pie b { font-variant-numeric: tabular-nums; color: var(--violeta); }
.cg-cerrar { margin-top: 6px; min-width: 140px; justify-content: center; }
.gira { animation: gira 1s linear infinite; color: var(--violeta); }
.cg-enter-active, .cg-leave-active { transition: opacity .2s; }
.cg-enter-active .cg-caja { animation: sube .35s cubic-bezier(.2, 1.2, .4, 1); }
.cg-enter-from, .cg-leave-to { opacity: 0; }
.salta { animation: pop .45s cubic-bezier(.3, 1.6, .5, 1) both; }
@keyframes flota { 0%, 100% { transform: translateY(0); } 50% { transform: translateY(-5px); } }
@keyframes onda { from { transform: scale(1); opacity: .8; } to { transform: scale(1.6); opacity: 0; } }
@keyframes brillo { to { background-position: -300% 0; } }
@keyframes gira { to { transform: rotate(360deg); } }
@keyframes pop { 0% { transform: scale(.3); } 70% { transform: scale(1.15); } 100% { transform: scale(1); } }
@keyframes sube { from { transform: translateY(20px) scale(.96); } to { transform: none; } }
@keyframes entra { from { opacity: 0; transform: translateY(6px); } to { opacity: 1; transform: none; } }
@media (prefers-reduced-motion: reduce) { .ic.sub, .onda, .cg-barra i { animation: none !important; } }
</style>
