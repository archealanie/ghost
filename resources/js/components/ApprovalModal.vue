<script setup>
import { computed, ref } from 'vue';

const props = defineProps({
    approval: { type: Object, required: true },
    decide: { type: Function, required: true },
});
defineEmits(['close']);

const feedback = ref('');
const busy = ref(false);
const error = ref('');

// Reject without feedback means something different per gate; feedback always means "redo it this way".
const LABELS = {
    final: ['Approve', 'Reject run'],
    loop: ['Try another round', 'Continue anyway'],
    review: ['Send back to fix', 'Ignore findings'],
    budget: ['Raise budget and continue', 'Stop run'],
};
const labels = computed(() => LABELS[props.approval.kind] ?? ['Approve', 'Reject']);
const rejectLabel = computed(() => (feedback.value.trim() ? 'Request changes' : labels.value[1]));

async function submit(approved) {
    if (!approved && !feedback.value.trim() && !LABELS[props.approval.kind]) {
        error.value = 'Tell Ghost what to change.';
        return;
    }
    busy.value = true;
    error.value = '';
    try {
        await props.decide({ approved, feedback: feedback.value.trim() || null });
    } catch (e) {
        error.value = e.message;
    } finally {
        busy.value = false;
    }
}
</script>

<template>
    <div role="dialog" aria-modal="true" :aria-label="approval.title" style="position: fixed; inset: 0; z-index: 50; display: grid; place-items: center; padding: 24px; background: color-mix(in srgb, var(--bg) 70%, transparent)" @click.self="$emit('close')">
        <div class="card" style="width: 100%; max-width: 820px; max-height: 85vh; display: flex; flex-direction: column; box-shadow: 0 20px 60px rgba(0, 0, 0, 0.45)">
            <header style="display: flex; justify-content: space-between; align-items: center; gap: 12px; padding: 14px 18px; border-bottom: 1px solid var(--border)">
                <div>
                    <div class="lbl" style="color: var(--amber)">Gate · {{ approval.kind }}</div>
                    <h2 style="margin: 2px 0 0; font-size: 16px">{{ approval.title }}</h2>
                </div>
                <button type="button" class="btn" aria-label="Close" style="min-height: 32px" @click="$emit('close')">Close</button>
            </header>
            <pre class="mono" style="flex: 1 1 auto; min-height: 0; overflow: auto; margin: 0; padding: 16px 18px; font-size: 12.5px; line-height: 1.55; white-space: pre-wrap; background: var(--code)">{{ approval.details }}</pre>
            <footer style="display: flex; flex-direction: column; gap: 10px; padding: 14px 18px; border-top: 1px solid var(--border)">
                <label for="gate-feedback" class="sr-only">Feedback</label>
                <textarea id="gate-feedback" v-model="feedback" rows="2" placeholder="Feedback for the agent (needed to request changes)…" />
                <p v-if="error" style="margin: 0; color: var(--red); font-size: 13px">{{ error }}</p>
                <div style="display: flex; gap: 8px; justify-content: flex-end">
                    <button class="btn" type="button" :disabled="busy" @click="submit(false)">{{ rejectLabel }}</button>
                    <button class="btn btn-p" type="button" :disabled="busy" @click="submit(true)">{{ labels[0] }}</button>
                </div>
            </footer>
        </div>
    </div>
</template>
