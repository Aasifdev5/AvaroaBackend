import './bootstrap';
import { init } from './echo';
import { createApp, h } from 'vue';
import { createInertiaApp } from '@inertiajs/vue3';
import { resolvePageComponent } from 'laravel-vite-plugin/inertia-helpers';
import '../css/app.css';

init();
console.log('APP JS LOADED');

createInertiaApp({
    title: (title) => (title ? `${title} - AVAROA` : 'AVAROA'),
    resolve: (name) =>
        resolvePageComponent(`./Pages/${name}.vue`, import.meta.glob('./Pages/**/*.vue')),
    setup({ el, App, props, plugin }) {
        const vueApp = createApp({ render: () => h(App, props) });
        vueApp.use(plugin);
        vueApp.mount(el);
    },
    progress: {
        color: '#6366f1',
        showSpinner: true,
    },
});
