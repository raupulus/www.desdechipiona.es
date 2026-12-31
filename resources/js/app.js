import './bootstrap';
import Alpine from 'alpinejs';
import { initProseLightbox } from './prose-lightbox';

window.Alpine = Alpine;
Alpine.start();

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', initProseLightbox, { once: true });
} else {
    initProseLightbox();
}

// Vue 3: importación dinámica condicional para optimizar el peso del bundle inicial ([PERF-02])
const vueRoot = document.getElementById('vue-app');
if (vueRoot) {
    Promise.all([
        import('vue'),
        Promise.all(
            Object.entries(import.meta.glob('./components/**/*.vue')).map(([path, loader]) =>
                loader().then((component) => ({
                    name: path.split('/').pop().replace('.vue', ''),
                    component: component.default,
                }))
            )
        ),
    ]).then(([{ createApp }, components]) => {
        const vueApp = createApp({});
        components.forEach(({ name, component }) => {
            vueApp.component(name, component);
        });
        vueApp.mount('#vue-app');
    });
}
