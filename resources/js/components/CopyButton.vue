<script setup>
import { ref } from 'vue';
import { copyText } from '../lib/git';

const props = defineProps({ text: { type: String, required: true }, label: { type: String, default: 'Copy' } });
const done = ref(false);

async function copy() {
    done.value = await copyText(props.text);
    setTimeout(() => (done.value = false), 1500);
}
</script>

<template>
    <button type="button" class="btn" :aria-label="`${label}: ${text.slice(0, 40)}`" style="min-height: 30px; padding: 0 10px; font-size: 12px; flex: none" @click="copy">{{ done ? 'Copied' : label }}</button>
</template>
