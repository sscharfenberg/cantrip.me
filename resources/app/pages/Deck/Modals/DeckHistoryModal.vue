<script setup lang="ts">
/**
 * DeckHistoryModal
 *
 * The deck's history for its owner: every change to its cards by day, newest first, loaded when
 * the dialog opens and a page at a time below. Each change shows its time once and its entries in
 * the order it wrote them; one that wrote more than {@link SHOWN} entries — leaving explicit
 * tracking frees every claim at once — shows the rest on request.
 */
import { onMounted, reactive } from "vue";
import { useI18n } from "vue-i18n";
import DeckHistoryEntry from "Components/Deck/History/DeckHistoryEntry.vue";
import Modal from "Components/Modal/Modal.vue";
import Icon from "Components/UI/Icon.vue";
import LoadingSpinner from "Components/UI/LoadingSpinner.vue";
import { useDeckHistory } from "Composables/useDeckHistory.ts";
import { useFormatting } from "Composables/useFormatting.ts";
import type { DeckHistoryBatch } from "Types/deckHistory.ts";
import type { DeckMeta } from "Types/deckPage.ts";

const props = defineProps<{ deck: DeckMeta }>();
const emit = defineEmits<{ close: [] }>();

/** Entries a change shows before the rest is asked for. */
const SHOWN = 5;

const { locale } = useI18n();
const { days, hasMore, loading, failed, events, load, loadMore } = useDeckHistory(() => props.deck.id);
const { formatDate } = useFormatting();
const expanded = reactive(new Set<string>());

/** Hours and minutes, in the app's language. */
const time = (iso: string | null): string =>
    iso === null ? "" : new Date(iso).toLocaleTimeString(locale.value, { hour: "2-digit", minute: "2-digit" });
const shown = (batch: DeckHistoryBatch) => (expanded.has(batch.id) ? batch.events : batch.events.slice(0, SHOWN));

onMounted(load);
</script>

<template>
    <modal @close="emit('close')">
        <template #header>{{ $t("pages.deck.history.title", { name: deck.name }) }}</template>
        <div class="deck-history">
            <p v-if="failed" class="deck-history__failed" role="alert">
                <icon name="error" :size="1" /> {{ $t("pages.deck.history.failed") }}
            </p>
            <p v-else-if="!loading && events.length === 0">{{ $t("pages.deck.history.empty") }}</p>
            <section v-for="day in days" :key="day.day" class="deck-history__day">
                <h3 class="deck-history__date">{{ day.day === "" ? "" : formatDate(day.day) }}</h3>
                <div v-for="batch in day.batches" :key="batch.id" class="deck-history__batch">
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
                </div>
            </section>
            <loading-spinner v-if="loading" :size="3" />
        </div>
        <template v-if="hasMore" #footer>
            <button type="button" class="btn-default" :disabled="loading" @click="loadMore">
                <icon name="chevron" />
                {{ $t("pages.deck.history.more") }}
            </button>
        </template>
    </modal>
</template>

<style lang="scss" scoped>
.deck-history {
    display: flex;
    flex-direction: column;

    gap: 1rem;

    &__failed {
        display: flex;
        align-items: center;

        gap: 0.5ch;
    }

    &__date {
        margin: 0 0 0.25rem;

        font-size: 1rem;
    }

    &__list {
        display: flex;
        flex-direction: column;

        padding: 0;
        margin: 0;
        gap: 0.25rem;

        list-style: none;
    }

    &__batch {
        display: flex;
        align-items: baseline;

        gap: 1ch;
    }

    &__time {
        opacity: 0.7;

        flex: 0 0 auto;

        font-variant-numeric: tabular-nums;
    }
}
</style>
