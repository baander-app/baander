import QtQuick
import Baander.Desktop.Components

/**
 * The unsaved edits of one album, artist or song, which the client core keeps and saves. `receive()` takes the version
 * of the item the server returned, and `form` is what the metadata form shows of it.
 */
Item {
    id: root
    property var client: null

    /** The state `metadata.draft`. */
    readonly property var form: draftWatch.state || ({ kind: "", publicId: "", title: "", fields: {}, lockedFields: [], locks: [],
                                                       conflicts: [], saving: false, saveError: "" })
    readonly property alias fields: fields
    /** `album`, `artist`, `song` or empty. */
    readonly property string kind: root.form.kind
    readonly property string publicId: root.form.publicId
    readonly property var lockedFields: root.form.lockedFields
    readonly property string saveError: root.form.saveError
    readonly property bool conflict: root.form.conflicts.length > 0
    readonly property bool failed: root.saveError.length > 0
    readonly property bool writing: root.form.saving || root.imageBusy
    property bool imageBusy: false

    /** The server has saved a change of `item.publicId`; `item` holds the new values. */
    signal saved(string kind, var item)

    function receive(kind, publicId, item) { actions.call("metadata.receive", { kind: kind, publicId: publicId, item: item }); }
    function change(field, value) { actions.call("metadata.edit", { field: field, value: value }); }
    function setLocked(field, locked) { actions.call("metadata.lock", { field: field, locked: locked }); }
    function save() { actions.call("metadata.save"); }
    function resolve(keepEdits) { actions.call(keepEdits ? "metadata.keep" : "metadata.adopt"); }
    /** Lets go of the item. The core saves the edits that were not sent yet. */
    function leave() { actions.call("metadata.leave"); }

    function uploadImage(fileUrl) {
        root.changeImage(done => actions.upload(root.kind + "s.setCover", { publicId: root.publicId }, fileUrl, done), "Image uploaded");
    }

    function removeImage() {
        root.changeImage(done => actions.call(root.kind + "s.removeCover", { publicId: root.publicId }, done), "Image removed");
    }

    function changeImage(request, success) {
        if (root.imageBusy) return;
        const kind = root.kind;
        root.imageBusy = true;
        request(result => {
            root.imageBusy = false;
            if (result.ok) {
                root.saved(kind, result.value);
                DesktopToasts.success(success);
            } else if (result.code !== "account_changed") {
                DesktopToasts.error(result.error);
            }
        });
    }

    /** The forms by kind of item, with their `sections`. */
    QtObject {
        id: fields
        readonly property var forms: formsWatch.state || ({})
        function has(kind) { return kind in fields.forms; }
    }

    ClientActions { id: actions; client: root.client }
    ClientWatch { id: formsWatch; client: root.client; name: "metadata.forms" }
    ClientWatch { id: draftWatch; client: root.client; name: "metadata.draft" }
    ClientWatch {
        client: root.client
        name: "metadata.news"
        onStateChanged: {
            const { kind, item, message, tone } = state;
            if (item !== null) root.saved(kind, item);
            DesktopToasts.show(message, tone);
        }
    }
}
