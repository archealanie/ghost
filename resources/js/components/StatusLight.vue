<script setup>
import { computed } from 'vue';

const props = defineProps({ status: { type: String, default: 'idle' } });

const color = computed(
    () =>
        ({
            working: 'bg-sky-400 text-sky-400 animate-glow',
            waiting: 'bg-amber-400 text-amber-400 animate-glow',
            done: 'bg-emerald-400 text-emerald-400 shadow-[0_0_6px_1px_currentColor]',
            failed: 'bg-rose-500 text-rose-500 shadow-[0_0_6px_1px_currentColor]',
        })[props.status] ?? 'bg-slate-600 text-slate-600',
);
</script>

<template>
    <span class="inline-block size-2 shrink-0 rounded-full" :class="color" :title="status" />
</template>
