<script setup>
import { computed, onBeforeUnmount, ref } from 'vue';
import { RouterLink } from 'vue-router';
import { ENGINE_LABELS, STEP_LABELS } from '../lib/agents';
import { ago } from '../lib/format';
import { SENT_BACK, VERDICTS, findingsLink, isCleared, loadCleared, saveCleared } from '../lib/reviews';
import RoundReader from './RoundReader.vue';

// The current request's checks (review, tests, security, verify) and failed steps, newest first,
// with what each one found and what happened next. Clear empties the card; every round stays
// on the Runs page, Review findings tab.
const props = defineProps({
    runs: { type: Array, default: () => [] },
    projectId: { type: Number, default: null },
});

const CHECK_STEPS = ['review', 'test', 'security', 'verify'];

const open = ref(null);
const showAll = ref(false);

const cleared = ref(loadCleared());
const lastCleared = ref(null); // { requestId, before } so Undo puts back exactly what Clear removed
const UNDO_MS = 8000; // the card leaves the page once the Undo window closes
let undoTimer = null;
onBeforeUnmount(() => clearTimeout(undoTimer));

function clear() {
    const requestId = rounds.value[0]?.work_request_id;
    if (!requestId) return;
    const map = { ...cleared.value };
    lastCleared.value = { requestId, before: map[requestId] ?? null };
    map[requestId] = Math.max(...rounds.value.map((r) => r.id));
    cleared.value = map;
    saveCleared(map);
    showAll.value = false;
    clearTimeout(undoTimer);
    undoTimer = setTimeout(() => (lastCleared.value = null), UNDO_MS);
}

function undo() {
    if (!lastCleared.value) return;
    const { requestId, before } = lastCleared.value;
    const map = { ...cleared.value };
    if (before === null) delete map[requestId];
    else map[requestId] = before;
    cleared.value = map;
    saveCleared(map);
    lastCleared.value = null;
    clearTimeout(undoTimer);
}

// Collapsed or open is remembered across reloads.
const COLLAPSE_KEY = 'ghost.reviewRounds.collapsed';
const collapsed = ref(localStorage.getItem(COLLAPSE_KEY) === '1');
function toggle() {
    collapsed.value = !collapsed.value;
    localStorage.setItem(COLLAPSE_KEY, collapsed.value ? '1' : '0');
}

/** The server sends each round's verdict; reading the output is only a fallback. */
function verdictOf(r) {
    if (r.verdict) return r.verdict;
    if (r.status === 'running' || r.status === 'queued') return 'running';
    if (r.status === 'stopped' || r.status === 'failed') return r.status;
    const v = [...(r.output ?? '').matchAll(/\b(VERDICT|SECURITY|TESTS):\s*(PASS|CHANGES|FAIL)\b/gi)].at(-1);
    if (!v) return 'done';
    if (v[1].toUpperCase() === 'TESTS') return v[2].toUpperCase() === 'PASS' ? 'tests_pass' : 'tests_fail';
    return v[2].toUpperCase() === 'PASS' ? 'pass' : 'changes';
}

const plain = (line) =>
    line
        .replace(/^\s*[-*]\s+/, '')
        .replace(/\[([^\]]+)\]\([^)]*\)/g, '$1')
        .replace(/\*\*|`/g, '')
        .trim();

function findingsOf(r, v) {
    if (r.findings) return r.findings;
    const lines = (r.output ?? '').split('\n');
    if (v === 'failed') return [plain(lines[0] ?? '')].filter(Boolean);
    const start = lines.findIndex((l) => /^#{1,4}\s*findings/i.test(l.trim()));
    const scope = start >= 0 ? lines.slice(start + 1) : lines;
    const out = [];
    for (const l of scope) {
        if (start >= 0 && /^#{1,4}\s/.test(l.trim())) break;
        if (/^\s*[-*]\s+\S/.test(l)) out.push(plain(l));
        if (out.length === 3) break;
    }
    return out;
}

const rounds = computed(() => {
    const sorted = [...props.runs].sort((a, b) => a.id - b.id);
    const checks = sorted.filter((r) => CHECK_STEPS.includes(r.step) || r.status === 'failed');
    return checks
        .map((r, i) => {
            const v = verdictOf(r);
            const next = sorted.find((o) => o.id > r.id && o.step === 'implement');
            return {
                id: r.id,
                work_request_id: r.work_request_id,
                n: i + 1,
                title: `${r.agent_name ?? STEP_LABELS[r.step] ?? r.step}`,
                engine: [ENGINE_LABELS[r.engine] ?? r.engine, r.model].filter(Boolean).join(' · '),
                v,
                ...VERDICTS[v],
                findings: findingsOf(r, v).slice(0, 2),
                followUp: ['changes', 'tests_fail'].includes(v) && next ? `${next.agent_name ?? 'Developer'} reworked it next` : null,
                at: r.finished_at ?? r.started_at,
            };
        })
        .reverse();
});

const shown = computed(() => rounds.value.filter((r) => !isCleared(cleared.value, r)));
const clearedCount = computed(() => rounds.value.length - shown.value.length);
const sentBack = computed(() => shown.value.filter((r) => SENT_BACK.includes(r.v)).length);
const visible = computed(() => (showAll.value ? shown.value : shown.value.slice(0, 3)));
const link = computed(() => findingsLink(props.projectId));
</script>

<template>
    <!-- Cleared rounds leave this page (after a short Undo window); new rounds bring the card back. -->
    <section v-if="shown.length || lastCleared" class="card" aria-label="Review rounds" style="padding: 12px 14px; display: flex; flex-direction: column; gap: 10px">
        <!-- Just cleared: Undo for a few seconds, then the card is gone. -->
        <div v-if="!shown.length" role="status" style="display: flex; align-items: center; gap: 8px; font-size: 12px; color: var(--muted)">
            <span style="flex: 1 1 auto"><span style="font-weight: 600; color: var(--text)">Review rounds</span> · {{ clearedCount }} cleared from this page</span>
            <button v-if="lastCleared" type="button" class="btn" style="min-height: 26px; padding: 0 10px; font-size: 12px" @click="undo">Undo</button>
            <RouterLink :to="link" class="btn" style="min-height: 26px; padding: 0 10px; font-size: 12px; color: var(--text)">All findings →</RouterLink>
        </div>

        <template v-else>
            <div style="display: flex; align-items: center; gap: 8px">
                <button type="button" :aria-expanded="!collapsed" aria-controls="review-rounds-list" style="all: unset; cursor: pointer; display: flex; align-items: center; gap: 8px; flex: 1 1 auto; min-width: 0" @click="toggle">
                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" :style="{ transform: collapsed ? 'rotate(-90deg)' : 'none', transition: 'transform .15s', color: 'var(--muted)' }"><path d="M6 9l6 6 6-6" /></svg>
                    <span style="font-size: 13px; font-weight: 600; flex: 1 1 auto">Review rounds <span v-if="collapsed" style="font-weight: 400; color: var(--muted)">· {{ shown.length }}</span></span>
                    <span class="chip" :style="{ color: sentBack ? 'var(--amber)' : 'var(--green)' }">{{ sentBack ? `${sentBack} sent back` : 'all passed' }}</span>
                </button>
                <button type="button" class="btn" aria-label="Remove review rounds from this page" title="Remove from this page. The rounds stay in Runs → Review findings." style="min-height: 26px; width: 26px; padding: 0; flex: none; color: var(--muted)" @click="clear">
                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="M6 6l12 12M18 6L6 18" /></svg>
                </button>
            </div>

            <div v-if="collapsed" style="display: flex; align-items: center; gap: 6px; font-size: 12px; color: var(--muted); min-width: 0">
                <span class="dot" :style="{ background: shown[0].color }" />
                <span style="white-space: nowrap; overflow: hidden; text-overflow: ellipsis">Latest: #{{ shown[0].n }} {{ shown[0].title }} · {{ shown[0].text }}</span>
            </div>

            <template v-else>
                <!-- All rounds: scroll inside the card, so a long list does not stretch the page. -->
                <ol id="review-rounds-list" :class="showAll ? 'aiw-scroll' : ''" :tabindex="showAll ? 0 : null" style="margin: 0; list-style: none; display: flex; flex-direction: column; gap: 8px" :style="showAll ? { maxHeight: '420px', overflowY: 'auto', padding: '0 6px 24px 0' } : { padding: 0 }">
                    <li v-for="r in visible" :key="r.id" style="flex: none; display: flex; flex-direction: column; gap: 6px; padding: 10px; border-radius: 8px; background: var(--panel2)" :style="{ borderLeft: `3px solid ${r.color}` }">
                        <div style="display: flex; align-items: center; gap: 8px">
                            <span class="mono" style="font-size: 11px; color: var(--muted)">#{{ r.n }}</span>
                            <span style="font-size: 13px; font-weight: 600; flex: 1 1 auto; min-width: 0; white-space: nowrap; overflow: hidden; text-overflow: ellipsis">{{ r.title }}</span>
                            <span style="font-size: 11px; font-weight: 700; flex: none" :style="{ color: r.color }">{{ r.text }}</span>
                        </div>
                        <ul v-if="r.findings.length" style="margin: 0; padding-left: 16px; font-size: 12px; display: flex; flex-direction: column; gap: 2px">
                            <li v-for="(f, i) in r.findings" :key="i" style="display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden">{{ f }}</li>
                        </ul>
                        <div style="display: flex; align-items: center; gap: 8px; font-size: 11px; color: var(--muted)">
                            <span style="flex: 1 1 auto; min-width: 0; white-space: nowrap; overflow: hidden; text-overflow: ellipsis">{{ r.engine }}{{ r.at ? ` · ${ago(r.at)}` : '' }}{{ r.followUp ? ` · ${r.followUp}` : '' }}</span>
                            <button type="button" class="btn" style="min-height: 26px; padding: 0 10px; font-size: 12px; flex: none" :aria-label="`Read round ${r.n}`" @click="open = r">Read</button>
                        </div>
                    </li>
                </ol>
                <div style="display: flex; gap: 8px; flex-wrap: wrap">
                    <button v-if="shown.length > 3" type="button" class="btn" style="min-height: 30px; font-size: 12px; flex: 1 1 0" @click="showAll = !showAll">{{ showAll ? 'Show fewer' : `Show all ${shown.length}` }}</button>
                    <button type="button" class="btn" style="min-height: 30px; font-size: 12px; flex: 1 1 0" title="Empty this card. The rounds stay in Runs → Review findings." @click="clear">Clear</button>
                    <RouterLink :to="link" class="btn" style="min-height: 30px; font-size: 12px; flex: 1 1 0; color: var(--text)">All findings →</RouterLink>
                </div>
            </template>
        </template>

        <RoundReader v-if="open" :round="open" @close="open = null" />
    </section>
</template>
