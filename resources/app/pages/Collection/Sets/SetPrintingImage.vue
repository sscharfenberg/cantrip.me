<script setup lang="ts">
/******************************************************************************
 * A printing's card on a set's completion page: a button that opens its
 * preview, and for a double-faced card the turn button the card previews
 * use (`face-image__flip`, the shared `_face-image.scss` partial). A missing
 * printing is greyed out inside a dashed frame.
 *****************************************************************************/
import { ref } from "vue";
import Icon from "Components/UI/Icon.vue";

defineProps<{
    name: string;
    /** Front face image URL. */
    image: string | null;
    /** Back face image URL; a double-faced card gets the turn button. */
    imageBack: string | null;
    missing: boolean;
}>();

/** @emits preview — the card was clicked. */
const emit = defineEmits<{ preview: [] }>();

/** True when the back face is showing. */
const flipped = ref(false);
/** True while the turn animation runs, so rapid clicks don't stack. */
const animating = ref(false);

function onFlip(): void {
    if (animating.value) return;
    animating.value = true;
    flipped.value = !flipped.value;
}
</script>

<template>
    <div
        class="face-image printing-image"
        :class="{ 'face-image--flipped': flipped, 'printing-image--missing': missing }"
        @transitionend="animating = false"
    >
        <button type="button" class="printing-image__card" @click="emit('preview')">
            <template v-if="image">
                <img
                    :src="image"
                    :alt="name"
                    class="face-image__front printing-image__face"
                    loading="lazy"
                    width="488"
                    height="680"
                />
                <img
                    v-if="imageBack"
                    :src="imageBack"
                    :alt="name"
                    class="face-image__back printing-image__face"
                    loading="lazy"
                    width="488"
                    height="680"
                />
            </template>
            <span v-else class="printing-image__face printing-image__face--none">{{ name }}</span>
        </button>
        <button
            v-if="image && imageBack"
            type="button"
            class="face-image__flip"
            :aria-label="$t('components.card_face_image.flip')"
            @click="onFlip"
        >
            <icon name="flip" />
        </button>
    </div>
</template>

<style lang="scss" scoped>
@use "sass:map";
@use "Abstracts/colors" as c;
@use "Abstracts/sizes" as s;

.printing-image {
    border-radius: map.get(s.$pages, "sets", "printing", "radius");

    &__card {
        display: block;
        position: relative;

        width: 100%;

        padding: 0;
        border: map.get(s.$pages, "sets", "printing", "missing-border") dashed transparent;

        background: none;
        border-radius: inherit;
        perspective: 800px;

        cursor: pointer;
    }

    &__face {
        height: auto;

        aspect-ratio: 488 / 680;

        &--none {
            display: flex;
            align-items: center;
            justify-content: center;

            width: 100%;
            padding: 1ch;

            text-align: center;
        }
    }

    // The back face fills the card the front face sizes.
    .face-image__back {
        height: 100%;
    }

    &--missing &__card {
        border-color: map.get(c.$pages, "sets", "printing", "missing-border");
    }

    &--missing &__face {
        opacity: 0.45;

        filter: grayscale(1);
    }
}
</style>
