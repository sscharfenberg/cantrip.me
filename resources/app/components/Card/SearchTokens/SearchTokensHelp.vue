<script setup lang="ts">
/**
 * The (i) button of a card search box and the popup it opens: every search
 * token the server's `CardSearchParser` reads, each with what it finds and
 * an example. The syntax itself is never translated — a German user types
 * `t:creature` too — so tokens and examples live here, the explanations in
 * the language files.
 */
import PopOver from "Components/UI/PopOver.vue";

type TokenRow = {
    /** Key under `card.search.tokens.rows`. */
    key: string;
    /** The token's spellings. */
    tokens: string[];
    /** A query that uses it. */
    example: string;
};

const rows: TokenRow[] = [
    { key: "name", tokens: [], example: "goblin guide" },
    { key: "type", tokens: ["t:", "type:"], example: "t:legendary t:creature" },
    { key: "oracle", tokens: ["o:", "oracle:"], example: 'o:"draw a card"' },
    { key: "mv", tokens: ["mv", "cmc"], example: "mv<=3" },
    { key: "rarity", tokens: ["r:", "rarity:"], example: "r>=rare" },
    { key: "color", tokens: ["c:", "color:"], example: "c:rg  c=rg  c<=rg  c:m  c:c" },
    { key: "identity", tokens: ["id:", "identity:"], example: "id:izzet" },
    { key: "set", tokens: ["set:", "s:", "e:"], example: "set:mh2" },
    { key: "number", tokens: ["cn:", "number:"], example: "set:mh2 cn:189" },
    { key: "negate", tokens: ["-"], example: "t:creature -t:legendary" }
];
</script>

<template>
    <pop-over
        icon="info-circle"
        :aria-label="$t('card.search.tokens.open')"
        class-string="popover-button--rounded popover-button--tiny search-tokens-help__button"
        width="min(40rem, 92dvw)"
    >
        <section class="search-tokens-help">
            <h2 class="search-tokens-help__title">{{ $t("card.search.tokens.title") }}</h2>
            <p>{{ $t("card.search.tokens.intro") }}</p>
            <dl class="search-tokens-help__list">
                <template v-for="row in rows" :key="row.key">
                    <dt>
                        <code v-for="token in row.tokens" :key="token">{{ token }}</code>
                        <template v-if="!row.tokens.length">{{ $t("card.search.tokens.name_label") }}</template>
                    </dt>
                    <dd>
                        {{ $t(`card.search.tokens.rows.${row.key}`) }}
                        <code class="search-tokens-help__example">{{ row.example }}</code>
                    </dd>
                </template>
            </dl>
            <p class="search-tokens-help__note">{{ $t("card.search.tokens.ignored") }}</p>
        </section>
    </pop-over>
</template>

<style lang="scss" scoped>
@use "sass:map";
@use "Abstracts/colors" as c;
@use "Abstracts/sizes" as s;

/**
 * Wider and taller than the menus the shared popover styles are made for,
 * so centred on the screen below the search box, or above it where there is
 * more room: anchored to the button's edge it ran off the screen.
 */
:deep(.popover-content) {
    inset: anchor(bottom) 0 auto;

    max-width: none;
    max-height: min(36rem, 70dvh);
    margin-inline: auto;

    position-try-fallbacks: flip-block;
}

.search-tokens-help {
    display: flex;
    flex-direction: column;

    gap: 0.75rem;

    &__title {
        margin: 0;

        font-size: 1.1rem;
    }

    p {
        margin: 0;
    }

    &__list {
        display: grid;
        grid-template-columns: max-content 1fr;

        margin: 0;
        gap: 0.5rem 1rem;

        dt {
            display: flex;
            align-content: start;
            flex-wrap: wrap;

            gap: 0.25rem;

            font-weight: 600;
        }

        dd {
            margin: 0;
        }
    }

    code {
        padding: 0 0.3ch;

        background-color: map.get(c.$components, "popover", "button", "background");

        border-radius: map.get(s.$components, "popover", "radius");

        font-family: ui-monospace, monospace;
        white-space: pre;
    }

    &__example {
        display: block;

        width: fit-content;
        margin-block-start: 0.25rem;
    }

    &__note {
        font-size: 0.9em;
    }
}
</style>
