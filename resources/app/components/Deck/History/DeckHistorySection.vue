<script setup lang="ts">
/**
 * DeckHistorySection
 *
 * The deck's history for its owner, as a collapsible below the deck statistics: every change to
 * its cards by day, newest first, loaded the first time it opens and a page at a time below. Each
 * change is a frame with its time and its entries in the order it wrote them; one that wrote more
 * than {@link SHOWN} entries — leaving explicit tracking frees every claim at once — shows the rest
 * on request.
 */
import { reactive, ref } from "vue";
import { useI18n } from "vue-i18n";
import Accordion from "Components/UI/Accordion.vue";
import Icon from "Components/UI/Icon.vue";
import LoadingSpinner from "Components/UI/LoadingSpinner.vue";
import { useDeckHistory } from "Composables/useDeckHistory.ts";
import { useFormatting } from "Composables/useFormatting.ts";
import type { DeckHistoryBatch } from "Types/deckHistory.ts";
import type { DeckMeta } from "Types/deckPage.ts";
import DeckHistoryEntry from "./DeckHistoryEntry.vue";

const props = defineProps<{ deck: DeckMeta }>();

/** Entries a change shows before the rest is asked for. */
const SHOWN = 5;

const { locale } = useI18n();
const { days, hasMore, loading, failed, events, load, loadMore } = useDeckHistory(() => props.deck.id);
const { formatDate } = useFormatting();
const expanded = reactive(new Set<string>());

/** The history loads the first time the section opens, never before. */
const loaded = ref(false);
const onToggle = (open: boolean): void => {
    if (!open || loaded.value) return;
    loaded.value = true;
    void load();
};

/** Hours and minutes, in the app's language. */
const time = (iso: string | null): string =>
    iso === null ? "" : new Date(iso).toLocaleTimeString(locale.value, { hour: "2-digit", minute: "2-digit" });
const shown = (batch: DeckHistoryBatch) => (expanded.has(batch.id) ? batch.events : batch.events.slice(0, SHOWN));
</script>

<template>
    <accordion class="deck-history" @toggle="onToggle">
        <template #head>
            <span class="deck-history__hdl"><icon name="calendar" />{{ $t("pages.deck.history.title") }}</span>
        </template>
        <template #body>
            <div class="deck-history__body">
                <p v-if="failed" class="deck-history__failed" role="alert">
                    <icon name="error" :size="1" /> {{ $t("pages.deck.history.failed") }}
                </p>
                <p v-else-if="loaded && !loading && events.length === 0" class="deck-history__empty">
                    {{ $t("pages.deck.history.empty") }}
                </p>
                <section v-for="day in days" :key="day.day" class="deck-history__day">
                    <h3 class="deck-history__date">
                        <icon name="calendar" :size="1" :additional-classes="['deck-history__date-icon']" />
                        {{ day.day === "" ? "" : formatDate(day.day) }}
                    </h3>
                    <ol class="deck-history__batches">
                        <li v-for="batch in day.batches" :key="batch.id" class="deck-history__batch">
                            <time class="deck-history__time" :datetime="batch.created_at ?? undefined">{{
                                time(batch.created_at)
                            }}</time>
                            <ul class="deck-history__list">
                                <li v-for="event in shown(batch)" :key="event.id" class="deck-history__entry">
                                    <deck-history-entry :event="event" />
                                </li>
                                <li v-if="batch.events.length > SHOWN && !expanded.has(batch.id)">
                                    <button type="button" class="btn-default" @click="expanded.add(batch.id)">
                                        {{ $t("pages.deck.history.show_more", { count: batch.events.length - SHOWN }) }}
                                    </button>
                                </li>
                            </ul>
                        </li>
                    </ol>
                </section>
                <loading-spinner v-if="loading" :size="3" />
                <button v-if="hasMore" type="button" class="btn-default deck-history__more" :disabled="loading" @click="loadMore">
                    <icon name="chevron" />
                    {{ $t("pages.deck.history.more") }}
                </button>
            </div>
        </template>
    </accordion>
</template>

<style lang="scss" scoped>
@use "sass:map";
@use "Abstracts/colors" as c;
@use "Abstracts/mixins" as m;
@use "Abstracts/sizes" as s;

.deck-history {
    &__hdl {
        display: flex;
        align-items: center;

        gap: 0.5rem;
    }

    &__body {
        display: flex;
        flex-direction: column;

        gap: map.get(s.$components, "deck-history", "day-gap");
    }

    &__failed {
        display: flex;
        align-items: center;

        margin: 0;
        gap: 0.5ch;
    }

    &__empty {
        margin: 0;
    }

    &__date {
        display: flex;
        align-items: center;

        margin: 0 0 0.5rem;
        gap: 0.75ch;

        font-size: 1rem;
    }

    &__date-icon {
        color: map.get(c.$components, "deck-history", "date-icon");
    }

    &__batches,
    &__list {
        display: flex;
        flex-direction: column;

        padding: 0;
        margin: 0;

        list-style: none;
    }

    &__batches {
        gap: 0.5rem;
    }

    &__list {
        gap: 0.25rem;
    }

    // one change: a frame, alternating like a data table's rows; the time beside its entries
    // once there is room, above them before
    &__batch {
        display: grid;
        grid-template-columns: 1fr;

        padding: map.get(s.$components, "deck-history", "batch", "padding");
        border: map.get(s.$components, "deck-history", "batch", "border") solid
            map.get(c.$components, "deck-history", "batch", "border");
        gap: map.get(s.$components, "deck-history", "batch", "gap");

        background-color: map.get(c.$components, "deck-history", "batch", "background", "odd");
        border-radius: map.get(s.$components, "deck-history", "batch", "radius");

        &:nth-child(even) {
            background-color: map.get(c.$components, "deck-history", "batch", "background", "even");
        }

        @include m.mq("landscape") {
            grid-template-columns: auto 1fr;
        }
    }

    &__time {
        color: map.get(c.$components, "deck-history", "time");

        font-size: 0.9rem;
        font-variant-numeric: tabular-nums;
        line-height: 1.6;
    }

    &__entry {
        line-height: 1.6;
    }

    &__more {
        align-self: flex-start;
    }
}
</style>
