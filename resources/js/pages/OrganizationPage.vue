<script setup>
import AppFreshness from '../components/AppFreshness.vue';
import { computed, nextTick, onBeforeUnmount, onMounted, onUnmounted, ref, watch } from 'vue';
import { storeToRefs } from 'pinia';
import { useDashboardStore } from '../stores/dashboard';
import { useOrgState } from '../composables/useOrgState';
import { useHandoffs } from '../composables/useHandoffs';
import { ENGINE_LABELS, STEP_TASKS, phaseOf, runtimeFor, tone } from '../lib/agents';
import { requestElapsed, stepElapsed } from '../lib/format';
import PageHeader from '../components/PageHeader.vue';
import AgentRuntime from '../components/AgentRuntime.vue';
import ReviewRounds from '../components/ReviewRounds.vue';
import StoppedRunCard from '../components/StoppedRunCard.vue';
import FlowStage from '../components/org/FlowStage.vue';
import LiveFeed from '../components/LiveFeed.vue';
import AiStream from '../components/AiStream.vue';
import RequestComposer from '../components/RequestComposer.vue';
import StreamEvents from '../components/StreamEvents.vue';
import OnboardCard from '../components/OnboardCard.vue';
import ApprovalModal from '../components/ApprovalModal.vue';
import StopButton from '../components/StopButton.vue';

const store = useDashboardStore();
const { project, currentRequest, approvals, paused } = storeToRefs(store);
const org = useOrgState(store);
const handoffs = useHandoffs(store);

const sel = ref(null);
const openGate = ref(null);
const feedOpen = ref(false);
// The stream of the request shown here (until a new request's first agent starts, the store still holds the last one's lines).
const streamStale = computed(() => !!store.streamRun && !!currentRequest.value && store.streamRun.work_request_id !== currentRequest.value.id);
const streamRun = computed(() => (streamStale.value ? null : store.streamRun));
const streamLines = computed(() => (streamStale.value ? [] : store.stream));
const streamWorking = computed(() => streamRun.value?.status === 'running');
const streamEngine = computed(() => [ENGINE_LABELS[streamRun.value?.engine] ?? streamRun.value?.engine, streamRun.value?.model].filter(Boolean).join(' · '));
const feedClose = ref(null);
const closeFeed = (e) => e.key === 'Escape' && (feedOpen.value = false);
watch(feedOpen, async (open) => {
    if (open) {
        window.addEventListener('keydown', closeFeed);
        await nextTick();
        feedClose.value?.focus();
    } else window.removeEventListener('keydown', closeFeed);
});
onUnmounted(() => window.removeEventListener('keydown', closeFeed));

const sub = computed(() => {
    const r = currentRequest.value;
    if (!project.value) return 'No project yet · onboard a folder to meet your team';
    if (!r) return `${project.value.name} · waiting for a request`;
    const step = handoffs.value.length;
    return `${r.title} · ${r.status === 'needs_approval' ? 'waiting on you' : r.status === 'completed' ? 'done' : r.status === 'failed' ? 'failed' : `step ${step}`}`;
});

// What Ghost is doing right now, for the status strip on the Organization card. Ticks every second.
const now = ref(Date.now());
let tick = null;
onMounted(() => (tick = setInterval(() => (now.value = Date.now()), 1000)));
onBeforeUnmount(() => clearInterval(tick));
const activity = computed(() => {
    const r = currentRequest.value;
    if (!r || !['queued', 'running', 'needs_approval', 'paused'].includes(r.status)) return null;
    const run = [...(r.runs ?? [])].reverse().find((x) => x.status === 'running');
    void now.value; // re-evaluate the elapsed time every tick
    if (r.status === 'needs_approval') return { kind: 'waiting', color: 'var(--amber)', title: 'Waiting on you', text: 'Approve or send back to continue' };
    if (r.status === 'paused') return { kind: 'paused', color: 'var(--muted)', title: 'Paused', text: 'Resume to continue' };
    if (run) {
        const task = STEP_TASKS[run.step] ?? run.step;
        return { kind: 'running', color: 'var(--accent)', title: `${run.agent_name ?? 'An agent'} is working`, text: task, run };
    }
    return { kind: 'running', color: 'var(--accent)', title: 'Processing', text: r.status === 'queued' ? 'Starting the next step…' : 'Handing off to the next agent…' };
});
// Same numbers as the Live activity page: time on the running step, and the whole request.
const stepTime = computed(() => (activity.value?.run ? stepElapsed(activity.value.run, now.value) : ''));
const totalTime = computed(() => (activity.value ? requestElapsed(currentRequest.value, now.value) : ''));

// "Needs you" holds only what is actually waiting on you: pending approvals.
const hasNeeds = computed(() => approvals.value.length > 0);

const selInfo = computed(() => {
    const k = sel.value;
    if (!k) return null;
    const runs = org.runs.value.filter((r) => r.agent_key === k);
    const last = runs.at(-1);
    const s = org.status.value[k] ?? 'idle';
    const agent = store.agents.find((a) => a.key === k);
    return {
        name: org.names.value[k],
        status: s,
        color: tone(s),
        phase: phaseOf(k)?.name.toLowerCase().replace(/^./, (c) => c.toUpperCase()),
        // The engine and model of its last run in this request, else what it is set to use.
        ...runtimeInfo(last, agent),
        task: last ? STEP_TASKS[last.step] : 'No task yet in this run',
        count: handoffs.value.filter((h) => h.from === k || h.to === k).length,
    };
});

function runtimeInfo(last, agent) {
    const engine = last?.engine ?? agent?.default_engine ?? 'claude';
    const tier = last?.tier ?? agent?.tier ?? null;
    const rt = runtimeFor(store.engineList, engine, tier);
    // The CLI reports the exact model it ran (e.g. a full model id), which beats the tier alias.
    if (last?.model) rt.model = last.model;
    return { rt, tier, modelNote: last ? 'last run' : '' };
}

const gateLabel = (a) => {
    if (a.kind === 'handoff') return a.payload?.suggestions === null ? 'Ready for you: check the changes' : 'Ready for you: suggestions for branch, commit and PR';
    if (a.kind === 'environment') return 'Set up Docker and the database';
    if (a.kind === 'design') return 'Choose a UI design for the new project';
    const run = org.runs.value.find((r) => r.id === a.agent_run_id);
    return `${a.title}${run ? ` (${run.agent_name})` : ''}`;
};
const gateTone = (a) => (a.kind === 'handoff' ? 'var(--green)' : a.kind === 'guard' ? 'var(--red)' : 'var(--amber)');

async function approve(a) {
    await store.decide(a, true);
}
</script>

<template>
    <main class="org">
        <!-- Scrolls by itself when the window is too low; the live activity and the input below always stay whole. -->
        <div class="top">
        <PageHeader :title="org.headline.value" :sub="sub" :size="22">
            <template #actions>
                <RouterLink class="btn" to="/tuning">Tuning</RouterLink>
            </template>
        </PageHeader>

        <OnboardCard v-if="!project && !store.loading" />

        <div style="display: flex; flex-wrap: wrap; gap: 20px; align-items: stretch">
            <section class="card" aria-label="Organization" style="flex: 999 1 620px; min-width: 0; overflow: hidden; display: flex; flex-direction: column">
                <div style="display: flex; justify-content: space-between; align-items: center; gap: 10px; flex-wrap: wrap; padding: 8px 14px">
                    <h2 style="margin: 0; font-size: 15px; font-weight: 600">Organization</h2>
                    <!-- What Ghost is doing right now. -->
                    <div v-if="activity" role="status" aria-live="polite" style="position: relative; flex: 1 1 240px; min-width: 0; box-sizing: border-box; min-height: 34px; padding: 5px 12px; border-radius: 10px; overflow: hidden; display: flex; align-items: center; gap: 10px; border: 1px solid var(--border); background: var(--panel2)">
                        <span v-if="activity.kind === 'running'" class="busy-spinner" aria-hidden="true" :style="{ borderColor: `color-mix(in srgb, ${activity.color} 30%, transparent)`, borderTopColor: activity.color, borderRightColor: activity.color }" />
                        <span v-else class="dot" aria-hidden="true" :style="{ background: activity.color, width: '10px', height: '10px', flex: 'none' }" />
                        <span style="font-size: 13px; color: var(--text); flex: 1 1 auto; min-width: 0; white-space: nowrap; overflow: hidden; text-overflow: ellipsis" :title="activity.text">{{ activity.title }}</span>
                        <span v-if="totalTime" class="mono" style="font-size: 12px; color: var(--muted); flex: none; white-space: nowrap"><span v-if="stepTime" title="Time on this step">step {{ stepTime }} · </span><span title="Since the request was sent, including time waiting on you">total {{ totalTime }}</span></span>
                        <span v-if="activity.kind === 'running'" class="busy-bar" aria-hidden="true" :style="{ background: activity.color }" />
                    </div>
                    <div style="display: flex; gap: 6px; align-items: center">
                        <button class="btn" type="button" style="min-height: 34px" :disabled="!store.isBusy" @click="store.togglePause()">{{ paused ? 'Resume' : 'Pause' }}</button>
                        <StopButton style="min-height: 34px" />
                        <button type="button" class="linkish" style="margin-left: 6px" @click="feedOpen = true">Live activity</button>
                    </div>
                </div>
                <!-- The app you open is older than the code: rebuild to see the changes. -->
                <AppFreshness :project-id="store.project?.id ?? null" :trigger="`${currentRequest?.id ?? ''}:${currentRequest?.status ?? ''}`" />
                <FlowStage
                    :names="org.names.value"
                    :status="org.status.value"
                    :outputs="org.outputs.value"
                    :handoffs="handoffs"
                    :request-id="currentRequest?.id ?? null"
                    :hub-status="org.hubStatus.value"
                    :selected="sel"
                    :you-lit="currentRequest?.status === 'queued'"
                    :git="org.git.value"
                    @pick="sel = sel === $event ? null : $event"
                />
            </section>

            <aside class="side-col">
                <section v-if="selInfo" class="card" aria-label="Agent detail" style="padding: 12px 14px; display: flex; flex-direction: column; gap: 10px; border-color: var(--accent); margin-bottom: 6px">
                    <div style="display: flex; justify-content: space-between; align-items: flex-start; gap: 8px">
                        <div>
                            <div style="font-weight: 700">{{ selInfo.name }}</div>
                            <div :style="{ fontSize: '12px', fontWeight: 600, color: selInfo.color }">{{ selInfo.status }} · {{ selInfo.phase }}</div>
                        </div>
                        <button type="button" class="btn" aria-label="Close agent detail" style="min-height: 30px; padding: 0 10px" @click="sel = null">Close</button>
                    </div>
                    <AgentRuntime :rt="selInfo.rt" :tier="selInfo.tier" :note="selInfo.modelNote" />
                    <div style="font-size: 13px"><span style="color: var(--muted)">Last task</span><div style="margin-top: 2px">{{ selInfo.task }}</div></div>
                    <div style="font-size: 13px; color: var(--muted)">{{ selInfo.count }} handoffs this run</div>
                    <div style="display: flex; gap: 6px">
                        <RouterLink class="btn" to="/activity" style="min-height: 32px; flex: 1 1 0">Live log</RouterLink>
                        <RouterLink class="btn" to="/agents" style="min-height: 32px; flex: 1 1 0">Change engine</RouterLink>
                    </div>
                </section>

                <h2 v-if="hasNeeds" style="margin: 0 0 2px; font-size: 15px; font-weight: 600">Needs you</h2>
                <div v-for="(a, i) in approvals" :key="a.id" class="card" :style="{ padding: '10px 12px', borderColor: gateTone(a), background: `color-mix(in srgb, ${gateTone(a)} 10%, var(--panel))`, display: 'flex', flexDirection: 'column', gap: '8px' }">
                    <div style="display: flex; align-items: center; gap: 10px">
                        <span :style="{ minWidth: '26px', height: '26px', borderRadius: '7px', display: 'inline-flex', alignItems: 'center', justifyContent: 'center', fontWeight: 700, fontSize: '13px', color: gateTone(a), background: `color-mix(in srgb, ${gateTone(a)} 16%, transparent)` }">{{ i + 1 }}</span>
                        <span style="font-size: 13px; flex-grow: 1; min-width: 0">{{ gateLabel(a) }}</span>
                    </div>
                    <div style="display: flex; gap: 6px">
                        <!-- The handoff card and the git guard need a look, never a blind approve. -->
                        <button v-if="['handoff', 'environment', 'design'].includes(a.kind)" class="btn btn-p" type="button" style="min-height: 32px; flex: 1 1 0" @click="openGate = a">Open</button>
                        <template v-else>
                            <button v-if="a.kind !== 'guard'" class="btn btn-p" type="button" style="min-height: 32px; flex: 1 1 0" @click="approve(a)">Approve</button>
                            <button class="btn" type="button" style="min-height: 32px; flex: 1 1 0" @click="openGate = a">View</button>
                        </template>
                    </div>
                </div>
                <ReviewRounds :runs="currentRequest?.runs ?? []" :project-id="store.projectId" />

                <section class="card" aria-label="Live activity" style="padding: 12px 6px 6px 14px; display: flex; flex-direction: column; gap: 8px; flex: 1 1 0; min-height: 240px; contain: size; overflow: hidden">
                    <div style="display: flex; align-items: center; justify-content: space-between; gap: 8px; padding-right: 8px">
                        <span style="display: flex; align-items: center; gap: 8px; font-size: 13px; font-weight: 600"><span class="dot" style="background: var(--green)" />Live activity</span>
                        <RouterLink to="/activity" style="font-size: 12px">Full log</RouterLink>
                    </div>
                    <div class="aiw-scroll" aria-live="polite" style="flex: 1 1 0; min-height: 0; overflow-y: auto; display: flex; flex-direction: column; gap: 12px; padding: 4px 8px 24px 0">
                        <LiveFeed :handoffs="handoffs" :names="org.names.value" />
                        <!-- Where the run ended: what it changed, as the last entry of the feed. -->
                        <StoppedRunCard v-if="currentRequest?.status === 'stopped'" :request="currentRequest" style="flex: none" />
                    </div>
                </section>
            </aside>
        </div>

        </div>

        <!-- Like a chat, in one card: what the agent working now does streams above, the input stays at the bottom of the window. -->
        <section class="card chat-card" aria-label="Live activity and request">
            <AiStream />
            <RequestComposer questions-only style="flex: none" />
        </section>

        <!-- Live activity: what the agent working now says and does (messages, tool calls, commands, diffs). -->
        <div v-if="feedOpen" class="feed-backdrop" @click.self="feedOpen = false">
            <section role="dialog" aria-modal="true" aria-label="Live activity" class="card feed-modal">
                <header style="display: flex; align-items: center; gap: 10px; flex-wrap: wrap; padding: 12px 18px; border-bottom: 1px solid var(--border)">
                    <span class="dot" :style="{ background: streamWorking ? 'var(--green)' : 'var(--muted)' }" />
                    <h2 style="margin: 0; font-size: 15px; font-weight: 600">{{ streamRun?.agent_name ?? 'Live activity' }}</h2>
                    <span v-if="streamEngine" class="chip" style="font-size: 11px; padding: 0 7px">{{ streamEngine }}</span>
                    <span style="font-size: 12px; color: var(--muted); flex: 1 1 120px; min-width: 0; white-space: nowrap; overflow: hidden; text-overflow: ellipsis">
                        {{ streamRun ? (STEP_TASKS[streamRun.step] ?? streamRun.step) : store.isBusy ? 'Starting…' : 'No agent is working' }}
                    </span>
                    <StopButton v-if="store.isBusy" compact />
                    <RouterLink class="btn" to="/activity" style="min-height: 32px">Full activity</RouterLink>
                    <button ref="feedClose" type="button" class="btn" style="min-height: 32px" @click="feedOpen = false">Close</button>
                </header>
                <div v-if="currentRequest" style="display: flex; gap: 10px; align-items: baseline; padding: 9px 18px; font-size: 13px; border-bottom: 1px solid var(--border); background: color-mix(in srgb, var(--accent) 10%, var(--panel))">
                    <span style="flex: none; font-weight: 600; color: var(--accent)">You · #{{ currentRequest.id }}</span>
                    <span style="flex: 1 1 auto; min-width: 0; white-space: nowrap; overflow: hidden; text-overflow: ellipsis">{{ currentRequest.body || currentRequest.title }}</span>
                </div>
                <div class="aiw-scroll" aria-live="polite" style="flex: 1 1 0; min-height: 0; overflow-y: auto; display: flex; flex-direction: column; gap: 10px; padding: 14px 18px 24px; background: var(--bg)">
                    <div v-if="streamWorking && !streamLines.length" style="color: var(--muted); font-size: 12px">{{ streamRun.agent_name }} is working…</div>
                    <StreamEvents :events="[...streamLines].reverse()" />
                    <div v-if="!streamLines.length && !streamWorking" style="font-size: 13px; color: var(--muted)">When an agent works, its messages, tool calls, commands and diffs stream here live.</div>
                </div>
            </section>
        </div>

        <ApprovalModal v-if="openGate" :approval="openGate" :decide="async (d) => { await store.decide(openGate, d.approved, d.feedback, d.extra); openGate = null; }" @close="openGate = null" />
    </main>
</template>

<style scoped>
/* One window, no page scroll: diagram on top, live activity in the space left, input at the bottom. */
.org {
    flex: 999 1 560px;
    min-width: 0;
    box-sizing: border-box;
    height: 100vh;
    position: sticky;
    top: 0;
    align-self: flex-start;
    padding: 0 24px 14px;
    display: flex;
    flex-direction: column;
    gap: 14px;
}
/* Gives way first when space runs out. The side margins put its scrollbar at the window edge. */
.top {
    flex: 0 1000 auto;
    min-height: 120px;
    overflow-y: auto;
    margin: 0 -24px;
    padding: 18px 24px 0;
    display: flex;
    flex-direction: column;
    gap: 14px;
}
.top > * { flex: none; }
.top, .side-col { scrollbar-width: thin; scrollbar-color: color-mix(in srgb, var(--accent) 45%, transparent) transparent; }
.live { min-height: 180px; }
.side-col { flex: 1 1 260px; min-width: 0; display: flex; flex-direction: column; gap: 8px; }
/* Next to the diagram: as high as the diagram, and scrolls when it holds more (approvals, review rounds). */
@media (min-width: 1200px) {
    .side-col { contain: size; overflow-y: auto; }
}
/* Phones and very low windows: a normal scrolling page. */
@media (max-width: 800px), (max-height: 560px) {
    .org { height: auto; position: static; }
    .top { flex: none; overflow: visible; }
    .live { min-height: 360px; }
}
/* The stream and the request input share one card: the inner cards lose their own frame. */
.chat-card { flex: 1 1 auto; min-height: 0; padding: 0; display: flex; flex-direction: column; overflow: hidden; }
.chat-card > :deep(.card) { border: 0; border-radius: 0; background: transparent; box-shadow: none; }
.chat-card > :deep(.card + .card) { border-top: 1px solid var(--border); }
.linkish { all: unset; cursor: pointer; font-size: 13px; color: var(--accent); }
.linkish:hover, .linkish:focus-visible { text-decoration: underline; }
.feed-backdrop { position: fixed; inset: 0; z-index: 55; display: grid; place-items: center; padding: 24px; background: color-mix(in srgb, var(--bg) 70%, transparent); }
.feed-modal { width: 100%; max-width: 1100px; height: 85vh; display: flex; flex-direction: column; overflow: hidden; box-shadow: 0 20px 60px rgba(0, 0, 0, 0.45); }
</style>
