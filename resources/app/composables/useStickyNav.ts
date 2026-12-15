import type { Ref } from "vue";
import { ref, onMounted, onUnmounted } from "vue";

/** Return type of the {@link useStickyNav} composable. */
export type UseStickyNavReturn = {
    sentinel: Ref<HTMLElement | null>;
    nav: Ref<HTMLElement | null>;
    isStuck: Ref<boolean>;
    activeSection: Ref<string | null>;
};

/**
 * Composable that drives a sticky nav's stuck state and active section
 * tracking using two separate `IntersectionObserver` instances.
 *
 * @param sections - The IDs of the sections the nav links point to. Must
 *   match the `id` attributes on the corresponding section elements.
 *
 * Returns a `sentinel` ref that must be bound to a zero-height element placed
 * immediately before the `<nav>` in the DOM — this is the anchor used to
 * detect when the nav has become stuck — and a `nav` ref for the `<nav>`
 * itself.
 *
 * `isStuck` and `activeSection` are reactive and update automatically as the
 * user scrolls or clicks a jump link. While mounted, the page's
 * `scroll-padding-top` is the nav's height, so a jump link or `scrollIntoView`
 * puts its section below the stuck nav rather than under it. The observers are
 * disconnected and the padding removed when the component that calls this
 * composable is unmounted.
 */
export const useStickyNav = (sections: string[]): UseStickyNavReturn => {
    const sentinel = ref<HTMLElement | null>(null);
    const nav = ref<HTMLElement | null>(null);
    const isStuck = ref(false);
    const activeSection = ref<string | null>(null);

    onMounted(() => {
        // The nav uses `position: sticky`, but CSS alone can't tell us when it's
        // actually stuck. The workaround: observe a zero-height sentinel placed
        // just before the nav. When the sentinel scrolls out of view (stops
        // intersecting), the nav must be stuck — so we flip `isStuck` to apply
        // the sticky variant styles.
        // threshold: [1] means the callback fires only when the sentinel is fully
        // visible or fully gone, avoiding intermediate states.
        const stickyObserver = new IntersectionObserver(
            entries => {
                isStuck.value = !entries[0]?.isIntersecting;
            },
            { threshold: [1] }
        );
        if (sentinel.value) stickyObserver.observe(sentinel.value);

        // rootMargin shrinks the effective viewport by 70% from the bottom,
        // creating a detection band in the top 30%. A section becomes "active"
        // the moment its top edge crosses into that band — whether the user
        // scrolled there or clicked a jump link.
        // threshold: 0 fires as soon as even 1px of the section enters the band.
        const sectionObserver = new IntersectionObserver(
            entries => {
                entries.forEach(entry => {
                    if (entry.isIntersecting) {
                        activeSection.value = entry.target.id;
                    }
                });
            },
            { rootMargin: "0px 0px -70% 0px", threshold: 0 }
        );
        sections.forEach(id => {
            const el = document.getElementById(id);
            if (el) sectionObserver.observe(el);
        });

        // The nav wraps onto more rows on a narrow screen, so its height is
        // measured, not assumed: set at once (a page scrolling to its #section
        // on mount comes right after), then kept as the nav resizes.
        const root = document.documentElement;
        const setScrollPadding = (height: number) => root.style.setProperty("scroll-padding-top", `${height}px`);
        const navObserver = new ResizeObserver(entries => {
            const height = entries[0]?.borderBoxSize[0]?.blockSize;
            if (height !== undefined) setScrollPadding(height);
        });
        if (nav.value) {
            setScrollPadding(nav.value.getBoundingClientRect().height);
            navObserver.observe(nav.value);
        }

        onUnmounted(() => {
            stickyObserver.disconnect();
            sectionObserver.disconnect();
            navObserver.disconnect();
            root.style.removeProperty("scroll-padding-top");
        });
    });

    return { sentinel, nav, isStuck, activeSection };
};
