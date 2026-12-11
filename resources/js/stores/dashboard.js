import { defineStore } from 'pinia';
import { computed, ref } from 'vue';
import { echo } from '@laravel/echo-vue';
import { api } from '../lib/api';

const STREAM_LIMIT = 400;

export const useDashboardStore = defineStore('dashboard', () => {
    const projects = ref([]);
    const overview = ref(null);
    const projectId = ref(Number(localStorage.getItem('ghost.project')) || null);
    const project = ref(null);
    const agents = ref([]);
    const engineList = ref([]);
    const currentRequest = ref(null);
    const approvals = ref([]);
    const activity = ref([]);
    const stream = ref([]);
    const streamRunId = ref(null);
    const loading = ref(true);
    const connected = ref(false);
    let channelName = null;

    const runs = computed(() => currentRequest.value?.runs ?? []);
    const streamRun = computed(() => activity.value.find((r) => r.id === streamRunId.value) ?? null);
    const isBusy = computed(() => ['queued', 'running', 'needs_approval', 'paused'].includes(currentRequest.value?.status));
    const paused = computed(() => currentRequest.value?.status === 'paused' || !!currentRequest.value?.pause_requested);

    async function loadMeta() {
        const [a, e] = await Promise.all([api.get('/agents').catch(() => null), api.get('/engines').catch(() => null)]);
        if (a?.length) agents.value = a;
        if (e) engineList.value = e;
    }

    async function loadProjects() {
        const res = await api.raw('/projects').catch(() => ({ data: [], meta: null }));
        projects.value = res.data ?? [];
        overview.value = res.meta;
        if (!projects.value.find((p) => p.id === projectId.value)) projectId.value = projects.value[0]?.id ?? null;
    }

    async function load() {
        if (!projectId.value) {
            project.value = null;
            loading.value = false;
            return;
        }
        loading.value = true;
        try {
            const data = await api.get(`/projects/${projectId.value}/dashboard`);
            project.value = data.project;
            if (data.agents?.length) agents.value = data.agents;
            currentRequest.value = data.current_request;
            approvals.value = data.approvals;
            activity.value = data.activity;
            stream.value = data.stream;
            streamRunId.value = data.stream[0]?.run_id ?? data.activity[0]?.id ?? null;
            subscribe();
        } finally {
            loading.value = false;
        }
    }

    async function selectProject(id) {
        projectId.value = id;
        localStorage.setItem('ghost.project', String(id));
        await load();
    }

    function subscribe() {
        const name = `projects.${projectId.value}`;
        if (channelName === name) return;
        try {
            if (channelName) echo().leave(channelName);
            channelName = name;
            echo().channel(name).listen('.activity', ({ kind, data }) => apply(kind, data));
            const conn = echo().connector?.pusher?.connection;
            conn?.bind('state_change', ({ current }) => (connected.value = current === 'connected'));
            connected.value = conn?.state === 'connected';
        } catch {
            connected.value = false;
        }
    }

    function upsert(list, item, { prepend = true } = {}) {
        const i = list.findIndex((x) => x.id === item.id);
        if (i >= 0) list.splice(i, 1, { ...list[i], ...item });
        else prepend ? list.unshift(item) : list.push(item);
    }

    function apply(kind, data) {
        switch (kind) {
            case 'run.event':
                if (data.run_id !== streamRunId.value) {
                    if (data.run_id < (streamRunId.value ?? 0)) return;
                    streamRunId.value = data.run_id;
                    stream.value = [];
                }
                stream.value.push(data);
                if (stream.value.length > STREAM_LIMIT) stream.value.splice(0, stream.value.length - STREAM_LIMIT);
                break;

            case 'run.updated':
                upsert(activity.value, data);
                if (currentRequest.value?.id === data.work_request_id) {
                    currentRequest.value.runs ??= [];
                    upsert(currentRequest.value.runs, data, { prepend: false });
                }
                if (data.status === 'running' && data.id > (streamRunId.value ?? 0)) {
                    streamRunId.value = data.id;
                    stream.value = [];
                }
                break;

            case 'request.updated':
                if (!currentRequest.value || data.id >= currentRequest.value.id) {
                    const keep = currentRequest.value?.id === data.id ? currentRequest.value : { runs: [], approvals: [] };
                    currentRequest.value = { ...keep, ...data, runs: keep.runs, approvals: keep.approvals };
                }
                break;

            case 'approval.updated':
                if (data.status === 'pending') upsert(approvals.value, data);
                else approvals.value = approvals.value.filter((a) => a.id !== data.id);
                if (currentRequest.value?.id === data.work_request_id) {
                    currentRequest.value.approvals ??= [];
                    upsert(currentRequest.value.approvals, data, { prepend: false });
                }
                break;
        }
    }

    async function submitRequest({ body, type = 'auto', engineMode = 'auto', gates = undefined, budget = undefined, agents: agentOverrides = undefined, project = null }) {
        const pid = project ?? projectId.value;
        if (pid !== projectId.value) await selectProject(pid);
        const created = await api.post(`/projects/${pid}/requests`, { body, type, engine_mode: engineMode, gates, budget_tokens: budget, agents: agentOverrides });
        currentRequest.value = { ...created, runs: [], approvals: [] };
        return created;
    }

    async function decide(approval, approved, feedback = null) {
        await api.post(`/approvals/${approval.id}/decision`, { approved, feedback });
        approvals.value = approvals.value.filter((a) => a.id !== approval.id);
        await load();
    }

    async function control(action, payload = {}) {
        if (!currentRequest.value) return;
        const updated = await api.post(`/requests/${currentRequest.value.id}/${action}`, payload);
        currentRequest.value = { ...currentRequest.value, ...updated, runs: currentRequest.value.runs, approvals: currentRequest.value.approvals };
    }
    const togglePause = () => control(paused.value ? 'resume' : 'pause');

    const scan = (path) => api.post('/projects/scan', { path });

    async function onboard(path, name = null, engine = 'claude', trust = false, gitInit = false, index = true) {
        const created = await api.post('/projects', { path, name, default_engine: engine, trust, git_init: gitInit, index });
        await loadProjects();
        await selectProject(created.id);
        return created;
    }

    return {
        projects, overview, projectId, project, agents, engineList, currentRequest, approvals, activity, stream, streamRunId, loading, connected,
        runs, streamRun, isBusy, paused,
        loadMeta, loadProjects, load, selectProject, submitRequest, decide, control, togglePause, scan, onboard, apply,
    };
});
