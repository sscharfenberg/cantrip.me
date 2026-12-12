<script setup lang="ts">
/**
 * The (i) button of a card search box and the modal it opens: every search
 * token the server's `CardSearchParser` reads, each with what it finds and
 * an example. The syntax itself is never translated — a German user types
 * `t:creature` too — so tokens and examples live here, the explanations in
 * the language files.
 */
import { ref } from "vue";
import Modal from "Components/Modal/Modal.vue";
import Icon from "Components/UI/Icon.vue";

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

/** Whether the modal is showing. */
const isOpen = ref(false);
</script>

<template>
    <div class="search-tokens-help">
        <button
            type="button"
            class="popover-button popover-button--rounded popover-button--tiny"
            :aria-label="$t('card.search.tokens.open')"
            @click="isOpen = true"
        >
            <icon name="info-circle" />
        </button>
        <modal v-if="isOpen" @close="isOpen = false">
            <template #header>{{ $t("card.search.tokens.title") }}</template>
            <div class="search-tokens-help__content">
                <p>{{ $t("card.search.tokens.intro") }}</p>
                <dl class="search-tokens-help__list">
                    <div v-for="row in rows" :key="row.key" class="search-tokens-help__row">
                        <dt>
                            <code v-for="token in row.tokens" :key="token">{{ token }}</code>
                            <template v-if="!row.tokens.length">{{ $t("card.search.tokens.name_label") }}</template>
                        </dt>
                        <dd>
                            {{ $t(`card.search.tokens.rows.${row.key}`) }}
                            <code class="search-tokens-help__example">{{ row.example }}</code>
                        </dd>
                    </div>
                </dl>
                <p class="search-tokens-help__note">{{ $t("card.search.tokens.ignored") }}</p>
            </div>
        </modal>
    </div>
</template>

<style lang="scss" scoped>
@use "sass:map";
@use "Abstracts/colors" as c;
@use "Abstracts/sizes" as s;

.search-tokens-help {
    &__content {
        display: flex;
        flex-direction: column;

        gap: 0.75rem;

        p {
            margin: 0;
        }

        code {
            padding: 0 0.3ch;

            background-color: map.get(c.$components, "popover", "button", "background");

            border-radius: map.get(s.$components, "popover", "radius");

            font-family: ui-monospace, monospace;
            white-space: pre;
        }
    }

    // One framed row per token, its columns shared with every other row.
    &__list {
        display: grid;
        grid-template-columns: max-content 1fr;

        margin: 0;
        row-gap: map.get(s.$components, "search-tokens", "gap");
    }

    &__row {
        display: grid;
        grid-template-columns: subgrid;
        grid-column: 1 / -1;

        padding: map.get(s.$components, "search-tokens", "padding");
        border: map.get(s.$components, "search-tokens", "border") solid
            map.get(c.$components, "search-tokens", "border");
        column-gap: map.get(s.$components, "search-tokens", "column-gap");

        background-color: map.get(c.$components, "search-tokens", "background", "odd");
        border-radius: map.get(s.$components, "search-tokens", "radius");

        &:nth-child(even) {
            background-color: map.get(c.$components, "search-tokens", "background", "even");
        }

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
