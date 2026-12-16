import { ref, watch } from 'vue';
import { getJson } from './utils';

interface RespuestaCp { catalogo: boolean; encontrado: boolean; municipio: string | null; estado: string | null; ciudad: string | null; colonias: { nombre: string; tipo: string | null }[] }
type Domicilio = { codigo_postal: string; colonia: string; municipio: string; estado: string | null; localidad?: string };

/**
 * Autocompleta municipio, estado y la lista de colonias a partir del código postal (catálogo SEPOMEX).
 * Al abrir un registro guardado no se pisa la colonia capturada; solo cuando la persona escribe otro código.
 */
export function useCodigoPostal(form: Domicilio, activo: () => boolean = () => true) {
    const colonias = ref<string[]>([]);
    const estadoCp = ref<'' | 'buscando' | 'ok' | 'no' | 'sin-catalogo' | 'error'>('');
    const resumen = ref('');
    let escrito = false;
    let pedido = 0;

    /** Llamar en el @input del campo: el cambio lo hizo la persona. */
    const alEscribir = () => (escrito = true);

    watch(() => form.codigo_postal, async (cp) => {
        colonias.value = [];
        resumen.value = '';
        if (!activo() || !/^\d{5}$/.test(cp ?? '')) {
            estadoCp.value = '';
            return;
        }
        const mio = ++pedido;
        estadoCp.value = 'buscando';
        try {
            const r = await getJson<RespuestaCp>(`/cp/${cp}`);
            if (mio !== pedido) return;
            if (!r.catalogo) return void (estadoCp.value = 'sin-catalogo');
            if (!r.encontrado) return void (estadoCp.value = 'no');
            colonias.value = r.colonias.map((c) => c.nombre);
            form.municipio = r.municipio ?? form.municipio;
            form.estado = r.estado ?? form.estado;
            if ('localidad' in form && (escrito || !form.localidad)) form.localidad = r.ciudad ?? r.municipio ?? form.localidad;
            if (colonias.value.length === 1) form.colonia = colonias.value[0];
            else if (escrito && !colonias.value.includes(form.colonia)) form.colonia = '';
            resumen.value = `${r.municipio}, ${r.estado} · ${colonias.value.length} colonia${colonias.value.length === 1 ? '' : 's'}`;
            estadoCp.value = 'ok';
        } catch {
            if (mio === pedido) estadoCp.value = 'error';
        } finally {
            escrito = false;
        }
    }, { immediate: true });

    const mensajes: Record<string, string> = {
        buscando: 'Buscando código postal…',
        no: 'No encontramos ese código postal; captura los datos a mano.',
        'sin-catalogo': 'El catálogo de códigos postales aún no está cargado; captura los datos a mano.',
        error: 'No se pudo consultar el código postal.',
    };
    const mensaje = () => (estadoCp.value === 'ok' ? resumen.value : mensajes[estadoCp.value] ?? '');

    return { colonias, estadoCp, mensaje, alEscribir };
}
