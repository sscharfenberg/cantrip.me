/** One of the user's live sessions, as DashboardController sends it (`UserSessions::listFor`). */
export interface UserSession {
    /** The session's opaque name — an HMAC of its id, never the id itself. */
    key: string;
    /** The address of its last request; null when none was recorded. */
    ipAddress: string | null;
    /** The browser string of its last request; null when the client sent none. */
    userAgent: string | null;
    /** When it was last active, as an ISO-8601 instant. */
    lastActiveAt: string;
    /** The session of the browser looking at the list. */
    current: boolean;
}

/** The dashboard props the devices section reads. */
export interface UserSessionsPageProps {
    sessions: UserSession[];
    /** How long a password confirmation lasts, in seconds (`auth.password_timeout`). */
    passwordConfirmSeconds: number;
}
