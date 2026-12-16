import '../css/app.css';

import { createApp, h, type DefineComponent } from 'vue';
import { createInertiaApp, router } from '@inertiajs/vue3';
import PrimeVue from 'primevue/config';
import ToastService from 'primevue/toastservice';
import Tooltip from 'primevue/tooltip';
import { instalarBase } from './base';
import AppLayout from './Layouts/AppLayout.vue';
import { SifacPreset, es, palette } from './theme';

// Si el sistema está publicado en una carpeta del dominio, las rutas fijas reciben su prefijo
instalarBase(router);

const pages = import.meta.glob<DefineComponent>('./Pages/**/*.vue');

createInertiaApp({
    title: (title) => (title ? `${title} · SIFAC` : 'SIFAC · Sistema de Facturación'),
    resolve: async (name) => {
        const page = await pages[`./Pages/${name}.vue`]();
        const component = page.default;
        if (component.layout === undefined && !name.startsWith('Auth/')) component.layout = AppLayout;
        return component;
    },
    setup({ el, App, props, plugin }) {
        createApp({ render: () => h(App, props) })
            .use(plugin)
            .use(PrimeVue, { theme: { preset: SifacPreset, options: { darkModeSelector: false, cssLayer: false } }, locale: es, ripple: false })
            .use(ToastService)
            .directive('tooltip', Tooltip)
            .mount(el!);
    },
    progress: { color: palette.violeta, showSpinner: false },
});
