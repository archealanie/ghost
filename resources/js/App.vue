<script setup>
import { onMounted } from 'vue';
import AppSidebar from './components/AppSidebar.vue';
import ApprovalPopup from './components/ApprovalPopup.vue';
import LiveFullscreen from './components/LiveFullscreen.vue';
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
        <!-- min-width: 0 keeps long titles (Running now) from widening the sidebar; they truncate instead. -->
        <div style="flex: 0 0 232px; max-width: 100%; min-width: 0; display: flex; flex-direction: column">
            <AppSidebar />
        </div>
        <RouterView />
        <ApprovalPopup />
        <LiveFullscreen />
    </div>
</template>
