import type Echo from 'laravel-echo';
import { computed, onUnmounted, ref, watch, type Ref } from 'vue';
import { useAttackSimulation } from '@/composables/useAttackSimulation';
import { demoMode } from '@/composables/useDemoMode';
import { useEcho } from '@/composables/useEcho';
import type { AgentExecutionUpdatedData, IncidentStatus } from '@/types/soc';

type EchoInstance = Echo<'reverb'>;

export interface AgentStep {
    step: number;
    thought: string;
    toolCalled: string | null;
    toolParameters: Record<string, unknown> | null;
    toolResult: string | null;
    status: IncidentStatus;
    timestamp: string;
}

interface AgentExecutionUpdatedPayload {
    incident_id: string;
    step: number;
    thought: string;
    tool_called: string | null;
    tool_parameters: Record<string, unknown> | null;
    tool_result: string | null;
    current_status: IncidentStatus;
}

const mergeSteps = (
    initial: AgentStep[],
    current: AgentStep[],
): AgentStep[] => {
    const merged = new Map<number, AgentStep>();
    for (const step of [...initial, ...current]) {
        merged.set(step.step, step);
    }

    return [...merged.values()].sort((a, b) => a.step - b.step);
};

export interface UseIncidentStreamReturn {
    steps: Ref<AgentStep[]>;
    status: Ref<IncidentStatus | null>;
    isConnected: Ref<boolean>;
    reset: () => void;
}

export interface UseIncidentStreamOptions {
    initialSteps?: AgentStep[];
    initialStatus?: IncidentStatus | null;
}

export function useIncidentStream(
    incidentId: string,
    options: UseIncidentStreamOptions = {},
): UseIncidentStreamReturn {
    const steps = ref<AgentStep[]>(mergeSteps(options.initialSteps ?? [], []));
    const status = ref<IncidentStatus | null>(
        options.initialStatus ?? options.initialSteps?.at(-1)?.status ?? null,
    );

    const { echo, connectionState } = useEcho();
    const simulation = useAttackSimulation();

    const isConnected = computed(() =>
        demoMode.value
            ? simulation.isRunning.value
            : connectionState.value === 'live',
    );
    const isOffline = computed(
        () => !demoMode.value && connectionState.value === 'offline',
    );

    let echoSubscribed = false;
    let unsubSimStep: (() => void) | null = null;
    let pollTimer: ReturnType<typeof setInterval> | null = null;

    /**
     * Poll while the socket is down, and stop the moment it comes back.
     *
     * The merge is keyed by step number, so polled and pushed data collapse
     * into one list rather than doubling: a step that arrives twice updates
     * instead of appending.
     */
    const pollRun = async (): Promise<void> => {
        try {
            const response = await fetch(`/incidents/${incidentId}/agent-run`, {
                headers: { Accept: 'application/json' },
            });

            if (!response.ok) {
                return;
            }

            const payload = (await response.json()) as {
                steps: AgentStep[];
                status: IncidentStatus | null;
            };

            steps.value = mergeSteps(steps.value, payload.steps ?? []);

            if (payload.status) {
                status.value = payload.status;
            }
        } catch {
            // A failed poll is not worth surfacing: the indicator already says
            // the connection is offline, and the next tick retries.
        }
    };

    watch(
        isOffline,
        (offline) => {
            if (offline && pollTimer === null) {
                void pollRun();
                pollTimer = setInterval(() => void pollRun(), 5000);
            } else if (!offline && pollTimer !== null) {
                clearInterval(pollTimer);
                pollTimer = null;
            }
        },
        { immediate: true },
    );

    onUnmounted(() => {
        if (pollTimer !== null) {
            clearInterval(pollTimer);
            pollTimer = null;
        }
    });

    const cleanupEcho = (): void => {
        if (echo.value && echoSubscribed) {
            echo.value.leave(`incident.${incidentId}`);
            echoSubscribed = false;
        }
    };

    const cleanupSim = (): void => {
        if (unsubSimStep) {
            unsubSimStep();
            unsubSimStep = null;
        }
    };

    const subscribeEcho = (instance: EchoInstance): void => {
        if (echoSubscribed) return;
        echoSubscribed = true;

        instance
            .private(`incident.${incidentId}`)
            .listen(
                '.AgentExecutionUpdated',
                (payload: AgentExecutionUpdatedPayload) => {
                    status.value = payload.current_status;

                    steps.value = mergeSteps(steps.value, [
                        {
                            step: payload.step,
                            thought: payload.thought,
                            toolCalled: payload.tool_called,
                            toolParameters: payload.tool_parameters,
                            toolResult: payload.tool_result,
                            status: payload.current_status,
                            timestamp: new Date().toISOString(),
                        },
                    ]);
                },
            );
    };

    const subscribeSim = (): void => {
        if (unsubSimStep) return;

        unsubSimStep = simulation.onAgentStep(
            incidentId,
            (stepData: AgentExecutionUpdatedData) => {
                status.value = stepData.current_status;

                steps.value = mergeSteps(steps.value, [
                    {
                        step: stepData.step,
                        thought: stepData.thought,
                        toolCalled: stepData.tool_called,
                        toolParameters: stepData.tool_parameters,
                        toolResult: stepData.tool_result,
                        status: stepData.current_status,
                        timestamp: new Date().toISOString(),
                    },
                ]);
            },
        );
    };

    watch(
        [demoMode, echo],
        ([isDemo, echoInstance]) => {
            if (isDemo) {
                cleanupEcho();
                subscribeSim();
            } else {
                cleanupSim();
                if (echoInstance) {
                    subscribeEcho(echoInstance);
                }
            }
        },
        { immediate: true },
    );

    onUnmounted(() => {
        cleanupEcho();
        cleanupSim();
    });

    return {
        steps,
        status,
        isConnected,
        reset: () => {
            steps.value = [];
            status.value = null;
        },
    };
}
