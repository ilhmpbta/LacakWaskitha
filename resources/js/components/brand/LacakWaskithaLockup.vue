<script setup lang="ts">
import LacakWaskithaMark from '@/components/brand/LacakWaskithaMark.vue';

withDefaults(
    defineProps<{
        size?: 'sm' | 'md';
        tagline?: boolean;
    }>(),
    {
        size: 'md',
        tagline: true,
    },
);
</script>

<template>
    <div class="flex min-w-0 items-center gap-3">
        <LacakWaskithaMark
            :class="size === 'md' ? 'h-10 w-10' : 'h-9 w-9'"
            class="shrink-0"
        />
        <div class="min-w-0 leading-none">
            <span
                :class="size === 'md' ? 'text-lg' : 'text-base'"
                class="flex items-baseline font-semibold tracking-[-0.014em] text-foreground"
            >
                <span>Lacak</span>
                <span class="text-emerald-700 dark:text-emerald-400"
                    >Waskitha</span
                >
            </span>
            <span
                v-if="tagline"
                class="mt-1 block truncate font-mono text-[10px] leading-none tracking-[0.15em] text-emerald-700 uppercase dark:text-emerald-400"
                >Agentic AI SIEM</span
            >
        </div>
    </div>
</template>
