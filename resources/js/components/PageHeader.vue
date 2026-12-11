<script setup>
import { useTheme } from '../composables/useTheme';

defineProps({ title: { type: String, required: true }, sub: { type: String, default: '' }, size: { type: Number, default: 24 } });
const { themeLabel, toggle } = useTheme();
</script>

<template>
    <header style="display: flex; flex-wrap: wrap; align-items: flex-end; justify-content: space-between; gap: 16px">
        <div>
            <h1 :style="{ margin: 0, fontSize: `${size}px`, fontWeight: 700, letterSpacing: '-0.01em' }">{{ title }}</h1>
            <p v-if="sub" style="margin: 4px 0 0; color: var(--muted)">{{ sub }}</p>
        </div>
        <div style="display: flex; gap: 8px; flex-wrap: wrap">
            <button class="btn" type="button" aria-label="Toggle light and dark theme" @click="toggle">
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="M21 13A9 9 0 1 1 11 3a7 7 0 0 0 10 10z" /></svg>{{ themeLabel }}
            </button>
            <slot name="actions" />
        </div>
    </header>
</template>
