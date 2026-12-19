<script setup lang="ts">
import { computed, nextTick, onMounted, onUnmounted, ref, watch } from 'vue';
import { Head } from '@inertiajs/vue3';
import {
    AlertCircle,
    Bot,
    ChevronRight,
    Loader2,
    MessageSquare,
    Plus,
    Send,
    Sparkles,
    Trash2,
    Wrench,
} from '@lucide/vue';
import MarkdownRenderer from '@/components/soc/MarkdownRenderer.vue';
import { demoMode } from '@/composables/useDemoMode';
import type { AssistantConversation, AssistantMessage } from '@/types/soc';

const props = defineProps<{
    conversations: AssistantConversation[];
}>();

interface ConversationResponse {
    conversation: AssistantConversation;
    messages: AssistantMessage[];
}

interface SendMessageResponse {
    conversation: AssistantConversation;
    userMessage: AssistantMessage;
    assistantMessage: AssistantMessage;
}

interface ValidationErrorBody {
    message?: string;
    errors?: Record<string, string[]>;
}

const POLL_INTERVAL_MS = 1500;
const MAX_TEXTAREA_HEIGHT = 160;

const examplePrompts = [
    'What critical incidents happened in the last 24 hours?',
    'List the currently active IP bans.',
    'Summarize failed SSH logins for 1.2.3.4 in the last hour.',
    'Which detection rules are active?',
];

const conversationList = ref<AssistantConversation[]>([...props.conversations]);
const activeConversationId = ref<number | null>(
    props.conversations[0]?.id ?? null,
);
const messages = ref<AssistantMessage[]>([]);
const draft = ref('');
const errorMessage = ref<string | null>(null);
const loadingConversation = ref(false);
const sending = ref(false);
const creating = ref(false);
const deletingId = ref<number | null>(null);
const threadRef = ref<HTMLElement | null>(null);
const composerRef = ref<HTMLTextAreaElement | null>(null);

let loadedConversationId: number | null = null;
let conversationSequence = 0;
let disposed = false;

let pollTimer: ReturnType<typeof setInterval> | null = null;
let pollConversationId: number | null = null;
let pollAbort: AbortController | null = null;
let pollInFlight = false;

const activeConversation = computed(
    () =>
        conversationList.value.find(
            (conversation) => conversation.id === activeConversationId.value,
        ) ?? null,
);

const isBusy = computed(() =>
    messages.value.some(
        (message) =>
            message.role === 'assistant' &&
            (message.status === 'PENDING' || message.status === 'RUNNING'),
    ),
);

const canSend = computed(
    () =>
        draft.value.trim().length > 0 &&
        !sending.value &&
        !isBusy.value &&
        !creating.value,
);

function readCookie(name: string): string | null {
    if (typeof document === 'undefined') return null;

    const prefix = `${name}=`;
    const match = document.cookie
        .split('; ')
        .find((row) => row.startsWith(prefix));

    if (!match) return null;

    const raw = match.slice(prefix.length);

    try {
        return decodeURIComponent(raw);
    } catch {
        return raw;
    }
}

function errorMessageFrom(error: unknown, fallback: string): string {
    return error instanceof Error && error.message ? error.message : fallback;
}

async function requestJson<T>(
    url: string,
    options: RequestInit = {},
): Promise<T> {
    const headers = new Headers(options.headers);
    headers.set('Accept', 'application/json');
    headers.set('X-Requested-With', 'XMLHttpRequest');

    if (options.body && !headers.has('Content-Type')) {
        headers.set('Content-Type', 'application/json');
    }

    const token = readCookie('XSRF-TOKEN');
    if (token) {
        headers.set('X-XSRF-TOKEN', token);
    }

    const response = await fetch(url, {
        ...options,
        headers,
        credentials: 'same-origin',
    });

    if (!response.ok) {
        let message = `Request failed (${response.status}).`;
        let body: ValidationErrorBody | null = null;

        try {
            body = (await response.json()) as ValidationErrorBody;
        } catch {
            body = null;
        }

        const firstError = body?.errors
            ? Object.values(body.errors)[0]?.[0]
            : undefined;

        if (response.status === 429) {
            message =
                'You are sending messages too quickly. Wait a moment and try again.';
        } else if (firstError) {
            message = firstError;
        } else if (body?.message) {
            message = body.message;
        }

        throw new Error(message);
    }

    if (response.status === 204) {
        return undefined as T;
    }

    return (await response.json()) as T;
}

function hasPending(list: AssistantMessage[]): boolean {
    return list.some(
        (message) =>
            message.role === 'assistant' &&
            (message.status === 'PENDING' || message.status === 'RUNNING'),
    );
}

function sortConversations(
    list: AssistantConversation[],
): AssistantConversation[] {
    return [...list].sort((a, b) => {
        const aTime = a.updatedAt ? Date.parse(a.updatedAt) : 0;
        const bTime = b.updatedAt ? Date.parse(b.updatedAt) : 0;

        if (bTime !== aTime) {
            return bTime - aTime;
        }

        return b.id - a.id;
    });
}

function upsertConversation(conversation: AssistantConversation): void {
    const exists = conversationList.value.some(
        (item) => item.id === conversation.id,
    );

    conversationList.value = sortConversations(
        exists
            ? conversationList.value.map((item) =>
                  item.id === conversation.id ? conversation : item,
              )
            : [conversation, ...conversationList.value],
    );
}

function scrollThreadToBottom(): void {
    void nextTick(() => {
        const el = threadRef.value;
        if (el) {
            el.scrollTop = el.scrollHeight;
        }
    });
}

function resizeComposer(): void {
    const el = composerRef.value;
    if (!el) return;

    el.style.height = 'auto';
    el.style.height = `${Math.min(el.scrollHeight, MAX_TEXTAREA_HEIGHT)}px`;
}

function formatTimestamp(value: string | null): string {
    if (!value) return '';

    const date = new Date(value);
    if (Number.isNaN(date.getTime())) return '';

    return date.toLocaleString(undefined, {
        month: 'short',
        day: 'numeric',
        hour: '2-digit',
        minute: '2-digit',
    });
}

function formatPayload(value: unknown): string {
    if (typeof value === 'string') {
        const trimmed = value.trim();
        if (!trimmed) return value;

        try {
            const parsed: unknown = JSON.parse(trimmed);
            return JSON.stringify(parsed, null, 2) ?? value;
        } catch {
            return value;
        }
    }

    try {
        return JSON.stringify(value, null, 2) ?? String(value);
    } catch {
        return String(value);
    }
}

function clearPolling(): void {
    if (pollTimer !== null) {
        clearInterval(pollTimer);
        pollTimer = null;
    }

    pollConversationId = null;

    if (pollAbort !== null) {
        pollAbort.abort();
        pollAbort = null;
    }
}

async function pollOnce(id: number): Promise<void> {
    if (disposed || pollInFlight || activeConversationId.value !== id) {
        return;
    }

    pollInFlight = true;
    const controller = new AbortController();
    pollAbort = controller;

    try {
        const data = await requestJson<ConversationResponse>(
            `/assistant/conversations/${id}`,
            { signal: controller.signal },
        );

        if (disposed || activeConversationId.value !== id) {
            return;
        }

        messages.value = data.messages;
        loadedConversationId = id;
        upsertConversation(data.conversation);

        if (!hasPending(data.messages)) {
            if (pollTimer !== null) {
                clearInterval(pollTimer);
                pollTimer = null;
            }
            pollConversationId = null;
        }
    } catch (error) {
        if (error instanceof Error && error.name === 'AbortError') {
            return;
        }
        // Transient poll failures are ignored; the next tick retries while the
        // reply is still pending.
    } finally {
        if (pollAbort === controller) {
            pollAbort = null;
        }
        pollInFlight = false;
    }
}

function startPolling(id: number): void {
    if (disposed) return;
    if (pollTimer !== null && pollConversationId === id) return;

    clearPolling();
    pollConversationId = id;
    void pollOnce(id);
    pollTimer = setInterval(() => {
        void pollOnce(id);
    }, POLL_INTERVAL_MS);
}

async function openConversation(id: number): Promise<void> {
    if (disposed) return;
    if (activeConversationId.value === id && loadedConversationId === id) {
        return;
    }

    clearPolling();
    conversationSequence++;
    const sequence = conversationSequence;

    activeConversationId.value = id;
    loadedConversationId = null;
    messages.value = [];
    loadingConversation.value = true;
    errorMessage.value = null;

    try {
        const data = await requestJson<ConversationResponse>(
            `/assistant/conversations/${id}`,
        );

        if (
            disposed ||
            sequence !== conversationSequence ||
            activeConversationId.value !== id
        ) {
            return;
        }

        messages.value = data.messages;
        loadedConversationId = id;
        upsertConversation(data.conversation);

        if (hasPending(data.messages)) {
            startPolling(id);
        }
    } catch (error) {
        if (sequence === conversationSequence) {
            errorMessage.value = errorMessageFrom(
                error,
                'Unable to load the conversation.',
            );
        }
    } finally {
        if (sequence === conversationSequence) {
            loadingConversation.value = false;
        }
    }
}

async function createConversationRequest(): Promise<AssistantConversation> {
    const data = await requestJson<{ conversation: AssistantConversation }>(
        '/assistant/conversations',
        {
            method: 'POST',
            body: JSON.stringify({}),
        },
    );

    clearPolling();
    conversationSequence++;

    const conversation = data.conversation;
    activeConversationId.value = conversation.id;
    loadedConversationId = conversation.id;
    loadingConversation.value = false;
    messages.value = [];
    upsertConversation(conversation);

    return conversation;
}

async function startNewConversation(): Promise<void> {
    if (creating.value || sending.value) return;

    creating.value = true;
    errorMessage.value = null;

    try {
        await createConversationRequest();
        await nextTick();
        resizeComposer();
        composerRef.value?.focus();
    } catch (error) {
        errorMessage.value = errorMessageFrom(
            error,
            'Unable to start a new conversation.',
        );
    } finally {
        creating.value = false;
    }
}

async function sendMessage(): Promise<void> {
    const content = draft.value.trim();

    if (!content || sending.value || isBusy.value || creating.value) {
        return;
    }

    errorMessage.value = null;
    sending.value = true;
    const draftBeforeSend = draft.value;

    try {
        let conversationId = activeConversationId.value;

        if (conversationId === null) {
            const created = await createConversationRequest();
            conversationId = created.id;
        }

        const data = await requestJson<SendMessageResponse>(
            `/assistant/conversations/${conversationId}/messages`,
            {
                method: 'POST',
                body: JSON.stringify({ content }),
            },
        );

        if (disposed || activeConversationId.value !== conversationId) {
            return;
        }

        messages.value = [
            ...messages.value,
            data.userMessage,
            data.assistantMessage,
        ];
        loadedConversationId = conversationId;
        upsertConversation(data.conversation);

        if (draft.value === draftBeforeSend) {
            draft.value = '';
        }

        await nextTick();
        resizeComposer();
        scrollThreadToBottom();
        startPolling(conversationId);
    } catch (error) {
        errorMessage.value = errorMessageFrom(
            error,
            'Unable to send the message.',
        );
    } finally {
        sending.value = false;
    }
}

async function deleteConversation(
    conversation: AssistantConversation,
): Promise<void> {
    if (deletingId.value !== null) return;

    if (
        typeof window !== 'undefined' &&
        !window.confirm(
            `Delete "${conversation.title || 'this conversation'}" and its messages?`,
        )
    ) {
        return;
    }

    deletingId.value = conversation.id;
    errorMessage.value = null;

    try {
        await requestJson<{ deleted: boolean }>(
            `/assistant/conversations/${conversation.id}`,
            { method: 'DELETE' },
        );

        conversationList.value = conversationList.value.filter(
            (item) => item.id !== conversation.id,
        );

        if (activeConversationId.value === conversation.id) {
            clearPolling();
            conversationSequence++;
            activeConversationId.value = null;
            loadedConversationId = null;
            messages.value = [];
            loadingConversation.value = false;

            const next = conversationList.value[0];
            if (next) {
                activeConversationId.value = next.id;
                void openConversation(next.id);
            }
        }
    } catch (error) {
        errorMessage.value = errorMessageFrom(
            error,
            'Unable to delete the conversation.',
        );
    } finally {
        deletingId.value = null;
    }
}

function useExample(prompt: string): void {
    draft.value = prompt;
    void nextTick(() => {
        resizeComposer();
        composerRef.value?.focus();
    });
}

function handleComposerKeydown(event: KeyboardEvent): void {
    if (event.key !== 'Enter' || event.shiftKey || event.isComposing) {
        return;
    }

    event.preventDefault();
    void sendMessage();
}

watch(draft, () => {
    void nextTick(resizeComposer);
});

watch(
    () =>
        messages.value
            .map(
                (message) =>
                    `${message.id}:${message.status}:${message.content?.length ?? 0}:${message.steps.length}`,
            )
            .join('|'),
    () => scrollThreadToBottom(),
);

onMounted(() => {
    const first = conversationList.value[0];
    if (first) {
        void openConversation(first.id);
    }
});

onUnmounted(() => {
    disposed = true;
    conversationSequence++;
    clearPolling();
});
</script>

<template>
    <Head title="AI Assistant" />

    <div class="flex h-[calc(100vh-7rem)] min-h-[32rem] flex-col gap-4">
        <div
            class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between"
        >
            <div class="min-w-0">
                <h1
                    class="flex items-center gap-2 text-lg font-bold tracking-tight text-foreground"
                >
                    <Bot
                        class="h-5 w-5 shrink-0 text-emerald-600 dark:text-emerald-400"
                    />
                    AI Assistant
                </h1>
                <p class="mt-0.5 text-xs text-muted-foreground">
                    Read-only chat over stored incidents, logs, detection rules,
                    and active bans. It cannot block IPs, notify on-call, or
                    change rules.
                </p>
            </div>
            <button
                type="button"
                class="inline-flex shrink-0 items-center justify-center gap-2 rounded-lg border border-emerald-500/30 bg-emerald-500/10 px-3 py-2 text-xs font-semibold text-emerald-700 transition-colors hover:bg-emerald-500/15 disabled:cursor-not-allowed disabled:opacity-60 dark:text-emerald-300"
                :disabled="creating"
                @click="startNewConversation"
            >
                <Loader2
                    v-if="creating"
                    class="h-3.5 w-3.5 animate-spin motion-reduce:animate-none"
                />
                <Plus v-else class="h-3.5 w-3.5" />
                New chat
            </button>
        </div>

        <div
            v-if="demoMode"
            class="flex items-start gap-2 rounded-xl border border-amber-500/30 bg-amber-500/10 px-4 py-3 text-xs text-amber-800 dark:text-amber-200"
        >
            <AlertCircle class="mt-0.5 h-4 w-4 shrink-0" />
            <p>
                <strong class="font-semibold">Demo mode is on.</strong>
                Dashboard and incident streams are simulated, but this assistant
                answers only from the real stored SOC database.
            </p>
        </div>

        <div
            class="grid min-h-0 flex-1 grid-rows-[auto_minmax(0,1fr)] gap-4 lg:grid-cols-[16rem_minmax(0,1fr)] lg:grid-rows-1"
        >
            <aside
                class="flex max-h-40 min-h-0 flex-col overflow-hidden rounded-xl border border-border bg-card shadow-sm lg:max-h-none"
            >
                <div
                    class="flex items-center justify-between gap-2 border-b border-border px-3 py-3"
                >
                    <div class="flex items-center gap-2">
                        <MessageSquare
                            class="h-4 w-4 text-emerald-600 dark:text-emerald-400"
                        />
                        <h2
                            class="text-xs font-semibold tracking-wide text-foreground uppercase"
                        >
                            Conversations
                        </h2>
                    </div>
                    <span
                        class="rounded-full border border-border bg-muted px-2 py-0.5 font-mono text-[10px] text-muted-foreground"
                        >{{ conversationList.length }}</span
                    >
                </div>

                <div class="min-h-0 flex-1 space-y-1 overflow-y-auto p-2">
                    <p
                        v-if="conversationList.length === 0"
                        class="px-2 py-6 text-center text-xs text-muted-foreground"
                    >
                        No conversations yet. Start one with a question.
                    </p>

                    <div
                        v-for="conversation in conversationList"
                        :key="conversation.id"
                        class="group flex items-center gap-1 rounded-lg border transition-colors"
                        :class="
                            conversation.id === activeConversationId
                                ? 'border-emerald-500/30 bg-emerald-500/10'
                                : 'border-transparent hover:bg-muted'
                        "
                    >
                        <button
                            type="button"
                            class="flex min-w-0 flex-1 items-center gap-2 px-2.5 py-2 text-left"
                            :aria-current="
                                conversation.id === activeConversationId
                                    ? 'true'
                                    : undefined
                            "
                            @click="openConversation(conversation.id)"
                        >
                            <MessageSquare
                                class="h-3.5 w-3.5 shrink-0"
                                :class="
                                    conversation.id === activeConversationId
                                        ? 'text-emerald-600 dark:text-emerald-400'
                                        : 'text-muted-foreground'
                                "
                            />
                            <span class="min-w-0 flex-1">
                                <span
                                    class="block truncate text-xs font-medium"
                                    :class="
                                        conversation.id === activeConversationId
                                            ? 'text-emerald-700 dark:text-emerald-300'
                                            : 'text-foreground'
                                    "
                                >
                                    {{
                                        conversation.title || 'New conversation'
                                    }}
                                </span>
                                <span
                                    class="block truncate text-[10px] text-muted-foreground"
                                >
                                    {{
                                        formatTimestamp(
                                            conversation.updatedAt,
                                        ) || 'No messages yet'
                                    }}
                                </span>
                            </span>
                        </button>
                        <button
                            type="button"
                            class="mr-1 rounded-md p-1.5 text-muted-foreground opacity-100 transition-colors hover:bg-rose-500/10 hover:text-rose-500 focus-visible:opacity-100 disabled:cursor-not-allowed disabled:opacity-40 sm:opacity-0 sm:group-hover:opacity-100 sm:focus-visible:opacity-100"
                            :disabled="deletingId === conversation.id"
                            :aria-label="`Delete ${conversation.title || 'conversation'}`"
                            title="Delete conversation"
                            @click="deleteConversation(conversation)"
                        >
                            <Loader2
                                v-if="deletingId === conversation.id"
                                class="h-3.5 w-3.5 animate-spin motion-reduce:animate-none"
                            />
                            <Trash2 v-else class="h-3.5 w-3.5" />
                        </button>
                    </div>
                </div>
            </aside>

            <section
                class="flex min-h-0 min-w-0 flex-col overflow-hidden rounded-xl border border-border bg-card shadow-sm"
            >
                <div
                    class="flex items-center justify-between gap-3 border-b border-border px-4 py-3"
                >
                    <div class="min-w-0">
                        <div class="flex items-center gap-2">
                            <Bot
                                class="h-4 w-4 shrink-0 text-emerald-600 dark:text-emerald-400"
                            />
                            <h2
                                class="truncate text-sm font-semibold text-foreground"
                            >
                                {{
                                    activeConversation?.title ||
                                    'New conversation'
                                }}
                            </h2>
                            <span
                                class="shrink-0 rounded-full border border-emerald-500/30 bg-emerald-500/10 px-2 py-0.5 text-[10px] font-semibold text-emerald-700 dark:text-emerald-300"
                            >
                                Read-only
                            </span>
                        </div>
                        <p class="mt-0.5 text-[11px] text-muted-foreground">
                            Answers are generated from stored SOC telemetry.
                            Verify important findings before acting.
                        </p>
                    </div>
                </div>

                <div
                    v-if="errorMessage"
                    class="flex items-start gap-2 border-b border-rose-500/20 bg-rose-500/5 px-4 py-2.5 text-xs text-rose-700 dark:text-rose-300"
                    role="alert"
                >
                    <AlertCircle class="mt-0.5 h-4 w-4 shrink-0" />
                    <p class="min-w-0 break-words">{{ errorMessage }}</p>
                </div>

                <div ref="threadRef" class="min-h-0 flex-1 overflow-y-auto p-4">
                    <div
                        v-if="loadingConversation"
                        class="flex h-full items-center justify-center gap-2 text-xs text-muted-foreground"
                    >
                        <Loader2
                            class="h-4 w-4 animate-spin motion-reduce:animate-none"
                        />
                        Loading conversation…
                    </div>

                    <div
                        v-else-if="messages.length === 0"
                        class="flex h-full min-h-[18rem] flex-col items-center justify-center p-2 text-center"
                    >
                        <div
                            class="mb-3 flex h-12 w-12 items-center justify-center rounded-2xl border border-emerald-500/30 bg-emerald-500/10 text-emerald-600 dark:text-emerald-300"
                        >
                            <Sparkles class="h-6 w-6" />
                        </div>
                        <h2 class="text-base font-semibold text-foreground">
                            Ask the SOC assistant
                        </h2>
                        <p
                            class="mt-1 max-w-md text-xs leading-relaxed text-muted-foreground"
                        >
                            It can look up recent incidents, search logs,
                            inspect detection rules, and list active firewall
                            bans. Answers are read-only and grounded in stored
                            SOC data.
                        </p>
                        <div
                            class="mt-5 grid w-full max-w-xl gap-2 sm:grid-cols-2"
                        >
                            <button
                                v-for="example in examplePrompts"
                                :key="example"
                                type="button"
                                class="rounded-xl border border-border bg-background/60 px-3 py-2.5 text-left text-xs text-muted-foreground transition-colors hover:border-emerald-500/40 hover:bg-emerald-500/5 hover:text-foreground"
                                @click="useExample(example)"
                            >
                                {{ example }}
                            </button>
                        </div>
                    </div>

                    <div v-else class="space-y-5">
                        <div
                            v-for="message in messages"
                            :key="message.id"
                            class="flex gap-3"
                            :class="
                                message.role === 'user'
                                    ? 'justify-end'
                                    : 'justify-start'
                            "
                        >
                            <div
                                v-if="message.role === 'assistant'"
                                class="mt-1 flex h-7 w-7 shrink-0 items-center justify-center rounded-full border border-emerald-500/30 bg-emerald-500/10 text-emerald-600 dark:text-emerald-300"
                            >
                                <Bot class="h-4 w-4" />
                            </div>

                            <div
                                class="max-w-[85%] min-w-0 space-y-2 sm:max-w-[78%]"
                                :class="
                                    message.role === 'user'
                                        ? 'flex flex-col items-end'
                                        : ''
                                "
                            >
                                <div
                                    v-if="message.role === 'user'"
                                    class="rounded-2xl rounded-tr-sm bg-emerald-600 px-4 py-2.5 text-sm leading-relaxed break-words whitespace-pre-wrap text-white shadow-xs"
                                >
                                    {{ message.content }}
                                </div>

                                <template v-else>
                                    <div
                                        class="w-full rounded-2xl rounded-tl-sm border border-border bg-background/60 px-4 py-3 shadow-xs"
                                    >
                                        <div
                                            v-if="message.status === 'FAILED'"
                                            class="flex items-start gap-2 text-xs text-rose-600 dark:text-rose-400"
                                            role="alert"
                                        >
                                            <AlertCircle
                                                class="mt-0.5 h-4 w-4 shrink-0"
                                            />
                                            <div class="space-y-1">
                                                <p class="font-semibold">
                                                    Assistant reply failed
                                                </p>
                                                <p
                                                    class="break-words text-muted-foreground"
                                                >
                                                    {{
                                                        message.errorMessage ||
                                                        'The assistant could not complete this reply.'
                                                    }}
                                                </p>
                                            </div>
                                        </div>
                                        <div
                                            v-else-if="
                                                !message.content &&
                                                (message.status === 'PENDING' ||
                                                    message.status ===
                                                        'RUNNING')
                                            "
                                            class="flex items-center gap-2 text-xs text-muted-foreground"
                                            aria-live="polite"
                                        >
                                            <Loader2
                                                class="h-3.5 w-3.5 animate-spin text-emerald-600 motion-reduce:animate-none dark:text-emerald-400"
                                            />
                                            <span>{{
                                                message.status === 'PENDING'
                                                    ? 'Queued — assistant is starting…'
                                                    : 'Searching stored SOC data…'
                                            }}</span>
                                        </div>
                                        <MarkdownRenderer
                                            v-else
                                            :content="message.content ?? ''"
                                        />
                                    </div>

                                    <details
                                        v-if="message.steps.length > 0"
                                        class="group w-full rounded-xl border border-border bg-muted/30"
                                    >
                                        <summary
                                            class="flex cursor-pointer list-none items-center gap-2 rounded-xl px-3 py-2 text-[11px] font-medium text-muted-foreground transition-colors hover:text-foreground [&::-webkit-details-marker]:hidden"
                                        >
                                            <ChevronRight
                                                class="h-3.5 w-3.5 transition-transform group-open:rotate-90"
                                            />
                                            <Wrench class="h-3.5 w-3.5" />
                                            <span
                                                >Investigation steps ({{
                                                    message.steps.length
                                                }})</span
                                            >
                                        </summary>
                                        <div
                                            class="space-y-3 border-t border-border p-3"
                                        >
                                            <div
                                                v-for="step in message.steps"
                                                :key="step.step"
                                                class="space-y-2"
                                            >
                                                <div
                                                    class="flex flex-wrap items-center gap-2 font-mono text-[10px] text-muted-foreground"
                                                >
                                                    <span
                                                        class="font-semibold text-foreground"
                                                        >Step
                                                        {{ step.step }}</span
                                                    >
                                                    <span
                                                        v-if="step.toolCalled"
                                                        class="inline-flex items-center gap-1 rounded-full border border-amber-500/30 bg-amber-500/10 px-2 py-0.5 text-amber-700 dark:text-amber-300"
                                                    >
                                                        <Wrench
                                                            class="h-3 w-3"
                                                        />{{ step.toolCalled }}
                                                    </span>
                                                    <span
                                                        v-else
                                                        class="rounded-full border border-violet-500/30 bg-violet-500/10 px-2 py-0.5 text-violet-700 dark:text-violet-300"
                                                        >Reasoning</span
                                                    >
                                                </div>

                                                <MarkdownRenderer
                                                    :content="step.thought"
                                                />

                                                <div
                                                    v-if="step.toolCalled"
                                                    class="space-y-2"
                                                >
                                                    <div
                                                        v-if="
                                                            step.toolParameters
                                                        "
                                                    >
                                                        <p
                                                            class="mb-1 text-[10px] font-semibold tracking-wider text-muted-foreground uppercase"
                                                        >
                                                            Parameters
                                                        </p>
                                                        <pre
                                                            class="max-h-48 overflow-auto rounded-md border border-border bg-neutral-950/80 p-2 font-mono text-[11px] leading-relaxed text-neutral-200"
                                                            >{{
                                                                formatPayload(
                                                                    step.toolParameters,
                                                                )
                                                            }}</pre>
                                                    </div>
                                                    <div
                                                        v-if="
                                                            step.toolResult !==
                                                            null
                                                        "
                                                    >
                                                        <p
                                                            class="mb-1 text-[10px] font-semibold tracking-wider text-muted-foreground uppercase"
                                                        >
                                                            Result
                                                        </p>
                                                        <pre
                                                            class="max-h-64 overflow-auto rounded-md border border-border bg-neutral-950/80 p-2 font-mono text-[11px] leading-relaxed whitespace-pre-wrap text-neutral-200"
                                                            >{{
                                                                formatPayload(
                                                                    step.toolResult,
                                                                )
                                                            }}</pre>
                                                    </div>
                                                </div>
                                            </div>
                                        </div>
                                    </details>

                                    <p
                                        v-if="message.createdAt"
                                        class="px-1 text-[10px] text-muted-foreground"
                                    >
                                        {{ formatTimestamp(message.createdAt) }}
                                    </p>
                                </template>

                                <p
                                    v-if="
                                        message.role === 'user' &&
                                        message.createdAt
                                    "
                                    class="px-1 text-[10px] text-muted-foreground"
                                >
                                    {{ formatTimestamp(message.createdAt) }}
                                </p>
                            </div>
                        </div>
                    </div>
                </div>

                <form
                    class="shrink-0 border-t border-border bg-card p-3 sm:p-4"
                    @submit.prevent="sendMessage"
                >
                    <div
                        class="flex items-end gap-2 rounded-xl border border-input bg-background p-2 transition-colors focus-within:border-emerald-500"
                    >
                        <label for="assistant-composer" class="sr-only"
                            >Message assistant</label
                        >
                        <textarea
                            id="assistant-composer"
                            ref="composerRef"
                            v-model="draft"
                            rows="1"
                            maxlength="4000"
                            placeholder="Ask about incidents, logs, rules, or active bans…"
                            class="max-h-40 min-h-10 flex-1 resize-none bg-transparent px-2 py-2 text-sm text-foreground outline-none placeholder:text-muted-foreground disabled:cursor-not-allowed disabled:opacity-60"
                            :disabled="sending"
                            @keydown="handleComposerKeydown"
                        ></textarea>
                        <button
                            type="submit"
                            class="inline-flex h-10 w-10 shrink-0 items-center justify-center rounded-lg bg-emerald-600 text-white transition-colors hover:bg-emerald-500 disabled:cursor-not-allowed disabled:opacity-40"
                            :disabled="!canSend"
                            :aria-label="
                                isBusy
                                    ? 'Waiting for assistant reply'
                                    : 'Send message'
                            "
                            :title="
                                isBusy
                                    ? 'Waiting for assistant reply'
                                    : 'Send message'
                            "
                        >
                            <Loader2
                                v-if="sending || isBusy"
                                class="h-4 w-4 animate-spin motion-reduce:animate-none"
                            />
                            <Send v-else class="h-4 w-4" />
                        </button>
                    </div>
                    <div
                        class="mt-1.5 flex flex-wrap items-center justify-between gap-2 text-[10px] text-muted-foreground"
                    >
                        <span
                            v-if="isBusy"
                            class="inline-flex items-center gap-1.5"
                        >
                            <Loader2
                                class="h-3 w-3 animate-spin motion-reduce:animate-none"
                            />
                            Assistant is analyzing stored SOC data…
                        </span>
                        <span v-else
                            >Read-only. Enter to send, Shift+Enter for a new
                            line.</span
                        >
                        <span class="font-mono">{{ draft.length }}/4000</span>
                    </div>
                </form>
            </section>
        </div>
    </div>
</template>
