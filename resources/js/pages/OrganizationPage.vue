<script setup>
import { computed, ref } from 'vue';
import { storeToRefs } from 'pinia';
import { useDashboardStore } from '../stores/dashboard';
import { useOrgState } from '../composables/useOrgState';
import { useHandoffs } from '../composables/useHandoffs';
import { ENGINE_LABELS, STEP_TASKS, phaseOf, tone } from '../lib/agents';
import PageHeader from '../components/PageHeader.vue';
import FlowStage from '../components/org/FlowStage.vue';
import LiveFeed from '../components/LiveFeed.vue';
import RequestComposer from '../components/RequestComposer.vue';
import AiStream from '../components/AiStream.vue';
import OnboardCard from '../components/OnboardCard.vue';
import ApprovalModal from '../components/ApprovalModal.vue';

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

const issues = computed(() => handoffs.value.filter((h) => h.kind === 'issue').length);
const hasNeeds = computed(() => approvals.value.length > 0 || issues.value > 0);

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
        engine: last ? ENGINE_LABELS[last.engine] : ENGINE_LABELS[agent?.default_engine] ?? 'Claude',
        task: last ? STEP_TASKS[last.step] : 'No task yet in this run',
        count: handoffs.value.filter((h) => h.from === k || h.to === k).length,
    };
});

const gateLabel = (a) => {
    const run = org.runs.value.find((r) => r.id === a.agent_run_id);
    return `${a.title}${run ? ` (${run.agent_name})` : ''}`;
};

async function approve(a) {
    await store.decide(a, true);
}
</script>

<template>
    <main style="flex: 999 1 560px; min-width: 0; padding: 18px 24px 20px; box-sizing: border-box; display: flex; flex-direction: column; gap: 14px">
        <PageHeader :title="org.headline.value" :sub="sub" :size="22">
            <template #actions>
                <RouterLink class="btn" to="/request">Full form</RouterLink>
            </template>
        </PageHeader>

        <OnboardCard v-if="!project && !store.loading" />

        <div style="display: flex; flex-wrap: wrap; gap: 20px; align-items: stretch">
            <section class="card" aria-label="Organization" style="flex: 999 1 620px; min-width: 0; overflow: hidden">
                <div style="display: flex; justify-content: space-between; align-items: center; gap: 10px; flex-wrap: wrap; padding: 8px 14px">
                    <h2 style="margin: 0; font-size: 15px; font-weight: 600">Organization</h2>
                    <div style="display: flex; gap: 6px; align-items: center">
                        <button class="btn" type="button" style="min-height: 34px" :disabled="!currentRequest" @click="store.togglePause()">{{ paused ? 'Resume' : 'Pause' }}</button>
                        <RouterLink to="/agents" style="font-size: 13px; margin-left: 6px">Manage agents</RouterLink>
                    </div>
                </div>
                <FlowStage
                    :names="org.names.value"
                    :status="org.status.value"
                    :outputs="org.outputs.value"
                    :handoffs="handoffs"
                    :hub-status="org.hubStatus.value"
                    :selected="sel"
                    :you-lit="currentRequest?.status === 'queued'"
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
                    <div style="font-size: 13px"><span style="color: var(--muted)">Engine</span> <span style="font-weight: 600">{{ selInfo.engine }}</span></div>
                    <div style="font-size: 13px"><span style="color: var(--muted)">Last task</span><div style="margin-top: 2px">{{ selInfo.task }}</div></div>
                    <div style="font-size: 13px; color: var(--muted)">{{ selInfo.count }} handoffs this run</div>
                    <div style="display: flex; gap: 6px">
                        <RouterLink class="btn" to="/activity" style="min-height: 32px; flex: 1 1 0">Live log</RouterLink>
                        <RouterLink class="btn" to="/agents" style="min-height: 32px; flex: 1 1 0">Change engine</RouterLink>
                    </div>
                </section>

                <h2 v-if="hasNeeds" style="margin: 0 0 2px; font-size: 15px; font-weight: 600">Needs you</h2>
                <div v-for="(a, i) in approvals" :key="a.id" class="card" style="padding: 10px 12px; border-color: var(--amber); background: color-mix(in srgb, var(--amber) 10%, var(--panel)); display: flex; flex-direction: column; gap: 8px">
                    <div style="display: flex; align-items: center; gap: 10px">
                        <span style="min-width: 26px; height: 26px; border-radius: 7px; display: inline-flex; align-items: center; justify-content: center; font-weight: 700; font-size: 13px; color: var(--amber); background: color-mix(in srgb, var(--amber) 16%, transparent)">{{ i + 1 }}</span>
                        <span style="font-size: 13px; flex-grow: 1; min-width: 0">{{ gateLabel(a) }}</span>
                    </div>
                    <div style="display: flex; gap: 6px">
                        <button class="btn btn-p" type="button" style="min-height: 32px; flex: 1 1 0" @click="approve(a)">Approve</button>
                        <button class="btn" type="button" style="min-height: 32px; flex: 1 1 0" @click="openGate = a">View</button>
                    </div>
                </div>
                <div v-if="issues" class="card" style="padding: 10px 12px; display: flex; align-items: center; gap: 10px">
                    <span style="min-width: 26px; height: 26px; border-radius: 7px; display: inline-flex; align-items: center; justify-content: center; font-weight: 700; font-size: 13px; color: var(--red); background: color-mix(in srgb, var(--red) 16%, transparent)">{{ issues }}</span>
                    <span style="font-size: 13px">review findings from agents</span>
                </div>

                <section class="card" aria-label="Live activity" style="padding: 12px 6px 6px 14px; display: flex; flex-direction: column; gap: 8px; flex: 1 1 0; min-height: 240px; contain: size; overflow: hidden">
                    <div style="display: flex; align-items: center; justify-content: space-between; gap: 8px; padding-right: 8px">
                        <span style="display: flex; align-items: center; gap: 8px; font-size: 13px; font-weight: 600"><span class="dot" style="background: var(--green)" />Live activity</span>
                        <RouterLink to="/activity" style="font-size: 12px">Full log</RouterLink>
                    </div>
                    <div class="aiw-scroll" aria-live="polite" style="flex: 1 1 0; min-height: 0; overflow-y: auto; display: flex; flex-direction: column; gap: 12px; padding: 4px 8px 24px 0">
                        <LiveFeed :handoffs="handoffs" :names="org.names.value" />
                    </div>
                </section>
            </aside>
        </div>

        <RequestComposer />
        <AiStream />

        <ApprovalModal v-if="openGate" :approval="openGate" :decide="async (d) => { await store.decide(openGate, d.approved, d.feedback); openGate = null; }" @close="openGate = null" />
    </main>
</template>
