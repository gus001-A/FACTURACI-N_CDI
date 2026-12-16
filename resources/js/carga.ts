/**
 * Carga de archivos con modal y barra de progreso.
 * subir() envía un FormData con XMLHttpRequest para conocer el avance real de la subida,
 * muestra «Procesando…» mientras el servidor lee el archivo y regresa la respuesta como fetch (ok, status, json).
 */
import { reactive } from 'vue';

export type FaseCarga = 'subiendo' | 'procesando' | 'listo' | 'error';
export const cargaEstado = reactive({
    visible: false, titulo: '', archivos: [] as { nombre: string; peso: number }[], fase: 'subiendo' as FaseCarga, avance: 0, mensaje: '', paso: '',
    cancelar: null as null | (() => void),
});

const xsrf = () => decodeURIComponent(document.cookie.match(/XSRF-TOKEN=([^;]+)/)?.[1] ?? '');
let cierre: ReturnType<typeof setTimeout> | undefined;

/** Abre el modal con los archivos que se van a subir (también lo usan las subidas por Inertia). */
export function iniciarCarga(titulo: string, archivos: File[], cancelar: (() => void) | null = null) {
    clearTimeout(cierre);
    Object.assign(cargaEstado, { visible: true, titulo, archivos: archivos.map((f) => ({ nombre: f.name, peso: f.size })), fase: 'subiendo', avance: 0, mensaje: '', paso: 'Subiendo archivo…', cancelar });
}
export function avanceCarga(porcentaje: number) {
    cargaEstado.avance = Math.max(cargaEstado.avance, Math.min(100, Math.round(porcentaje)));
    if (cargaEstado.avance >= 100 && cargaEstado.fase === 'subiendo') Object.assign(cargaEstado, { fase: 'procesando', paso: 'Leyendo y validando la información…' });
}
/** Termina con éxito: muestra la palomita y cierra solo. */
export function terminarCarga(mensaje = 'Archivo leído correctamente') {
    Object.assign(cargaEstado, { fase: 'listo', avance: 100, mensaje, paso: '', cancelar: null });
    cierre = setTimeout(() => (cargaEstado.visible = false), 900);
}
/** Termina con error: el modal se queda abierto con la explicación hasta que el usuario lo cierre. */
export function fallarCarga(mensaje: string) {
    Object.assign(cargaEstado, { fase: 'error', mensaje, paso: '', cancelar: null });
}
export function cerrarCarga() {
    clearTimeout(cierre);
    cargaEstado.visible = false;
}

export interface Respuesta<T = any> { ok: boolean; status: number; json: T }

/**
 * Sube archivos mostrando el modal. Si el servidor responde con error de validación, el modal lo explica;
 * la página recibe igualmente la respuesta para mostrar el error en su lugar.
 */
export function subir<T = any>(url: string, datos: FormData, o: { titulo?: string; exito?: string | false } = {}): Promise<Respuesta<T>> {
    const archivos = [...datos.values()].filter((v): v is File => v instanceof File);
    return new Promise((resolver) => {
        const x = new XMLHttpRequest();
        iniciarCarga(o.titulo ?? (archivos.length > 1 ? `Cargando ${archivos.length} archivos` : 'Cargando archivo'), archivos, () => x.abort());
        x.open('POST', url);
        x.withCredentials = true;
        x.setRequestHeader('Accept', 'application/json');
        x.setRequestHeader('X-Requested-With', 'XMLHttpRequest');
        x.setRequestHeader('X-XSRF-TOKEN', xsrf());
        x.upload.onprogress = (e) => e.lengthComputable && avanceCarga((e.loaded / e.total) * 100);
        x.upload.onload = () => avanceCarga(100);
        x.onload = () => {
            let json: any = {};
            try { json = JSON.parse(x.responseText || '{}'); } catch { /* respuesta no JSON */ }
            const ok = x.status >= 200 && x.status < 300;
            if (ok) {
                if (o.exito === false) cerrarCarga();
                else terminarCarga(o.exito ?? 'Archivo leído correctamente');
            } else {
                fallarCarga((Object.values(json.errors ?? {}).flat()[0] as string) ?? json.message ?? (x.status === 413 ? 'El archivo es demasiado grande para el servidor.' : `El servidor respondió con error ${x.status}.`));
            }
            resolver({ ok, status: x.status, json });
        };
        x.onerror = () => {
            fallarCarga('No se pudo enviar el archivo. Revisa tu conexión e inténtalo de nuevo.');
            resolver({ ok: false, status: 0, json: { message: 'No se pudo enviar el archivo. Revisa tu conexión e inténtalo de nuevo.' } as T });
        };
        x.onabort = () => {
            cerrarCarga();
            resolver({ ok: false, status: 0, json: { message: 'Carga cancelada.', cancelada: true } as T });
        };
        x.send(datos);
    });
}
