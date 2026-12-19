<script setup>
import { computed, nextTick, onMounted, onUnmounted, ref, watch } from 'vue';
import { useRoute } from 'vue-router';
import PageHeader from '../components/PageHeader.vue';
import StreamEvents from '../components/StreamEvents.vue';
import RunControls from '../components/RunControls.vue';
import StopButton from '../components/StopButton.vue';
import StoppedRunCard from '../components/StoppedRunCard.vue';
import { useDashboardStore } from '../stores/dashboard';
import { ENGINE_LABELS, STEP_LABELS, phaseColor } from '../lib/agents';
import { api } from '../lib/api';
import { duration, tokens } from '../lib/format';

const store = useDashboardStore();
const route = useRoute();

const runId = ref(Number(route.query.run) || null);
const loaded = ref({ run: null, events: [] });
const filter = ref('all');
const follow = ref(true);
const note = ref('');
const sent = ref([]);
const feed = ref(null);
const now = ref(Date.now());
let tick = null;

const runs = computed(() => store.runs);
const tabs = computed(() =>
    [...runs.value].reverse().slice(0, 12).map((r) => ({
        id: r.id,
        name: r.agent_name + (r.story ? ` · story ${r.story}` : ''),
        engine: `${ENGINE_LABELS[r.engine] ?? r.engine}${r.model ? ` · ${r.model}` : ''}`,
        step: STEP_LABELS[r.step] ?? r.step,
        status: r.status,
        color: phaseColor(r.agent_key),
    })),
);

const run = computed(() => runs.value.find((r) => r.id === runId.value) ?? loaded.value.run);

// Loaded log plus live events from Reverb for this run.
const events = computed(() => {
    const seen = new Set();
    const all = [...loaded.value.events, ...store.stream.filter((e) => e.run_id === runId.value)].filter((e) => !seen.has(e.id) && seen.add(e.id));
    return all.concat(sent.value.filter((m) => m.run_id === runId.value));
});

const KIND = { message: 'msg', tool: 'tool', command: 'cmd', diff: 'diff', you: 'msg', status: 'msg', usage: 'other', error: 'msg', log: 'other' };
const shown = computed(() => (filter.value === 'all' ? events.value : events.value.filter((e) => KIND[e.type] === filter.value)));
const count = (k) => events.value.filter((e) => KIND[e.type] === k).length;
const filters = computed(() => [
    ['all', 'All', events.value.length],
    ['msg', 'Messages', count('msg')],
    ['tool', 'Tool calls', count('tool')],
    ['cmd', 'Commands', count('cmd')],
    ['diff', 'Diffs', count('diff')],
]);

const files = computed(() => {
    const map = {};
    for (const e of events.value.filter((x) => x.type === 'diff')) for (const f of e.payload?.files ?? []) map[f.path] = Math.max(map[f.path] ?? 0, f.added ?? 0);
    return Object.entries(map).map(([name, add]) => ({ name, add }));
});

const toolCount = computed(() => count('tool') + count('cmd') + count('diff'));
const live = computed(() => run.value?.status === 'running');
const state = computed(() => {
    const req = store.currentRequest;
    if (req?.status === 'stopped') return ['Stopped', '--red'];
    if (req?.status === 'paused') return ['Paused', '--amber'];
    if (live.value) return [req?.pause_requested ? 'Pausing after this step' : 'Streaming', '--info'];
    if (run.value?.status === 'failed') return ['Failed', '--red'];
    if (run.value?.status === 'succeeded') return ['Stage complete', '--green'];
    return ['Idle', '--muted'];
});
const elapsed = computed(() => (now.value, duration(run.value?.started_at, run.value?.finished_at)));
const stageIndex = computed(() => runs.value.findIndex((r) => r.id === runId.value) + 1);

async function load(id) {
    if (!id) return;
    try {
        const data = await api.get(`/runs/${id}`);
        loaded.value = { run: data.run, events: data.events };
    } catch {
        loaded.value = { run: null, events: [] };
    }
}

async function sendNote() {
    const text = note.value.trim();
    if (!text || !store.currentRequest) return;
    await store.control('message', { text });
    sent.value.push({ id: `you-${Date.now()}`, run_id: runId.value, type: 'you', payload: { text }, created_at: new Date().toISOString() });
    note.value = '';
}

watch(runId, load);
watch(
    () => store.streamRunId,
    (id) => {
        // Follow the agent that is working now unless you picked a tab yourself.
        if (id && follow.value && !route.query.run) runId.value = id;
    },
);
watch(
    () => events.value.length,
    async () => {
        if (!follow.value) return;
        await nextTick();
        if (feed.value) feed.value.scrollTop = feed.value.scrollHeight;
    },
);

onMounted(async () => {
    if (!store.project) await store.load();
    runId.value ??= store.streamRunId ?? runs.value.at(-1)?.id ?? null;
    await load(runId.value);
    tick = setInterval(() => (now.value = Date.now()), 1000);
});
onUnmounted(() => clearInterval(tick));
</script>

<template>
    <main style="flex: 999 1 560px; min-width: 0; padding: 28px 32px 40px; box-sizing: border-box; display: flex; flex-direction: column; gap: 24px">
        <div>
            <div style="display: flex; gap: 6px; flex-wrap: wrap; margin-bottom: 8px">
                <span class="chip">{{ store.project?.name ?? 'No project' }}</span>
                <span v-if="store.currentRequest" class="chip">{{ store.currentRequest.title }}</span>
                <span v-if="stageIndex" class="chip">Stage {{ stageIndex }} of {{ runs.length }}</span>
                <span class="chip" :style="{ color: `var(${state[1]})`, background: `color-mix(in srgb, var(${state[1]}) 15%, transparent)`, borderColor: 'transparent', fontWeight: 600 }"><span class="dot" :style="{ background: `var(${state[1]})` }" />{{ state[0] }}</span>
            </div>
            <PageHeader title="Live activity" sub="Everything the agent says and does, as it happens. Pause, stop, or step in at any point." :back="{ to: '/workflow', label: 'Workflow' }">
                <template #actions>
                    <StopButton v-if="store.isBusy" label="Stop run" />
                </template>
            </PageHeader>
        </div>

        <div role="tablist" aria-label="Agents in this run" style="display: flex; gap: 8px; flex-wrap: wrap">
            <button
                v-for="t in tabs"
                :key="t.id"
                type="button"
                role="tab"
                :aria-selected="t.id === runId"
                :style="{ font: 'inherit', fontSize: '13px', cursor: 'pointer', minHeight: '40px', padding: '0 14px', borderRadius: '10px', border: `1px solid ${t.id === runId ? 'var(--accent)' : 'var(--border)'}`, background: t.id === runId ? 'var(--panel)' : 'transparent', color: 'var(--text)', display: 'inline-flex', alignItems: 'center', gap: '8px' }"
                @click="runId = t.id"
            >
                <span class="dot" :style="{ background: t.status === 'running' ? 'var(--info)' : t.status === 'failed' ? 'var(--red)' : t.status === 'succeeded' ? 'var(--green)' : 'var(--muted)' }" />
                <span style="font-weight: 600">{{ t.name }}</span><span style="color: var(--muted)">{{ t.step }} · {{ t.engine }}</span>
            </button>
            <span v-if="!tabs.length" style="color: var(--muted); font-size: 13px">No agent has run yet. Start a request from the Organization or New request screen.</span>
        </div>

        <div style="display: flex; flex-wrap: wrap; gap: 20px; align-items: flex-start">
            <section class="card" aria-label="Activity stream" style="flex: 999 1 560px; min-width: 0; display: flex; flex-direction: column; overflow: hidden">
                <div style="display: flex; justify-content: space-between; align-items: center; gap: 10px; flex-wrap: wrap; padding: 12px 16px; border-bottom: 1px solid var(--border)">
                    <div role="group" aria-label="Filter" style="display: flex; gap: 6px; flex-wrap: wrap">
                        <button
                            v-for="[id, label, n] in filters"
                            :key="id"
                            type="button"
                            :aria-pressed="filter === id"
                            :style="{ font: 'inherit', fontSize: '12px', fontWeight: 600, cursor: 'pointer', minHeight: '32px', padding: '0 12px', borderRadius: '999px', border: '1px solid var(--border)', background: filter === id ? 'var(--accent)' : 'var(--panel2)', color: filter === id ? 'var(--accentText)' : 'var(--muted)' }"
                            @click="filter = id"
                        >
                            {{ label }} {{ n }}
                        </button>
                    </div>
                    <label style="display: flex; gap: 8px; align-items: center; font-size: 12px; color: var(--muted); cursor: pointer"><input v-model="follow" type="checkbox" style="width: 16px; height: 16px; padding: 0" />Follow output</label>
                </div>
                <div ref="feed" class="aiw-scroll" aria-live="polite" style="height: 620px; overflow-y: auto; padding: 16px; display: flex; flex-direction: column; gap: 12px; background: var(--bg)">
                    <StreamEvents :events="shown" />
                    <div v-if="live" style="display: flex; gap: 12px; align-items: center; color: var(--muted); font-size: 13px">
                        <span style="width: 58px" /><span class="dot spin" style="background: var(--info)" />{{ run?.agent_name }} is working…
                    </div>
                    <div v-if="!shown.length && !live" style="color: var(--muted); font-size: 13px">Nothing to show for this filter yet.</div>
                    <!-- Where the run ended: what it changed, right after its last step. -->
                    <StoppedRunCard v-if="store.currentRequest?.status === 'stopped'" :request="store.currentRequest" style="flex: none" />
                </div>
                <form style="border-top: 1px solid var(--border); padding: 12px 16px; display: flex; gap: 8px; flex-wrap: wrap; align-items: center" @submit.prevent="sendNote">
                    <label for="note" class="sr-only">Message to the agent</label>
                    <input id="note" v-model="note" placeholder="Step in: give the agent a note, correction or new constraint…" style="flex: 1 1 300px" :disabled="!store.isBusy" />
                    <button class="btn btn-p" type="submit" :disabled="!store.isBusy || !note.trim()">Send to agent</button>
                </form>
            </section>

            <aside style="flex: 1 1 300px; min-width: 0; display: flex; flex-direction: column; gap: 16px">
                <RunControls />

                <section class="card" aria-label="Usage" style="padding: 16px; display: flex; flex-direction: column; gap: 12px">
                    <div class="lbl">Agent</div>
                    <div>
                        <div style="font-weight: 600; font-size: 16px">{{ run?.agent_name ?? '—' }}</div>
                        <div style="font-size: 13px; color: var(--muted)">
                            {{ run ? `${ENGINE_LABELS[run.engine] ?? run.engine}${run.model ? ' · ' + run.model : ''} · tier ${run.tier ?? 'standard'}` : 'No run selected' }}
                        </div>
                    </div>
                    <div style="display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 8px">
                        <div><div class="lbl">In</div><div class="mono" style="font-weight: 600">{{ tokens(run?.tokens_in) }}</div></div>
                        <div><div class="lbl">Out</div><div class="mono" style="font-weight: 600">{{ tokens(run?.tokens_out) }}</div></div>
                        <div><div class="lbl">Cost</div><div class="mono" style="font-weight: 600">{{ run?.cost_usd ? `$${run.cost_usd.toFixed(2)}` : '—' }}</div></div>
                    </div>
                    <div style="display: flex; justify-content: space-between; font-size: 13px"><span style="color: var(--muted)">Tool calls</span><span class="mono" style="font-weight: 600">{{ toolCount }}</span></div>
                    <div style="display: flex; justify-content: space-between; font-size: 13px"><span style="color: var(--muted)">Elapsed</span><span class="mono" style="font-weight: 600">{{ elapsed || '—' }}</span></div>
                    <div v-if="run?.artifact" style="display: flex; justify-content: space-between; gap: 8px; font-size: 13px"><span style="color: var(--muted)">Handoff</span><span class="mono" style="font-size: 12px; overflow-wrap: anywhere">{{ run.artifact }}</span></div>
                </section>

                <section class="card" aria-label="Files touched" style="padding: 16px; display: flex; flex-direction: column; gap: 8px">
                    <div class="lbl">Files touched</div>
                    <div v-for="f in files" :key="f.name" style="display: flex; justify-content: space-between; gap: 8px; font-size: 12px">
                        <span class="mono" style="overflow-wrap: anywhere">{{ f.name }}</span><span class="mono" style="color: var(--green); white-space: nowrap">+{{ f.add }}</span>
                    </div>
                    <div v-if="!files.length" style="font-size: 12px; color: var(--muted)">None yet</div>
                </section>
            </aside>
        </div>
    </main>
</template>
