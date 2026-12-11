import { createRouter, createWebHistory } from 'vue-router';
import OrganizationPage from './pages/OrganizationPage.vue';
import ProjectsPage from './pages/ProjectsPage.vue';

export default createRouter({
    history: createWebHistory(),
    routes: [
        { path: '/', name: 'organization', component: OrganizationPage },
        { path: '/projects', name: 'projects', component: ProjectsPage },
    ],
});
