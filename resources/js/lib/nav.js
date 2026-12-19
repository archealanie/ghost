import { computed } from 'vue';
import { useRoute, useRouter } from 'vue-router';

/*
 * Back buttons for pages you dig into. A page reached through a link inside another page gets
 * "← Back to <that page>"; a page you opened from the sidebar is a starting point and gets none
 * (or its fallback). Each history entry remembers which it was, so browser back/forward agree.
 */

let topLevelAt = 0;

/** Call on a sidebar click: the next navigation starts fresh instead of digging in. */
export function markTopLevel() {
    topLevelAt = Date.now();
}

export function installNav(router) {
    router.afterEach((to, from, failure) => {
        // A sidebar click counts for the one navigation it starts, even a slow one; one that
        // went nowhere (already on that page) must not carry over to the next click.
        const top = topLevelAt > 0 && Date.now() - topLevelAt < 15000;
        topLevelAt = 0;
        if (failure) return;
        // Decided once, when the entry is made. Reload, browser back/forward and replace (filters,
        // tabs) keep the entry's flag, so Back does not appear or vanish on its own.
        if (typeof window.history.state?.ghostTop === 'boolean') return;
        window.history.replaceState({ ...window.history.state, ghostTop: top }, '');
    });
}

const NAMES = {
    '/': 'Organization',
    '/projects': 'Projects',
    '/tuning': 'Tuning',
    '/workflow': 'Workflow',
    '/activity': 'Live activity',
    '/agents': 'Agents',
    '/memory': 'Memory',
    '/runs': 'Runs',
    '/engines': 'Engines',
    '/settings': 'Settings',
};

function nameOf(url) {
    const [path, rest = ''] = url.split('?');
    const query = new URLSearchParams(rest.split('#')[0]);
    if (/^\/projects\/\d+/.test(path)) return query.get('story') ? `story ${query.get('story')}` : 'Project dashboard';
    if (path === '/runs' && query.get('tab') === 'findings') return 'Review rounds';
    return NAMES[path] ?? 'previous page';
}

/**
 * @param {() => ({ to: any, label: string } | null)} fallback  where Back goes when you did not dig in from another page
 */
export function useBack(fallback = () => null) {
    const route = useRoute();
    const router = useRouter();

    const target = computed(() => {
        void route.fullPath; // re-read the history entry on every navigation
        const state = window.history.state ?? {};
        const back = typeof state.back === 'string' ? state.back : null;
        if (back && !state.ghostTop && back.split(/[?#]/)[0] !== route.path) {
            return { history: true, label: nameOf(back) };
        }
        return fallback();
    });

    function goBack() {
        if (!target.value) return;
        if (target.value.history) router.back();
        else router.push(target.value.to);
    }

    return { target, goBack };
}
