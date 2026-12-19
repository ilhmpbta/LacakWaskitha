import type Echo from 'laravel-echo';
import { computed, onMounted, onUnmounted, ref, watch, type Ref } from 'vue';
import { useAttackSimulation } from '@/composables/useAttackSimulation';
import { demoMode } from '@/composables/useDemoMode';
import { useEcho } from '@/composables/useEcho';
import type { IncidentTriggeredData, NormalizedLog } from '@/types/soc';

type EchoInstance = Echo<'reverb'>;

/** Payload dari backend — dibungkus .listen('.LogIngested') jadi class event. */
interface LogIngestedPayload {
    log: NormalizedLog;
}

export interface UseSocChannelOptions {
    maxLogs?: number;
    maxIncidents?: number;
    initialLogs?: NormalizedLog[];
    initialIncidents?: IncidentTriggeredData[];
}

export interface UseSocChannelReturn {
    logs: Ref<NormalizedLog[]>;
    incidents: Ref<IncidentTriggeredData[]>;
    isConnected: Ref<boolean>;
    paused: Ref<boolean>;
    togglePause: () => void;
    clearLogs: () => void;
}

const logs = ref<NormalizedLog[]>([]);
const incidents = ref<IncidentTriggeredData[]>([]);
const paused = ref(false);

let maxLogs = 1_000;
let maxIncidents = 50;

const POLL_INTERVAL_MS = 5_000;

let echoSubscribed = false;
let subscribedEcho: EchoInstance | null = null;
let unsubSimLog: (() => void) | null = null;
let unsubSimIncident: (() => void) | null = null;
let pollTimer: ReturnType<typeof setInterval> | null = null;
let mountedConsumers = 0;

const mergeLogs = (
    persisted: NormalizedLog[],
    current: NormalizedLog[],
    maxEntries: number,
): NormalizedLog[] => {
    const merged = new Map<string, NormalizedLog>();
    for (const log of [...persisted, ...current]) {
        merged.set(log.id, log);
    }

    return [...merged.values()]
        .sort((a, b) => a.timestamp.localeCompare(b.timestamp))
        .slice(-maxEntries);
};

const mergeIncidents = (
    persisted: IncidentTriggeredData[],
    current: IncidentTriggeredData[],
    maxEntries: number,
): IncidentTriggeredData[] => {
    const merged = new Map<string, IncidentTriggeredData>();
    for (const incident of [...persisted, ...current]) {
        // Live updates are more recent when the same incident arrives twice.
        merged.set(incident.incident_id, incident);
    }

    return [...merged.values()]
        .sort((a, b) => b.first_seen.localeCompare(a.first_seen))
        .slice(0, maxEntries);
};

const cleanupEcho = (): void => {
    if (subscribedEcho && echoSubscribed) {
        subscribedEcho.leave('soc-logs');
        subscribedEcho.leave('soc-incidents');
        echoSubscribed = false;
    }

    subscribedEcho = null;
};

const cleanupSim = (): void => {
    if (unsubSimLog) {
        unsubSimLog();
        unsubSimLog = null;
    }
    if (unsubSimIncident) {
        unsubSimIncident();
        unsubSimIncident = null;
    }
};

const subscribeEcho = (instance: EchoInstance): void => {
    if (echoSubscribed) return;
    echoSubscribed = true;
    subscribedEcho = instance;

    instance
        .channel('soc-logs')
        .listen('.LogIngested', (payload: LogIngestedPayload) => {
            if (paused.value) return;

            logs.value = mergeLogs([payload.log], logs.value, maxLogs);
        });

    // Public channel: soc-incidents
    instance
        .channel('soc-incidents')
        .listen('.IncidentTriggered', (payload: IncidentTriggeredData) => {
            incidents.value = mergeIncidents(
                [payload],
                incidents.value,
                maxIncidents,
            );
        });
};

const subscribeSim = (
    simulation: ReturnType<typeof useAttackSimulation>,
): void => {
    if (unsubSimLog || unsubSimIncident) return;

    simulation.start();

    unsubSimLog = simulation.onLog((log: NormalizedLog) => {
        if (paused.value) return;

        logs.value = mergeLogs([log], logs.value, maxLogs);
    });

    unsubSimIncident = simulation.onIncident(
        (incident: IncidentTriggeredData) => {
            incidents.value = mergeIncidents(
                [incident],
                incidents.value,
                maxIncidents,
            );
        },
    );
};

const pollLogs = async (): Promise<void> => {
    try {
        const response = await fetch('/logs/feed', {
            headers: { Accept: 'application/json' },
        });

        if (!response.ok) {
            return;
        }

        const payload = (await response.json()) as {
            logs?: NormalizedLog[];
        };

        if (paused.value) return;

        logs.value = mergeLogs(payload.logs ?? [], logs.value, maxLogs);
    } catch {
        // A failed poll is not worth surfacing: the indicator already says
        // the connection is offline, and the next tick retries.
    }
};

const stopPolling = (): void => {
    if (pollTimer !== null) {
        clearInterval(pollTimer);
        pollTimer = null;
    }
};

const pollIncidents = async (): Promise<void> => {
    try {
        const response = await fetch('/incidents/feed', {
            headers: { Accept: 'application/json' },
        });

        if (!response.ok) {
            return;
        }

        const payload = (await response.json()) as {
            incidents?: IncidentTriggeredData[];
        };

        incidents.value = mergeIncidents(
            payload.incidents ?? [],
            incidents.value,
            maxIncidents,
        );
    } catch {
        // A failed poll is not worth surfacing: the indicator already says
        // the connection is offline, and the next tick retries.
    }
};

const pollOnce = (): void => {
    void pollLogs();
    void pollIncidents();
};

export function useSocChannel(
    options: UseSocChannelOptions = {},
): UseSocChannelReturn {
    maxLogs = Math.max(maxLogs, options.maxLogs ?? 0);
    maxIncidents = Math.max(maxIncidents, options.maxIncidents ?? 0);
    const initialLogs = options.initialLogs ?? [];
    const initialIncidents = options.initialIncidents ?? [];

    if (
        !demoMode.value &&
        (initialLogs.length > 0 || initialIncidents.length > 0)
    ) {
        logs.value = mergeLogs(initialLogs, logs.value, maxLogs);
        incidents.value = mergeIncidents(
            initialIncidents,
            incidents.value,
            maxIncidents,
        );
    }

    const { echo, connectionState, isConnected: echoIsConnected } = useEcho();
    const simulation = useAttackSimulation();

    const isConnected = computed(() =>
        demoMode.value ? simulation.isRunning.value : echoIsConnected.value,
    );

    const syncSource = (): void => {
        if (demoMode.value) {
            cleanupEcho();
            subscribeSim(simulation);

            return;
        }

        cleanupSim();
        simulation.stop();

        if (echo.value) {
            subscribeEcho(echo.value);
        }
    };

    const syncPolling = (): void => {
        const offline =
            !demoMode.value &&
            connectionState.value === 'offline' &&
            mountedConsumers > 0;

        if (offline && pollTimer === null) {
            pollOnce();
            pollTimer = setInterval(pollOnce, POLL_INTERVAL_MS);
        } else if (!offline && pollTimer !== null) {
            stopPolling();
        }
    };

    // The subscription is shared for the SPA lifetime. Leaving on component
    // unmount would run after the next Inertia page has already subscribed and
    // silently cut off the channel until a full page refresh.
    watch(
        [demoMode, echo, connectionState],
        () => {
            syncSource();
            syncPolling();
        },
        { immediate: true },
    );

    onMounted(() => {
        mountedConsumers++;
        syncPolling();
    });

    onUnmounted(() => {
        mountedConsumers = Math.max(0, mountedConsumers - 1);
        paused.value = false;

        if (mountedConsumers === 0) {
            stopPolling();
        }
    });

    return {
        logs,
        incidents,
        isConnected,
        paused,
        togglePause: () => {
            paused.value = !paused.value;
        },
        clearLogs: () => {
            logs.value = [];
        },
    };
}
