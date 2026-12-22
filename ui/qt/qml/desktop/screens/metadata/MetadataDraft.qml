import QtQuick
import Baander.Desktop.Components

/**
 * The unsaved edits of one album, artist or song and the requests that save them. An edit is saved 800 ms after the
 * last keystroke, with the edited fields only, and a lock at once.
 *
 * `receive()` takes the version of the item the server returned. A field without an edit follows it. A field that was
 * edited here and has changed on the server waits in `conflicts`, and nothing is saved until `resolve()`.
 */
Item {
    id: root
    property var api: null

    /** `album`, `artist`, `song` or empty. */
    property string kind: ""
    property string publicId: ""
    /** The server's values the edits are based on. */
    property var stored: ({})
    /** The edits of the running save, or null. */
    property var sending: null
    property var edits: ({})
    /** The server's value of each field in conflict. */
    property var conflicts: ({})
    property string saveError: ""
    property bool imageBusy: false
    /** Grows when a write starts and ends: an answer to a read that began in an earlier edition is out of date. */
    property int edition: 0
    /** The running save. `after` runs once it has ended, when the item was let go meanwhile. */
    property var run: null

    readonly property alias fields: fields
    readonly property var values: Object.assign({}, root.stored, root.sending || {}, root.edits)
    readonly property var lockedFields: helper.arrayOf(root.values.lockedFields)
    readonly property bool writing: root.sending !== null || root.imageBusy
    readonly property bool conflict: Object.keys(root.conflicts).length > 0
    readonly property bool failed: root.saveError.length > 0 && Object.keys(root.edits).length > 0

    /** The server has saved a change of `item.publicId`; `item` holds the new values. */
    signal saved(string kind, var item)

    onWritingChanged: ++root.edition

    function receive(kind, publicId, item) {
        if (kind !== root.kind || publicId !== root.publicId) {
            root.leave();
            root.kind = kind;
            root.publicId = publicId;
            root.stored = item;
            return;
        }
        // Some fields are missing from every answer; those keep the value saved here.
        const stored = Object.assign({}, root.stored, item);
        const conflicts = {};
        for (const key of Object.keys(root.edits)) {
            if (!(key in item) || root.same(item[key], root.stored[key]) || root.same(item[key], root.edits[key])) continue;
            conflicts[key] = item[key];
            stored[key] = root.stored[key];
        }
        root.stored = stored;
        root.conflicts = conflicts;
    }

    function same(a, b) {
        const plain = value => Array.isArray(value) ? value.slice().sort().join() : value ?? "";
        return plain(a) === plain(b);
    }

    function change(key, value) {
        const edits = Object.assign({}, root.edits);
        const current = root.sending !== null && key in root.sending ? root.sending[key] : root.stored[key];
        if (root.same(value, current) && !(key in root.conflicts)) delete edits[key];
        else edits[key] = value;
        root.edits = edits;
        root.saveError = "";
        autosave.restart();
    }

    function setLocked(key, locked) {
        const others = root.lockedFields.filter(field => field !== key);
        root.change("lockedFields", locked ? others.concat([key]) : others);
        root.save();
    }

    /** Why the server would not take the edit of this field; empty when it would. */
    function problem(key) {
        const field = key in root.edits ? fields.field(root.kind, key) : null;
        if (field === null) return "";
        const value = root.edits[key];
        if (field.required && String(value).trim().length === 0) return "Enter a " + field.label.toLowerCase() + ".";
        // The API reads null as "unchanged".
        return field.type === "number" && value === null ? "A saved number can be changed, not removed." : "";
    }

    function split() {
        const changes = {};
        const rest = {};
        for (const key of Object.keys(root.edits)) (root.problem(key).length === 0 ? changes : rest)[key] = root.edits[key];
        return { changes: changes, rest: rest };
    }

    function save() {
        autosave.stop();
        const { changes, rest } = root.split();
        if (root.sending !== null || root.conflict || Object.keys(changes).length === 0) return;
        const run = { after: null };
        root.run = run;
        root.sending = changes;
        root.edits = rest;
        root.send(root.kind, root.publicId, changes, (response, item) => {
            if (run !== root.run) {
                if (run.after) run.after();
                return;
            }
            const ok = helper.ok(response);
            if (ok) root.stored = Object.assign({}, root.stored, item);
            else root.edits = Object.assign({}, changes, root.edits);
            root.saveError = ok ? "" : helper.errorMessage(response, "The changes could not be saved.");
            root.sending = null;
            root.run = null;
            if (ok && Object.keys(root.edits).length > 0) autosave.restart();
        });
    }

    function send(kind, publicId, changes, done) {
        helper.patch(root.path(kind, publicId), changes, response => {
            const ok = helper.ok(response);
            const item = ok ? Object.assign({ publicId: publicId }, changes, helper.payload(response)) : null;
            done(response, item);
            if (ok) root.saved(kind, item);
            if (ok) DesktopToasts.success(fields.label(kind) + " updated");
            else DesktopToasts.failure(response, "The changes could not be saved.");
        });
    }

    function path(kind, publicId) {
        return "/api/" + kind + "s/" + encodeURIComponent(publicId);
    }

    /**
     * Lets go of the item. Edits that were not sent yet are saved now, after a save that is still running. Edits in
     * conflict are dropped: the user has not said which side to keep.
     */
    function leave() {
        autosave.stop();
        const { kind, publicId } = root;
        const { changes } = root.split();
        if (root.conflict) {
            DesktopToasts.show("Your unsaved edits were dropped, because the " + kind + " changed on the server.", "warning");
        } else if (Object.keys(changes).length > 0) {
            const saveRest = () => root.send(kind, publicId, changes, () => {});
            if (root.run !== null) root.run.after = saveRest;
            else saveRest();
        }
        root.run = null;
        root.kind = "";
        root.publicId = "";
        root.sending = null;
        root.edits = ({});
        root.conflicts = ({});
        root.stored = ({});
        root.saveError = "";
    }

    function resolve(keepEdits) {
        const edits = Object.assign({}, root.edits);
        if (!keepEdits) Object.keys(root.conflicts).forEach(key => delete edits[key]);
        root.stored = Object.assign({}, root.stored, root.conflicts);
        root.edits = edits;
        root.conflicts = ({});
        autosave.restart();
    }

    function uploadImage(fileUrl) {
        root.changeImage((path, done) => helper.upload(path, "cover", fileUrl, done), "Image uploaded", "The image could not be uploaded.");
    }

    function removeImage() {
        root.changeImage((path, done) => helper.remove(path, done), "Image removed", "The image could not be removed.");
    }

    function changeImage(request, success, failure) {
        if (root.imageBusy) return;
        const { kind, publicId } = root;
        root.imageBusy = true;
        request(root.path(kind, publicId) + "/cover", response => {
            root.imageBusy = false;
            if (!helper.ok(response)) {
                DesktopToasts.failure(response, failure);
                return;
            }
            const image = helper.payload(response);
            root.saved(kind, { publicId: publicId, coverImage: image && image.url ? { url: String(image.url) } : null });
            DesktopToasts.success(success);
        });
    }

    MetadataFields { id: fields }
    MusicApi { id: helper; api: root.api }

    Timer {
        id: autosave
        interval: 800
        onTriggered: root.save()
    }
}
