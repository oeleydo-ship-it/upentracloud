import { useCallback, useEffect, useState } from 'react';

export type FavoriteItem = {
    id: string;
    title: string;
    href: string;
    kind: 'server' | 'app' | 'database';
};

const STORAGE_KEY = 'upentra_favorites_v1';
const EVENT_NAME = 'upentra:favorites-changed';

function readFavorites(): FavoriteItem[] {
    if (typeof window === 'undefined') {
        return [];
    }
    try {
        const raw = window.localStorage.getItem(STORAGE_KEY);
        if (!raw) {
            return [];
        }
        const parsed = JSON.parse(raw) as unknown;
        return Array.isArray(parsed) ? (parsed as FavoriteItem[]) : [];
    } catch {
        return [];
    }
}

export function useFavorites() {
    const [favorites, setFavorites] = useState<FavoriteItem[]>(() =>
        readFavorites(),
    );

    useEffect(() => {
        const sync = () => setFavorites(readFavorites());
        window.addEventListener(EVENT_NAME, sync);
        window.addEventListener('storage', sync);
        return () => {
            window.removeEventListener(EVENT_NAME, sync);
            window.removeEventListener('storage', sync);
        };
    }, []);

    const isFavorite = useCallback(
        (id: string) => favorites.some((f) => f.id === id),
        [favorites],
    );

    const toggleFavorite = useCallback((item: FavoriteItem) => {
        const current = readFavorites();
        const exists = current.some((f) => f.id === item.id);
        const next = exists
            ? current.filter((f) => f.id !== item.id)
            : [...current, item];
        try {
            window.localStorage.setItem(STORAGE_KEY, JSON.stringify(next));
        } catch {
            // Ignore storage quota errors
        }
        setFavorites(next);
        window.dispatchEvent(new CustomEvent(EVENT_NAME));
    }, []);

    return { favorites, isFavorite, toggleFavorite };
}
