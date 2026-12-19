<script setup>
// "Runs on / Model / Access" for one agent. `rt` comes from runtimeFor() in lib/agents.js.
defineProps({
    rt: { type: Object, required: true },
    tier: { type: String, default: null },
    // Shown after the model, e.g. "used in the last run".
    note: { type: String, default: '' },
});
</script>

<template>
    <dl style="margin: 0; display: grid; grid-template-columns: auto 1fr; gap: 6px 12px; font-size: 13px">
        <dt style="color: var(--muted)">Runs on</dt>
        <dd style="margin: 0; display: flex; flex-wrap: wrap; align-items: center; gap: 6px; min-width: 0">
            <span style="font-weight: 600">{{ rt.product }}</span>
            <span v-if="rt.runs" class="chip mono" style="font-size: 11px">{{ rt.runs }}</span>
            <span v-if="rt.version" class="mono" style="font-size: 11px; color: var(--muted)">v{{ rt.version }}</span>
        </dd>
        <dt style="color: var(--muted)">Model</dt>
        <dd style="margin: 0; display: flex; flex-wrap: wrap; align-items: center; gap: 6px; min-width: 0">
            <span class="mono" style="font-weight: 600; overflow-wrap: anywhere">{{ rt.model }}</span>
            <span v-if="tier" style="font-size: 12px; color: var(--muted)">{{ tier }} tier{{ rt.effort ? ` · ${rt.effort} effort` : '' }}</span>
            <span v-if="note" style="font-size: 12px; color: var(--muted)">· {{ note }}</span>
        </dd>
        <template v-if="rt.access">
            <dt style="color: var(--muted)">Access</dt>
            <dd style="margin: 0; display: flex; align-items: center; gap: 6px; font-size: 12px">
                <span class="dot" :style="{ background: rt.accessColor }" />
                <RouterLink v-if="rt.accessColor === 'var(--amber)'" to="/engines" :style="{ color: rt.accessColor }">{{ rt.access }} · sign in</RouterLink>
                <span v-else :style="{ color: rt.accessColor }">{{ rt.access }}</span>
            </dd>
        </template>
    </dl>
</template>
