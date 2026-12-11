<script setup>
import { ref } from 'vue';

const props = defineProps({
    engines: { type: Object, required: true },
    disabled: { type: Boolean, default: false },
    send: { type: Function, required: true },
});

const body = ref('');
const engineMode = ref('auto');
const sending = ref(false);
const error = ref('');

async function submit() {
    if (!body.value.trim() || sending.value) return;
    sending.value = true;
    error.value = '';
    try {
        await props.send({ body: body.value.trim(), engineMode: engineMode.value });
        body.value = '';
    } catch (e) {
        error.value = e.message;
    } finally {
        sending.value = false;
    }
}
</script>

<template>
    <form class="rounded-xl border border-indigo-400/50 bg-slate-900/70 p-4" @submit.prevent="submit">
        <textarea
            v-model="body"
            rows="2"
            class="w-full resize-y bg-transparent text-sm placeholder:text-slate-500 focus:outline-none"
            placeholder="Describe the adjustment you need…"
            @keydown.meta.enter="submit"
            @keydown.ctrl.enter="submit"
        />
        <div class="mt-3 flex flex-wrap items-center gap-3">
            <select class="rounded-lg border border-slate-700 bg-slate-950 px-3 py-2 text-sm" disabled title="Feature and new-project workflows come after the MVP">
                <option>Adjustment</option>
            </select>
            <select v-model="engineMode" class="rounded-lg border border-slate-700 bg-slate-950 px-3 py-2 text-sm">
                <option value="auto">Auto: Ghost picks the engine per step</option>
                <option v-for="(label, key) in engines" :key="key" :value="key">Only {{ label }}</option>
            </select>
            <p v-if="error" class="text-sm text-rose-400">{{ error }}</p>
            <p v-else-if="disabled" class="text-sm text-slate-500">Ghost is busy on this project.</p>
            <button
                type="submit"
                :disabled="sending || disabled || !body.trim()"
                class="ml-auto rounded-lg bg-indigo-500 px-4 py-2 text-sm font-medium text-white hover:bg-indigo-400 disabled:opacity-40"
            >
                Send to Ghost
            </button>
        </div>
    </form>
</template>
