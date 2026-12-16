<script setup lang="ts">
import { Link, router } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import Button from 'primevue/button';
import { BookUser, Building2, Globe, History, Mail, MailX, MapPin, Pencil, Phone, Power, UserPlus, UserRound } from '@lucide/vue';
import PageHeader from '@/Components/PageHeader.vue';
import TablaApp, { type Col } from '@/Components/TablaApp.vue';
import Acciones from '@/Components/Acciones.vue';
import Modal from '@/Components/Modal.vue';
import Persona from '@/Components/Persona.vue';
import TrazaModal from '@/Components/TrazaModal.vue';
import { confirmarYEnviar, eliminar } from '@/acciones';
import { telefono } from '@/utils';

interface Cliente {
    id: number; rfc: string; razon_social: string; nombre_comercial: string; persona: string; regimen_nombre: string; uso_nombre: string;
    residencia_nombre: string | null; num_reg_id_trib: string | null; telefono: string | null; telefono_ext: string | null; celular: string | null;
    correo: string | null; correo_alterno: string | null; pais_nombre: string; ubicacion: string | null; domicilio: string | null; referencia: string | null;
    localidad: string | null; activo: boolean; estado_txt: string;
    creado: string; creado_por: string | null; modificado: string; modificado_por: string | null;
}

const props = defineProps<{ clientes: Cliente[] }>();

const total = computed(() => props.clientes.length);
const cuenta = (p: string) => props.clientes.filter((c) => c.persona === p).length;
const sinCorreo = computed(() => props.clientes.filter((c) => !c.correo && c.activo).length);

const columnas: Col[] = [
    { key: 'razon_social', label: 'Cliente', valor: (c) => `${c.razon_social} ${c.nombre_comercial}`, ancho: '215px' },
    { key: 'rfc', label: 'RFC y persona', valor: (c) => `${c.rfc} ${c.persona}`, ancho: '150px' },
    { key: 'regimen_nombre', label: 'Régimen fiscal', filtro: 'lista', ancho: '170px' },
    { key: 'uso_nombre', label: 'Uso CFDI', filtro: 'lista', ancho: '170px' },
    { key: 'ubicacion', label: 'Ubicación', ancho: '150px' },
    { key: 'correo', label: 'Contacto', valor: (c) => `${c.correo ?? ''} ${c.telefono ?? ''} ${c.celular ?? ''}`, ancho: '180px' },
    { key: 'estado_txt', label: 'Estado', filtro: 'lista', ancho: '110px' },
];

const COLOR_PERSONA: Record<string, string> = { Moral: '#6d5dfc', 'Física': '#0d9488', Extranjero: '#2563eb', 'Público en general': '#ea580c' };

// ===== Ver =====
const viendo = ref<Cliente | null>(null);
const modalVer = ref(false);
const modalTraza = ref(false);
function ver(c: Cliente) {
    viendo.value = c;
    modalVer.value = true;
}

function editar(c: Cliente) {
    router.visit(`/clientes/${c.id}/editar`);
}
function estado(c: Cliente) {
    confirmarYEnviar(
        c.activo ? `¿Desactivar a ${c.razon_social}?` : `¿Activar a ${c.razon_social}?`,
        c.activo ? 'Ya no aparecerá al facturar. Sus datos y su historial se conservan.' : 'Volverá a aparecer al facturar.',
        'put', `/clientes/${c.id}/estado`, {}, { aceptar: c.activo ? 'Sí, desactivar' : 'Sí, activar', peligro: c.activo },
    );
}
function borrar(c: Cliente) {
    eliminar(`/clientes/${c.id}`, c.razon_social, 'Dejará de mostrarse. Las facturas emitidas conservan sus datos y el registro queda en la bitácora.', () => (modalVer.value = false));
}
const tel = (c: Cliente) => (c.telefono ? telefono(c.telefono) + (c.telefono_ext ? ` ext. ${c.telefono_ext}` : '') : null);
</script>

<template>
    <div class="page">
        <PageHeader titulo="Clientes" desc="Catálogo general de receptores para todas las empresas, con sus datos fiscales para CFDI 4.0." :icono="BookUser">
            <Link href="/clientes/nuevo"><Button class="btn-nuevo"><UserPlus :size="16" /> Agregar cliente</Button></Link>
        </PageHeader>

        <div class="kpis anim">
            <div class="kpi c1"><span>Clientes</span><b>{{ total }}</b><small>{{ clientes.filter((c) => c.activo).length }} activos para facturar</small><i class="k-ico"><BookUser :size="19" /></i></div>
            <div class="kpi c2"><span>Personas morales</span><b>{{ cuenta('Moral') }}</b><small>empresas y asociaciones</small><i class="k-ico"><Building2 :size="19" /></i></div>
            <div class="kpi c3"><span>Personas físicas</span><b>{{ cuenta('Física') }}</b><small>{{ cuenta('Extranjero') }} extranjero(s) · {{ cuenta('Público en general') }} público en general</small><i class="k-ico"><UserRound :size="19" /></i></div>
            <div class="kpi c4"><span>Sin correo</span><b>{{ sinCorreo }}</b><small>no recibirán su factura por correo</small><i class="k-ico"><MailX :size="19" /></i></div>
        </div>

        <section class="panel tabla">
            <TablaApp :filas="clientes" :columnas="columnas" :clase-fila="(c: Cliente) => (c.activo ? '' : 'inactivo')" vacio="Aún no hay clientes. Usa «Agregar cliente» para registrar el primero.">
                <template #razon_social="{ fila }">
                    <Persona :nombre="fila.razon_social" :sub="fila.nombre_comercial !== fila.razon_social ? fila.nombre_comercial : null" :color="COLOR_PERSONA[fila.persona]" />
                </template>
                <template #rfc="{ fila }">
                    <div class="rfc">
                        <span class="mono">{{ fila.rfc }}</span>
                        <small :style="{ color: COLOR_PERSONA[fila.persona] }"><Globe v-if="fila.persona === 'Extranjero'" :size="11" />{{ fila.persona }}</small>
                    </div>
                </template>
                <template #regimen_nombre="{ fila }"><span class="corta" v-tooltip.top="fila.regimen_nombre">{{ fila.regimen_nombre }}</span></template>
                <template #uso_nombre="{ fila }"><span class="corta" v-tooltip.top="fila.uso_nombre">{{ fila.uso_nombre }}</span></template>
                <template #ubicacion="{ fila }"><span :class="{ muted: !fila.ubicacion }">{{ fila.ubicacion ?? 'Sin domicilio' }}</span></template>
                <template #correo="{ fila }">
                    <div class="contacto">
                        <span v-if="fila.correo"><Mail :size="12" /> {{ fila.correo }}</span>
                        <span v-if="fila.celular || fila.telefono" class="muted"><Phone :size="12" /> {{ telefono(fila.celular || fila.telefono) }}</span>
                        <span v-if="!fila.correo && !fila.celular && !fila.telefono" class="muted">—</span>
                    </div>
                </template>
                <template #estado_txt="{ fila }"><span class="pill" :class="fila.activo ? 'ok' : 'bad'"><span class="dot" />{{ fila.estado_txt }}</span></template>
                <template #acciones="{ fila }">
                    <Acciones ver editar eliminar @ver="ver(fila)" @editar="editar(fila)" @eliminar="borrar(fila)">
                        <button type="button" :class="fila.activo ? 'violeta' : 'verde'" v-tooltip.top="fila.activo ? 'Desactivar' : 'Activar'" :aria-label="fila.activo ? 'Desactivar' : 'Activar'" @click.stop="estado(fila)"><Power :size="16" /></button>
                    </Acciones>
                </template>
            </TablaApp>
        </section>
    </div>

    <!-- ===== Detalle ===== -->
    <Modal v-model="modalVer" :titulo="viendo?.razon_social ?? ''" :sub="viendo ? `${viendo.rfc} · ${viendo.persona}` : ''" :icono="BookUser" ancho="lg">
        <div v-if="viendo" class="det">
            <section class="caja">
                <h4>Datos generales</h4>
                <dl>
                    <dt>RFC</dt><dd class="mono">{{ viendo.rfc }}</dd>
                    <dt>Razón social</dt><dd>{{ viendo.razon_social }}</dd>
                    <dt>Nombre comercial</dt><dd>{{ viendo.nombre_comercial }}</dd>
                    <dt>Régimen fiscal</dt><dd>{{ viendo.regimen_nombre }}</dd>
                    <dt>Uso CFDI</dt><dd>{{ viendo.uso_nombre }}</dd>
                    <template v-if="viendo.residencia_nombre"><dt>Residencia fiscal</dt><dd>{{ viendo.residencia_nombre }}</dd><dt>Registro tributario</dt><dd class="mono">{{ viendo.num_reg_id_trib }}</dd></template>
                    <dt>Teléfono</dt><dd>{{ tel(viendo) ?? '—' }}</dd>
                    <dt>Celular</dt><dd>{{ viendo.celular ? telefono(viendo.celular) : '—' }}</dd>
                    <dt>Correo</dt><dd>{{ viendo.correo ?? '—' }}</dd>
                    <dt>Correo alterno</dt><dd>{{ viendo.correo_alterno ?? '—' }}</dd>
                </dl>
            </section>
            <section class="caja">
                <h4><MapPin :size="14" /> Domicilio</h4>
                <p>{{ viendo.domicilio ?? 'Sin domicilio capturado.' }}</p>
                <p v-if="viendo.localidad" class="muted">Localidad: {{ viendo.localidad }}</p>
                <p v-if="viendo.referencia" class="muted">Referencia: {{ viendo.referencia }}</p>
                <h4 style="margin-top: 14px"><History :size="14" /> Trazabilidad</h4>
                <p class="muted">Registrado por {{ viendo.creado_por ?? '—' }} el {{ viendo.creado }}</p>
                <p class="muted">Última modificación: {{ viendo.modificado_por ?? '—' }}, {{ viendo.modificado }}</p>
            </section>
        </div>
        <template #pie>
            <Button severity="secondary" text @click="modalTraza = true"><History :size="15" /> Historial</Button>
            <span style="flex: 1" />
            <Button v-if="viendo" @click="editar(viendo)"><Pencil :size="15" /> Editar</Button>
        </template>
    </Modal>

    <TrazaModal v-model="modalTraza" :sub="viendo?.razon_social" :url="viendo ? `/clientes/${viendo.id}` : null" :registro="viendo" />
</template>

<style scoped>
.btn-nuevo { display: inline-flex; gap: 7px; padding-inline: 16px; }
.corta { display: block; max-width: 150px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.rfc { display: flex; flex-direction: column; gap: 1px; }
.rfc small { font-size: 11px; font-weight: 600; display: inline-flex; align-items: center; gap: 4px; }
.contacto { display: flex; flex-direction: column; gap: 2px; font-size: 12.5px; min-width: 0; }
.contacto span { display: inline-flex; align-items: center; gap: 5px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.muted { color: var(--ink-3); }
.det { display: grid; grid-template-columns: 1.3fr 1fr; gap: 14px; }
.caja { border: 1px solid var(--line); border-radius: 14px; padding: 14px; }
.caja h4 { margin: 0 0 10px; font-size: 13.5px; display: flex; align-items: center; gap: 6px; color: #2a1f7a; }
.caja p { margin: 0 0 4px; font-size: 13px; }
dl { display: grid; grid-template-columns: 140px minmax(0, 1fr); gap: 7px 10px; margin: 0; font-size: 13px; }
dt { color: var(--ink-3); }
dd { margin: 0; word-break: break-word; }
@media (max-width: 860px) { .det { grid-template-columns: 1fr; } }
</style>
