<script setup>
import { ref } from 'vue';
import { useRouter } from 'vue-router';
import { useDashboardStore } from '../stores/dashboard';
import FolderPicker from './FolderPicker.vue';

defineProps({ compact: { type: Boolean, default: false } });
const emit = defineEmits(['done', 'cancel']);

const store = useDashboardStore();
const router = useRouter();
const path = ref('');
const scan = ref(null);
const busy = ref(false);
const error = ref('');
const gitInit = ref(true);
const index = ref(true);
const picking = ref(false);

function picked(folder) {
    picking.value = false;
    path.value = folder;
    doScan();
}

async function doScan() {
    error.value = '';
    busy.value = true;
    try {
        scan.value = await store.scan(path.value.trim());
    } catch (e) {
        error.value = e.message;
        scan.value = null;
    } finally {
        busy.value = false;
    }
}

async function onboard() {
    busy.value = true;
    error.value = '';
    try {
        const created = await store.onboard(path.value.trim(), null, 'claude', scan.value?.trust_required ?? false, gitInit.value && !scan.value?.stack?.includes('git'), index.value);
        emit('done', created);
        if (router.currentRoute.value.path !== '/') router.push('/');
    } catch (e) {
        error.value = e.message;
    } finally {
        busy.value = false;
    }
}
</script>

<template>
    <section class="card" aria-label="Onboard a folder" style="padding: 20px; display: flex; flex-direction: column; gap: 16px; border-color: var(--accent)">
        <div>
            <h2 style="margin: 0; font-size: 16px">Onboard a local folder</h2>
            <p style="margin: 4px 0 0; color: var(--muted); font-size: 13px">
                New or existing project. The folder is bind-mounted into the worker container at the same path (inside <span class="mono">GHOST_PROJECTS_ROOT</span>).
            </p>
        </div>
        <form style="display: flex; gap: 8px; flex-wrap: wrap" @submit.prevent="doScan">
            <label for="onboard-path" class="sr-only">Folder path</label>
            <input id="onboard-path" v-model="path" class="mono" placeholder="/home/you/projects/my-app" style="flex: 1 1 320px" />
            <button class="btn" type="button" :disabled="busy" @click="picking = true">Browse…</button>
            <button class="btn btn-p" type="submit" :disabled="busy || !path.trim()">Scan folder</button>
        </form>
        <p v-if="error" style="margin: 0; color: var(--red); font-size: 13px">{{ error }}</p>
        <template v-if="scan">
            <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(240px, 1fr)); gap: 8px">
                <div v-for="d in scan.detected" :key="d.title" style="display: flex; gap: 10px; align-items: flex-start; padding: 10px 12px; background: var(--panel2); border-radius: 8px">
                    <span class="dot" :style="{ background: `var(--${d.tone})`, marginTop: '6px' }" />
                    <div>
                        <div style="font-weight: 500">{{ d.title }}</div>
                        <div class="mono" style="font-size: 12px; color: var(--muted)">{{ d.detail }}</div>
                    </div>
                </div>
            </div>
            <div v-if="scan.trust_required" class="card" style="padding: 10px 12px; border-color: var(--amber); background: color-mix(in srgb, var(--amber) 10%, var(--panel)); font-size: 13px">
                This folder ships Claude Code settings that run automatically in headless mode:
                <span class="mono">{{ scan.trust_files.join(', ') }}</span>. Onboarding confirms you trust them.
            </div>
            <div style="display: flex; gap: 18px; flex-wrap: wrap; font-size: 13px">
                <label v-if="!scan.stack.includes('git')" style="display: flex; gap: 8px; align-items: center; cursor: pointer">
                    <input v-model="gitInit" type="checkbox" style="width: 18px; height: 18px; padding: 0" />Run <span class="mono">git init</span> now (only this once: Ghost never commits, branches or pushes)
                </label>
                <label v-if="scan.kind === 'brownfield'" style="display: flex; gap: 8px; align-items: center; cursor: pointer">
                    <input v-model="index" type="checkbox" style="width: 18px; height: 18px; padding: 0" />Index the codebase now (Architect writes project-context, architecture, standards; you check them)
                </label>
            </div>
            <div style="display: flex; gap: 8px; justify-content: flex-end; flex-wrap: wrap">
                <button class="btn" type="button" @click="scan = null; emit('cancel')">Cancel</button>
                <button class="btn btn-p" type="button" :disabled="busy" @click="onboard">
                    {{ scan.trust_required ? 'Trust folder, onboard and create .aiw/' : 'Onboard and create .aiw/' }}
                </button>
            </div>
        </template>
        <FolderPicker v-if="picking" :start="path.trim()" @pick="picked" @close="picking = false" />
    </section>
</template>
