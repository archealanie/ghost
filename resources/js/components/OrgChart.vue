<script setup>
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import StatusLight from './StatusLight.vue';

const props = defineProps({
    agents: { type: Array, required: true },
    agentStatus: { type: Object, required: true },
    request: { type: Object, default: null },
    runs: { type: Array, default: () => [] },
});

const PHASES = [
    { key: 'plan', label: 'Plan', color: 'text-indigo-300', line: '#818cf8' },
    { key: 'build', label: 'Build', color: 'text-sky-300', line: '#38bdf8' },
    { key: 'verify', label: 'Verify', color: 'text-violet-300', line: '#a78bfa' },
    { key: 'ship', label: 'Ship', color: 'text-pink-300', line: '#f472b6' },
];

const INPUTS = [
    { id: 'in-request', label: 'Your request', icon: '💬' },
    { id: 'in-git', label: 'Git repository', icon: '⑂' },
    { id: 'in-memory', label: '.aiw memory', icon: '🗎' },
];

const OUTPUTS = [
    { id: 'out-plan', label: 'Plan', step: 'analyze', phase: 'plan' },
    { id: 'out-changes', label: 'Code changes', step: 'implement', phase: 'build' },
    { id: 'out-review', label: 'Review', step: 'review', phase: 'verify' },
    { id: 'out-tests', label: 'Test report', step: 'test', phase: 'verify' },
    { id: 'out-summary', label: 'Run summary', step: null, phase: 'ship' },
];

const grouped = computed(() =>
    PHASES.map((p) => ({ ...p, agents: props.agents.filter((a) => a.phase === p.key) })),
);

const activePhase = computed(() => {
    const working = props.agents.find((a) => ['working', 'waiting'].includes(props.agentStatus[a.key]));
    return working?.phase ?? null;
});

function outputState(out) {
    if (!out.step) {
        return { completed: 'Saved to .aiw/runs', rejected: 'Rejected', failed: 'Failed' }[props.request?.status] ?? 'Pending';
    }
    const run = [...props.runs].filter((r) => r.step === out.step).sort((a, b) => b.id - a.id)[0];
    if (!run) return 'Pending';
    return { running: 'In progress', succeeded: 'Ready', failed: 'Failed' }[run.status] ?? 'Pending';
}

const stateClass = (s) =>
    ({ 'In progress': 'text-sky-400', Ready: 'text-emerald-400', 'Saved to .aiw/runs': 'text-emerald-400', Failed: 'text-rose-400', Rejected: 'text-rose-400' })[s] ??
    'text-slate-500';

const hubLabel = computed(() => {
    const s = props.request?.status;
    if (s === 'running' || s === 'queued') return 'coordinating';
    if (s === 'needs_approval') return 'waiting on you';
    return 'ready';
});

/* ---------- connector lines ---------- */
const root = ref(null);
const paths = ref([]);
let observer;

const edges = computed(() => [
    ...INPUTS.map((i) => ({ from: i.id, to: 'hub', color: '#64748b', active: i.id === 'in-request' && !!activePhase.value })),
    ...PHASES.map((p) => ({ from: 'hub', to: `phase-${p.key}`, color: p.line, active: activePhase.value === p.key })),
    ...OUTPUTS.map((o) => ({
        from: `phase-${o.phase}`,
        to: o.id,
        color: PHASES.find((p) => p.key === o.phase).line,
        active: outputState(o) === 'In progress',
    })),
]);

function measure() {
    const el = root.value;
    if (!el) return;
    const box = el.getBoundingClientRect();
    const rect = (id) => el.querySelector(`[data-node="${id}"]`)?.getBoundingClientRect();
    paths.value = edges.value
        .map((e) => {
            const a = rect(e.from);
            const b = rect(e.to);
            if (!a || !b) return null;
            const x1 = a.right - box.left;
            const y1 = a.top + a.height / 2 - box.top;
            const x2 = b.left - box.left;
            const y2 = b.top + b.height / 2 - box.top;
            const dx = Math.max(24, (x2 - x1) / 2);
            return { ...e, d: `M${x1},${y1} C${x1 + dx},${y1} ${x2 - dx},${y2} ${x2},${y2}` };
        })
        .filter(Boolean);
}

onMounted(() => {
    observer = new ResizeObserver(() => measure());
    observer.observe(root.value);
    nextTick(measure);
});
onBeforeUnmount(() => observer?.disconnect());
watch(() => [props.agents.length, activePhase.value, props.runs.length, props.request?.status], () => nextTick(measure));
</script>

<template>
    <div ref="root" class="dot-grid relative overflow-x-auto rounded-lg bg-slate-950/60 p-5">
        <svg class="pointer-events-none absolute inset-0 size-full" aria-hidden="true">
            <path
                v-for="(p, i) in paths"
                :key="i"
                :d="p.d"
                fill="none"
                :stroke="p.color"
                :stroke-opacity="p.active ? 0.95 : 0.35"
                :stroke-width="p.active ? 2 : 1.25"
                :stroke-dasharray="p.active ? '6 10' : null"
                :class="p.active ? 'animate-dash' : ''"
            />
        </svg>

        <div class="relative grid min-w-[760px] grid-cols-[minmax(130px,1fr)_minmax(140px,1fr)_minmax(200px,1.3fr)_minmax(150px,1fr)] items-center gap-x-10">
            <!-- inputs -->
            <div class="flex flex-col gap-6">
                <div
                    v-for="input in INPUTS"
                    :key="input.id"
                    :data-node="input.id"
                    class="flex items-center gap-2 rounded-lg border border-slate-700 bg-slate-900 px-3 py-2 text-sm font-medium text-slate-200"
                    :class="input.id === 'in-request' && request && activePhase ? 'border-indigo-400/70' : ''"
                >
                    <span class="text-slate-400">{{ input.icon }}</span>{{ input.label }}
                </div>
            </div>

            <!-- hub -->
            <div class="grid place-items-center">
                <div
                    data-node="hub"
                    class="grid size-36 place-items-center rounded-full border-2 border-indigo-400/70 bg-slate-900 text-center shadow-[0_0_40px_6px_rgb(99_102_241/0.25)]"
                    :class="activePhase ? 'shadow-[0_0_55px_10px_rgb(99_102_241/0.4)]' : ''"
                >
                    <div>
                        <div class="text-xl font-semibold tracking-wide text-white">GHOST</div>
                        <div class="text-xs text-indigo-300">{{ hubLabel }}</div>
                    </div>
                </div>
            </div>

            <!-- phase groups -->
            <div class="flex flex-col gap-3">
                <div
                    v-for="phase in grouped"
                    :key="phase.key"
                    :data-node="`phase-${phase.key}`"
                    class="rounded-lg border bg-slate-900 px-3 py-2"
                    :class="activePhase === phase.key ? 'border-indigo-400 shadow-[0_0_18px_rgb(99_102_241/0.35)]' : 'border-slate-700'"
                >
                    <div class="mb-1 text-xs font-semibold tracking-wider uppercase" :class="phase.color">{{ phase.label }}</div>
                    <div v-for="agent in phase.agents" :key="agent.key" class="flex items-center justify-between py-0.5 text-sm">
                        <span class="flex items-center gap-2">
                            <StatusLight :status="agentStatus[agent.key] ?? 'idle'" />
                            {{ agent.name }}
                        </span>
                        <span
                            class="text-[10px] font-semibold tracking-wider uppercase"
                            :class="{
                                'text-sky-400': agentStatus[agent.key] === 'working',
                                'text-amber-400': agentStatus[agent.key] === 'waiting',
                                'text-emerald-400': agentStatus[agent.key] === 'done',
                                'text-rose-400': agentStatus[agent.key] === 'failed',
                                'text-slate-500': !agentStatus[agent.key],
                            }"
                            >{{ agentStatus[agent.key] ?? 'idle' }}</span
                        >
                    </div>
                </div>
            </div>

            <!-- outputs -->
            <div class="flex flex-col gap-4">
                <div
                    v-for="out in OUTPUTS"
                    :key="out.id"
                    :data-node="out.id"
                    class="rounded-lg border border-slate-700 bg-slate-900 px-3 py-2"
                >
                    <div class="text-sm font-medium text-slate-200">{{ out.label }}</div>
                    <div class="text-xs" :class="stateClass(outputState(out))">{{ outputState(out) }}</div>
                </div>
            </div>
        </div>
    </div>
</template>
