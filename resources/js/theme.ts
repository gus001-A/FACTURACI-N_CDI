import { definePreset } from '@primeuix/themes';
import Aura from '@primeuix/themes/aura';

/** Paleta inspirada en la plantilla «Discovery»: negro tinta, blancos limpios y acento violeta con degradado azul → fucsia. */
export const palette = { ink: '#0a0a0b', violeta: '#6d5dfc', azul: '#2563eb', fucsia: '#c026d3', teal: '#0d9488' };

export const SifacPreset = definePreset(Aura, {
    semantic: {
        // Botones principales en negro, como «Get Pro» de la plantilla
        primary: {
            50: '#f6f6f7', 100: '#ececef', 200: '#d9d9de', 300: '#b4b4bd', 400: '#7c7c88', 500: '#18181b',
            600: '#2a2a30', 700: '#18181b', 800: '#111113', 900: '#0a0a0b', 950: '#050506',
        },
        focusRing: { width: '2px', style: 'solid', color: '#6d5dfc', offset: '2px' },
        formField: { borderRadius: '10px' },
        colorScheme: {
            light: {
                surface: { 0: '#ffffff', 50: '#fafafa', 100: '#f4f4f5', 200: '#ececf0', 300: '#dcdce2', 400: '#a1a1aa', 500: '#71717a', 600: '#52525b', 700: '#3f3f46', 800: '#27272a', 900: '#18181b', 950: '#09090b' },
                formField: { focusBorderColor: '#6d5dfc', hoverBorderColor: '#c4c4cc' },
                highlight: { background: '#f1efff', focusBackground: '#e7e3ff', color: '#3b2fc9', focusColor: '#3b2fc9' },
            },
        },
    },
    components: {
        datatable: { headerCell: { padding: '10px 14px' }, bodyCell: { padding: '9px 14px' }, footerCell: { padding: '7px 8px' } },
        dialog: { root: { borderRadius: '20px' } },
        button: { root: { borderRadius: '999px' } },
        toggleswitch: { colorScheme: { light: { root: { checkedBackground: '#6d5dfc', checkedHoverBackground: '#5b4bf0' } } } },
        checkbox: { colorScheme: { light: { root: { checkedBackground: '#6d5dfc', checkedBorderColor: '#6d5dfc', checkedHoverBackground: '#5b4bf0', checkedHoverBorderColor: '#5b4bf0' } } } },
    },
});

export const es = {
    startsWith: 'Empieza con', contains: 'Contiene', notContains: 'No contiene', endsWith: 'Termina con', equals: 'Igual', notEquals: 'Distinto',
    noFilter: 'Sin filtro', lt: 'Menor que', lte: 'Menor o igual', gt: 'Mayor que', gte: 'Mayor o igual', dateIs: 'Fecha es', dateIsNot: 'Fecha no es',
    dateBefore: 'Antes de', dateAfter: 'Después de', clear: 'Limpiar', apply: 'Aplicar', matchAll: 'Todos', matchAny: 'Cualquiera',
    addRule: 'Agregar regla', removeRule: 'Quitar regla', accept: 'Sí', reject: 'No', choose: 'Elegir', upload: 'Subir', cancel: 'Cancelar',
    completed: 'Completado', pending: 'Pendiente', fileSizeTypes: ['B', 'KB', 'MB', 'GB', 'TB', 'PB', 'EB', 'ZB', 'YB'],
    dayNames: ['domingo', 'lunes', 'martes', 'miércoles', 'jueves', 'viernes', 'sábado'],
    dayNamesShort: ['dom', 'lun', 'mar', 'mié', 'jue', 'vie', 'sáb'], dayNamesMin: ['D', 'L', 'M', 'M', 'J', 'V', 'S'],
    monthNames: ['enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre'],
    monthNamesShort: ['ene', 'feb', 'mar', 'abr', 'may', 'jun', 'jul', 'ago', 'sep', 'oct', 'nov', 'dic'],
    chooseYear: 'Elegir año', chooseMonth: 'Elegir mes', chooseDate: 'Elegir fecha', prevDecade: 'Década anterior', nextDecade: 'Década siguiente',
    prevYear: 'Año anterior', nextYear: 'Año siguiente', prevMonth: 'Mes anterior', nextMonth: 'Mes siguiente', prevHour: 'Hora anterior', nextHour: 'Hora siguiente',
    prevMinute: 'Minuto anterior', nextMinute: 'Minuto siguiente', prevSecond: 'Segundo anterior', nextSecond: 'Segundo siguiente', am: 'am', pm: 'pm',
    today: 'Hoy', now: 'Ahora', weekHeader: 'Sem', firstDayOfWeek: 1, showMonthAfterYear: false, dateFormat: 'dd/mm/yy', weak: 'Débil', medium: 'Media',
    strong: 'Fuerte', passwordPrompt: 'Escribe una contraseña', emptyFilterMessage: 'Sin resultados', searchMessage: '{0} resultados',
    selectionMessage: '{0} seleccionados', emptySelectionMessage: 'Nada seleccionado', emptySearchMessage: 'Sin resultados', emptyMessage: 'Sin opciones',
    aria: { trueLabel: 'Sí', falseLabel: 'No', nullLabel: 'Sin seleccionar', pageLabel: 'Página {page}', firstPageLabel: 'Primera página', lastPageLabel: 'Última página', nextPageLabel: 'Siguiente', previousPageLabel: 'Anterior', rowsPerPageLabel: 'Registros por página', close: 'Cerrar' },
};
