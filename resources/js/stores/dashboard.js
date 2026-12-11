import { defineStore } from 'pinia';
import { computed, ref } from 'vue';
import { echo } from '@laravel/echo-vue';
import { api } from '../lib/api';

const STREAM_LIMIT = 300;

export const useDashboardStore = defineStore('dashboard', () => {
    const projects = ref([]);
    const projectId = ref(Number(localStorage.getItem('ghost.project')) || null);
    const project = ref(null);
    const agents = ref([]);
    const engines = ref({});
    const currentRequest = ref(null);
    const approvals = ref([]);
    const activity = ref([]);
    const stream = ref([]);
    const streamRunId = ref(null);
    const loading = ref(false);
    const connected = ref(false);
    let channelName = null;

    const runs = computed(() => currentRequest.value?.runs ?? []);
    const streamRun = computed(() => activity.value.find((r) => r.id === streamRunId.value) ?? null);
    const isBusy = computed(() => ['queued', 'running', 'needs_approval'].includes(currentRequest.value?.status));

    /** idle | working | done | waiting | failed, from the current request's runs. */
    const agentStatus = computed(() => {
        const status = {};
        const pendingRunIds = new Set(approvals.value.map((a) => a.agent_run_id));
        for (const run of [...runs.value].sort((a, b) => a.id - b.id)) {
            if (!run.agent_key) continue;
            status[run.agent_key] =
                run.status === 'running' ? 'working' : run.status === 'failed' ? 'failed' : 'done';
        }
        if (currentRequest.value?.status === 'needs_approval') {
            const last = [...runs.value].sort((a, b) => b.id - a.id)[0];
            if (last?.agent_key) status[last.agent_key] = 'waiting';
        }
        return status;
    });

    async function loadProjects() {
        projects.value = await api.get('/projects');
        if (!projects.value.find((p) => p.id === projectId.value)) {
            projectId.value = projects.value[0]?.id ?? null;
        }
    }

    async function load() {
        if (!projectId.value) return;
        loading.value = true;
        try {
            const data = await api.get(`/projects/${projectId.value}/dashboard`);
            project.value = data.project;
            agents.value = data.agents;
            engines.value = data.engines;
            currentRequest.value = data.current_request;
            approvals.value = data.approvals;
            activity.value = data.activity;
            stream.value = data.stream;
            streamRunId.value = data.activity[0]?.id ?? null;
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
        if (channelName) echo().leave(channelName);
        channelName = name;
        echo().channel(name).listen('.activity', ({ kind, data }) => apply(kind, data));
        const conn = echo().connector?.pusher?.connection;
        conn?.bind('state_change', ({ current }) => (connected.value = current === 'connected'));
        connected.value = conn?.state === 'connected';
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
                break;
        }
    }

    async function submitRequest(body, engineMode) {
        const created = await api.post(`/projects/${projectId.value}/requests`, { body, engine_mode: engineMode });
        currentRequest.value = { ...created, runs: [], approvals: [] };
        return created;
    }

    async function decide(approval, approved, feedback = null) {
        await api.post(`/approvals/${approval.id}/decision`, { approved, feedback });
        approvals.value = approvals.value.filter((a) => a.id !== approval.id);
    }

    async function onboard(path, name, engine) {
        const created = await api.post('/projects', { path, name: name || null, default_engine: engine });
        await loadProjects();
        await selectProject(created.id);
        return created;
    }

    return {
        projects, projectId, project, agents, engines, currentRequest, approvals, activity, stream, streamRunId,
        loading, connected, runs, streamRun, isBusy, agentStatus,
        loadProjects, load, selectProject, submitRequest, decide, onboard, apply,
    };
});
