<script setup>
import { onMounted } from 'vue';
import AppSidebar from './components/AppSidebar.vue';
import { useDashboardStore } from './stores/dashboard';
import { useTheme } from './composables/useTheme';

const store = useDashboardStore();
const { rootClass } = useTheme();

onMounted(async () => {
    await Promise.all([store.loadMeta(), store.loadProjects()]);
    await store.load();
});
</script>

<template>
    <div :class="rootClass" style="min-height: 100vh; display: flex; flex-wrap: wrap">
        <div style="flex: 0 0 232px; max-width: 100%; display: flex; flex-direction: column">
            <AppSidebar />
        </div>
        <RouterView />
    </div>
</template>
