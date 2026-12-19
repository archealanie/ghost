<script setup>
import { ref } from 'vue';
import { ago } from '../lib/format';
import { STEP_LABELS } from '../lib/agents';

// Shown when you typed "continue", "retry"… and Ghost is not sure which run you mean.
// Pick a run to continue it, send your text as a new request, or say what you meant under Other.
const props = defineProps({
    text: { type: String, required: true },
    reason: { type: String, default: '' },
    choices: { type: Array, default: () => [] },
    busy: { type: Boolean, default: false },
});
const emit = defineEmits(['pick', 'new', 'other', 'cancel']);
const other = ref('');
const showOther = ref(false);
const STATUS = { failed: ['Failed', 'var(--red)'], stopped: ['Stopped', 'var(--muted)'], paused: ['Paused', 'var(--amber)'] };
</script>

<template>
    <div role="dialog" aria-label="Which run do you mean?" class="cc">
        <div style="font-size: 13px; font-weight: 600">{{ props.reason || 'Which run do you mean?' }}</div>

        <button v-for="c in props.choices" :key="c.id" type="button" class="cc-opt" :disabled="props.busy" @click="emit('pick', c.id)">
            <span style="display: flex; justify-content: space-between; gap: 10px; align-items: baseline">
                <span style="font-weight: 600; overflow: hidden; text-overflow: ellipsis; white-space: nowrap">Continue #{{ c.id }} · {{ c.title }}</span>
                <span class="cc-status" :style="{ color: (STATUS[c.status] ?? [c.status, 'var(--muted)'])[1] }">{{ (STATUS[c.status] ?? [c.status])[0] }}</span>
            </span>
            <span style="font-size: 12px; color: var(--muted)">
                From {{ STEP_LABELS[c.step] ?? c.step }}<template v-if="c.story"> · story {{ c.story }}</template> · {{ ago(c.updated_at) }}
            </span>
            <span v-if="c.reason" style="font-size: 12px; color: var(--muted); overflow: hidden; text-overflow: ellipsis; white-space: nowrap">{{ c.reason }}</span>
        </button>

        <button type="button" class="cc-opt" :disabled="props.busy" @click="emit('new')">
            <span style="font-weight: 600">Start a new request with this text</span>
            <span style="font-size: 12px; color: var(--muted); overflow: hidden; text-overflow: ellipsis; white-space: nowrap">“{{ props.text }}”</span>
        </button>

        <button v-if="!showOther" type="button" class="cc-opt" :disabled="props.busy" @click="showOther = true">
            <span style="font-weight: 600">Other…</span>
            <span style="font-size: 12px; color: var(--muted)">Say what you mean; it goes as a new request.</span>
        </button>
        <form v-else class="cc-other" @submit.prevent="other.trim() && emit('other', other.trim())">
            <label for="cc-other" class="lbl">What do you want Ghost to do?</label>
            <textarea id="cc-other" v-model="other" rows="2" placeholder="e.g. Finish the remaining UI stories of the dispute portal" />
            <div style="display: flex; gap: 8px; justify-content: flex-end">
                <button class="btn" type="button" style="min-height: 32px" @click="showOther = false">Back</button>
                <button class="btn btn-p" type="submit" style="min-height: 32px" :disabled="props.busy || other.trim().length < 5">Send</button>
            </div>
        </form>

        <div style="display: flex; justify-content: flex-end">
            <button class="btn" type="button" style="min-height: 30px; font-size: 12px" @click="emit('cancel')">Cancel</button>
        </div>
    </div>
</template>

<style scoped>
.cc { display: flex; flex-direction: column; gap: 8px; padding: 12px; border-radius: 10px; border: 1px solid color-mix(in srgb, var(--accent) 45%, var(--border)); background: color-mix(in srgb, var(--accent) 6%, var(--panel)); }
.cc-opt { font: inherit; text-align: left; display: flex; flex-direction: column; gap: 2px; padding: 9px 12px; border-radius: 8px; border: 1px solid var(--border); background: var(--panel); color: var(--text); cursor: pointer; min-width: 0; }
.cc-opt:hover:not(:disabled), .cc-opt:focus-visible { border-color: var(--accent); }
.cc-opt:disabled { opacity: 0.5; cursor: not-allowed; }
.cc-status { font-size: 12px; font-weight: 600; white-space: nowrap; }
.cc-other { display: flex; flex-direction: column; gap: 6px; padding: 10px 12px; border-radius: 8px; border: 1px solid var(--accent); background: var(--panel); }
.cc-other textarea { font: inherit; font-size: 13px; resize: vertical; border-radius: 8px; border: 1px solid var(--border); background: var(--panel2); color: var(--text); padding: 8px 10px; }
</style>
