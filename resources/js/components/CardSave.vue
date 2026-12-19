<script setup>
/**
 * Save row at the bottom of one card: shows only when that card has unsaved changes (or just saved,
 * or failed), so it is clear what the button saves.
 */
defineProps({
    dirty: { type: Boolean, default: false },
    busy: { type: Boolean, default: false },
    saved: { type: Boolean, default: false },
    error: { type: String, default: '' },
    label: { type: String, default: 'Save' },
});
const emit = defineEmits(['save', 'discard']);
</script>

<template>
    <div v-if="dirty || saved || error" class="cardsave">
        <p v-if="error" role="alert" class="msg" style="color: var(--red)">{{ error }}</p>
        <span v-else role="status" class="msg" :style="{ color: saved && !dirty ? 'var(--green)' : 'var(--muted)' }">{{ saved && !dirty ? 'Saved' : 'Unsaved changes' }}</span>
        <template v-if="dirty">
            <button class="btn" type="button" :disabled="busy" style="min-height: 32px" @click="emit('discard')">Discard</button>
            <button class="btn btn-p" type="button" :disabled="busy" style="min-height: 32px" @click="emit('save')">{{ busy ? 'Saving…' : label }}</button>
        </template>
    </div>
</template>

<style scoped>
.cardsave { flex-basis: 100%; display: flex; align-items: center; gap: 8px; flex-wrap: wrap; padding-top: 12px; border-top: 1px solid var(--border); }
.msg { margin: 0; flex: 1 1 auto; font-size: 13px; }
</style>
