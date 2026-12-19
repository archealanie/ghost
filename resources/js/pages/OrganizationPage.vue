<script setup>
import AppFreshness from '../components/AppFreshness.vue';
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { storeToRefs } from 'pinia';
import { useDashboardStore } from '../stores/dashboard';
import { useOrgState } from '../composables/useOrgState';
import { useHandoffs } from '../composables/useHandoffs';
import { STEP_TASKS, phaseOf, runtimeFor, tone } from '../lib/agents';
import { requestElapsed, stepElapsed } from '../lib/format';
import PageHeader from '../components/PageHeader.vue';
import AgentRuntime from '../components/AgentRuntime.vue';
import ReviewRounds from '../components/ReviewRounds.vue';
import StoppedRunCard from '../components/StoppedRunCard.vue';
import FlowStage from '../components/org/FlowStage.vue';
import LiveFeed from '../components/LiveFeed.vue';
import RequestComposer from '../components/RequestComposer.vue';
import AiStream from '../components/AiStream.vue';
import OnboardCard from '../components/OnboardCard.vue';
import ApprovalModal from '../components/ApprovalModal.vue';
import StopButton from '../components/StopButton.vue';

const store = useDashboardStore();
const { project, currentRequest, approvals, paused } = storeToRefs(store);
const org = useOrgState(store);
const handoffs = useHandoffs(store);

const sel = ref(null);
const openGate = ref(null);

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
// Same numbers as the Workflow page: time on the running step, and the whole request.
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
    <main style="flex: 999 1 560px; min-width: 0; padding: 18px 24px 20px; box-sizing: border-box; display: flex; flex-direction: column; gap: 14px">
        <PageHeader :title="org.headline.value" :sub="sub" :size="22">
            <template #actions>
                <RouterLink class="btn" to="/tuning">Tuning</RouterLink>
            </template>
        </PageHeader>

        <OnboardCard v-if="!project && !store.loading" />

        <div style="display: flex; flex-wrap: wrap; gap: 20px; align-items: stretch">
            <section class="card" aria-label="Organization" style="flex: 999 1 620px; min-width: 0; overflow: hidden">
                <div style="display: flex; justify-content: space-between; align-items: center; gap: 10px; flex-wrap: wrap; padding: 8px 14px">
                    <h2 style="margin: 0; font-size: 15px; font-weight: 600">Organization</h2>
                    <div style="display: flex; gap: 6px; align-items: center">
                        <button class="btn" type="button" style="min-height: 34px" :disabled="!currentRequest" @click="store.togglePause()">{{ paused ? 'Resume' : 'Pause' }}</button>
                        <StopButton style="min-height: 34px" />
                        <RouterLink to="/agents" style="font-size: 13px; margin-left: 6px">Manage agents</RouterLink>
                    </div>
                </div>
                <!-- The app you open is older than the code: rebuild to see the changes. -->
                <AppFreshness :project-id="store.project?.id ?? null" :trigger="`${currentRequest?.id ?? ''}:${currentRequest?.status ?? ''}`" />
                <!-- What Ghost is doing right now. -->
                <div v-if="activity" role="status" aria-live="polite" style="position: relative; margin: 0 12px 10px; padding: 9px 12px; border-radius: 10px; overflow: hidden; display: flex; align-items: center; gap: 10px; border: 1px solid var(--border); background: var(--panel2)">
                    <span v-if="activity.kind === 'running'" class="busy-spinner" aria-hidden="true" :style="{ borderColor: `color-mix(in srgb, ${activity.color} 30%, transparent)`, borderTopColor: activity.color, borderRightColor: activity.color }" />
                    <span v-else class="dot" aria-hidden="true" :style="{ background: activity.color, width: '10px', height: '10px', flex: 'none' }" />
                    <span style="font-size: 13px; color: var(--text); flex: 1 1 auto; min-width: 0; white-space: nowrap; overflow: hidden; text-overflow: ellipsis" :title="activity.text">{{ activity.title }}</span>
                    <span v-if="totalTime" class="mono" style="font-size: 12px; color: var(--muted); flex: none; white-space: nowrap"><span v-if="stepTime" title="Time on this step">step {{ stepTime }} · </span><span title="Since the request was sent, including time waiting on you">total {{ totalTime }}</span></span>
                    <span v-if="activity.kind === 'running'" class="busy-bar" aria-hidden="true" :style="{ background: activity.color }" />
                </div>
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

            <aside style="flex: 1 1 260px; min-width: 0; display: flex; flex-direction: column; gap: 8px">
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

        <RequestComposer />
        <AiStream />

        <ApprovalModal v-if="openGate" :approval="openGate" :decide="async (d) => { await store.decide(openGate, d.approved, d.feedback, d.extra); openGate = null; }" @close="openGate = null" />
    </main>
</template>
