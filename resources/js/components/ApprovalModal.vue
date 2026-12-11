<script setup>
import { ref } from 'vue';

const props = defineProps({
    approval: { type: Object, required: true },
    decide: { type: Function, required: true },
});
defineEmits(['close']);

const feedback = ref('');
const busy = ref(false);
const error = ref('');

async function submit(approved) {
    if (!approved && !feedback.value.trim() && props.approval.kind === 'plan') {
        error.value = 'Tell Ghost what to change so it can re-plan.';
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
    <div class="fixed inset-0 z-50 grid place-items-center bg-slate-950/70 p-6" @click.self="$emit('close')">
        <div class="flex max-h-[85vh] w-full max-w-3xl flex-col rounded-xl border border-slate-700 bg-slate-900 shadow-2xl">
            <header class="flex items-center justify-between border-b border-slate-800 px-5 py-3">
                <h2 class="font-semibold text-white">{{ approval.title }}</h2>
                <button type="button" class="text-slate-400 hover:text-white" @click="$emit('close')">✕</button>
            </header>
            <pre class="min-h-0 flex-1 overflow-auto px-5 py-4 font-mono text-[13px] whitespace-pre-wrap text-slate-300">{{ approval.details }}</pre>
            <footer class="space-y-3 border-t border-slate-800 px-5 py-4">
                <textarea
                    v-model="feedback"
                    rows="2"
                    class="w-full rounded-lg border border-slate-700 bg-slate-950 px-3 py-2 text-sm focus:border-indigo-400 focus:outline-none"
                    :placeholder="approval.kind === 'plan' ? 'Feedback if you want a different plan…' : 'Ask for changes, or leave empty to reject as is…'"
                />
                <p v-if="error" class="text-sm text-rose-400">{{ error }}</p>
                <div class="flex justify-end gap-2">
                    <button type="button" :disabled="busy" class="rounded-lg border border-slate-700 px-4 py-2 text-sm hover:bg-slate-800" @click="submit(false)">
                        {{ approval.kind === 'plan' ? 'Re-plan' : feedback.trim() ? 'Request changes' : 'Reject' }}
                    </button>
                    <button type="button" :disabled="busy" class="rounded-lg bg-indigo-500 px-4 py-2 text-sm font-medium text-white hover:bg-indigo-400" @click="submit(true)">
                        {{ approval.kind === 'plan' ? 'Approve plan' : 'Accept changes' }}
                    </button>
                </div>
            </footer>
        </div>
    </div>
</template>
