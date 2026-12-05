import '../css/app.css';

import { createApp, h, type DefineComponent } from 'vue';
import { createInertiaApp } from '@inertiajs/vue3';
import { resolvePageComponent } from 'laravel-vite-plugin/inertia-helpers';
import AppLayout from '@/layouts/AppLayout.vue';
import AuthLayout from '@/layouts/AuthLayout.vue';
import ErrorLayout from '@/layouts/ErrorLayout.vue';
import KioskLayout from '@/layouts/KioskLayout.vue';
import MarketingLayout from '@/layouts/MarketingLayout.vue';
import PrintLayout from '@/layouts/PrintLayout.vue';
import PublicOrderLayout from '@/layouts/PublicOrderLayout.vue';

const appName = import.meta.env.VITE_APP_NAME || 'Resto Manager';

void createInertiaApp({
    title: (title) => (title ? `${title} — ${appName}` : appName),
    resolve: (name) =>
        resolvePageComponent(
            `./pages/${name}.vue`,
            import.meta.glob<DefineComponent>('./pages/**/*.vue'),
        ),
    layout: (name) => {
        if (name.startsWith('Print/')) {
            return PrintLayout;
        }

        if (name.startsWith('Public/Kiosk')) {
            return KioskLayout;
        }

        if (name.startsWith('Public/Order')) {
            return PublicOrderLayout;
        }

        if (name.startsWith('Public/')) {
            return MarketingLayout;
        }

        if (name.startsWith('Auth/')) {
            return AuthLayout;
        }

        if (name.startsWith('Errors/')) {
            return ErrorLayout;
        }

        return AppLayout;
    },
    setup({ el, App, props, plugin }) {
        createApp({ render: () => h(App, props) })
            .use(plugin)
            .mount(el);
    },
    progress: {
        color: '#16b364',
        showSpinner: false,
    },
});

if (import.meta.env.PROD && 'serviceWorker' in navigator) {
    window.addEventListener('load', () => {
        void navigator.serviceWorker.register('/sw.js').catch(() => {
            /* Le mode hors ligne reste indisponible si l'enregistrement échoue. */
        });
    });
}
