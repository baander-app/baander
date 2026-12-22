import QtQuick
import Baander.Desktop.Components

/**
 * One list of the account, answered as `{ data: [...] }` at `path`. `load()` shows its progress and its
 * failure; the read after a live change shows neither and keeps the loaded items when it fails. A list
 * without `families` has no live changes to follow. Declare it as a direct child of its section.
 */
DesktopLiveReload {
    id: root

    property var api: null
    property string path: ""
    property string failure: ""
    property var items: []
    property bool loading: false
    property bool loaded: false
    property string errorMessage: ""
    property int serial: 0
    property bool ready: false

    reload: done => root.load(done)

    onApiChanged: if (root.ready) root.load()
    Component.onCompleted: {
        root.ready = true
        root.load()
    }

    function load(done) {
        if (!root.api || typeof root.api.get !== "function") {
            if (done) done(false)
            return
        }
        const serial = ++root.serial
        if (!done) {
            root.loading = true
            root.errorMessage = ""
        }
        root.api.get(root.path, function(response) {
            if (serial !== root.serial) {
                if (done) done(false)
                return
            }
            root.loading = false
            if (done && root.held) {
                done(false)
                return
            }
            const refused = root.refused(response)
            if (response.ok) {
                const list = response.data && Array.isArray(response.data.data) ? response.data.data : []
                if (root.differs(root.items, list)) root.items = list
                root.loaded = true
                root.errorMessage = ""
            } else if (!done || refused || !root.loaded) {
                if (refused) root.items = []
                root.errorMessage = String(response.error || root.failure)
            }
            if (done) done(response.ok || refused)
        })
    }
}
