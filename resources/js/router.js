import { createRouter, createWebHistory } from 'vue-router';
import OrganizationPage from './pages/OrganizationPage.vue';
import ProjectsPage from './pages/ProjectsPage.vue';

export default createRouter({
    history: createWebHistory(),
    routes: [
        { path: '/', name: 'organization', component: OrganizationPage },
        { path: '/projects', name: 'projects', component: ProjectsPage },
        { path: '/request', name: 'request', component: () => import('./pages/RequestPage.vue') },
        { path: '/workflow', name: 'workflow', component: () => import('./pages/WorkflowPage.vue') },
        { path: '/activity', name: 'activity', component: () => import('./pages/ActivityPage.vue') },
        { path: '/agents', name: 'agents', component: () => import('./pages/AgentsPage.vue') },
        { path: '/memory', name: 'memory', component: () => import('./pages/MemoryPage.vue') },
        { path: '/runs', name: 'runs', component: () => import('./pages/RunsPage.vue') },
        { path: '/settings', name: 'settings', component: () => import('./pages/SettingsPage.vue') },
        { path: '/:pathMatch(.*)*', redirect: '/' },
    ],
});
