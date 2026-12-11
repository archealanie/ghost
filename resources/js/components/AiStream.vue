<script setup>
import { computed, nextTick, ref, watch } from 'vue';
import { storeToRefs } from 'pinia';
import { useDashboardStore } from '../stores/dashboard';
import { ENGINE_LABELS, STEP_TASKS } from '../lib/agents';
import StreamEvents from './StreamEvents.vue';

const props = defineProps({ height: { type: String, default: '280px' } });

const store = useDashboardStore();
const { stream, streamRun } = storeToRefs(store);
const scroller = ref(null);

const running = computed(() => streamRun.value?.status === 'running');
const color = computed(() => (running.value ? 'var(--green)' : 'var(--muted)'));
const toolCalls = computed(() => stream.value.filter((e) => ['command', 'tool', 'diff'].includes(e.type)).length);
const tokenCount = computed(() => {
    const u = [...stream.value].reverse().find((e) => e.type === 'usage');
    const n = u ? u.payload.tokens_in + u.payload.tokens_out : (streamRun.value?.tokens_in ?? 0) + (streamRun.value?.tokens_out ?? 0);
    return `${(n / 1000).toFixed(1)}k`;
});
const engine = computed(() => {
    const r = streamRun.value;
    if (!r) return 'Claude';
    return [ENGINE_LABELS[r.engine] ?? r.engine, r.model].filter(Boolean).join(' · ');
});

watch(
    () => stream.value.length,
    async () => {
        await nextTick();
        if (scroller.value) scroller.value.scrollTop = scroller.value.scrollHeight;
    },
);
</script>

<template>
    <section class="card" aria-label="AI working now" style="display: flex; flex-direction: column; overflow: hidden">
        <div style="display: flex; align-items: center; gap: 10px; flex-wrap: wrap; padding: 10px 16px; border-bottom: 1px solid var(--border)">
            <span :class="running ? 'sled' : ''" :style="{ width: '8px', height: '8px', borderRadius: '50%', background: color, boxShadow: `0 0 8px 2px ${color}` }" />
            <span style="font-size: 13px; font-weight: 600">{{ streamRun?.agent_name ?? 'Ghost' }}</span>
            <span class="chip" style="font-size: 11px; padding: 0 7px">{{ engine }}</span>
            <span style="font-size: 12px; color: var(--muted); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; min-width: 0; flex: 1 1 120px">
                {{ streamRun ? (STEP_TASKS[streamRun.step] ?? streamRun.step) : 'Waiting for a request' }}
            </span>
            <span class="mono" style="font-size: 11px; color: var(--muted)">{{ tokenCount }} tokens · {{ toolCalls }} tool calls</span>
            <RouterLink to="/activity" style="font-size: 12px">Open full</RouterLink>
        </div>
        <div ref="scroller" class="aiw-scroll" aria-live="polite" :style="{ height: props.height, overflowY: 'auto', padding: '12px 16px 20px', display: 'flex', flexDirection: 'column', gap: '10px', background: 'var(--bg)' }">
            <StreamEvents :events="stream" />
            <div v-if="!stream.length" style="font-size: 13px; color: var(--muted)">When an agent works, its messages, tool calls, commands and diffs stream here live.</div>
            <div v-if="running" style="display: flex; gap: 12px; align-items: center; color: var(--muted); font-size: 12px">
                <span style="width: 58px" />
                <span class="spin" :style="{ width: '10px', height: '10px', borderRadius: '50%', border: `2px solid ${color}`, borderTopColor: 'transparent', animationDuration: '.8s' }" />
                {{ streamRun.agent_name }} is working…
            </div>
        </div>
    </section>
</template>
