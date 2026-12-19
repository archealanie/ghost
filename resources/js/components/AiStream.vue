<script setup>
import { computed, nextTick, ref, watch } from 'vue';
import { storeToRefs } from 'pinia';
import { useDashboardStore } from '../stores/dashboard';
import { ENGINE_LABELS, STEP_TASKS } from '../lib/agents';
import StreamEvents from './StreamEvents.vue';
import StopButton from './StopButton.vue';

const props = defineProps({ height: { type: String, default: '280px' } });

// Your height for the stream (drag the bottom edge), remembered across reloads. Double-click resets.
const HEIGHT_KEY = 'ghost.aiStream.height';
const MIN = 160;
const MAX = 1600;
const custom = ref(Number(localStorage.getItem(HEIGHT_KEY)) || null);
const full = ref(false);
const boxHeight = computed(() => (custom.value ? `${custom.value}px` : props.height));
function setHeight(h) {
    custom.value = h === null ? null : Math.round(Math.min(MAX, Math.max(MIN, h)));
    if (custom.value === null) localStorage.removeItem(HEIGHT_KEY);
    else localStorage.setItem(HEIGHT_KEY, String(custom.value));
}
function startResize(e) {
    e.preventDefault();
    const startY = e.clientY;
    const startH = scroller.value.getBoundingClientRect().height;
    const move = (m) => setHeight(startH + m.clientY - startY);
    const up = () => {
        window.removeEventListener('pointermove', move);
        window.removeEventListener('pointerup', up);
    };
    window.addEventListener('pointermove', move);
    window.addEventListener('pointerup', up);
}
const nudge = (delta) => setHeight(scroller.value.getBoundingClientRect().height + delta);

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
            <button type="button" aria-label="Show the stream full screen" title="Full screen" style="all: unset; cursor: pointer; display: inline-flex; color: var(--muted)" @click="full = true">
                <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M15 3h6v6M9 21H3v-6M21 3l-7 7M3 21l7-7" /></svg>
            </button>
            <StopButton v-if="store.isBusy" compact />
            <RouterLink to="/activity" style="font-size: 12px">Open full</RouterLink>
        </div>
        <div ref="scroller" class="aiw-scroll" aria-live="polite" :style="{ height: boxHeight, overflowY: 'auto', padding: '12px 16px 20px', display: 'flex', flexDirection: 'column', gap: '10px', background: 'var(--bg)' }">
            <StreamEvents :events="stream" />
            <div v-if="!stream.length" style="font-size: 13px; color: var(--muted)">When an agent works, its messages, tool calls, commands and diffs stream here live.</div>
            <div v-if="running" style="display: flex; gap: 12px; align-items: center; color: var(--muted); font-size: 12px">
                <span style="width: 58px" />
                <span class="spin" :style="{ width: '10px', height: '10px', borderRadius: '50%', border: `2px solid ${color}`, borderTopColor: 'transparent', animationDuration: '.8s' }" />
                {{ streamRun.agent_name }} is working…
            </div>
        </div>
        <!-- Drag to make the stream taller or shorter; arrow keys work too; double-click resets. -->
        <div
            role="separator"
            aria-orientation="horizontal"
            aria-label="Resize the stream (drag, or use the arrow keys; double-click to reset)"
            :aria-valuenow="custom ?? undefined"
            :aria-valuemin="MIN"
            :aria-valuemax="MAX"
            tabindex="0"
            title="Drag to resize · double-click to reset"
            class="grip"
            style="height: 14px; cursor: ns-resize; display: flex; align-items: center; justify-content: center; touch-action: none; border-top: 1px solid var(--border); background: var(--panel)"
            @pointerdown="startResize"
            @dblclick="setHeight(null)"
            @keydown.up.prevent="nudge(-40)"
            @keydown.down.prevent="nudge(40)"
        >
            <span style="width: 40px; height: 4px; border-radius: 4px; background: var(--border)" />
        </div>

        <div v-if="full" role="dialog" aria-modal="true" aria-label="AI working now" style="position: fixed; inset: 0; z-index: 50; display: grid; place-items: center; padding: 24px; background: color-mix(in srgb, var(--bg) 70%, transparent)" @click.self="full = false" @keydown.esc="full = false">
            <div class="card" style="width: 100%; max-width: 1100px; height: 90vh; display: flex; flex-direction: column; overflow: hidden; box-shadow: 0 20px 60px rgba(0, 0, 0, 0.45)">
                <header style="display: flex; align-items: center; gap: 10px; padding: 12px 18px; border-bottom: 1px solid var(--border)">
                    <span :style="{ width: '8px', height: '8px', borderRadius: '50%', background: color }" />
                    <span style="font-size: 14px; font-weight: 600">{{ streamRun?.agent_name ?? 'Ghost' }}</span>
                    <span class="chip" style="font-size: 11px; padding: 0 7px">{{ engine }}</span>
                    <span class="mono" style="font-size: 11px; color: var(--muted); flex: 1 1 auto">{{ tokenCount }} tokens · {{ toolCalls }} tool calls</span>
                    <button type="button" class="btn" style="min-height: 32px" @click="full = false">Close</button>
                </header>
                <div class="aiw-scroll" aria-live="polite" style="flex: 1 1 0; min-height: 0; overflow-y: auto; padding: 14px 18px 24px; display: flex; flex-direction: column; gap: 10px; background: var(--bg)">
                    <StreamEvents :events="stream" />
                    <div v-if="!stream.length" style="font-size: 13px; color: var(--muted)">When an agent works, its messages, tool calls, commands and diffs stream here live.</div>
                </div>
            </div>
        </div>
    </section>
</template>

<style scoped>
.grip:hover span,
.grip:focus-visible span {
    background: var(--accent) !important;
}
.grip:focus-visible {
    outline: none;
}
</style>
