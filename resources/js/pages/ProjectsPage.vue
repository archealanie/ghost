<script setup>
import { ref } from 'vue';
import { storeToRefs } from 'pinia';
import { useRouter } from 'vue-router';
import { useDashboardStore } from '../stores/dashboard';

const store = useDashboardStore();
const { projects, engines } = storeToRefs(store);
const router = useRouter();

const form = ref({ path: '', name: '', engine: 'claude' });
const busy = ref(false);
const error = ref('');

async function onboard() {
    busy.value = true;
    error.value = '';
    try {
        await store.onboard(form.value.path.trim(), form.value.name.trim(), form.value.engine);
        router.push('/');
    } catch (e) {
        error.value = e.message;
    } finally {
        busy.value = false;
    }
}

async function open(id) {
    await store.selectProject(id);
    router.push('/');
}
</script>

<template>
    <div class="max-w-3xl space-y-6">
        <h1 class="text-2xl font-semibold text-white">Projects</h1>

        <form class="space-y-3 rounded-xl border border-slate-800 bg-slate-900/60 p-5" @submit.prevent="onboard">
            <h2 class="font-semibold text-white">Onboard a folder</h2>
            <p class="text-sm text-slate-400">
                Use the folder's path as Ghost's containers see it (inside <code class="text-slate-300">GHOST_PROJECTS_ROOT</code>). Ghost creates a
                <code class="text-slate-300">.aiw/</code> memory folder there and never overwrites existing files.
            </p>
            <input v-model="form.path" required class="w-full rounded-lg border border-slate-700 bg-slate-950 px-3 py-2 font-mono text-sm" placeholder="/home/you/projects/my-app" />
            <div class="flex gap-3">
                <input v-model="form.name" class="flex-1 rounded-lg border border-slate-700 bg-slate-950 px-3 py-2 text-sm" placeholder="Name (defaults to folder name)" />
                <select v-model="form.engine" class="rounded-lg border border-slate-700 bg-slate-950 px-3 py-2 text-sm">
                    <option v-for="(label, key) in engines" :key="key" :value="key">{{ label }}</option>
                </select>
                <button :disabled="busy" class="rounded-lg bg-indigo-500 px-4 py-2 text-sm font-medium text-white disabled:opacity-40">Onboard</button>
            </div>
            <p v-if="error" class="text-sm text-rose-400">{{ error }}</p>
        </form>

        <ul class="divide-y divide-slate-800 rounded-xl border border-slate-800">
            <li v-for="p in projects" :key="p.id" class="flex items-center justify-between px-5 py-3">
                <div>
                    <div class="font-medium text-white">{{ p.name }}</div>
                    <div class="font-mono text-xs text-slate-500">{{ p.path }}</div>
                    <div class="mt-1 flex gap-1">
                        <span v-for="s in p.stack" :key="s" class="rounded bg-slate-800 px-1.5 text-[11px] text-slate-400">{{ s }}</span>
                    </div>
                </div>
                <button class="rounded-lg border border-slate-700 px-3 py-1.5 text-sm hover:bg-slate-800" @click="open(p.id)">Open</button>
            </li>
            <li v-if="!projects.length" class="px-5 py-4 text-sm text-slate-500">No projects yet.</li>
        </ul>
    </div>
</template>
