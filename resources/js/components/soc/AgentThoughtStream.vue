<script setup lang="ts">
import { watch } from 'vue';
import {
    useIncidentStream,
    type AgentStep,
} from '@/composables/useIncidentStream';
import type { IncidentStatus } from '@/types/soc';
import AgentThoughtStep from './AgentThoughtStep.vue';

const props = withDefaults(
    defineProps<{
        incidentId: string;
        initialSteps?: AgentStep[];
        initialStatus?: IncidentStatus | null;
        runStatus?: string | null;
        runError?: string | null;
    }>(),
    {
        initialSteps: () => [],
        initialStatus: null,
        runStatus: null,
        runError: null,
    },
);

const emit = defineEmits<{
    statusChange: [status: IncidentStatus];
    stepsChange: [steps: AgentStep[]];
}>();

const { steps, status } = useIncidentStream(props.incidentId, {
    initialSteps: props.initialSteps,
    initialStatus:
        props.initialStatus ?? props.initialSteps.at(-1)?.status ?? null,
});

watch(status, (value) => {
    if (value) {
        emit('statusChange', value);
    }
});

watch(steps, (value) => {
    emit('stepsChange', value);
});
</script>

<template>
    <div class="space-y-2">
        <AgentThoughtStep
            v-for="(step, i) in steps"
            :key="step.step"
            :step="step"
            :index="i"
            :is-last="i === steps.length - 1"
        />
        <div
            v-if="status === 'ANALYZING'"
            class="animate-pulse text-emerald-400 motion-reduce:animate-none"
        >
            ● Agent thinking...
        </div>
        <p
            v-if="steps.length === 0 && status !== 'ANALYZING'"
            class="text-xs text-muted-foreground"
        >
            {{
                runStatus === 'FAILED'
                    ? 'The agent run failed before producing any reasoning.'
                    : 'Waiting for an agent run to complete.'
            }}
        </p>
        <div
            v-if="steps.length === 0 && runStatus === 'FAILED' && runError"
            class="rounded-lg border border-rose-500/30 bg-rose-500/5 p-3"
        >
            <p class="text-xs font-medium text-rose-600 dark:text-rose-400">
                Failure reason
            </p>
            <p
                class="mt-1 font-mono text-[11px] break-words text-muted-foreground"
            >
                {{ runError }}
            </p>
        </div>
    </div>
</template>
