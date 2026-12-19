<script setup>
import { computed, ref } from 'vue';
import { useDashboardStore } from '../stores/dashboard';

// Stop for real: Ctrl+C to the agent and everything it started, then SIGTERM, then SIGKILL.
// Never starts anything. Defaults to the open project's current request.
const props = defineProps({
    request: { type: Object, default: null },
    label: { type: String, default: 'Stop' },
    compact: { type: Boolean, default: false },
});
const emit = defineEmits(['stopped', 'error']);
const store = useDashboardStore();
const busy = ref(false);

const req = computed(() => props.request ?? store.currentRequest);
const active = computed(() => ['queued', 'running', 'needs_approval', 'paused'].includes(req.value?.status));

async function stop() {
    const r = req.value;
    if (!r) return;
    const where = r.project?.name ? ` in ${r.project.name}` : '';
    if (!confirm(`Stop "${r.title}"${where}?\n\nThe agent and anything it started get Ctrl+C, then are ended. Nothing else starts. Files stay as they are on disk; Ghost runs no git.`)) return;
    busy.value = true;
    try {
        await store.stopRequest(r.id);
        emit('stopped', r);
    } catch (e) {
        emit('error', e);
    } finally {
        busy.value = false;
    }
}
</script>

<template>
    <button
        type="button"
        class="btn"
        :disabled="!active || busy"
        :aria-label="`Stop ${req?.title ?? 'the run'}`"
        :style="{ color: 'var(--red)', borderColor: 'color-mix(in srgb, var(--red) 50%, var(--border))', ...(compact ? { minHeight: '30px', padding: '0 10px', fontSize: '12px' } : {}) }"
        @click.stop="stop"
    >
        {{ busy ? 'Stopping…' : label }}
    </button>
</template>
