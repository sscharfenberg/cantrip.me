/** The site's main areas, as the header's site menu offers them. */
export type SiteArea = "collection" | "decks";

/** Path prefixes of each area: containers are part of the collection. */
const AREAS: Record<SiteArea, readonly string[]> = {
    collection: ["/collection", "/containers"],
    decks: ["/decks"]
};

/**
 * The area a page belongs to, read from its URL (`/decks/abc?tab=x`), or
 * null for a page in none of them. A prefix counts as a whole path
 * segment: `/decksomething` is no deck page.
 */
export function siteArea(url: string): SiteArea | null {
    const path = url.split(/[?#]/, 1)[0];

    for (const [area, prefixes] of Object.entries(AREAS) as [SiteArea, readonly string[]][]) {
        if (prefixes.some(prefix => path === prefix || path.startsWith(prefix + "/"))) return area;
    }

    return null;
}
