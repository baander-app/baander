pragma Singleton
import QtQuick

/**
 * Raises a toast from any desktop page, menu or helper. The desktop shell assigns itself as
 * `host` and draws the message; while no shell exists the message is dropped.
 */
QtObject {
    id: root
    property var host: null
    /** Something that covers the shell, also from another window; the toasts lie in it while it is set. */
    property Item layer: null

    /** `kind` is `info`, `success`, `warning` or `error`. */
    function show(text, kind) {
        if (root.host) root.host.notify(text, kind);
    }

    /** A toast with a button named `actionText`, which calls `action`. */
    function offer(text, actionText, action) {
        if (root.host) root.host.notify(text, "info", actionText, action);
    }

    function success(text) { root.show(text, "success"); }
    function error(text) { root.show(text, "error"); }

    /** Shows why an operation of the client core failed. */
    function refused(answer) {
        // The operation belongs to an account that has signed out since.
        if (answer.code !== "account_changed") root.error(answer.error);
    }

    /** Shows the message of a failed `desktopApi` response, or `fallback` when it carries none. */
    function failure(response, fallback) {
        // The request belongs to an account that has signed out since.
        if (response && response.errorCode === "session_changed") return;
        const message = response && response.error ? String(response.error) : fallback;
        const seconds = response ? Number(response.retryAfterSeconds) || 0 : 0;
        root.error(seconds > 0 ? message + " Try again in " + seconds + " seconds." : message);
    }
}
