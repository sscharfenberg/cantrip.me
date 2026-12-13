import { usePage } from "@inertiajs/vue3";
import { type Ref, ref } from "vue";
import { useI18n } from "vue-i18n";
import { postJson } from "@/utils/postJson.ts";
import type { DeckListParseResult } from "Types/deckListImport.ts";

/** A pasted list, or a deck list file uploaded on the deck import page. */
export type DeckListParseInput = { format: string } & ({ text: string } | { filename: string });

export type UseDeckListParseReturn = {
    /** A parse request is in flight. */
    parsing: Ref<boolean>;
    /** Validation errors of the last parse, field → message. */
    errors: Ref<Record<string, string>>;
    /** Parse and resolve the list for the review; null when it failed, see `errors`. */
    parse: (input: DeckListParseInput) => Promise<DeckListParseResult | null>;
};

/**
 * Parse and resolve a deck list for the review step
 * (`POST /api/decks/import-list/parse`, which writes nothing) — the paste
 * page's text and the deck import page's uploaded file alike. A failure
 * without validation errors is reported on the field the list came from.
 */
export const useDeckListParse = (): UseDeckListParseReturn => {
    const page = usePage();
    const { t } = useI18n();
    const parsing = ref(false);
    const errors = ref<Record<string, string>>({});

    const parse = async (input: DeckListParseInput): Promise<DeckListParseResult | null> => {
        parsing.value = true;
        errors.value = {};
        try {
            const result = await postJson<DeckListParseResult>(
                "/api/decks/import-list/parse",
                input,
                page.props.csrfToken as string,
                t
            );
            if (result.ok) return result.data;
            errors.value =
                Object.keys(result.errors).length > 0
                    ? result.errors
                    : { ["text" in input ? "text" : "filename"]: t("pages.deck_list_import.paste.failed") };
            return null;
        } finally {
            parsing.value = false;
        }
    };

    return { parsing, errors, parse };
};
