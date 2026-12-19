<script setup lang="ts">
/******************************************************************************
 * SiteMenu
 * The site's two main areas, Collection and Decks, as two primary buttons
 * joined in the middle (landscape and wider; the portrait header has
 * SiteMenuPopover instead). The button of the area the page belongs to is
 * `aria-current`: "page" on the area's own page, "true" on a page within it.
 * The button styles light either with a halo.
 *****************************************************************************/
import { Link, usePage } from "@inertiajs/vue3";
import { computed } from "vue";
import Icon from "Components/UI/Icon.vue";
import { siteArea } from "./siteArea.ts";

const page = usePage();

/** The area the current page belongs to, if any. */
const currentArea = computed(() => siteArea(page.url));

/** The page's path, without query or fragment. */
const currentPath = computed(() => page.url.split(/[?#]/, 1)[0]);

/** `aria-current` of an area's link: the page itself, a page within it, or none. */
const ariaCurrent = (area: string, href: string): "page" | "true" | undefined => {
    if (currentArea.value !== area) return undefined;
    return currentPath.value === href ? "page" : "true";
};

const links = [
    { area: "collection", href: "/collection", icon: "collection", label: "pages.collection.link" },
    { area: "decks", href: "/decks", icon: "deck", label: "pages.decks.link" }
] as const;
</script>

<template>
    <ul class="site-menus" :aria-label="$t('header.site_nav')">
        <li v-for="link in links" :key="link.area">
            <Link
                :href="link.href"
                class="btn-primary"
                :aria-current="ariaCurrent(link.area, link.href)"
            >
                <icon :name="link.icon" />
                {{ $t(link.label) }}
            </Link>
        </li>
    </ul>
</template>

<style scoped lang="scss">
@use "sass:map";
@use "Abstracts/mixins" as m;
@use "Abstracts/sizes" as s;

.site-menus {
    display: none;

    padding: 0;
    margin: 0;

    list-style: none;

    @include m.mq("landscape") {
        display: flex;
        flex-direction: row;

        margin-left: auto;
        gap: map.get(s.$components, "header", "sitelink-gap");
    }

    > li {
        display: flex;
    }

    // joined in the middle: only the outer edges stay round
    > li:first-child > .btn-primary {
        border-start-end-radius: 0;
        border-end-end-radius: 0;
    }

    > li:last-child > .btn-primary {
        border-start-start-radius: 0;
        border-end-start-radius: 0;
    }
}
</style>
