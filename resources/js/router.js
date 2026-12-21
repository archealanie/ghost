import { createRouter, createWebHistory } from 'vue-router';
import OrganizationPage from './pages/OrganizationPage.vue';
import ProjectsPage from './pages/ProjectsPage.vue';

const router = createRouter({
    history: createWebHistory(),
    routes: [
        { path: '/', name: 'organization', component: OrganizationPage },
        { path: '/projects', name: 'projects', component: ProjectsPage },
        { path: '/projects/:id(\\d+)', name: 'project-dashboard', component: () => import('./pages/ProjectDashboardPage.vue') },
        // Requests start in chat; the phase options to pick from live on the Tuning page.
        { path: '/tuning', name: 'tuning', component: () => import('./pages/TuningPage.vue') },
        { path: '/request', redirect: '/tuning' },
        // One page shows a run: its stages and each stage's log. ?request=<id> opens an older one.
        { path: '/workflow', redirect: '/activity' },
        { path: '/activity', name: 'activity', component: () => import('./pages/ActivityPage.vue') },
        { path: '/agents', name: 'agents', component: () => import('./pages/AgentsPage.vue') },
        { path: '/memory', name: 'memory', component: () => import('./pages/MemoryPage.vue') },
        { path: '/runs', name: 'runs', component: () => import('./pages/RunsPage.vue') },
        { path: '/engines', name: 'engines', component: () => import('./pages/EnginesPage.vue') },
        { path: '/settings', name: 'settings', component: () => import('./pages/SettingsPage.vue') },
        { path: '/:pathMatch(.*)*', redirect: '/' },
    ],
});

// A rebuild renames the page files, so a tab opened before it asks for files that are gone. Load the
// page you clicked from the server instead: that brings the new build. At most once every 10 seconds,
// so a file that is really missing shows its error and never reloads in a loop.
const STALE_BUILD = /dynamically imported module|module script failed|unable to preload css/i;
const RELOADED_AT = 'ghost.reloaded-at';

router.onError((error, to) => {
    if (!STALE_BUILD.test(error?.message ?? '')) return;
    if (Date.now() - Number(sessionStorage.getItem(RELOADED_AT) ?? 0) < 10_000) return;
    sessionStorage.setItem(RELOADED_AT, String(Date.now()));
    window.location.assign(to.fullPath);
});

export default router;
