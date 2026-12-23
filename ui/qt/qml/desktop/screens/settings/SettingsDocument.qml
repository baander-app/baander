import QtQuick
import Baander.Desktop.Components

/**
 * Preferences that the devices of an account save over each other, by their name in the client core. Declare it as
 * a direct child of its page.
 */
ClientWatch {
    id: root

    // They follow the state together, before `answered`. Bindings would follow it one after the other.
    property var payload: ({})
    property int version: 0
    property bool busy: false
    property bool loaded: false
    property string errorMessage: ""
    /** A save that met a newer server version, for SettingsConflictDialog, or null. */
    property var conflict: null
    /** What to call when the saves that are on their way have an outcome. */
    property var waiting: []

    /** There is an answer to show, or the reason why there is none. */
    signal answered()
    /** The server has taken what this device saved. */
    signal saved()

    /** Saves other values for these members, and calls `done(ok, message)` once the server or the person has decided. */
    function change(members, done) {
        root.run("change", members, done)
    }

    function save(payload) {
        root.run("save", { payload: payload }, null)
    }

    function run(operation, parameters, done) {
        const wait = done || (() => {})
        root.waiting.push(wait)
        actions.call(root.name + "." + operation, parameters, reply => {
            if (reply.ok) return
            root.waiting = root.waiting.filter(other => other !== wait)
            wait(false, reply.error)
        })
    }

    function follow() {
        const state = root.state
        root.payload = state && state.payload ? state.payload : ({})
        root.version = state ? state.version : 0
        root.busy = state !== null && (state.loading || state.saving)
        root.errorMessage = state && state.failure ? state.failure.message : ""
        root.loaded = state !== null && state.loaded
        if (!state) return
        if (state.conflict === null) {
            root.conflict = null
        } else if (root.conflict === null) {
            root.conflict = {
                version: state.conflict,
                keep: () => actions.call(root.name + ".keep"),
                adopt: () => actions.call(root.name + ".adopt")
            }
        }
        if (state.loading || state.saving || state.conflict !== null) return
        const waiting = root.waiting
        root.waiting = []
        root.answered()
        if (waiting.length > 0 && state.failure === null) root.saved()
        for (const done of waiting) done(state.failure === null, root.errorMessage)
    }

    onStateChanged: root.follow()

    ClientActions {
        id: actions
        client: root.client
    }
}
