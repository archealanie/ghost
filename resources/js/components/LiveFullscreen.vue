<script setup>
// Live activity full screen: the agent working now, and the run's report once it ends.
// Opens from the stream's full-screen button, and by itself whenever a run you watched ends.
import { computed, nextTick, onUnmounted, ref, watch } from 'vue';
import { storeToRefs } from 'pinia';
import { useDashboardStore } from '../stores/dashboard';
import { ENGINE_LABELS, STEP_TASKS, TYPES } from '../lib/agents';
import MarkdownText from './MarkdownText.vue';
import StopButton from './StopButton.vue';
import StreamEvents from './StreamEvents.vue';

const store = useDashboardStore();
const { stream: lines, streamRun: lastRun, currentRequest, liveFull } = storeToRefs(store);

const ACTIVE = ['queued', 'running', 'needs_approval', 'paused'];
const ENDED = { completed: ['Done', 'var(--green)', 'Report'], failed: ['Failed', 'var(--red)', 'What went wrong'], stopped: ['Stopped', 'var(--muted)', 'Where it stopped'] };
const STATUS = { queued: ['Starting', 'var(--info)'], running: ['Working', 'var(--info)'], needs_approval: ['Waiting on you', 'var(--amber)'], paused: ['Paused', 'var(--muted)'], ...ENDED };

// A run you watched (seen active in this tab) that ends opens the window with its report.
const seenActive = new Set();
watch(
    () => (currentRequest.value ? `${currentRequest.value.id}|${currentRequest.value.status}` : ''),
    () => {
        const r = currentRequest.value;
        if (!r) return;
        if (ACTIVE.includes(r.status)) seenActive.add(r.id);
        else if (ENDED[r.status] && seenActive.delete(r.id)) liveFull.value = true;
    },
    { immediate: true },
);

const req = computed(() => currentRequest.value);
const stale = computed(() => !!lastRun.value && !!req.value && lastRun.value.work_request_id !== req.value.id);
const stream = computed(() => (stale.value ? [] : lines.value));
const run = computed(() => (stale.value ? null : lastRun.value));
const newestFirst = computed(() => [...stream.value].reverse());
const working = computed(() => run.value?.status === 'running');

const state = computed(() => STATUS[req.value?.status] ?? [req.value?.status ?? '', 'var(--muted)']);
const report = computed(() => {
    const r = req.value;
    if (!r) return null;
    if (ENDED[r.status]) return { title: ENDED[r.status][2], text: r.summary || (r.status === 'completed' ? 'Done. Nothing more to report.' : 'No details.') };
    if (r.status === 'paused' && r.hold?.text) return { title: 'Paused', text: r.hold.text };
    return null;
});
const engine = computed(() => [ENGINE_LABELS[run.value?.engine] ?? run.value?.engine, run.value?.model].filter(Boolean).join(' · '));
const tokens = computed(() => {
    const n = (req.value?.runs ?? []).reduce((sum, x) => sum + (x.tokens_in ?? 0) + (x.tokens_out ?? 0), 0);
    return n >= 1e6 ? `${(n / 1e6).toFixed(2)}M` : `${(n / 1000).toFixed(1)}k`;
});

const closeButton = ref(null);
const close = () => (liveFull.value = false);
const onKey = (e) => e.key === 'Escape' && close();
watch(liveFull, async (open) => {
    document.body.style.overflow = open ? 'hidden' : '';
    if (open) {
        window.addEventListener('keydown', onKey);
        await nextTick();
        closeButton.value?.focus();
    } else {
        window.removeEventListener('keydown', onKey);
    }
});
onUnmounted(() => {
    window.removeEventListener('keydown', onKey);
    document.body.style.overflow = '';
});
</script>

<template>
    <div v-if="liveFull" class="backdrop" @click.self="close">
    <div role="dialog" aria-modal="true" :aria-label="report ? report.title : 'Live activity'" class="card full">
        <header class="bar">
            <span class="led" :class="{ sled: working }" :style="{ background: state[1], boxShadow: `0 0 8px 2px ${state[1]}` }" />
            <div class="what">
                <div class="title">
                    <span v-if="req" class="mono" style="color: var(--muted)">#{{ req.id }}</span>
                    {{ req?.title ?? 'Live activity' }}
                </div>
                <div class="sub">
                    <span v-if="req" :style="{ color: state[1], fontWeight: 600 }">{{ state[0] }}</span>
                    <span v-if="req">{{ TYPES[req.type]?.name ?? req.type }}</span>
                    <span v-if="req" class="mono">{{ tokens }} tokens</span>
                </div>
            </div>
            <StopButton v-if="store.isBusy" compact />
            <RouterLink v-if="req" :to="`/activity?request=${req.id}`" class="btn" style="min-height: 32px" @click="close">Open run</RouterLink>
            <button ref="closeButton" type="button" class="btn" style="min-height: 32px" @click="close">Close</button>
        </header>

        <!-- A run with a report shows only the report; while agents work, their live activity. -->
        <section v-if="report" class="pane" aria-label="Report">
            <h2 class="pane-title">{{ report.title }}</h2>
            <div class="pane-scroll"><MarkdownText :text="report.text" /></div>
        </section>
        <section v-else class="pane" aria-label="Live activity">
            <div class="pane-title" style="display: flex; align-items: center; gap: 10px; flex-wrap: wrap">
                <span>{{ run?.agent_name ?? 'Ghost' }}</span>
                <span v-if="engine" class="chip" style="font-size: 11px; padding: 0 7px; font-weight: 400">{{ engine }}</span>
                <span style="font-size: 12px; font-weight: 400; color: var(--muted)">
                    {{ run ? (STEP_TASKS[run.step] ?? run.step) : store.isBusy ? 'Starting…' : 'No agent is working' }}
                </span>
            </div>
            <div class="pane-scroll stream" aria-live="polite">
                <div v-if="working && !stream.length" style="color: var(--muted); font-size: 12px">{{ run.agent_name }} is working…</div>
                <StreamEvents :events="newestFirst" />
                <div v-if="!stream.length && !working" style="font-size: 13px; color: var(--muted)">When an agent works, its messages, tool calls, commands and diffs stream here live.</div>
            </div>
        </section>
    </div>
    </div>
</template>

<style scoped>
.backdrop { position: fixed; inset: 0; z-index: 60; display: grid; place-items: center; padding: 24px; background: color-mix(in srgb, var(--bg) 70%, transparent); }
.full { width: 100%; max-width: 1100px; height: 90vh; display: flex; flex-direction: column; overflow: hidden; box-shadow: 0 20px 60px rgba(0, 0, 0, 0.45); }
.bar { display: flex; align-items: center; gap: 12px; padding: 12px 18px; border-bottom: 1px solid var(--border); }
.led { flex: none; width: 10px; height: 10px; border-radius: 50%; }
.what { flex: 1 1 auto; min-width: 0; }
.title { font-size: 15px; font-weight: 600; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.sub { display: flex; gap: 12px; flex-wrap: wrap; font-size: 12px; color: var(--muted); }
.pane { flex: 1 1 0; min-height: 0; display: flex; flex-direction: column; }
.pane-title { margin: 0; padding: 12px 18px; font-size: 13px; font-weight: 600; border-bottom: 1px solid var(--border); }
.pane-scroll { flex: 1 1 0; min-height: 0; overflow-y: auto; padding: 16px 18px 28px; font-size: 14px; line-height: 1.55; background: var(--bg); }
.stream { display: flex; flex-direction: column; gap: 10px; font-size: 13px; }
</style>
