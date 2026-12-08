import '../css/app.css';
import './bootstrap';
import './swalInDialog';

import { createInertiaApp } from '@inertiajs/vue3';
import { resolvePageComponent } from 'laravel-vite-plugin/inertia-helpers';
import { createApp, h } from 'vue';
import { ZiggyVue } from '../../vendor/tightenco/ziggy';

const appName = 'Pick a Winner';

createInertiaApp({
    // title: (title) => `${title} - ${appName}`,
    title: (title) => `${appName}`,
    resolve: (name) =>
        resolvePageComponent(
            `./Pages/${name}.vue`,
            import.meta.glob('./Pages/**/*.vue'),
        ),
    setup({ el, App, props, plugin }) {
        const app = createApp({ render: () => h(App, props) });
        
        // Add global error handler for session expiration
        app.config.errorHandler = (error) => {
            if (error.response && error.response.status === 419) {
                window.location.href = '/login';
            }
        };
        
        return app
            .use(plugin)
            .use(ZiggyVue)
            .mount(el);
    },
    progress: {
        color: '#4B5563',
    },
});
