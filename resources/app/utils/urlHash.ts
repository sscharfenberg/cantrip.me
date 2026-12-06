/**
 * Point the address bar's hash at `hash` (or drop it, for null) without a
 * new history entry — and without touching `history.state`, where Inertia
 * keeps the page it restores on Back and Forward. `replaceState(null, …)`
 * would wipe that page, and assigning `location.hash` would push an entry
 * Inertia has no page for.
 */
export function replaceUrlHash(hash: string | null): void {
    const url = `${window.location.pathname}${window.location.search}${hash ? `#${hash}` : ""}`;
    history.replaceState(history.state, "", url);
}
