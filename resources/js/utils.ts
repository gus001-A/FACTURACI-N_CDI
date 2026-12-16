/** "2026-11-09" → "09/11/2026"; "2026-11-09 08:02" → "09/11/2026 08:02" */
export function fecha(s?: string | null): string {
    if (!s) return '';
    const [y, m, d] = s.slice(0, 10).split('-');
    return `${d}/${m}/${y}${s.length > 10 ? ' ' + s.slice(11, 16) : ''}`;
}

export const iniciales = (n?: string | null) =>
    (n || '?').split(' ').filter(Boolean).slice(0, 2).map((x) => x[0]).join('').toUpperCase();

/** Texto comparable: sin acentos, minúsculas y espacios simples. */
export const normal = (t: any) => String(t ?? '').normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase().replace(/\s+/g, ' ').trim();

export const telefono = (t?: string | null) => (t && t.length === 10 ? `${t.slice(0, 3)} ${t.slice(3, 6)} ${t.slice(6)}` : t || '');

/** Hace cuánto: "hace 5 min", "hace 2 h", "hace 3 días". */
export function hace(s?: string | null): string {
    if (!s) return 'Nunca';
    const t = new Date(s.replace(' ', 'T')).getTime();
    const min = Math.round((Date.now() - t) / 60000);
    if (min < 1) return 'Justo ahora';
    if (min < 60) return `hace ${min} min`;
    const h = Math.round(min / 60);
    if (h < 24) return `hace ${h} h`;
    const d = Math.round(h / 24);
    return d < 30 ? `hace ${d} día${d === 1 ? '' : 's'}` : fecha(s);
}

/** Color estable de avatar a partir del nombre. */
const TONOS_AVATAR = ['#6d5dfc', '#2563eb', '#c026d3', '#0d9488', '#ea580c', '#0891b2', '#7c3aed', '#db2777'];
export const colorDe = (n?: string | null) => TONOS_AVATAR[[...(n || '?')].reduce((a, c) => a + c.charCodeAt(0), 0) % TONOS_AVATAR.length];

export async function getJson<T = any>(url: string): Promise<T> {
    const r = await fetch(url, { headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'same-origin' });
    if (!r.ok) throw new Error(`Error ${r.status}`);
    return r.json();
}
