<script setup>
import { ref } from 'vue';
import { storeToRefs } from 'pinia';
import { useRouter } from 'vue-router';
import { useDashboardStore } from '../stores/dashboard';

const props = defineProps({ id: { type: String, default: 'ask' } });

const store = useDashboardStore();
const { projects, projectId, isBusy } = storeToRefs(store);
const router = useRouter();

const ask = ref('');
const type = ref('auto');
const busy = ref(false);
const error = ref('');

async function changeProject(e) {
    const v = e.target.value;
    if (v === 'add') {
        router.push('/projects?onboard=1');
        return;
    }
    await store.selectProject(Number(v));
}

async function send() {
    const body = ask.value.trim();
    if (!body || busy.value) return;
    if (!projectId.value) {
        error.value = 'Onboard a project folder first.';
        return;
    }
    busy.value = true;
    error.value = '';
    try {
        await store.submitRequest({ body, type: type.value });
        ask.value = '';
    } catch (e) {
        error.value = e.message;
    } finally {
        busy.value = false;
    }
}
</script>

<template>
    <section aria-label="Send a request" class="card" style="padding: 12px 16px; border: 1px solid var(--accent); display: flex; flex-direction: column; gap: 12px">
        <label :for="props.id" class="sr-only">Request for Ghost</label>
        <textarea
            :id="props.id"
            v-model="ask"
            rows="1"
            placeholder="Describe what you need…"
            style="width: 100%; resize: vertical; border: 0; background: transparent; font-size: 15px; padding: 4px 0; outline: none"
            @keydown.meta.enter="send"
            @keydown.ctrl.enter="send"
        />
        <div style="display: flex; gap: 8px; flex-wrap: wrap; align-items: center">
            <select aria-label="Project" :value="projectId ?? ''" @change="changeProject">
                <option v-if="!projects.length" value="">No project yet</option>
                <option v-for="p in projects" :key="p.id" :value="p.id">{{ p.name }}</option>
                <option value="add">+ Onboard a folder…</option>
            </select>
            <select v-model="type" aria-label="Workflow type">
                <option value="auto">Ghost decides the type</option>
                <option value="new_project">New project</option>
                <option value="feature">Feature</option>
                <option value="adjustment">Adjustment</option>
                <option value="bugfix">Bugfix</option>
            </select>
            <span v-if="error" style="color: var(--red); font-size: 13px">{{ error }}</span>
            <span v-else-if="isBusy" style="color: var(--muted); font-size: 13px">Ghost is busy on this project. New requests queue behind it.</span>
            <span style="flex-grow: 1" />
            <button class="btn btn-p" type="button" :disabled="busy || !ask.trim()" @click="send">Send to Ghost</button>
        </div>
    </section>
</template>
