const WIB_TIME_ZONE = 'Asia/Jakarta';

const dateTimeFormatter = new Intl.DateTimeFormat('en-US', {
    timeZone: WIB_TIME_ZONE,
    year: 'numeric',
    month: '2-digit',
    day: '2-digit',
    hour: '2-digit',
    minute: '2-digit',
    second: '2-digit',
    hourCycle: 'h23',
});

const shortFormatter = new Intl.DateTimeFormat('en-US', {
    timeZone: WIB_TIME_ZONE,
    month: 'short',
    day: 'numeric',
    hour: '2-digit',
    minute: '2-digit',
    hourCycle: 'h23',
});

function toDate(value: string | null | undefined): Date | null {
    if (!value) return null;
    const date = new Date(value);
    return Number.isNaN(date.getTime()) ? null : date;
}

function partsInWib(date: Date): Record<string, string> {
    const parts: Record<string, string> = {};
    for (const part of dateTimeFormatter.formatToParts(date)) {
        parts[part.type] = part.value;
    }
    return parts;
}

export function formatWibClock(value: string | null | undefined): string {
    const date = toDate(value);
    if (!date) return value ?? '';

    const parts = partsInWib(date);
    return `${parts.hour}:${parts.minute}:${parts.second}`;
}

export function formatWibDateTime(value: string | null | undefined): string {
    const date = toDate(value);
    if (!date) return value ?? '';

    const parts = partsInWib(date);
    return `${parts.year}-${parts.month}-${parts.day} ${parts.hour}:${parts.minute}:${parts.second} WIB`;
}

export function formatWibShort(value: string | null | undefined): string {
    const date = toDate(value);
    if (!date) return '';

    return `${shortFormatter.format(date)} WIB`;
}
