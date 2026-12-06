import { router, usePage } from "@inertiajs/vue3";
import { useI18n } from "vue-i18n";
import { requestFailureMessage } from "@/utils/requestFailure.ts";
import { useToast } from "Composables/useToast.ts";

/** Return type of the {@link useAssignStack} composable. */
export type UseAssignStackReturn = {
    assignStack: (deckId: string, deckCardId: string, stackId: string | null, reload: string[]) => Promise<void>;
};

/**
 * "Assign physical copy" for a deck card — a mainboard row, a commander or
 * the companion, which are all deck cards.
 */
export function useAssignStack(): UseAssignStackReturn {
    const page = usePage();
    const { t } = useI18n();
    const { addToast } = useToast();

    /**
     * PATCH the chosen stack id (or null to clear), then reload the props
     * that show it: the row's own list for its collection-status badge,
     * `deck` because the header's worth prices a claimed copy at its stack's
     * finish, and `hasUnclaimedCards` for the "Unclaimed cards" menu entry.
     * A refused or lost request reloads nothing and says why in a toast.
     *
     * @param reload - The props to reload on success.
     */
    async function assignStack(
        deckId: string,
        deckCardId: string,
        stackId: string | null,
        reload: string[]
    ): Promise<void> {
        const response = await fetch(`/api/decks/${deckId}/cards/${deckCardId}/assigned-stacks`, {
            method: "PATCH",
            headers: {
                "Content-Type": "application/json",
                "X-CSRF-TOKEN": page.props.csrfToken as string,
                Accept: "application/json"
            },
            body: JSON.stringify({ card_stack_id: stackId })
        }).catch(() => null);
        if (!response?.ok) {
            addToast(await requestFailureMessage(response, t), "error");
            return;
        }
        router.reload({ only: reload });
    }

    return { assignStack };
}
