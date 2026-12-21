<script setup>
import { computed, onMounted, ref } from 'vue';
import { api } from '../lib/api';
import { ENGINE_LABELS, STEP_LABELS } from '../lib/agents';

/** Input, cached and output tokens of every agent run in one request, with the total. */
const props = defineProps({ requestId: { type: Number, required: true } });

const runs = ref(null);
const error = ref('');

const num = (n) => (n ?? 0).toLocaleString('en-US');
const sum = (key) => (runs.value ?? []).reduce((n, r) => n + (r[key] ?? 0), 0);
const total = computed(() => ({ in: sum('tokens_in'), cached: sum('tokens_cached'), out: sum('tokens_out') }));
const stats = computed(() => [
    ['Input', total.value.in, 'cached included'],
    ['Cached input', total.value.cached, 're-read by the agent'],
    ['Fresh input', total.value.in - total.value.cached, 'input minus cached'],
    ['Output', total.value.out, 'written by the agent'],
]);

onMounted(async () => {
    try {
        runs.value = (await api.get(`/requests/${props.requestId}`)).runs ?? [];
    } catch (e) {
        error.value = e.message;
    }
});
</script>

<template>
    <p v-if="error" role="alert" style="margin: 0; color: var(--red); font-size: 13px">{{ error }}</p>
    <p v-else-if="!runs" style="margin: 0; color: var(--muted); font-size: 13px">Loading tokens…</p>
    <p v-else-if="!runs.length" style="margin: 0; color: var(--muted); font-size: 13px">No agent has run yet, so no tokens were used.</p>
    <div v-else style="display: flex; flex-direction: column; gap: 14px">
        <div style="display: flex; gap: 28px; flex-wrap: wrap">
            <div v-for="[label, value, hint] in stats" :key="label">
                <div style="font-size: 12px; color: var(--muted)">{{ label }}</div>
                <div class="mono" style="font-size: 16px; font-weight: 600">{{ num(value) }}</div>
                <div style="font-size: 11px; color: var(--muted)">{{ hint }}</div>
            </div>
        </div>
        <div style="max-height: 360px; overflow: auto">
            <table style="width: 100%; border-collapse: collapse; font-size: 12px">
                <thead>
                    <tr style="text-align: left; color: var(--muted)">
                        <th style="padding: 6px 8px 6px 0; font-weight: 600">Step</th><th style="padding: 6px 8px; font-weight: 600">Agent</th><th style="padding: 6px 8px; font-weight: 600">Engine</th><th style="padding: 6px 8px; font-weight: 600">Status</th>
                        <th style="padding: 6px 8px; font-weight: 600; text-align: right">Input</th><th style="padding: 6px 8px; font-weight: 600; text-align: right">Cached</th><th style="padding: 6px 8px; font-weight: 600; text-align: right">Output</th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="r in runs" :key="r.id" style="border-top: 1px solid var(--border)">
                        <td style="padding: 6px 8px 6px 0">{{ STEP_LABELS[r.step] ?? r.step }}<span v-if="r.story" style="color: var(--muted)"> · story {{ r.story }}</span></td>
                        <td style="padding: 6px 8px">{{ r.agent_name }}</td>
                        <td style="padding: 6px 8px">{{ ENGINE_LABELS[r.engine] ?? r.engine }}<span v-if="r.model" style="color: var(--muted)"> · <span class="mono">{{ r.model }}</span></span></td>
                        <td style="padding: 6px 8px" :style="{ color: r.status === 'failed' ? 'var(--red)' : 'var(--muted)' }">{{ r.status }}</td>
                        <td class="mono" style="padding: 6px 8px; text-align: right">{{ num(r.tokens_in) }}</td>
                        <td class="mono" style="padding: 6px 8px; text-align: right; color: var(--muted)">{{ num(r.tokens_cached) }}</td>
                        <td class="mono" style="padding: 6px 8px; text-align: right">{{ num(r.tokens_out) }}</td>
                    </tr>
                </tbody>
            </table>
        </div>
    </div>
</template>
