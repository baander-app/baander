import QtQuick
import QtQuick.Layouts
import Baander.DesktopTheme
import Baander.Desktop.Components

/** The corrections that an administrator makes to a show or an episode, each in the same dialog with a form of its own. */
Item {
    id: root
    property var client: null
    property var auth: null
    /** Whether the account may correct podcasts. */
    property bool offered: root.auth !== null && root.auth.isAdmin === true

    /** Those of a show and of an episode, as a menu or a row of buttons offers them. */
    readonly property var showChoices: [{ id: "show", label: "Correct details" }, { id: "cover", label: "Choose cover" }]
    readonly property var episodeChoices: [{ id: "episode", label: "Correct episode" }]

    property string kind: "show"
    /** The show or the episode as it was when the dialog opened. */
    property var item: null
    property bool saving: false
    property string refusal: ""
    /** What was entered into the form, by field. */
    property var entered: ({})
    property url picture: ""

    readonly property alias dialog: dialog
    readonly property Item saveButton: dialog.saveButton
    readonly property Item cancelButton: dialog.cancelButton
    readonly property Item form: dialog.formItem
    readonly property alias administered: administeredRead

    /** What the client core needs of each kind that has a form of fields. */
    readonly property var forms: ({
        show: { read: "podcasts.administeredShow", check: "podcasts.showForm", save: "podcasts.correctShow", id: "showId", stored: "show" },
        episode: { read: "podcasts.administeredEpisode", check: "podcasts.episodeForm", save: "podcasts.correctEpisode", id: "episodeId", stored: "episode" }
    })
    readonly property var shownForm: root.forms[root.kind] || null

    /** The fields as the client core has checked them. */
    readonly property var details: {
        let answer = null;
        if (root.shownForm && administeredRead.value !== null && checks.client) {
            checks.call(root.shownForm.check, { [root.shownForm.stored]: administeredRead.value, fields: root.entered }, reply => { answer = reply.value; });
        }
        return answer || { fields: {}, problems: {}, ready: false };
    }

    /** What the dialog says and does for each kind. */
    readonly property var words: ({
        show: {
            title: "Correct details", save: "Save", ready: root.details.ready, form: showFields,
            text: "What you change here stays, whatever the files say at the next scan. The files keep what they have."
        },
        episode: {
            title: "Correct episode", save: "Save", ready: root.details.ready, form: episodeFields,
            text: (root.item ? root.item.fullName : "") + ". What you change here stays, whatever the file says at the next scan."
        },
        cover: {
            title: "Choose cover", save: "Save cover", ready: root.picture.toString().length > 0, form: coverChoice,
            text: "“" + (root.item ? root.item.title : "") + "” keeps this cover, whatever pictures the files have at the next scan."
        }
    })[root.kind]

    function start(kind, item) {
        root.item = item;
        root.entered = {};
        root.picture = "";
        root.refusal = "";
        root.kind = kind;
        dialog.open();
    }

    function enter(field, text) { root.entered = Object.assign({}, root.entered, { [field]: text }); }

    function save() {
        const done = answer => {
            root.saving = false;
            root.refusal = answer.error;
            if (answer.ok) dialog.close();
        };
        root.saving = true;
        root.refusal = "";
        if (root.kind === "cover") return actions.upload("podcasts.setCover", { showId: root.item.publicId }, root.picture, done);
        actions.call(root.shownForm.save, { [root.shownForm.id]: root.item.publicId, [root.shownForm.stored]: administeredRead.value, fields: root.entered }, done);
    }

    ClientActions { id: actions; client: root.client }
    // Its answers come within the call, so they leave `busy` of the other one alone.
    ClientActions { id: checks; client: root.client }

    ClientRead {
        id: administeredRead
        client: root.client
        name: dialog.visible && root.item !== null && root.shownForm ? root.shownForm.read : ""
        parameters: root.item !== null && root.shownForm ? { [root.shownForm.id]: root.item.publicId, dates: SystemDates.words } : {}
        onLoadingChanged: if (!administeredRead.loading) dialog.focusForm()
    }

    CorrectionDialog {
        id: dialog
        objectName: "podcastCorrectionDialog"
        title: root.words.title
        text: root.words.text
        saveText: root.words.save
        ready: root.words.ready
        saving: root.saving
        refusal: root.refusal
        form: root.words.form
        onSaveRequested: root.save()
        onCancelRequested: dialog.close()
    }

    component Field: CorrectionField {
        form: root.details
        enabled: !root.saving
        onEntered: (field, text) => root.enter(field, text)
    }

    component Lines: CorrectionLines {
        form: root.details
        enabled: !root.saving
        onEntered: (field, text) => root.enter(field, text)
    }

    /** The fields are there once the server has told what they hold. */
    component Fields: Column {
        id: fields
        property alias fields: loader.sourceComponent
        spacing: 16

        CorrectionReadState {
            width: parent.width
            read: administeredRead
            loadingText: "Loading details…"
        }

        Loader {
            id: loader
            width: parent.width
            active: administeredRead.value !== null
            visible: active
        }
    }

    Component {
        id: showFields

        Fields {
            fields: ColumnLayout {
                spacing: 16
                Field { field: "title"; label: "Title" }
                Field { field: "author"; label: "Author" }
                Lines { field: "description"; label: "Description" }
            }
        }
    }

    Component {
        id: episodeFields

        Fields {
            fields: ColumnLayout {
                spacing: 16

                Field { field: "title"; label: "Title" }

                RowLayout {
                    Layout.fillWidth: true
                    spacing: 8
                    Field { field: "date"; label: "Date"; placeholderText: "2026-12-17"; Layout.preferredWidth: 2 }
                    Field { field: "season"; label: "Season" }
                    Field { field: "number"; label: "Number" }
                }

                CorrectionHint {
                    objectName: "episodeDateDoubt"
                    Layout.fillWidth: true
                    visible: text.length > 0 && root.details.fields.date === ""
                    text: administeredRead.value ? String(administeredRead.value.dateDoubt || "") : ""
                }

                Lines { field: "description"; label: "Notes" }
            }
        }
    }

    Component {
        id: coverChoice

        CoverChoice {
            coverSource: String(root.item.coverUrl || "")
            iconName: "podcasts"
            picture: root.picture
            enabled: !root.saving
            onChosen: file => root.picture = file
        }
    }
}
