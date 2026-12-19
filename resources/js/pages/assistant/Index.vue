<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import type { AssistantConversation } from '@/types/soc';

defineProps<{
    conversations: AssistantConversation[];
}>();
</script>

<template>
    <Head title="AI Assistant" />
    <div class="p-6 text-sm">AI Assistant</div>
</template>
