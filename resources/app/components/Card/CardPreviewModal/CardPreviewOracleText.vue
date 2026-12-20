<script setup lang="ts">
/**
 * A card's Oracle text in the card details, under a headline like the other
 * sections and framed: a paragraph per line of the text, the symbols the
 * server knows drawn as their SVGs, reminder text in italics as cards print
 * it. A card with several faces names each one above its text; on a
 * double-faced card the text of the face its image shows stands out, and
 * follows the image when it turns.
 */
import { computed } from "vue";
import { parseOracleText } from "@/utils/oracleText.ts";
import Headline from "Components/UI/Headline.vue";
import type { CardSymbol, OracleTextFace } from "Types/cardPreview";
const props = defineProps<{
    /** Each face's Oracle text, front first. */
    faces: OracleTextFace[];
    /** The symbols the server knows, by notation ("{T}"). */
    symbols: Record<string, CardSymbol>;
    /** The face the card image shows (0 the front, 1 the back) on a double-faced card; null for any other. */
    visibleFace?: number | null;
}>();
/** Each face with its text split into lines of text and symbols. */
const parsed = computed(() =>
    props.faces.map(face => ({ face: face.face, name: face.name, lines: parseOracleText(face.text, props.symbols) }))
);
/** True when the faces can turn, so each is framed and the shown one stands out. */
const turnable = computed(() => props.visibleFace !== null && props.visibleFace !== undefined && props.faces.length > 1);
</script>

<template>
    <div class="cardstack-preview__collection">
        <headline :size="4">{{ $t("components.card_preview.oracle_text") }}</headline>
        <div class="cardstack-preview__oracle">
            <div
                v-for="(face, f) in parsed"
                :key="f"
                class="cardstack-preview__oracle-face"
                :class="{
                    'cardstack-preview__oracle-face--turnable': turnable,
                    'cardstack-preview__oracle-face--visible': turnable && face.face === visibleFace
                }"
            >
                <p v-if="parsed.length > 1" class="cardstack-preview__oracle-name">{{ face.name }}</p>
                <p v-for="(line, l) in face.lines" :key="l" class="cardstack-preview__oracle-line">
                    <template v-for="(segment, s) in line" :key="s">
                        <img
                            v-if="segment.kind === 'symbol'"
                            :src="segment.symbol.path"
                            :alt="segment.symbol.english"
                            class="cardstack-preview__oracle-symbol"
                        /><em v-else-if="segment.reminder">{{ segment.text }}</em
                        ><template v-else>{{ segment.text }}</template>
                    </template>
                </p>
            </div>
        </div>
    </div>
</template>
