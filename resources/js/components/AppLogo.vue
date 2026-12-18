<script setup lang="ts">
import LacakWaskithaMark from '@/components/brand/LacakWaskithaMark.vue';
</script>

<template>
    <div class="size-8 shrink-0 overflow-hidden rounded-lg">
        <LacakWaskithaMark class="size-8" />
    </div>
    <div
        class="ml-1 grid min-w-0 flex-1 text-left leading-tight group-data-[collapsible=icon]:hidden"
    >
        <span class="truncate text-sm font-semibold tracking-tight">
            <span>Lacak</span>
            <span class="text-emerald-700 dark:text-emerald-400">Waskitha</span>
        </span>
        <span
            class="truncate font-mono text-[9px] tracking-[0.15em] text-emerald-700 uppercase dark:text-emerald-400"
            >Agentic AI SIEM</span
        >
    </div>
</template>
