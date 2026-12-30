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

    /** Takes a toast away whose words or whose button no longer hold. */
    function dismiss(text) { if (root.host && root.host.toasts) root.host.toasts.dismiss(text); }

    function success(text) { root.show(text, "success"); }
    function error(text) { root.show(text, "error"); }

    /** Shows why an operation of the client core failed. The button is for what it did before. */
    function refused(answer, actionText, action) {
        // The operation belongs to an account that has signed out since.
        if (root.host && answer.code !== "account_changed") root.host.notify(answer.error, "error", actionText, action);
    }
}
