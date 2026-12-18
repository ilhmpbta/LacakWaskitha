<script setup lang="ts">
withDefaults(
    defineProps<{
        title?: string;
    }>(),
    {
        title: '',
    },
);
</script>

<template>
    <svg
        xmlns="http://www.w3.org/2000/svg"
        width="64"
        height="64"
        viewBox="0 0 64 64"
        fill="none"
        :role="title ? 'img' : undefined"
        :aria-label="title || undefined"
        :aria-hidden="title ? undefined : 'true'"
    >
        <rect width="64" height="64" rx="15" fill="#06140F" />
        <path
            d="M11.7 17V51H48.7"
            fill="none"
            stroke="#34D399"
            stroke-width="5.6"
            stroke-linecap="round"
            stroke-linejoin="round"
        />
        <path
            d="M11.7 17L21.4 42.5L30 27.1L38.6 42.5L48.3 17"
            fill="none"
            stroke="#ECFDF5"
            stroke-width="5.4"
            stroke-linecap="round"
            stroke-linejoin="round"
        />
        <rect
            x="43.4"
            y="12.1"
            width="9.8"
            height="9.8"
            rx="1.3"
            fill="#C7F464"
            transform="rotate(45 48.3 17)"
        />
    </svg>
</template>
