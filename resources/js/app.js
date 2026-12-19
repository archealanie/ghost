import { createApp } from 'vue';
import { createPinia } from 'pinia';
import { configureEcho } from '@laravel/echo-vue';
import App from './App.vue';
import router from './router';
import { installNav } from './lib/nav';

configureEcho({
    broadcaster: 'reverb',
    key: import.meta.env.VITE_REVERB_APP_KEY,
    wsHost: import.meta.env.VITE_REVERB_HOST,
    wsPort: import.meta.env.VITE_REVERB_PORT ?? 8081,
    wssPort: import.meta.env.VITE_REVERB_PORT ?? 443,
    forceTLS: (import.meta.env.VITE_REVERB_SCHEME ?? 'http') === 'https',
    enabledTransports: ['ws', 'wss'],
});

installNav(router);
createApp(App).use(createPinia()).use(router).mount('#app');
