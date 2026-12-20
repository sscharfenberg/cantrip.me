<script setup lang="ts">
/**
 * /help/brackets — the Commander Brackets, laid out like Wizards' infographic:
 * what sets each bracket apart from the one below, then the five brackets,
 * each with what its players expect and what is off the table unless agreed.
 * After them the Game Changers (the Permanent Fast Mana ones apart), extra
 * turns, two-card combos and what the bracket hint on cantrip.me reads.
 * Each Game Changer previews on hover and opens the card detail modal.
 * Linked from the bracket field of the deck form and the bracket picker in
 * the deck header.
 *
 * The limits and both lists come from the server (`HelpController::brackets()`),
 * so the page says what `BracketSuggestionService` checks. No table: on a
 * phone every block stacks, side by side only where there is room.
 */
import { Head } from "@inertiajs/vue3";
import { computed, onMounted, ref } from "vue";
import { useI18n } from "vue-i18n";
import CardPreviewModal from "Components/Card/CardPreviewModal/CardPreviewModal.vue";
import Headline from "Components/UI/Headline.vue";
import Icon from "Components/UI/Icon.vue";
import LabelledLink from "Components/UI/LabelledLink.vue";
import Paragraph from "Components/UI/Paragraph.vue";
import StickyNav from "Components/UI/StickyNav.vue";
import { useBreadcrumbs } from "Composables/useBreadcrumbs.ts";
import BracketsHelpCards, { type BracketsHelpCard } from "./BracketsHelpCards.vue";

const props = defineProps<{
    /** Every card Scryfall marks as a Game Changer, by name, with the printing that pictures it. */
    gameChangers: BracketsHelpCard[];
    /** The Game Changers of the Permanent Fast Mana category, by name — only those the card data marks as Game Changers. */
    fastMana: string[];
    /** Game Changers brackets 3 and 4 allow, and fast-mana ones among bracket 4's. */
    limits: { bracket3: number; bracket4: number; bracket4FastMana: number };
}>();
const { t } = useI18n();
const { setBreadcrumbs } = useBreadcrumbs();
setBreadcrumbs([{ labelKey: "pages.help.brackets.link" }]);

const CONTENTS = ["brackets", "game-changers", "turns-and-combos", "cantrip"];
const CATEGORIES = ["disruption", "tutors", "resource_advantage", "fast_mana", "combo"];
const navItems = computed(() => CONTENTS.map(id => ({ id, label: t(`pages.help.brackets.toc.${id}`) })));

/** One line of a bracket's "unless agreed upon" list: the amount in bold, what it counts, and the qualifier below. */
type Rule = { key: string; amount: string; label: string; note?: string };
type Bracket = { number: number; turns: number | null; rules: Rule[] };

const brackets = computed<Bracket[]>(() => {
    const no = t("pages.help.brackets.rules.no");
    const upTo = (count: number) => `0–${count}`;
    const gameChangers = (amount: string, note?: string): Rule => ({
        key: "game_changers",
        amount,
        label: t("pages.help.brackets.rules.game_changers"),
        note
    });
    const extraTurns: Rule = { key: "extra_turns", amount: upTo(1), label: t("pages.help.brackets.rules.extra_turns") };
    const combos: Rule = {
        key: "combos",
        amount: no,
        label: t("pages.help.brackets.rules.combos"),
        note: t("pages.help.brackets.rules.combos_note")
    };
    const mld: Rule = { key: "mld", amount: no, label: t("pages.help.brackets.rules.mld") };
    return [
        { number: 1, turns: 9, rules: [gameChangers(no), extraTurns, combos, mld] },
        { number: 2, turns: 8, rules: [gameChangers(no), extraTurns, combos, mld] },
        {
            number: 3,
            turns: 7,
            rules: [
                gameChangers(upTo(props.limits.bracket3), t("pages.help.brackets.rules.not_fast_mana")),
                extraTurns,
                combos,
                mld
            ]
        },
        {
            number: 4,
            turns: 5,
            rules: [
                gameChangers(
                    upTo(props.limits.bracket4),
                    t("pages.help.brackets.rules.fast_mana_up_to", { count: props.limits.bracket4FastMana })
                ),
                mld
            ]
        },
        { number: 5, turns: null, rules: [] }
    ];
});

/** The Game Changers of the Permanent Fast Mana category, and the others. */
const fastManaCards = computed(() => props.gameChangers.filter(card => props.fastMana.includes(card.name)));
const otherGameChangers = computed(() => props.gameChangers.filter(card => !props.fastMana.includes(card.name)));

/** Preview-modal endpoint, or null while the modal is closed. */
const previewUrl = ref<string | null>(null);
const openPreview = (printingId: string): void => {
    previewUrl.value = `/cards/${printingId}/preview`;
};

/** A link from the deck form opens this page in a new tab: scroll to its #section once it exists. */
onMounted(() => {
    const id = decodeURIComponent(window.location.hash.slice(1));
    if (id) document.getElementById(id)?.scrollIntoView();
});
</script>

<template>
    <Head
        ><title>{{ $t("pages.help.brackets.title") }}</title></Head
    >
    <headline>
        <icon name="swords" :size="3" />
        {{ $t("pages.help.brackets.title") }}
    </headline>
    <paragraph>{{ $t("pages.help.brackets.intro") }}</paragraph>
    <sticky-nav :items="navItems" :label="$t('pages.help.brackets.contents')" />

    <section id="brackets" class="help-section">
        <headline :size="3">{{ $t("pages.help.brackets.toc.brackets") }}</headline>
        <ol class="steps" :aria-label="$t('pages.help.brackets.steps_label')">
            <li v-for="to in [2, 3, 4, 5]" :key="to" class="steps__step">
                <span class="steps__numbers"
                    >{{ to - 1 }} <icon name="chevron" :size="1" class="steps__arrow" aria-hidden="true" />
                    {{ to }}</span
                >
                <span class="steps__difference">
                    {{ $t("pages.help.brackets.difference") }}
                    <strong>{{ $t(`pages.help.brackets.steps.${to}`) }}</strong>
                </span>
            </li>
        </ol>

        <ol class="brackets">
            <li
                v-for="bracket in brackets"
                :id="`bracket-${bracket.number}`"
                :key="bracket.number"
                class="bracket help-section"
                :class="{ 'bracket--competitive': bracket.number === 5 }"
            >
                <div class="bracket__head">
                    <span class="bracket__number">{{ bracket.number }}</span>
                    <span class="bracket__title">
                        <strong class="bracket__name">{{ $t(`enums.bracket.${bracket.number}`) }}</strong>
                        <span class="bracket__kind">{{
                            $t(
                                bracket.number === 5
                                    ? "pages.help.brackets.competitive"
                                    : "pages.help.brackets.expressive"
                            )
                        }}</span>
                    </span>
                </div>
                <div class="bracket__block">
                    <h4 class="bracket__label">{{ $t("pages.help.brackets.players_expect") }}</h4>
                    <ul class="bracket__list">
                        <li v-for="part in ['first', 'second']" :key="part">
                            <strong>{{ $t(`pages.help.brackets.expect.${bracket.number}.${part}.lead`) }}</strong>
                            {{ $t(`pages.help.brackets.expect.${bracket.number}.${part}.text`) }}
                        </li>
                        <li>
                            <i18n-t v-if="bracket.turns" keypath="pages.help.brackets.setup" scope="global">
                                <template #turns>
                                    <strong>{{
                                        $t("pages.help.brackets.setup_turns", { count: bracket.turns })
                                    }}</strong>
                                </template>
                            </i18n-t>
                            <i18n-t v-else keypath="pages.help.brackets.any_turn" scope="global">
                                <template #turn>
                                    <strong>{{ $t("pages.help.brackets.any_turn_strong") }}</strong>
                                </template>
                            </i18n-t>
                        </li>
                    </ul>
                </div>
                <div class="bracket__block">
                    <template v-if="bracket.rules.length > 0">
                        <h4 class="bracket__label">{{ $t("pages.help.brackets.unless_agreed") }}</h4>
                        <ul class="bracket__list">
                            <li v-for="rule in bracket.rules" :key="rule.key">
                                <strong class="bracket__amount">{{ rule.amount }}</strong> {{ rule.label }}
                                <em v-if="rule.note" class="bracket__note">{{ rule.note }}</em>
                            </li>
                        </ul>
                    </template>
                    <template v-else>
                        <h4 class="bracket__label">{{ $t("pages.help.brackets.no_restrictions") }}</h4>
                        <div class="bracket__cedh">
                            <strong>cEDH</strong>
                            <p>{{ $t("pages.help.brackets.cedh") }}</p>
                        </div>
                    </template>
                </div>
            </li>
        </ol>
    </section>

    <section id="game-changers" class="help-section">
        <headline :size="3">{{ $t("pages.help.brackets.game_changers.title") }}</headline>
        <paragraph>{{
            $t("pages.help.brackets.game_changers.intro", {
                bracket3: limits.bracket3,
                bracket4: limits.bracket4
            })
        }}</paragraph>
        <ul class="categories">
            <li v-for="category in CATEGORIES" :key="category">
                <strong>{{ $t(`pages.help.brackets.game_changers.categories.${category}.name`) }}:</strong>
                {{ $t(`pages.help.brackets.game_changers.categories.${category}.text`) }}
            </li>
        </ul>
        <headline :size="4">{{ $t("pages.help.brackets.game_changers.fast_mana_title") }}</headline>
        <paragraph>{{
            $t("pages.help.brackets.game_changers.fast_mana_text", { count: limits.bracket4FastMana })
        }}</paragraph>
        <brackets-help-cards
            v-if="fastManaCards.length > 0"
            class="fast-mana"
            :cards="fastManaCards"
            @preview="openPreview"
        />
        <template v-if="otherGameChangers.length > 0">
            <headline :size="4">{{ $t("pages.help.brackets.game_changers.others_title") }}</headline>
            <brackets-help-cards class="other-game-changers" :cards="otherGameChangers" @preview="openPreview" />
        </template>
    </section>

    <section id="turns-and-combos" class="help-section">
        <headline :size="3">{{ $t("pages.help.brackets.toc.turns-and-combos") }}</headline>
        <headline :size="4">{{ $t("pages.help.brackets.turns.title") }}</headline>
        <paragraph>{{ $t("pages.help.brackets.turns.text") }}</paragraph>
        <headline :size="4">{{ $t("pages.help.brackets.combos.title") }}</headline>
        <paragraph>{{ $t("pages.help.brackets.combos.text") }}</paragraph>
    </section>

    <section id="cantrip" class="help-section">
        <headline :size="3">{{ $t("pages.help.brackets.cantrip.title") }}</headline>
        <paragraph>{{ $t("pages.help.brackets.cantrip.hint") }}</paragraph>
        <paragraph>{{ $t("pages.help.brackets.cantrip.not_checked") }}</paragraph>
        <paragraph>
            <i18n-t keypath="pages.help.brackets.cantrip.badges" scope="global">
                <!-- The deck view's own badges: its classes, inside the group its styles hang off. -->
                <template #gameChanger>
                    <span class="text-card-group badge-sample"
                        ><icon
                            v-tooltip="$t('pages.deck.game_changer')"
                            name="balance"
                            role="img"
                            :aria-label="$t('pages.help.brackets.cantrip.game_changer_icon')"
                            :additional-classes="['card__game-changer']"
                    /></span>
                </template>
                <template #mld>
                    <span class="text-card-group badge-sample"
                        ><icon
                            v-tooltip="$t('pages.deck.mld')"
                            name="landslide"
                            role="img"
                            :aria-label="$t('pages.help.brackets.cantrip.mld_icon')"
                            :additional-classes="['card__mld']"
                    /></span>
                </template>
            </i18n-t>
        </paragraph>
        <paragraph>
            <i18n-t keypath="pages.help.brackets.cantrip.source" scope="global">
                <template #announcement>
                    <labelled-link
                        href="https://magic.wizards.com/en/news/announcements/commander-brackets-beta-update-december-14-2026"
                        >{{ $t("pages.help.brackets.cantrip.announcement") }}</labelled-link
                    >
                </template>
                <template #infographic>
                    <labelled-link
                        href="https://media.wizards.com/2026/images/daily/Commander%20Brackets_12.14.2026_Hsdj38dhhD.pdf"
                        >{{ $t("pages.help.brackets.cantrip.infographic") }}</labelled-link
                    >
                </template>
            </i18n-t>
        </paragraph>
    </section>
    <card-preview-modal v-if="previewUrl" :preview-url="previewUrl" @close="previewUrl = null" />
</template>

<style scoped lang="scss">
@use "sass:map";
@use "Abstracts/colors" as c;
@use "Abstracts/mixins" as m;
@use "Abstracts/sizes" as s;

.help-section {
    scroll-margin-top: 1rem;
}

/* The infographic's band: what sets each bracket apart from the one below. One per row on a phone, two, then four. */
.steps {
    display: grid;
    grid-template-columns: 1fr;

    padding: 0;
    margin: 0 0 1lh;
    gap: 0.5rem;

    list-style: none;

    @include m.mq("portrait") {
        grid-template-columns: repeat(2, 1fr);
    }

    @include m.mq("desktop") {
        grid-template-columns: repeat(4, 1fr);
    }

    &__step {
        display: flex;
        align-items: center;

        padding: map.get(s.$components, "stats", "padding");
        border: map.get(s.$components, "stats", "border") solid map.get(c.$components, "stats", "border");
        gap: 1ch;

        background-color: map.get(c.$components, "stats", "explanation-background");
        border-radius: map.get(s.$components, "stats", "radius");
    }

    &__numbers {
        display: inline-flex;
        align-items: center;
        flex-shrink: 0;

        gap: 0.5ch;

        font-size: 1.5rem;
        font-weight: 900;
    }

    &__arrow {
        transform: rotate(-90deg);
    }

    &__difference {
        display: flex;
        flex-direction: column;

        overflow-wrap: break-word;

        min-width: 0;

        font-size: 0.8rem;
        line-height: 1.3;

        strong {
            font-size: 1rem;
        }
    }
}

/*
 * The five brackets: stacked on a phone, two side by side from landscape
 * (bracket 5 across both), the infographic's five columns once the page is
 * wide enough — where subgrid lines up their "Players expect" and "Unless
 * agreed upon" rows the way the infographic does.
 */
.brackets {
    display: grid;
    grid-template-columns: 1fr;

    padding: 0;
    margin: 1lh 0;
    gap: 0.75rem;

    list-style: none;

    @include m.mq("landscape") {
        grid-template-columns: repeat(2, 1fr);

        .bracket--competitive {
            grid-column: 1 / -1;
        }
    }

    @include m.mq("full") {
        grid-template-columns: repeat(5, 1fr);

        .bracket {
            grid-template-columns: 1fr;
            grid-template-rows: subgrid;
            grid-row: span 3;
        }

        .bracket--competitive {
            grid-column: auto;
        }
    }
}

.bracket {
    display: grid;
    align-content: start;

    /* "Players expect" beside "Unless agreed upon" once both get 15rem — never more than those two columns. */
    grid-template-columns: repeat(auto-fit, minmax(max(min(15rem, 100%), calc((100% - 3ch) / 2)), 1fr));

    padding: map.get(s.$components, "stats", "padding");
    border: map.get(s.$components, "stats", "border") solid map.get(c.$components, "stats", "border");
    gap: 0 3ch;

    background-color: map.get(c.$components, "stats", "background");
    color: map.get(c.$components, "stats", "surface");
    border-radius: map.get(s.$components, "stats", "radius");

    &__head {
        display: flex;
        align-items: center;
        grid-column: 1 / -1;

        gap: 1ch;
    }

    &__number {
        font-size: 2.5rem;
        font-weight: 900;
        line-height: 1;
    }

    &__title {
        display: flex;
        flex-direction: column;
    }

    &__name {
        font-size: 1.25rem;
        text-transform: uppercase;
        letter-spacing: 0.03em;
    }

    &__kind {
        font-size: 0.8rem;
    }

    &__label {
        margin: 0.75lh 0 0.25lh;

        font-size: 0.8rem;
        font-weight: 700;
        text-transform: uppercase;
        letter-spacing: 0.05em;
    }

    &__list {
        padding: 0;
        margin: 0;

        list-style: none;

        > li + li {
            margin-top: 0.4lh;
        }
    }

    &__amount {
        text-transform: uppercase;
    }

    &__note {
        display: block;

        font-size: 0.9em;
    }

    &__cedh {
        padding: map.get(s.$components, "stats", "explanation-padding");

        background-color: map.get(c.$components, "stats", "explanation-background");
        border-radius: map.get(s.$components, "stats", "radius");

        p {
            margin: 0.25lh 0 0;
        }
    }
}

.badge-sample {
    display: inline-flex;

    vertical-align: middle;
}

.categories > li + li {
    margin-top: 0.25lh;
}
</style>
