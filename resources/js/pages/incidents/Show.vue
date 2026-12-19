<script setup lang="ts">
import { computed, ref } from 'vue';
import AgentThoughtStream from '@/components/soc/AgentThoughtStream.vue';
import IncidentTimeline, {
    type TimelineEvent,
} from '@/components/soc/IncidentTimeline.vue';
import SeverityBadge from '@/components/soc/SeverityBadge.vue';
import IncidentBadge from '@/components/soc/IncidentBadge.vue';
import ConnectionIndicator from '@/components/soc/ConnectionIndicator.vue';
import MarkdownRenderer from '@/components/soc/MarkdownRenderer.vue';
import { Bot, Clock } from '@lucide/vue';
import { formatWibDateTime } from '@/lib/soc/datetime';
import type { AgentStep } from '@/composables/useIncidentStream';
import type { IncidentStatus, IncidentTriggeredData } from '@/types/soc';

const props = defineProps<{
    incident: IncidentTriggeredData;
    incidentId: string;
    steps: AgentStep[];
    runStatus?: string | null;
    runError?: string | null;
    finalResponse?: string | null;
    conclusion?: {
        verdict: string;
        findings: string[];
        actions: Array<{ action: string; verified: boolean }>;
        recommendation: string;
    } | null;
}>();

const streamStatus = ref<IncidentStatus>(props.incident.status);
const liveSteps = ref<AgentStep[]>([...props.steps]);

const verdictTone = computed<string>(
    () =>
        ({
            MALICIOUS: 'border-rose-500/30 bg-rose-500/15 text-rose-300',
            BENIGN: 'border-emerald-500/30 bg-emerald-500/15 text-emerald-300',
            INCONCLUSIVE: 'border-amber-500/30 bg-amber-500/15 text-amber-300',
        })[props.conclusion?.verdict ?? ''] ?? 'border-border bg-card',
);

const incidentSeverity = computed(() => props.incident.severity);
const incidentStatus = computed(() => streamStatus.value);
const targetServer = computed(() => props.incident.target_server);
const attackerIp = computed(() => props.incident.attacker_ip);
const ruleId = computed(() => props.incident.triggered_rule_id);

const formatTimestamp = (timestamp: string): string =>
    formatWibDateTime(timestamp);

const latestStep = computed(() => liveSteps.value.at(-1) ?? null);

const timelineEvents = computed<TimelineEvent[]>(() => {
    const events: TimelineEvent[] = [
        {
            id: 'incident-triggered',
            timestamp: formatTimestamp(props.incident.first_seen),
            title: 'Incident Triggered',
            description: `Rule ${props.incident.triggered_rule_id} matched anomalous activity from ${props.incident.attacker_ip}`,
            severity: props.incident.severity,
            status: 'NEW',
            actor: 'Correlation engine',
        },
    ];

    if (latestStep.value) {
        events.push({
            id: `agent-step-${latestStep.value.step}`,
            timestamp: formatTimestamp(latestStep.value.timestamp),
            title: latestStep.value.toolCalled
                ? `Agent called ${latestStep.value.toolCalled}`
                : 'Agent reasoning',
            description: latestStep.value.thought,
            severity: props.incident.severity,
            status: latestStep.value.status,
            actor: 'AI Agent',
        });
    } else {
        events.push({
            id: 'agent-pending',
            timestamp: formatTimestamp(props.incident.last_seen),
            title: 'Agent Investigation',
            description:
                props.runStatus === 'RUNNING'
                    ? 'The agent is investigating this incident.'
                    : 'Waiting for an agent run to complete.',
            severity: props.incident.severity,
            status: props.incident.status,
            actor: 'AI Agent',
        });
    }

    return events;
});

function handleStatusChange(status: IncidentStatus): void {
    streamStatus.value = status;
}

function handleStepsChange(steps: AgentStep[]): void {
    liveSteps.value = steps;
}
</script>

<template>
    <div class="space-y-6">
        <!-- Incident Header banner -->
        <div
            class="flex flex-col gap-4 rounded-xl border border-border bg-card p-6 shadow-sm backdrop-blur-xs md:flex-row md:items-center md:justify-between"
        >
            <div class="space-y-2">
                <div class="flex items-center gap-3">
                    <span
                        class="font-mono text-sm font-semibold text-muted-foreground"
                        >{{ incidentId }}</span
                    >
                    <SeverityBadge :severity="incidentSeverity" />
                    <IncidentBadge :status="incidentStatus" />
                </div>
                <h1 class="text-xl font-bold tracking-tight text-foreground">
                    {{ incident.title }}
                </h1>
                <div
                    class="flex items-center gap-4 font-mono text-xs text-muted-foreground"
                >
                    <span
                        >Target:
                        <strong class="text-foreground">{{
                            targetServer
                        }}</strong></span
                    >
                    <span
                        >Attacker IP:
                        <strong class="text-rose-600 dark:text-rose-400">{{
                            attackerIp
                        }}</strong></span
                    >
                    <span
                        >Rule ID:
                        <strong class="text-foreground">{{
                            ruleId
                        }}</strong></span
                    >
                </div>
            </div>
        </div>

        <!-- Agent conclusion -->
        <div v-if="props.finalResponse" class="space-y-4">
            <div class="flex items-center gap-2 border-b border-border pb-2">
                <Bot class="h-4 w-4 text-emerald-600 dark:text-emerald-400" />
                <h2
                    class="text-xs font-medium tracking-wider text-muted-foreground uppercase"
                >
                    Agent Conclusion
                </h2>
            </div>
            <div class="rounded-xl border border-border bg-card p-4">
                <MarkdownRenderer :content="props.finalResponse" />
            </div>
        </div>

        <!-- Structured verdict -->
        <div v-if="props.conclusion" class="space-y-4">
            <div class="flex items-center gap-2 border-b border-border pb-2">
                <Bot class="h-4 w-4 text-emerald-600 dark:text-emerald-400" />
                <h2
                    class="text-xs font-medium tracking-wider text-muted-foreground uppercase"
                >
                    Verdict
                </h2>
                <span
                    class="ml-auto rounded-full border px-2 py-0.5 text-[10px] font-semibold"
                    :class="verdictTone"
                >
                    {{ props.conclusion.verdict }}
                </span>
            </div>
            <div
                class="rounded-xl border border-border bg-card p-4 text-sm leading-relaxed"
            >
                <p
                    class="mb-2 text-xs tracking-wider text-muted-foreground uppercase"
                >
                    Findings
                </p>
                <ul class="mb-4 list-disc space-y-1 pl-5">
                    <li
                        v-for="(finding, i) in props.conclusion.findings"
                        :key="i"
                    >
                        {{ finding }}
                    </li>
                </ul>

                <p
                    class="mb-2 text-xs tracking-wider text-muted-foreground uppercase"
                >
                    Actions
                </p>
                <ul class="mb-4 space-y-1">
                    <li
                        v-for="(action, i) in props.conclusion.actions"
                        :key="i"
                        class="flex items-start gap-2"
                    >
                        <span
                            class="mt-0.5 shrink-0"
                            :class="
                                action.verified
                                    ? 'text-emerald-500'
                                    : 'text-rose-500'
                            "
                            >{{ action.verified ? '✓' : '✗' }}</span
                        >
                        <span>{{ action.action }}</span>
                        <span
                            v-if="!action.verified"
                            class="text-[11px] text-muted-foreground"
                            >— claimed, but no tool in this run succeeded with
                            that name</span
                        >
                    </li>
                </ul>

                <p
                    class="mb-2 text-xs tracking-wider text-muted-foreground uppercase"
                >
                    Recommendation
                </p>
                <p class="whitespace-pre-wrap">
                    {{ props.conclusion.recommendation }}
                </p>
            </div>
        </div>

        <!-- Two Column Layout: Agent Stream & Timeline -->
        <div class="grid grid-cols-1 gap-6 lg:grid-cols-2">
            <!-- Left: AI Agent Thought & Tool Stream -->
            <div class="space-y-4">
                <div
                    class="flex items-center gap-2 border-b border-border pb-2"
                >
                    <Bot class="h-4 w-4 text-violet-600 dark:text-violet-400" />
                    <h2
                        class="text-xs font-medium tracking-wider text-muted-foreground uppercase"
                    >
                        AI Agent Execution Stream
                    </h2>
                    <ConnectionIndicator class="ml-auto" />
                </div>
                <div class="rounded-xl border border-border bg-card p-4">
                    <AgentThoughtStream
                        :incident-id="incidentId"
                        :initial-steps="steps"
                        :initial-status="incident.status"
                        :run-status="runStatus"
                        :run-error="runError"
                        @status-change="handleStatusChange"
                        @steps-change="handleStepsChange"
                    />
                </div>
            </div>

            <!-- Right: Incident Chronological Timeline -->
            <div class="space-y-4">
                <div
                    class="flex items-center gap-2 border-b border-border pb-2"
                >
                    <Clock
                        class="h-4 w-4 text-emerald-600 dark:text-emerald-400"
                    />
                    <h2
                        class="text-xs font-medium tracking-wider text-muted-foreground uppercase"
                    >
                        Incident Timeline
                    </h2>
                </div>
                <div class="rounded-xl border border-border bg-card p-6">
                    <IncidentTimeline :events="timelineEvents" />
                </div>
            </div>
        </div>
    </div>
</template>
