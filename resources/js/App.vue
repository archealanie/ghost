<script setup>
import { onMounted } from 'vue';
import AppSidebar from './components/AppSidebar.vue';
import { useDashboardStore } from './stores/dashboard';

const store = useDashboardStore();

onMounted(async () => {
    await store.loadProjects();
    await store.load();
});
</script>

<template>
    <div class="flex h-full min-h-screen">
        <AppSidebar />
        <main class="min-w-0 flex-1 overflow-y-auto p-6">
            <RouterView />
        </main>
    </div>
</template>
