import QtQuick
import QtQuick.Controls.Basic
import QtQuick.Layouts
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * The corrections that an administrator makes to a book, each in the same dialog with a form of its own. Joining and
 * splitting take a second step that says what stays, and a split a third one that names the new book.
 */
Item {
    id: root
    property var client: null
    property var auth: null
    /** Whether the account may correct books. */
    property bool offered: root.auth !== null && root.auth.isAdmin === true

    /** Those of every book, as a menu or a row of buttons offers them. */
    readonly property var choices: [
        { id: "correct", label: "Correct details" },
        { id: "cover", label: "Choose cover" },
        { id: "join", label: "Join with another book" },
        { id: "split", label: "Split book" }
    ]
    /** For a book that nobody wrote, such as a folk tale, which is in the review list for that. */
    readonly property var withoutAuthor: ({ id: "author", label: "Leave without an author" })

    property string kind: "correct"
    /** `form`, `confirm`, or `name` for the new book of a split. */
    property string step: "form"
    /** The book as it was when the dialog opened. */
    property var book: null
    property bool saving: false
    property string refusal: ""

    /** What was entered, by the kind of correction. */
    property var entered: ({})
    property url picture: ""
    property var joined: null
    property var chosenFiles: []
    property int lastFile: 0
    property var newBook: null
    property string newTitle: ""

    readonly property alias dialog: dialog
    readonly property Item saveButton: dialog.saveButton
    readonly property Item cancelButton: dialog.cancelButton
    readonly property Item form: dialog.formItem
    readonly property alias administered: administeredRead

    readonly property string bookTitle: root.book ? root.book.title : ""
    readonly property string joinedTitle: root.joined ? root.joined.title : ""
    readonly property var files: root.kind === "split" && administeredRead.value ? administeredRead.value.files : []

    /** The details as the client core has checked them. */
    readonly property var details: root.ask("audiobooks.form", root.kind === "correct" && administeredRead.value !== null,
        { book: administeredRead.value, fields: root.entered }) || { fields: {}, problems: {}, ready: false }
    readonly property var split: root.ask("audiobooks.splitForm", root.kind === "split", { files: root.files, chosen: root.chosenFiles })
        || { leavingText: "", stayingText: "", ready: false }

    /** What the dialog says and does at each step. */
    readonly property var words: {
        const confirms = root.step === "confirm";
        switch (root.kind) {
        case "correct": return {
            title: "Correct details", save: "Save", ready: root.details.ready, form: detailFields,
            text: "What you change here stays, whatever the files say at the next scan. The files keep what they have."
        };
        case "cover": return {
            title: "Choose cover", save: "Save cover", ready: root.picture.toString().length > 0, form: pictureChoice,
            text: "“" + root.bookTitle + "” keeps this cover, whatever pictures the files have at the next scan."
        };
        case "join": return {
            title: "Join with another book", save: "Join books", ready: root.joined !== null, form: confirms ? stayingBook : bookChoice,
            text: confirms ? "The files of “" + root.joinedTitle + "”, and where members stopped in them, move into the book below, which keeps its title and cover. “"
                    + root.joinedTitle + "” then leaves the list, and what was corrected in it is lost."
                : "Choose the book of the same library whose files belong to “" + root.bookTitle + "”."
        };
        case "split": return root.step === "name" ? {
            title: "Name the new book", save: "Save title", form: titleField,
            ready: root.newTitle.trim().length > 0 && root.newTitle.trim() !== root.newBook.title,
            text: "The files are a book of their own now, with the title “" + root.newBook.title + "”."
        } : {
            title: "Split book", save: "Split book", ready: root.split.ready, form: confirms ? null : fileChoice,
            text: confirms ? "The new book gets " + root.split.leavingText + ". “" + root.bookTitle + "” keeps " + root.split.stayingText
                    + " and its corrections. Where members stopped goes with the files."
                : "Choose the files of “" + root.bookTitle + "” that are a book of their own."
        };
        default: return {
            title: "Leave without an author", save: "Leave without an author", ready: true, form: null,
            text: "“" + root.bookTitle + "” has no author that is known. It leaves this list, and no scan gives it one."
        };
        }
    }

    function enter(field, text) { root.entered = Object.assign({}, root.entered, { [field]: text }); }

    /** What the client core answers within the call, or null. */
    function ask(name, applies, parameters) {
        let answer = null;
        if (applies && checks.client) checks.call(name, parameters, reply => { answer = reply.value; });
        return answer;
    }

    function start(kind, book) {
        root.step = "form";
        root.book = book;
        root.entered = {};
        root.picture = "";
        root.joined = null;
        root.chosenFiles = [];
        root.lastFile = 0;
        root.newBook = null;
        root.refusal = "";
        root.kind = kind;
        dialog.open();
    }

    function show(step) {
        root.refusal = "";
        root.step = step;
        Qt.callLater(dialog.focusFirst);
    }

    function goOn() {
        const bookId = root.book.publicId;
        if ((root.kind === "join" || root.kind === "split") && root.step === "form") return root.show("confirm");
        switch (root.kind) {
        case "correct": return root.send("audiobooks.correct", { audiobookId: bookId, book: administeredRead.value, fields: root.entered });
        case "cover": return root.send("audiobooks.setCover", { audiobookId: bookId });
        case "join": return root.send("audiobooks.join", { audiobookId: bookId, audiobook: root.joined.publicId });
        case "split":
            if (root.step === "name")
                return root.send("audiobooks.correct", { audiobookId: root.newBook.publicId, book: root.newBook, fields: { title: root.newTitle } });
            return root.send("audiobooks.split", { audiobookId: bookId, files: root.chosenFiles }, saved => {
                root.newBook = saved;
                root.newTitle = saved.title;
                root.show("name");
            });
        default: return root.send("audiobooks.leaveWithoutAuthor", { audiobookId: bookId });
        }
    }

    /** Closes the dialog once the server has taken the correction, unless `then` goes on with the answer. */
    function send(name, parameters, then) {
        const done = answer => {
            root.saving = false;
            root.refusal = answer.error;
            if (!answer.ok) return;
            if (then) then(answer.value);
            else dialog.close();
        };
        root.saving = true;
        root.refusal = "";
        if (root.kind === "cover") actions.upload(name, parameters, root.picture, done);
        else actions.call(name, parameters, done);
    }

    /** A press on a file takes it or leaves it, and with Shift all from the one that was pressed before. */
    function pressFile(index, withShift) {
        const chosen = !root.chosenFiles.includes(root.files[index].publicId);
        const from = withShift ? root.lastFile : index;
        const covered = root.files.slice(Math.min(from, index), Math.max(from, index) + 1).map(file => file.publicId);
        root.chosenFiles = root.chosenFiles.filter(id => !covered.includes(id)).concat(chosen ? covered : []);
        root.lastFile = index;
    }

    ClientActions { id: actions; client: root.client }
    // Its answers come within the call, so they leave `busy` of the other one alone.
    ClientActions { id: checks; client: root.client }

    ClientRead {
        id: administeredRead
        client: root.client
        name: dialog.visible && root.book !== null && (root.kind === "correct" || root.kind === "split") ? "audiobooks.administered" : ""
        parameters: ({ audiobookId: root.book ? root.book.publicId : "" })
        onLoadingChanged: if (!administeredRead.loading) dialog.focusForm()
    }

    CorrectionDialog {
        id: dialog
        objectName: "audiobookCorrectionDialog"
        title: root.words.title
        text: root.words.text
        saveText: root.words.save
        cancelText: root.step === "confirm" ? "Back" : root.step === "name" ? "Keep title" : "Cancel"
        ready: root.words.ready
        saving: root.saving
        refusal: root.refusal
        form: root.words.form
        wide: root.kind === "correct"
        onSaveRequested: root.goOn()
        onCancelRequested: root.step === "confirm" ? root.show("form") : dialog.close()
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

    Component {
        id: detailFields

        Column {
            spacing: 16

            CorrectionReadState {
                width: parent.width
                read: administeredRead
                loadingText: "Loading details…"
            }

            Loader {
                id: grid
                readonly property bool twoColumns: width >= 520
                width: parent.width
                active: administeredRead.value !== null
                visible: active
                sourceComponent: GridLayout {
                    columns: grid.twoColumns ? 2 : 1
                    columnSpacing: 16
                    rowSpacing: 16

                    Field { field: "title"; label: "Title" }
                    Field { field: "subtitle"; label: "Subtitle" }
                    Lines { field: "authors"; label: "Authors"; hint: "One name on each line." }
                    Lines { field: "narrators"; label: "Narrators"; hint: "One name on each line." }

                    RowLayout {
                        Layout.fillWidth: true
                        Layout.alignment: Qt.AlignTop
                        spacing: 8
                        Field { field: "series"; label: "Series" }
                        Field { field: "seriesPlace"; label: "Place"; Layout.fillWidth: false; Layout.preferredWidth: 88 }
                    }

                    RowLayout {
                        Layout.fillWidth: true
                        Layout.alignment: Qt.AlignTop
                        spacing: 8
                        Field { field: "publisher"; label: "Publisher" }
                        Field { field: "year"; label: "Year"; Layout.fillWidth: false; Layout.preferredWidth: 88 }
                    }

                    Lines { field: "description"; label: "Description"; Layout.columnSpan: parent.columns }
                }
            }
        }
    }

    Component {
        id: pictureChoice

        CoverChoice {
            coverSource: String(root.book.coverUrl || "")
            iconName: "audiobook"
            picture: root.picture
            enabled: !root.saving
            onChosen: file => root.picture = file
        }
    }

    Component {
        id: bookChoice

        Column {
            id: bookColumn
            readonly property alias searchField: searchField
            readonly property alias rows: bookRows
            /** What the list is asked for, which follows the typing a moment later. */
            property string asked: ""
            spacing: 16

            ClientRead {
                id: othersRead
                client: root.client
                name: "audiobooks.books"
                parameters: ({ library: root.book.libraryPublicId, except: root.book.publicId, q: bookColumn.asked, limit: 20 })
            }

            Timer {
                id: typing
                interval: 200
                onTriggered: bookColumn.asked = searchField.text.trim()
            }

            DesktopTextField {
                id: searchField
                objectName: "audiobookJoinSearch"
                width: parent.width
                label: "Find the other book"
                enabled: !root.saving
                onTextChanged: {
                    // The chosen book would go out of sight with the list.
                    root.joined = null;
                    typing.restart();
                }
            }

            DesktopScrollArea {
                width: parent.width
                height: Math.min(bookRows.implicitHeight, DesktopTheme.scaled(240), dialog.listRoom)
                visible: othersRead.rows.length > 0

                Column {
                    id: bookRows
                    width: bookColumn.width
                    spacing: 2

                    ArrowGroup {}

                    Repeater {
                        model: DesktopRowModel { items: othersRead.rows }
                        delegate: CorrectionChoice {
                            readonly property var other: JSON.parse(model.json)
                            objectName: "audiobookJoinChoice-" + other.publicId
                            width: bookRows.width
                            group: "Join with"
                            title: other.title
                            subtitle: other.authorsText
                            trailingText: other.lengthText
                            selected: root.joined !== null && root.joined.publicId === other.publicId
                            onClicked: root.joined = other
                        }
                    }
                }
            }

            CorrectionReadState {
                width: parent.width
                read: othersRead
                loadingText: "Loading audiobooks…"
            }

            CorrectionHint {
                objectName: "audiobookJoinHint"
                width: parent.width
                visible: text.length > 0
                text: othersRead.loading || othersRead.errorMessage.length > 0 ? ""
                    : othersRead.rows.length === 0 ? (bookColumn.asked.length === 0 ? "This library has no other audiobook." : "No other audiobook of this library has these words.")
                    : othersRead.pages > 1 ? "These are the first 20 of " + othersRead.total + " audiobooks. Enter words to find another one." : ""
            }
        }
    }

    Component {
        id: stayingBook

        Row {
            spacing: 16
            Accessible.role: Accessible.Grouping
            Accessible.name: "The book that stays"

            SpokenCover {
                id: stayingCover
                width: 80
                height: 80
                radius: DesktopTheme.radius.sm
                source: String(root.book.coverUrl || "")
                iconName: "audiobook"
            }

            Column {
                anchors.verticalCenter: parent.verticalCenter
                width: parent.width - stayingCover.width - parent.spacing
                spacing: 4

                DesktopText {
                    width: parent.width
                    text: root.bookTitle
                    fit: "wrap"
                }

                CorrectionHint {
                    width: parent.width
                    visible: text.length > 0
                    text: root.book ? String(root.book.authorsText || "") : ""
                }
            }
        }
    }

    Component {
        id: fileChoice

        Column {
            readonly property alias list: fileList
            spacing: 16

            CorrectionReadState {
                width: parent.width
                read: administeredRead
                loadingText: "Loading files…"
            }

            CorrectionHint {
                width: parent.width
                visible: root.files.length === 1
                text: "This book has one file, which cannot be split."
            }

            ListView {
                id: fileList
                objectName: "audiobookSplitFiles"
                width: parent.width
                height: Math.min(contentHeight, DesktopTheme.scaled(288), dialog.listRoom)
                visible: root.files.length > 1
                clip: true
                boundsBehavior: Flickable.StopAtBounds
                highlightFollowsCurrentItem: false
                keyNavigationEnabled: false
                Accessible.role: Accessible.List
                Accessible.name: "Files of the new book"
                onCurrentItemChanged: if (fileList.currentItem !== null) dialog.focusForm()
                ScrollBar.vertical: ScrollBar { policy: ScrollBar.AsNeeded }
                model: DesktopRowModel { items: root.files.length > 1 ? root.files : [] }

                ArrowGroup {}
                FocusReveal { view: fileList }

                delegate: AudiobookFileRow {
                    required property int index
                    required property var model
                    objectName: "audiobookSplitFile-" + file.publicId
                    width: ListView.view.width
                    file: JSON.parse(model.json)
                    checkable: true
                    checked: root.chosenFiles.includes(file.publicId)
                    enabled: !root.saving
                    onPressed: withShift => root.pressFile(index, withShift)
                }
            }

            CorrectionHint {
                objectName: "audiobookSplitHint"
                width: parent.width
                visible: root.files.length > 1
                text: root.split.leavingText || "Hold Shift to choose all files between two."
            }
        }
    }

    Component {
        id: titleField

        DesktopTextField {
            objectName: "audiobookNewTitle"
            label: "Title"
            enabled: !root.saving
            Component.onCompleted: text = root.newTitle
            onTextChanged: root.newTitle = text
        }
    }
}
