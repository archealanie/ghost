<script setup>
defineProps({ approvals: { type: Array, required: true } });
defineEmits(['open']);
</script>

<template>
    <section v-if="approvals.length" class="rounded-xl border border-amber-400/40 bg-amber-400/5 p-3">
        <header class="mb-2 flex items-center gap-2 text-sm font-semibold text-amber-300">
            <span class="size-2 animate-glow rounded-full bg-amber-400 text-amber-400" />Needs you
            <span class="ml-auto rounded-full bg-amber-400 px-1.5 text-xs text-slate-950">{{ approvals.length }}</span>
        </header>
        <button
            v-for="a in approvals"
            :key="a.id"
            type="button"
            class="flex w-full items-center justify-between rounded-md px-2 py-1.5 text-left text-sm text-slate-200 hover:bg-amber-400/10"
            @click="$emit('open', a)"
        >
            <span class="truncate">{{ a.title }}</span>
            <span class="text-xs text-amber-300">Review →</span>
        </button>
    </section>
</template>
