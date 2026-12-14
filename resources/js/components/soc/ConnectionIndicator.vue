<script setup lang="ts">
import { computed } from 'vue';
import { useEcho, type ConnectionState } from '@/composables/useEcho';
import { demoMode } from '@/composables/useDemoMode';

/**
 * Whether the live stream is actually streaming.
 *
 * The dashboard and incident page both subscribe over a WebSocket, and when
 * that socket is down the pages simply stop updating — which reads exactly
 * like "nothing is happening". Silence has to say so.
 */
const { connectionState } = useEcho();

const label = computed<string>(() => {
    if (demoMode.value) {
        return 'Simulated stream';
    }

    return {
        live: 'Live',
        connecting: 'Connecting…',
        offline: 'Offline — polling',
    }[connectionState.value as ConnectionState];
});

const tone = computed<string>(() => {
    if (demoMode.value) {
        return 'border-violet-500/30 bg-violet-500/15 text-violet-300';
    }

    return {
        live: 'border-emerald-500/30 bg-emerald-500/15 text-emerald-300',
        connecting: 'border-amber-500/30 bg-amber-500/15 text-amber-300',
        offline: 'border-rose-500/30 bg-rose-500/15 text-rose-300',
    }[connectionState.value as ConnectionState];
});

const dot = computed<string>(() =>
    demoMode.value
        ? 'bg-violet-400'
        : {
              live: 'bg-emerald-400',
              connecting: 'bg-amber-400',
              offline: 'bg-rose-400',
          }[connectionState.value as ConnectionState],
);
</script>

<template>
    <span
        class="inline-flex items-center gap-1.5 rounded-full border px-2 py-0.5 text-[10px] font-medium"
        :class="tone"
        :title="
            connectionState === 'live'
                ? 'Connected to the realtime server; updates arrive as they happen.'
                : 'The realtime server is not reachable, so this page polls for updates instead of receiving them.'
        "
    >
        <span class="h-1.5 w-1.5 rounded-full" :class="dot" />
        {{ label }}
    </span>
</template>
