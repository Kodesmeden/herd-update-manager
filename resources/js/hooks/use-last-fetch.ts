import { useSyncExternalStore } from 'react';

const STORAGE_KEY = 'last-fetch';

const listeners = new Set<() => void>();

const subscribe = (callback: () => void) => {
    listeners.add(callback);

    return () => listeners.delete(callback);
};

const formatLastFetch = (timestamp: string): string => {
    const date = new Date(timestamp);
    const time = date.toLocaleTimeString([], {
        hour: '2-digit',
        minute: '2-digit',
    });

    if (date.toDateString() === new Date().toDateString()) {
        return time;
    }

    return `${date.toLocaleDateString()} ${time}`;
};

/**
 * When "Fetch all" last succeeded for a section, or for the Laravel sites when null.
 */
export function useLastFetch(sectionId: number | null) {
    const storageKey =
        sectionId === null ? STORAGE_KEY : `${STORAGE_KEY}-${sectionId}`;
    const timestamp = useSyncExternalStore(
        subscribe,
        () => localStorage.getItem(storageKey),
        () => null,
    );

    const markFetched = (): void => {
        localStorage.setItem(storageKey, new Date().toISOString());
        listeners.forEach((listener) => listener());
    };

    return {
        lastFetch: timestamp ? formatLastFetch(timestamp) : null,
        markFetched,
    };
}
