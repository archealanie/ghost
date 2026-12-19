<script setup>
import { useBack } from '../lib/nav';

// "← Back to <page>": the page you dug in from, else `fallback` ({ to, label }), else nothing.
const props = defineProps({ fallback: { type: Object, default: null } });
const { target, goBack } = useBack(() => props.fallback);
</script>

<template>
    <button v-if="target" type="button" class="backbtn" @click="goBack">
        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M15 18l-6-6 6-6" /></svg>Back to {{ target.label }}
    </button>
</template>

<style scoped>
.backbtn { font: inherit; font-size: 13px; font-weight: 500; width: fit-content; display: inline-flex; align-items: center; gap: 4px; margin-left: -4px; padding: 4px 8px 4px 4px; min-height: 32px; border: 0; border-radius: 6px; background: none; color: var(--accent); cursor: pointer; }
.backbtn:hover { background: color-mix(in srgb, var(--accent) 10%, transparent); }
.backbtn:focus-visible { outline: 2px solid var(--accent); outline-offset: 1px; }
</style>
