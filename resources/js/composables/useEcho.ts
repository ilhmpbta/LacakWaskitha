import Echo from 'laravel-echo';
import Pusher from 'pusher-js';
import {
    computed,
    onMounted,
    ref,
    shallowRef,
    type Ref,
    type ShallowRef,
} from 'vue';

declare global {
    interface Window {
        Pusher: typeof Pusher;
        Echo: Echo<'reverb'>;
    }
}

let echoInstance: Echo<'reverb'> | null = null;

const echoRef = shallowRef<Echo<'reverb'> | null>(null);

/**
 * Where the socket actually is. A boolean could not distinguish "not attempted
 * yet" from "tried and failed", which is the difference between a page that is
 * still loading and a page that will never update — and that ambiguity is what
 * made a silent outage look like a working app.
 */
export type ConnectionState = 'connecting' | 'live' | 'offline';

const connectionState = ref<ConnectionState>('connecting');
const isConnected = computed(() => connectionState.value === 'live');

export interface UseEchoReturn {
    echo: ShallowRef<Echo<'reverb'> | null>;
    connectionState: Ref<ConnectionState>;
    isConnected: Ref<boolean>;
}

export function useEcho(): UseEchoReturn {
    onMounted(() => {
        if (!echoInstance) {
            window.Pusher = Pusher;

            echoInstance = new Echo({
                broadcaster: 'reverb',
                key: import.meta.env.VITE_REVERB_APP_KEY,
                wsHost: import.meta.env.VITE_REVERB_HOST,
                wsPort: import.meta.env.VITE_REVERB_PORT ?? 80,
                wssPort: import.meta.env.VITE_REVERB_PORT ?? 443,
                forceTLS:
                    (import.meta.env.VITE_REVERB_SCHEME ?? 'https') === 'https',
                enabledTransports: ['ws', 'wss'],
            });

            const connection = echoInstance.connector?.pusher.connection;

            connection?.bind('connected', () => {
                connectionState.value = 'live';
            });
            connection?.bind('disconnected', () => {
                connectionState.value = 'connecting';
            });
            // 'unavailable' is pusher's name for "retrying will not help" — the
            // server is unreachable, as opposed to briefly interrupted.
            connection?.bind('unavailable', () => {
                connectionState.value = 'offline';
            });
            connection?.bind('failed', () => {
                connectionState.value = 'offline';
            });
        }

        echoRef.value = echoInstance;
    });

    return { echo: echoRef, connectionState, isConnected };
}
