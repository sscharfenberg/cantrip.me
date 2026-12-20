/******************************************************************************
 * The user's API tokens, as the dashboard receives them (DashboardController, ApiTokenController::row).
 *
 * Never the token itself: the server keeps only its hash, and answers the whole token once, to the
 * request that makes it. Instants are ISO-8601, formatted in the user's locale on the client.
 *****************************************************************************/

/** One of the user's API tokens. */
export type ApiToken = {
    /** UUID — :key, and the route parameter for deleting it. */
    id: string;
    /** The user's name for it: which server holds it. */
    name: string;
    /** Its last four characters, to tell it apart from the others. */
    hint: string;
    /** When it was made. */
    createdAt: string | null;
    /** When a request last used it, to the minute; null for one never used. */
    lastUsedAt: string | null;
};

/** The account's standing with the API, and the limits the section names. */
export type ApiAccess = {
    /** Since when the account's API access is suspended; null while it is not. */
    suspendedAt: string | null;
    /** Requests a minute, all of the account's tokens together. */
    perMinute: number;
    /** Requests a UTC day, all of the account's tokens together. */
    perDay: number;
    /** Tokens an account may hold. */
    maxTokens: number;
    /** On how many days over the limits suspend an account … */
    suspendAfterDays: number;
    /** … within how many days. */
    withinDays: number;
};

/** A token just made: the one moment its whole value is known. */
export type CreatedApiToken = {
    name: string;
    plain: string;
};

/** The props the API section reads. */
export type ApiTokensPageProps = {
    apiTokens: ApiToken[];
    apiAccess: ApiAccess;
    /** How long one password confirmation lasts, in seconds (`auth.password_timeout`). */
    passwordConfirmSeconds: number;
    csrfToken: string;
};
