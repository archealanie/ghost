import { computed, ref } from 'vue';

const theme = ref(localStorage.getItem('aiw-theme') || 'dark');

export function useTheme() {
    const toggle = () => {
        theme.value = theme.value === 'dark' ? 'light' : 'dark';
        localStorage.setItem('aiw-theme', theme.value);
    };
    return { theme, rootClass: computed(() => `aiw aiw-${theme.value}`), themeLabel: computed(() => (theme.value === 'dark' ? 'Light' : 'Dark')), toggle };
}
