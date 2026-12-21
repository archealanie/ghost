<script setup>
import { computed, ref, watch } from 'vue';
import RunPipeline from './RunPipeline.vue';
import { useDashboardStore } from '../stores/dashboard';
import { AGENT_NAMES, ENGINE_LABELS, PHASES, STEP_LABELS, TIER_LABELS, TYPES, modelFor, phaseColor, phaseOf } from '../lib/agents';
import { failPlan, returnArrows } from '../lib/routes';

/**
 * The complete flow of one request type, before any request: every step in order (the ones you did not
 * pick are dim), where it stops for you, and where the work goes back when a check fails. It follows the
 * option shown on Tuning as you change it, saved or not.
 */
const props = defineProps({
    preview: { type: Object, default: null }, // POST /preview
    type: { type: String, required: true },
    selected: { type: Array, default: null }, // step ids; null = all
    gates: { type: Object, required: true }, // approval stops, from Settings
    developers: { type: Array, default: () => ['backend', 'frontend'] }, // who does the build steps
    editable: { type: Boolean, default: false }, // steps are being edited under Phases
});
const emit = defineEmits(['toggle']);
const store = useDashboardStore();

const steps = computed(() => props.preview?.workflow?.steps ?? []);
const on = (id) => !props.selected || props.selected.includes(id);
// Stories exist only when the step that writes them runs; otherwise the request is one piece of work.
const hasStories = computed(() => steps.value.some((s) => s.split_stories && on(s.id)));
const agentsOf = (step) => (step.agent === 'developer' ? props.developers : [step.agent]);
const nameOf = (key) => store.agents.find((a) => a.key === key)?.name ?? AGENT_NAMES[key] ?? key;

// What each approval stop asks, and when it comes up.
const STOPS = {
    design: ['Choose a UI design', 'Before the first step, when you have saved UI templates and the project has no design yet.'],
    plan: ['Approve the plan', 'Ghost waits until you approve what this step wrote, or send it back with a note.'],
    architecture: ['Approve the architecture', 'Ghost waits until you approve the architecture, or send it back with a note.'],
    environment: ['Set up Docker and database', 'DevOps starts the project’s Docker stack when Ghost may run Docker (otherwise you do), and you confirm its database.'],
    review: ['Review findings', 'Only when the review finds problems: you decide whether they go back to be fixed.'],
    memory: ['Check the project memory', 'You check what Ghost wrote about the project.'],
    handoff: ['Ready for you', 'Suggested branch, commit and PR text to copy, unless you pick “No git” in chat. Ghost never commits.'],
};
function stop(gate, key) {
    const [title, text] = STOPS[gate] ?? [gate, 'Ghost waits for your approval.'];
    return { key, kind: 'gate', gate, title, text, agent: 'You', artifact: gate === 'handoff' ? 'branch, commit and PR text' : 'your answer', sLabel: gate === 'review' ? 'Asks if needed' : 'Asks you', sColor: 'var(--amber)' };
}

const cards = computed(() => {
    const out = [];
    const def = props.preview?.workflow;
    if (!def) return out;
    if (def.key === 'new_project' && props.gates.design) out.push(stop('design', 'gate-design'));
    for (const step of steps.value) {
        const route = props.preview.steps.find((s) => s.id === step.id);
        const picked = on(step.id);
        out.push({
            key: step.id, kind: 'step', step, route, picked, dim: !picked,
            title: STEP_LABELS[step.id] ?? step.id,
            // DevOps also builds: Ghost gives it the Docker, CI and deployment work of a developer step.
            agent: (agentsOf(step).length > 1 ? 'Backend / Frontend Dev' : nameOf(agentsOf(step)[0])) + (step.agent === 'developer' ? ' · DevOps' : ''),
            engine: route?.engine ? (ENGINE_LABELS[route.engine] ?? route.engine) : 'no engine',
            artifact: step.writes ? ({ architecture: 'architecture.md', adr: 'an ADR' }[step.writes] ?? step.writes) : 'code',
            sLabel: !picked ? 'Not picked' : step.when ? 'If security-sensitive' : step.per_story && hasStories.value ? 'Each story' : 'Runs',
            sColor: picked ? phaseColor(agentsOf(step)[0]) : 'var(--muted)',
        });
        if (picked && step.gate && props.gates[step.gate]) out.push(stop(step.gate, `gate-${step.id}`));
    }
    if (def.gate === 'handoff' && props.gates.handoff) out.push(stop('handoff', 'gate-final'));
    return out;
});
const runs = computed(() => cards.value.filter((c) => c.picked));
const returns = computed(() => returnArrows(runs.value, null));

const chosen = ref(null);
watch(() => props.type, () => (chosen.value = null));
const sel = computed(() => cards.value.find((c) => c.key === chosen.value) ?? null);
const plan = computed(() => (sel.value?.picked ? failPlan(sel.value.step, { phases: props.selected, gates: props.gates }) : null));

const skillsOf = (step) => store.skills.filter((s) => s.enabled && agentsOf(step).some((k) => s.agents.includes(k)));

const unused = computed(() => {
    const used = steps.value.flatMap((s) => (s.agent === 'developer' ? ['backend', 'frontend'] : [s.agent]));
    return PHASES.flatMap((p) => p.keys).filter((k) => !used.includes(k)).map(nameOf);
});
</script>

<template>
    <section class="card" aria-label="Process flow" style="padding: 18px; display: flex; flex-direction: column; gap: 14px; min-width: 0">
        <div style="display: flex; justify-content: space-between; align-items: center; gap: 12px; flex-wrap: wrap">
            <div>
                <h2 class="lbl" style="margin: 0">Process flow</h2>
                <p style="margin: 4px 0 0; font-size: 13px; color: var(--muted)">What a {{ TYPES[type].name.toLowerCase() }} request goes through with the option above. Click a step for details.</p>
            </div>
        </div>

        <p v-if="preview && !runs.length" role="status" style="margin: 0; font-size: 13px; color: var(--amber)">None of the picked phases exist for this type, so Ghost would refuse the request. Turn a step on, or pick another option.</p>

        <RunPipeline v-if="cards.length" bare :cards="cards" :selected="sel?.key ?? null" :returns="returns" @select="(c) => (chosen = chosen === c.key ? null : c.key)" />

        <div v-if="sel" aria-label="Step detail" role="region" style="display: flex; flex-wrap: wrap; gap: 24px; padding: 16px; border-radius: 12px; background: var(--panel2); font-size: 13px">
            <template v-if="sel.kind === 'gate'">
                <div style="flex: 1 1 300px">
                    <div style="font-weight: 600; font-size: 15px">{{ sel.title }}</div>
                    <p style="margin: 6px 0 0">{{ sel.text }}</p>
                    <p style="margin: 6px 0 0; color: var(--muted)">Turn it on or off in <RouterLink to="/settings">Settings</RouterLink>.</p>
                </div>
            </template>
            <template v-else>
                <div style="flex: 2 1 340px; min-width: 0; display: flex; flex-direction: column; gap: 12px">
                    <div style="display: flex; justify-content: space-between; gap: 12px; align-items: flex-start; flex-wrap: wrap">
                        <div>
                            <div style="font-weight: 600; font-size: 15px">{{ sel.title }} <span style="font-weight: 400; color: var(--muted)">· {{ sel.agent }}</span></div>
                            <div style="color: var(--muted); margin-top: 2px">{{ phaseOf(agentsOf(sel.step)[0])?.name.toLowerCase() ?? 'other' }} phase</div>
                        </div>
                        <label v-if="editable" style="display: inline-flex; gap: 8px; align-items: center; cursor: pointer; font-weight: 600"><input type="checkbox" :checked="sel.picked" style="width: 16px; height: 16px; padding: 0" @change="emit('toggle', sel.key)" />Run this step</label>
                        <span v-else style="color: var(--muted)">{{ sel.picked ? 'Runs' : 'Not picked' }}</span>
                    </div>
                    <p v-if="sel.step.task" style="margin: 0; line-height: 1.55">{{ sel.step.task }}</p>
                    <dl class="facts">
                        <dt>Engine</dt>
                        <dd>{{ sel.engine }}<template v-if="sel.route?.engine"> · {{ sel.route.model ?? modelFor(store.engineList, sel.route.engine, sel.route.tier) }} · {{ (TIER_LABELS[sel.route.tier] ?? sel.route.tier ?? 'standard').toLowerCase() }} tier</template> <RouterLink to="/agents">Change</RouterLink></dd>
                        <dt>Runs</dt>
                        <dd>{{ sel.step.per_story && hasStories ? 'once for each story' : 'once' }}{{ sel.step.when ? ', only for security-sensitive work' : '' }}{{ sel.step.other_vendor_than ? `, on another engine than ${STEP_LABELS[sel.step.other_vendor_than]} when one is ready` : '' }}</dd>
                        <dt>Reads</dt>
                        <dd class="mono">{{ sel.step.reads.join(', ') || 'request' }}</dd>
                        <dt>Writes</dt>
                        <dd class="mono">{{ sel.artifact }}</dd>
                        <dt>Skills</dt>
                        <dd><template v-for="(s, i) in skillsOf(sel.step)" :key="s.slug">{{ i ? ', ' : '' }}<RouterLink :to="{ path: '/agents', query: { tab: 'skills', skill: s.slug } }">{{ s.name }}</RouterLink></template><template v-if="!skillsOf(sel.step).length">none assigned</template></dd>
                    </dl>
                </div>
                <div style="flex: 1 1 280px; min-width: 0">
                    <div style="font-weight: 600">If this step fails</div>
                    <p v-if="!plan" style="margin: 6px 0 0; color: var(--muted)">It does not run: the step is not picked.</p>
                    <template v-else>
                        <p style="margin: 6px 0 0; color: var(--muted)">{{ plan.intro }}</p>
                        <ol v-if="plan.steps.length" style="margin: 8px 0 0; padding-left: 20px; display: flex; flex-direction: column; gap: 4px; list-style: decimal"><li v-for="s in plan.steps" :key="s">{{ s }}</li></ol>
                        <p v-if="plan.end" style="margin: 8px 0 0; color: var(--muted)">{{ plan.end }}</p>
                    </template>
                </div>
            </template>
        </div>

        <p v-if="unused.length && steps.length" style="margin: 0; font-size: 12px; color: var(--muted)">Not part of a {{ TYPES[type].name.toLowerCase() }}: {{ unused.join(', ') }}.</p>
    </section>
</template>

<style scoped>
.facts { margin: 0; display: grid; grid-template-columns: max-content minmax(0, 1fr); gap: 6px 16px; }
.facts dt { color: var(--muted); }
.facts dd { margin: 0; overflow-wrap: anywhere; }
</style>
