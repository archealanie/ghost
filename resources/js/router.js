import { createRouter, createWebHistory } from 'vue-router';
import OrganizationPage from './pages/OrganizationPage.vue';
import ProjectsPage from './pages/ProjectsPage.vue';

export default createRouter({
    history: createWebHistory(),
    routes: [
        { path: '/', name: 'organization', component: OrganizationPage },
        { path: '/projects', name: 'projects', component: ProjectsPage },
        { path: '/projects/:id(\\d+)', name: 'project-dashboard', component: () => import('./pages/ProjectDashboardPage.vue') },
        // Requests start in chat; their run settings live on the Tuning page.
        { path: '/tuning', name: 'tuning', component: () => import('./pages/TuningPage.vue') },
        { path: '/request', redirect: '/tuning' },
        { path: '/workflow', name: 'workflow', component: () => import('./pages/WorkflowPage.vue') },
        { path: '/activity', name: 'activity', component: () => import('./pages/ActivityPage.vue') },
        { path: '/agents', name: 'agents', component: () => import('./pages/AgentsPage.vue') },
        { path: '/memory', name: 'memory', component: () => import('./pages/MemoryPage.vue') },
        { path: '/runs', name: 'runs', component: () => import('./pages/RunsPage.vue') },
        { path: '/engines', name: 'engines', component: () => import('./pages/EnginesPage.vue') },
        { path: '/settings', name: 'settings', component: () => import('./pages/SettingsPage.vue') },
        { path: '/:pathMatch(.*)*', redirect: '/' },
    ],
});
