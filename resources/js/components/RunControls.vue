<script setup>
import { computed, ref } from 'vue';
import { useDashboardStore } from '../stores/dashboard';
import StopButton from './StopButton.vue';

const store = useDashboardStore();
const switching = ref(false);
const engine = ref('auto');
const error = ref('');
const busy = ref(false);

const req = computed(() => store.currentRequest);
const active = computed(() => store.isBusy);
const pinned = computed(() => req.value?.overrides?.engine ?? null);
const engines = computed(() => store.engineList.filter((e) => e.enabled));

async function run(action, payload = {}) {
    error.value = '';
    busy.value = true;
    try {
        await store.control(action, payload);
    } catch (e) {
        error.value = e.message;
    } finally {
        busy.value = false;
    }
}

async function doSwitch() {
    await run('switch', { engine: engine.value, restart: true });
    switching.value = false;
}
</script>

<template>
    <section class="card" aria-label="Run controls" style="padding: 16px; display: flex; flex-direction: column; gap: 12px">
        <div class="lbl">Controls</div>
        <div style="display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 8px">
            <button class="btn" type="button" :disabled="!active || busy" @click="store.togglePause()">{{ store.paused ? 'Resume' : 'Pause' }}</button>
            <StopButton @error="(e) => (error = e.message)" />
        </div>
        <button v-if="!switching" class="btn" type="button" :disabled="!active" style="width: 100%" @click="switching = true; engine = pinned ?? 'auto'">
            Switch engine mid-run…<span v-if="pinned" class="chip" style="margin-left: 4px">pinned: {{ pinned }}</span>
        </button>
        <div v-else style="display: flex; gap: 8px; flex-wrap: wrap">
            <label for="switch-engine" class="sr-only">Engine</label>
            <select id="switch-engine" v-model="engine" style="flex: 1 1 140px">
                <option value="auto">Auto (router decides)</option>
                <option v-for="e in engines" :key="e.key" :value="e.key">{{ e.label }}</option>
            </select>
            <button class="btn btn-p" type="button" :disabled="busy" @click="doSwitch">Switch</button>
            <button class="btn" type="button" @click="switching = false">Cancel</button>
        </div>
        <p v-if="error" style="margin: 0; color: var(--red); font-size: 12px">{{ error }}</p>
        <p style="margin: 0; font-size: 12px; color: var(--muted)">
            Pause takes effect after the current step. Stop sends Ctrl+C to the agent and everything it started, then SIGTERM and SIGKILL if needed; nothing else starts and files stay as they are on disk. Switching restarts the current step on the new engine.
        </p>
    </section>
</template>
