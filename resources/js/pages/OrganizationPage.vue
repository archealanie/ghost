<script setup>
import { computed, ref } from 'vue';
import { storeToRefs } from 'pinia';
import { useDashboardStore } from '../stores/dashboard';
import { STEP_LABELS } from '../lib/format';
import OrgChart from '../components/OrgChart.vue';
import LiveActivity from '../components/LiveActivity.vue';
import NeedsYou from '../components/NeedsYou.vue';
import RequestBox from '../components/RequestBox.vue';
import AgentStream from '../components/AgentStream.vue';
import ApprovalModal from '../components/ApprovalModal.vue';

const store = useDashboardStore();
const { project, agents, engines, currentRequest, approvals, activity, stream, streamRun, runs, agentStatus, isBusy } = storeToRefs(store);

const openApproval = ref(null);

const headline = computed(() => {
    const r = currentRequest.value;
    if (!r || !isBusy.value) return { title: 'Agents are idle', sub: r ? `Last: ${r.title} · ${r.status}` : 'Send Ghost a request to get started.' };
    if (r.status === 'needs_approval') return { title: 'Ghost needs you', sub: `${r.title} · waiting for your approval` };
    return { title: STEP_LABELS[r.current_step] ?? 'Working', sub: r.title };
});

async function send({ body, engineMode }) {
    await store.submitRequest(body, engineMode);
}

async function decide({ approved, feedback }) {
    await store.decide(openApproval.value, approved, feedback);
    openApproval.value = null;
}
</script>

<template>
    <div v-if="!project" class="mx-auto mt-24 max-w-md text-center">
        <h1 class="text-2xl font-semibold text-white">Welcome to Ghost</h1>
        <p class="mt-2 text-slate-400">Onboard a project folder to meet your AI workforce.</p>
        <RouterLink to="/projects" class="mt-6 inline-block rounded-lg bg-indigo-500 px-4 py-2 font-medium text-white">Add a project</RouterLink>
    </div>

    <div v-else class="space-y-4">
        <header>
            <h1 class="text-2xl font-semibold text-white">{{ headline.title }}</h1>
            <p class="text-sm text-slate-400">{{ headline.sub }}</p>
        </header>

        <div class="grid gap-4 xl:grid-cols-[minmax(0,1fr)_300px]">
            <section class="rounded-xl border border-slate-800 bg-slate-900/40 p-4">
                <h2 class="mb-3 font-semibold text-white">Organization</h2>
                <OrgChart :agents="agents" :agent-status="agentStatus" :request="currentRequest" :runs="runs" />
            </section>

            <!-- right column: never taller than the org card; feed scrolls inside -->
            <div class="relative min-h-[320px]">
                <div class="flex flex-col gap-3 xl:absolute xl:inset-0">
                    <NeedsYou :approvals="approvals" @open="openApproval = $event" />
                    <LiveActivity :activity="activity" :request="currentRequest" />
                </div>
            </div>
        </div>

        <RequestBox :engines="engines" :disabled="isBusy" :send="send" />
        <AgentStream :run="streamRun" :events="stream" />

        <ApprovalModal v-if="openApproval" :approval="openApproval" :decide="decide" @close="openApproval = null" />
    </div>
</template>
