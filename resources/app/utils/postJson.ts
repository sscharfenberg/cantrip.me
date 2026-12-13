import { requestFailureKey } from "@/utils/requestFailure.ts";

/** A JSON POST's outcome: the answer, or the validation errors and what to tell the user. */
export type PostJsonResult<T> =
    | { ok: true; data: T }
    | {
          ok: false;
          /** Validation errors flattened to field → first message; empty when the request failed otherwise. */
          errors: Record<string, string>;
          /** What to tell the user: the first validation error, else the message for the status. */
          message: string;
      };

/**
 * POST a JSON body with the page's CSRF token and read the JSON answer.
 * A 422 comes back as its errors, flattened to one message per field; any
 * other failure — no connection, an expired session, an answer that is no
 * JSON — as the message for its status ({@link requestFailureKey}).
 *
 * @param url - Where to POST.
 * @param body - The request body, sent as JSON.
 * @param csrfToken - The page's CSRF token.
 * @param t - The caller's translate function.
 */
export const postJson = async <T>(
    url: string,
    body: unknown,
    csrfToken: string,
    t: (key: string) => string
): Promise<PostJsonResult<T>> => {
    const failure = (status: number): PostJsonResult<T> => ({
        ok: false,
        errors: {},
        message: t(requestFailureKey(status))
    });
    let response: Response;
    try {
        response = await fetch(url, {
            method: "POST",
            headers: {
                "Content-Type": "application/json",
                "X-CSRF-TOKEN": csrfToken,
                Accept: "application/json"
            },
            body: JSON.stringify(body)
        });
    } catch {
        return failure(0);
    }
    const data = (await response.json().catch(() => undefined)) as unknown;
    if (response.ok) {
        return data === undefined ? failure(response.status) : { ok: true, data: data as T };
    }
    if (response.status === 422) {
        const answer = (data ?? {}) as { errors?: Record<string, string[]>; message?: string };
        const errors = Object.fromEntries(
            Object.entries(answer.errors ?? {}).map(([field, messages]) => [field, messages[0] ?? ""])
        );
        const message = Object.values(errors)[0] || answer.message || t(requestFailureKey(422));
        return { ok: false, errors, message };
    }
    return failure(response.status);
};
