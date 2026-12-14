<script setup lang="ts">
import { useMarkdown } from '@/composables/useMarkdown';
import type { MaybeRefOrGetter } from 'vue';

/**
 * Renders the agent's answer as markdown, sanitised before it reaches the
 * template. See useMarkdown for why both of those are mandatory rather than
 * optional.
 */
const props = withDefaults(
    defineProps<{
        content: MaybeRefOrGetter<string | null>;
        /** 'code' keeps the monospace block the tool payloads had before. */
        tone?: 'prose' | 'code';
    }>(),
    { tone: 'prose' },
);

const { html } = useMarkdown(props.content);
</script>

<template>
    <div
        class="markdown-body text-sm leading-relaxed"
        :class="tone === 'code' ? 'font-mono text-xs' : 'font-sans'"
        v-html="html"
    />
</template>

<style scoped>
/* The agent writes real markdown: headings, tables, lists. Without these the
   sanitized HTML inherits nothing useful, which is why it looked like plain
   text before. */
.markdown-body :deep(h1),
.markdown-body :deep(h2),
.markdown-body :deep(h3) {
    margin-top: 0.75rem;
    margin-bottom: 0.35rem;
    font-weight: 600;
}

.markdown-body :deep(h1) {
    font-size: 1rem;
}
.markdown-body :deep(h2) {
    font-size: 0.9rem;
}
.markdown-body :deep(h3) {
    font-size: 0.85rem;
}

.markdown-body :deep(p) {
    margin: 0.35rem 0;
}

.markdown-body :deep(ul),
.markdown-body :deep(ol) {
    margin: 0.35rem 0;
    padding-left: 1.25rem;
}

.markdown-body :deep(ul) {
    list-style: disc;
}
.markdown-body :deep(ol) {
    list-style: decimal;
}

.markdown-body :deep(table) {
    margin: 0.5rem 0;
    width: 100%;
    border-collapse: collapse;
    font-size: 0.8rem;
}

.markdown-body :deep(th),
.markdown-body :deep(td) {
    border: 1px solid var(--border);
    padding: 0.25rem 0.5rem;
    text-align: left;
}

.markdown-body :deep(code) {
    border-radius: 0.25rem;
    background-color: var(--muted);
    padding: 0.05rem 0.25rem;
    font-family: ui-monospace, monospace;
    font-size: 0.8em;
}

.markdown-body :deep(pre) {
    overflow-x: auto;
    border-radius: 0.375rem;
    background-color: var(--muted);
    padding: 0.5rem 0.75rem;
}

.markdown-body :deep(pre code) {
    background: none;
    padding: 0;
}

.markdown-body :deep(blockquote) {
    margin: 0.5rem 0;
    border-left: 2px solid var(--border);
    padding-left: 0.75rem;
    color: var(--muted-foreground);
}

.markdown-body :deep(a) {
    color: var(--primary);
    text-decoration: underline;
}
</style>
