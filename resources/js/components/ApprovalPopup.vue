<script setup>
// A new approval (gate, handoff, environment, design) opens by itself, wherever you are.
// Closing it leaves it in "Needs you", to decide later.
import { ref, watch } from 'vue';
import { storeToRefs } from 'pinia';
import { useDashboardStore } from '../stores/dashboard';
import ApprovalModal from './ApprovalModal.vue';

const store = useDashboardStore();
const { approvals, loading } = storeToRefs(store);

const open = ref(null);
const seen = new Set();
// Only approvals that arrive while you are here: not the ones already waiting when the page loads.
const FRESH_MS = 2 * 60 * 1000;
watch(
    () => approvals.value.map((a) => a.id).join(),
    () => {
        const fresh = approvals.value.filter((a) => !seen.has(a.id));
        fresh.forEach((a) => seen.add(a.id));
        if (loading.value) return;
        const next = fresh.find((a) => Date.now() - new Date(a.created_at).getTime() < FRESH_MS);
        if (next && !open.value) open.value = next;
        // Decided elsewhere (another tab, the Needs you list): close it here too.
        if (open.value && !approvals.value.some((a) => a.id === open.value.id)) open.value = null;
    },
    { immediate: true },
);

async function decide(d) {
    await store.decide(open.value, d.approved, d.feedback, d.extra);
    open.value = null;
}
</script>

<template>
    <ApprovalModal v-if="open" :approval="open" :decide="decide" @close="open = null" />
</template>
