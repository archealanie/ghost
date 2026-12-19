<script setup>
import { onBeforeUnmount, onMounted, ref, watch } from 'vue';
import CopyButton from './CopyButton.vue';
import { api } from '../lib/api';
import { TZ } from '../lib/format';

// "Your app is out of date": the app you open (Docker & DB → app port) was built before the latest
// code changes, so you don't see them yet. Ghost never runs Docker: it shows the command to run.
const props = defineProps({
    projectId: { type: Number, default: null },
    // Changes when a run finishes, so the check runs again right then.
    trigger: { type: [String, Number], default: null },
});

const f = ref(null);
const busy = ref(false);
const at = (iso) => (iso ? new Date(iso).toLocaleTimeString([], { hour: '2-digit', minute: '2-digit', hour12: false, timeZone: TZ }) : '');

async function check() {
    if (!props.projectId) return (f.value = null);
    busy.value = true;
    try {
        f.value = await api.get(`/projects/${props.projectId}/app-freshness`);
    } catch {
        f.value = null;
    } finally {
        busy.value = false;
    }
}

watch(() => [props.projectId, props.trigger], check, { immediate: true });
// Coming back to the tab after rebuilding: check again.
const onFocus = () => document.visibilityState === 'visible' && check();
onMounted(() => document.addEventListener('visibilitychange', onFocus));
onBeforeUnmount(() => document.removeEventListener('visibilitychange', onFocus));
</script>

<template>
    <div v-if="f?.stale" role="status" style="margin: 0 12px 10px; padding: 10px 12px; border-radius: 10px; border: 1px solid color-mix(in srgb, var(--amber) 50%, var(--border)); background: color-mix(in srgb, var(--amber) 8%, var(--panel)); display: flex; flex-direction: column; gap: 8px">
        <div style="display: flex; justify-content: space-between; align-items: flex-start; gap: 10px; flex-wrap: wrap">
            <div style="min-width: 0">
                <div style="font-size: 13px; font-weight: 600; color: var(--amber)">Your app is out of date</div>
                <div style="font-size: 12.5px; color: var(--muted); margin-top: 2px">
                    <a :href="f.url" target="_blank" rel="noopener" class="mono" style="color: inherit">{{ f.url.replace('http://', '') }}</a> was built at {{ at(f.built_at) }}.
                    {{ f.count }} changed file{{ f.count === 1 ? '' : 's' }} came after it, so you don't see {{ f.count === 1 ? 'it' : 'them' }} yet.
                </div>
            </div>
            <div style="display: flex; gap: 6px; flex: none">
                <CopyButton :text="f.command" label="Copy rebuild command" />
                <button class="btn" type="button" style="min-height: 30px" :disabled="busy" @click="check">{{ busy ? 'Checking…' : 'Check again' }}</button>
            </div>
        </div>
        <pre class="mono" style="margin: 0; padding: 8px 10px; border-radius: 8px; background: var(--code); font-size: 12px; white-space: pre-wrap; overflow-wrap: anywhere">{{ f.command }}</pre>
        <details style="font-size: 12px; color: var(--muted)">
            <summary style="cursor: pointer">Changed after the build</summary>
            <ul class="mono" style="margin: 6px 0 0; padding-left: 18px">
                <li v-for="file in f.files" :key="file">{{ file }}</li>
                <li v-if="f.count > f.files.length">… and {{ f.count - f.files.length }} more</li>
            </ul>
        </details>
        <div style="font-size: 12px; color: var(--muted)">To skip this every time: keep <span class="mono">docker compose watch</span> running in a terminal in the project folder. It rebuilds by itself after each change.</div>
    </div>
</template>
