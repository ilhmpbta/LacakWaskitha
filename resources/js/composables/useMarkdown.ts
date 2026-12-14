import { marked } from 'marked';
import { onMounted, ref, toValue, watch, type Ref } from 'vue';
import type { MaybeRefOrGetter } from 'vue';

/**
 * Render a markdown string as HTML, sanitized.
 *
 * Two constraints shape this:
 *
 * 1. The agent's answer is derived from log lines an attacker wrote, so the
 *    result is never trusted — it is parsed, then sanitized, and only then
 *    handed to the template. `v-html` on raw model output would be a script
 *    injection primitive on a page that already holds a session.
 *
 * 2. DOMPurify reaches for `window` the moment it is imported, so importing it
 *    statically would break server-side rendering for every page. It is loaded
 *    on demand, and until it arrives the plain text is shown, escaped — so the
 *    server render and the client's first render agree and hydration is clean.
 */
interface UseMarkdownReturn {
    html: Ref<string>;
    isRendered: Ref<boolean>;
}

const escapeHtml = (value: string): string =>
    value
        .replace(/&/g, '&')
        .replace(/</g, '<')
        .replace(/>/g, '>')
        .replace(/"/g, '"');

export function useMarkdown(
    source: MaybeRefOrGetter<string | null>,
): UseMarkdownReturn {
    const html = ref('');
    const isRendered = ref(false);

    const text = () => toValue(source) ?? '';

    const render = async (): Promise<void> => {
        const markdown = text();

        if (markdown.trim() === '') {
            html.value = '';
            isRendered.value = false;
            return;
        }

        if (typeof window === 'undefined') {
            // Server render: show the text, do not attempt to sanitise.
            html.value = escapeHtml(markdown);
            isRendered.value = false;
            return;
        }

        try {
            const [{ default: DOMPurify }] = await Promise.all([
                import('dompurify'),
                import('marked'),
            ]);

            const parsed = marked.parse(markdown, { async: false, gfm: true });

            html.value = DOMPurify.sanitize(parsed, {
                // The answer is prose about a security incident; it has no
                // reason to contain forms, styles or frames.
                FORBID_TAGS: ['style', 'form', 'iframe', 'object', 'embed'],
                FORBID_ATTR: ['style', 'srcset'],
            });
            isRendered.value = true;
        } catch {
            // A parse or sanitise failure falls back to the escaped text rather
            // than leaving the panel empty.
            html.value = escapeHtml(markdown);
            isRendered.value = false;
        }
    };

    onMounted(() => void render());
    watch(text, () => void render());

    return { html, isRendered };
}
