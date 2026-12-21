<script setup>
import { computed } from 'vue';
import { phaseColor } from '../lib/agents';
import { time } from '../lib/format';
import { toolTarget } from '../lib/tools';
import { useDashboardStore } from '../stores/dashboard';
import MarkdownText from './MarkdownText.vue';

const props = defineProps({ events: { type: Array, required: true } });
const store = useDashboardStore();

const rows = computed(() =>
    props.events.map((e) => {
        const p = e.payload ?? {};
        const base = { id: e.id, time: time(e.created_at), who: e.agent_name, color: phaseColor(e.agent_key), type: e.type };
        if (e.type === 'diff') {
            const files = (p.files ?? []).map((f) => {
                const lines = (f.lines ?? []).map((t) => ({
                    t,
                    bg: t[0] === '+' ? 'color-mix(in srgb, var(--green) 13%, transparent)' : t[0] === '-' ? 'color-mix(in srgb, var(--red) 13%, transparent)' : 'transparent',
                    color: t[0] === '+' ? 'var(--green)' : t[0] === '-' ? 'var(--red)' : 'var(--muted)',
                }));
                return { path: f.path, lines, add: f.added ?? lines.filter((l) => l.t[0] === '+').length, del: f.removed ?? 0 };
            });
            return { ...base, files };
        }
        if (e.type === 'tool') return { ...base, ...p, target: p.target ?? toolTarget(p.input, store.project?.path) };
        return { ...base, ...p };
    }),
);
</script>

<template>
    <div v-for="e in rows" :key="e.id" style="display: flex; gap: 12px; align-items: flex-start">
        <span class="mono" style="font-size: 11px; color: var(--muted); width: 58px; flex: none; padding-top: 3px">{{ e.time }}</span>
        <div style="flex-grow: 1; min-width: 0">
            <div v-if="e.type === 'message'" style="font-size: 13px; line-height: 1.55">
                <!-- A short line sits next to the name, a longer answer goes below it. -->
                <div v-if="(e.text ?? '').trim().includes('\n')" :style="{ fontWeight: 600, color: e.color, marginBottom: '4px' }">{{ e.who }}</div>
                <span v-else :style="{ fontWeight: 600, color: e.color, float: 'left', marginRight: '6px' }">{{ e.who }}</span>
                <MarkdownText :text="e.text" />
            </div>

            <div v-else-if="e.type === 'tool'" style="display: flex; gap: 8px; align-items: center; flex-wrap: wrap; font-size: 12px">
                <span class="chip" style="color: var(--accent); font-weight: 600; font-size: 11px; padding: 0 7px">{{ e.name }}</span>
                <span class="mono" :title="e.input" style="overflow-wrap: anywhere">{{ e.target }}</span>
                <span v-if="e.result" style="color: var(--muted)">{{ e.result }}</span>
            </div>

            <div v-else-if="e.type === 'command'" class="mono" style="font-size: 12px; background: var(--code); border: 1px solid var(--border); border-radius: 8px; overflow: hidden">
                <div style="padding: 6px 10px; display: flex; justify-content: space-between; gap: 8px; border-bottom: 1px solid var(--border)">
                    <span style="overflow-wrap: anywhere"><span style="color: var(--green)">$</span> {{ e.command }}</span>
                    <span v-if="e.exit_code != null" :style="{ color: e.exit_code === 0 ? 'var(--green)' : 'var(--red)', flex: 'none' }">exit {{ e.exit_code }}</span>
                </div>
                <div v-if="e.output" style="padding: 6px 10px; white-space: pre-wrap; color: var(--muted); line-height: 1.5; max-height: 180px; overflow: auto">{{ e.output }}</div>
            </div>

            <template v-else-if="e.type === 'diff'">
                <div v-for="f in e.files" :key="f.path" class="mono" style="font-size: 12px; background: var(--code); border: 1px solid var(--border); border-radius: 8px; overflow: hidden; margin-bottom: 6px">
                    <div style="padding: 6px 10px; border-bottom: 1px solid var(--border); display: flex; justify-content: space-between; gap: 8px">
                        <span style="overflow-wrap: anywhere">{{ f.path }}</span>
                        <span><span style="color: var(--green)">+{{ f.add }}</span><span v-if="f.del" style="color: var(--red)"> -{{ f.del }}</span></span>
                    </div>
                    <div v-if="f.lines.length" style="overflow-x: auto; max-height: 220px">
                        <div v-for="(l, i) in f.lines" :key="i" :style="{ padding: '1px 10px', whiteSpace: 'pre', background: l.bg, color: l.color }">{{ l.t }}</div>
                    </div>
                </div>
            </template>

            <div v-else-if="e.type === 'you'" style="font-size: 13px; line-height: 1.55; background: color-mix(in srgb, var(--amber) 14%, transparent); border-radius: 10px; padding: 10px 12px">
                <span style="font-weight: 700; color: var(--amber)">You stepped in:</span> {{ e.text }}
                <span style="color: var(--muted)"> (reaches the agent at its next step)</span>
            </div>

            <div v-else-if="e.type === 'error'" style="font-size: 13px; color: var(--red)">{{ e.text }}</div>
            <div v-else-if="e.type === 'usage'" class="mono" style="font-size: 11px; color: var(--muted)">{{ ((e.tokens_in ?? 0) / 1000).toFixed(1) }}k in · {{ ((e.tokens_out ?? 0) / 1000).toFixed(1) }}k out</div>
            <!-- Red status: the git guard (agent moved HEAD or the branch) or Stop (which signal ended the agent). -->
            <div v-else-if="e.tone === 'red'" role="status" style="font-size: 13px; font-weight: 600; color: var(--red); background: color-mix(in srgb, var(--red) 10%, transparent); border-radius: 8px; padding: 6px 10px">
                {{ e.text }}<span v-if="e.signal" class="mono" style="font-weight: 400"> · {{ e.signal }}</span>
            </div>
            <div v-else style="font-size: 12px; color: var(--muted)">{{ e.text ?? e.type }}</div>
        </div>
    </div>
</template>
