<script setup>
import { computed, nextTick, onMounted, onUpdated, ref, watch } from 'vue';
import { storeToRefs } from 'pinia';
import { useDashboardStore } from '../stores/dashboard';
import { ENGINE_LABELS, STEP_TASKS } from '../lib/agents';
import { time } from '../lib/format';
import StreamEvents from './StreamEvents.vue';
import StopButton from './StopButton.vue';

// The panel fills the space the page leaves it. Drag its top edge to make it taller (the diagram above gives way);
// remembered across reloads. Double-click resets.
const HEIGHT_KEY = 'ghost.aiStream.panelHeight';
const MIN = 180;
const MAX = 1600;
const custom = ref(Number(localStorage.getItem(HEIGHT_KEY)) || null);
const panel = ref(null);
function setHeight(h) {
    custom.value = h === null ? null : Math.round(Math.min(MAX, Math.max(MIN, h)));
    if (custom.value === null) localStorage.removeItem(HEIGHT_KEY);
    else localStorage.setItem(HEIGHT_KEY, String(custom.value));
}
const panelHeight = () => panel.value.getBoundingClientRect().height;
function startResize(e) {
    e.preventDefault();
    const startY = e.clientY;
    const startH = panelHeight();
    const move = (m) => setHeight(startH + startY - m.clientY);
    const up = () => {
        window.removeEventListener('pointermove', move);
        window.removeEventListener('pointerup', up);
    };
    window.addEventListener('pointermove', move);
    window.addEventListener('pointerup', up);
}
const nudge = (delta) => setHeight(panelHeight() + delta);

const store = useDashboardStore();
const { stream: lines, streamRun: lastRun, currentRequest } = storeToRefs(store);

// Until the first agent of a new request starts, the store still holds the previous request's lines: leave them out.
const stale = computed(() => !!lastRun.value && !!currentRequest.value && lastRun.value.work_request_id !== currentRequest.value.id);
const stream = computed(() => (stale.value ? [] : lines.value));
const streamRun = computed(() => (stale.value ? null : lastRun.value));
// Newest first, so the latest line is in view right under your request.
// Oldest at the top, newest at the bottom next to the input, like a chat. It follows the newest line
// unless you scrolled up to read; scroll back to the bottom and it follows again.
const scroller = ref(null);
const following = ref(true);
function onScroll() {
    const el = scroller.value;
    following.value = el.scrollHeight - el.scrollTop - el.clientHeight < 40;
}
function toBottom() {
    const el = scroller.value;
    if (el && following.value) el.scrollTop = el.scrollHeight;
}
onMounted(toBottom);
onUpdated(toBottom);
// A new request starts at the bottom again.
watch(() => currentRequest.value?.id, () => {
    following.value = true;
    nextTick(toBottom);
});

// Your last request, pinned on top of the stream. Long ones open on click.
const STATUS = {
    queued: ['Starting', 'var(--info)'],
    running: ['Working', 'var(--info)'],
    needs_approval: ['Waiting on you', 'var(--amber)'],
    paused: ['Paused', 'var(--muted)'],
    completed: ['Done', 'var(--green)'],
    failed: ['Failed', 'var(--red)'],
    stopped: ['Stopped', 'var(--muted)'],
};
const request = computed(() => {
    const r = currentRequest.value;
    if (!r) return null;
    const [label, color] = STATUS[r.status] ?? [r.status, 'var(--muted)'];
    const text = (r.body || r.title || '').trim();
    return { id: r.id, text, label, color, at: time(r.created_at), long: text.length > 140 || text.includes('\n') };
});
// Ghost's last note for this request (started, done, a reply to your message), as the newest line of the stream.
// Its questions with buttons stay above the input.
const ghostNote = computed(() => {
    const r = currentRequest.value;
    const m = [...store.thread].reverse().find((x) => x.from === 'ghost' && !x.choices);
    if (!m || (r && new Date(m.at) < new Date(r.created_at))) return null;
    return { text: m.text, at: time(m.at) };
});
const whole = ref(false);
watch(() => currentRequest.value?.id, () => (whole.value = false));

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
</script>

<template>
    <section ref="panel" class="card" aria-label="AI working now" :style="{ flex: `1 1 ${custom ?? MIN}px` }" style="box-sizing: border-box; display: flex; flex-direction: column; overflow: hidden">
        <!-- Drag up to make the stream taller, down for shorter; arrow keys work too; double-click resets. -->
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
            style="flex: none; height: 9px; cursor: ns-resize; display: flex; align-items: center; justify-content: center; touch-action: none; background: var(--panel)"
            @pointerdown="startResize"
            @dblclick="setHeight(null)"
            @keydown.up.prevent="nudge(40)"
            @keydown.down.prevent="nudge(-40)"
        >
            <span style="width: 40px; height: 3px; border-radius: 4px; background: var(--border)" />
        </div>
        <div style="display: flex; align-items: center; gap: 10px; flex-wrap: wrap; padding: 2px 16px 8px; border-bottom: 1px solid var(--border)">
            <span :class="running ? 'sled' : ''" :style="{ width: '8px', height: '8px', borderRadius: '50%', background: color, boxShadow: `0 0 8px 2px ${color}` }" />
            <span style="font-size: 13px; font-weight: 600">{{ streamRun?.agent_name ?? 'Ghost' }}</span>
            <span class="chip" style="font-size: 11px; padding: 0 7px">{{ engine }}</span>
            <span style="font-size: 12px; color: var(--muted); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; min-width: 0; flex: 1 1 120px">
                {{ streamRun ? (STEP_TASKS[streamRun.step] ?? streamRun.step) : store.isBusy ? 'Starting…' : 'Waiting for a request' }}
            </span>
            <span class="mono" style="font-size: 11px; color: var(--muted)">{{ tokenCount }} tokens · {{ toolCalls }} tool calls</span>
            <button type="button" aria-label="Show the stream full screen" title="Full screen" style="all: unset; cursor: pointer; display: inline-flex; color: var(--muted)" @click="store.liveFull = true">
                <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M15 3h6v6M9 21H3v-6M21 3l-7 7M3 21l7-7" /></svg>
            </button>
            <StopButton v-if="store.isBusy" compact />
            <RouterLink to="/activity" style="font-size: 12px">Open full</RouterLink>
        </div>
        <div v-if="request" class="asked" aria-label="Your last request">
            <span class="asked-id">You · #{{ request.id }}</span>
            <span class="asked-text" :class="{ whole }">{{ request.text }}</span>
            <button v-if="request.long" type="button" class="asked-more" :aria-expanded="whole" @click="whole = !whole">{{ whole ? 'Less' : 'More' }}</button>
            <span class="asked-state" :style="{ color: request.color }">{{ request.label }}</span>
            <span class="mono asked-time">{{ request.at }}</span>
        </div>
        <div ref="scroller" class="aiw-scroll" aria-live="polite" @scroll="onScroll" :style="{ flex: '1 1 0', minHeight: 0, overflowY: 'auto', padding: '12px 16px 20px', display: 'flex', flexDirection: 'column', gap: '10px', background: 'var(--bg)' }">
            <div v-if="!stream.length && !running" style="font-size: 13px; color: var(--muted)">When an agent works, its messages, tool calls, commands and diffs stream here live.</div>
            <StreamEvents :events="stream" />
            <div v-if="running && !stream.length" style="display: flex; gap: 12px; align-items: center; color: var(--muted); font-size: 12px">
                <span style="width: 58px" />
                <span class="spin" :style="{ width: '10px', height: '10px', borderRadius: '50%', border: `2px solid ${color}`, borderTopColor: 'transparent', animationDuration: '.8s' }" />
                {{ streamRun.agent_name }} is working…
            </div>
            <div v-if="ghostNote" class="ghost-note">
                <span class="mono" style="flex: none; width: 58px; font-size: 11px; color: var(--muted)">{{ ghostNote.at }}</span>
                <span style="flex: none; font-weight: 600; color: var(--accent)">Ghost</span>
                <span style="min-width: 0; white-space: pre-wrap; overflow-wrap: anywhere">{{ ghostNote.text }}</span>
            </div>
        </div>

    </section>
</template>

<style scoped>
.ghost-note { display: flex; gap: 12px; align-items: baseline; font-size: 13px; }
.asked { display: flex; align-items: baseline; gap: 10px; padding: 9px 16px; font-size: 13px; border-bottom: 1px solid var(--border); background: color-mix(in srgb, var(--accent) 10%, var(--panel)); }
.asked-id { flex: none; font-weight: 600; color: var(--accent); }
.asked-text { flex: 1 1 auto; min-width: 0; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.asked-text.whole { white-space: pre-wrap; overflow-wrap: anywhere; max-height: 200px; overflow-y: auto; }
.asked-more { flex: none; font: inherit; font-size: 12px; padding: 0; border: 0; background: none; color: var(--accent); cursor: pointer; }
.asked-state { flex: none; font-size: 12px; font-weight: 600; }
.asked-time { flex: none; font-size: 11px; color: var(--muted); }
.grip:hover span,
.grip:focus-visible span {
    background: var(--accent) !important;
}
.grip:focus-visible {
    outline: none;
}
</style>
