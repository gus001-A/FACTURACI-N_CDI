/** Apoyo de las pantallas de Facturar (mismo cálculo que App\Support\CalculoCfdi). */
export const r2 = (n: number) => Math.round((n + Number.EPSILON) * 100) / 100;

/** Base sin IVA (cantidad 1) cuyo IVA redondeado da exactamente el total capturado; p. ej. 500 con IVA 16 % → 431.04. */
export function baseDesdeTotal(total: number, tasa: number): number {
    const base = r2(total / (1 + tasa));
    for (const d of [0, 0.01, -0.01, 0.02, -0.02]) {
        const b = r2(base + d);
        if (Math.abs(b + r2(b * tasa) - total) < 0.001) return b;
    }
    return base;
}

export const dinero = (n: number) => (n ?? 0).toLocaleString('es-MX', { style: 'currency', currency: 'MXN' });

export const hoy = () => new Date(Date.now() - new Date().getTimezoneOffset() * 60000).toISOString().slice(0, 10);

/** Descarga un CSV (con BOM para que Excel respete los acentos). */
export function descargarCsv(nombre: string, filas: (string | number | null)[][]) {
    const txt = filas.map((f) => f.map((v) => `"${String(v ?? '').replace(/"/g, '""')}"`).join(',')).join('\r\n');
    const a = document.createElement('a');
    a.href = URL.createObjectURL(new Blob(['﻿' + txt], { type: 'text/csv;charset=utf-8' }));
    a.download = nombre;
    a.click();
    setTimeout(() => URL.revokeObjectURL(a.href), 1000);
}
