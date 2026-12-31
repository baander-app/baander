import QtQuick
import QtQuick.Layouts
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * The corrections that an administrator makes to a book, each in the same dialog with a form of its own. Joining takes a second
 * step that says what stays. The dialog stays open until the server has taken the correction, and shows a refusal beside what
 * was entered.
 */
Item {
    id: root
    property var client: null

    /** Those of every book, as a menu or a row of buttons offers them. */
    readonly property var choices: [
        { id: "correct", label: "Correct details" },
        { id: "join", label: "Join with another book" }
    ]

    /** `correct`, `join`, `separate`, `author` for a book that nobody wrote, or `keep` for two that name the same edition. */
    property string kind: "correct"
    /** `form` or `confirm`. */
    property string step: "form"
    /** The book as it was when the dialog opened. */
    property var book: null
    /** The file that `separate` is about. */
    property var file: null
    /** The other book that `keep` is about, and that `join` offers first. */
    property var other: null
    property bool saving: false
    property string refusal: ""

    property var entered: ({})
    property var joined: null

    readonly property alias dialog: dialog
    readonly property Item saveButton: dialog.saveButton
    readonly property Item cancelButton: dialog.cancelButton
    readonly property Item form: dialog.formItem

    readonly property string bookTitle: root.book ? root.book.title : ""
    readonly property string joinedTitle: root.joined ? root.joined.title : ""

    /** The details as the client core has checked them. */
    readonly property var details: (root.kind === "correct" && root.book !== null ? root.checked("books.form", { book: root.book, fields: root.entered }) : null)
        || { fields: {}, problems: {}, ready: false }

    /** What the dialog says and does at each step. */
    readonly property var words: {
        const confirms = root.step === "confirm";
        switch (root.kind) {
        case "correct": return {
            title: "Correct details", save: "Save", ready: root.details.ready, form: detailFields,
            text: "What you change here stays, whatever the file says at the next scan. The file keeps what it has."
        };
        case "join": return {
            title: "Join with another book", save: "Join books", ready: root.joined !== null, form: confirms ? stayingBook : bookChoice,
            text: confirms ? "The files of “" + root.joinedTitle + "”, and the places, bookmarks and highlights of members in them, move into the book below, which keeps its title and cover. “"
                    + root.joinedTitle + "” then leaves the list, and what was corrected in it is lost."
                : "Choose the book of the same library whose files belong to “" + root.bookTitle + "”."
        };
        case "separate": return {
            title: "Separate file", save: "Separate file", ready: true, form: filePath,
            text: "This file becomes a book of its own, beside “" + root.bookTitle + "”."
        };
        case "author": return {
            title: "Leave without an author", save: "Leave without an author", ready: true, form: null,
            text: "“" + root.bookTitle + "” has no author that is known. It leaves this list, and no scan gives it one."
        };
        default: return {
            title: "Keep both books", save: "Keep both", ready: true, form: null,
            text: "“" + root.bookTitle + "” and “" + (root.other ? root.other.title : "")
                + "” name the same edition and differ in their text. Both stay, and this one leaves the list."
        };
        }
    }

    function enter(field, text) { root.entered = Object.assign({}, root.entered, { [field]: text }); }

    /** What the client core says to an entered form, which it does at once. */
    function checked(name, parameters) {
        let answer = null;
        if (checks.client) checks.call(name, parameters, reply => { answer = reply.value; });
        return answer;
    }

    /** `about` is the file of `separate`, or the other book of `join` and `keep`. */
    function start(kind, book, about) {
        root.step = "form";
        root.book = book;
        root.file = kind === "separate" ? about : null;
        root.other = kind !== "separate" && about ? about : null;
        root.entered = {};
        root.joined = kind === "join" ? root.other : null;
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
        if (root.kind === "join" && root.step === "form") return root.show("confirm");
        const [name, parameters] = {
            correct: () => ["books.correct", { bookId: bookId, book: root.book, fields: root.entered }],
            join: () => ["books.join", { bookId: bookId, book: root.joined.publicId }],
            separate: () => ["books.separate", { bookId: bookId, file: root.file.publicId }],
            author: () => ["books.leaveWithoutAuthor", { bookId: bookId }],
            keep: () => ["books.keepApart", { bookId: bookId, title: root.book.title }]
        }[root.kind]();
        root.saving = true;
        root.refusal = "";
        actions.call(name, parameters, answer => {
            root.saving = false;
            root.refusal = answer.error;
            if (answer.ok) dialog.close();
        });
    }

    ClientActions { id: actions; client: root.client }
    // Its answers come within the call, so they leave `busy` of the other one alone.
    ClientActions { id: checks; client: root.client }

    CorrectionDialog {
        id: dialog
        objectName: "bookCorrectionDialog"
        title: root.words.title
        text: root.words.text
        saveText: root.words.save
        cancelText: root.step === "confirm" ? "Back" : "Cancel"
        ready: root.words.ready
        saving: root.saving
        refusal: root.refusal
        form: root.words.form
        onSaveRequested: root.goOn()
        onCancelRequested: root.step === "confirm" ? root.show("form") : dialog.close()
    }

    component Field: CorrectionField {
        form: root.details
        enabled: !root.saving
        onEntered: (field, text) => root.enter(field, text)
    }

    Component {
        id: detailFields

        ColumnLayout {
            spacing: 16

            Field { field: "title"; label: "Title" }

            CorrectionLines {
                field: "authors"
                label: "Authors"
                hint: "One name on each line."
                form: root.details
                enabled: !root.saving
                onEntered: (field, text) => root.enter(field, text)
            }

            RowLayout {
                Layout.fillWidth: true
                spacing: 8
                Field { field: "series"; label: "Series" }
                Field { field: "seriesNumber"; label: "Number"; Layout.fillWidth: false; Layout.preferredWidth: 88 }
            }
        }
    }

    Component {
        id: filePath

        DesktopText {
            text: root.file ? root.file.path : ""
            typeRole: DesktopTheme.text.monoSm
            fit: "wrap"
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
            /** The book of the review stands before the others. */
            readonly property var others: root.other && bookColumn.asked.length === 0
                ? [root.other].concat(othersRead.rows.filter(row => row.publicId !== root.other.publicId)) : othersRead.rows
            spacing: 16

            ClientRead {
                id: othersRead
                client: root.client
                name: "books.books"
                parameters: ({ library: root.book.libraryPublicId, except: root.book.publicId, q: bookColumn.asked, limit: 20 })
            }

            Timer {
                id: typing
                interval: 200
                onTriggered: bookColumn.asked = searchField.text.trim()
            }

            DesktopTextField {
                id: searchField
                objectName: "bookJoinSearch"
                width: parent.width
                label: "Find the other book"
                enabled: !root.saving
                onTextChanged: {
                    if (text.trim() === bookColumn.asked && !typing.running) return;
                    // The chosen book would go out of sight with the list.
                    root.joined = null;
                    typing.restart();
                }
            }

            DesktopScrollArea {
                width: parent.width
                height: Math.min(bookRows.implicitHeight, DesktopTheme.scaled(240), dialog.listRoom)
                visible: bookColumn.others.length > 0

                Column {
                    id: bookRows
                    width: bookColumn.width
                    spacing: 2

                    ArrowGroup {}

                    Repeater {
                        model: DesktopRowModel { items: bookColumn.others }
                        delegate: CorrectionChoice {
                            readonly property var other: JSON.parse(model.json)
                            objectName: "bookJoinChoice-" + other.publicId
                            width: bookRows.width
                            group: "Join with"
                            title: other.title
                            subtitle: other.authorsText
                            trailingText: other.year ? String(other.year) : ""
                            selected: root.joined !== null && root.joined.publicId === other.publicId
                            onClicked: root.joined = other
                        }
                    }
                }
            }

            CorrectionReadState {
                width: parent.width
                read: othersRead
                loadingText: "Loading books…"
            }

            CorrectionHint {
                objectName: "bookJoinHint"
                width: parent.width
                visible: text.length > 0
                text: othersRead.loading || othersRead.errorMessage.length > 0 ? ""
                    : bookColumn.others.length === 0 ? (bookColumn.asked.length === 0 ? "This library has no other book." : "No other book of this library has these words.")
                    : othersRead.pages > 1 ? "These are the first 20 of " + othersRead.total + " books. Enter words to find another one." : ""
            }
        }
    }

    Component {
        id: stayingBook

        Row {
            spacing: 16
            Accessible.role: Accessible.Grouping
            Accessible.name: "The book that stays"

            PrintedCover {
                id: stayingCover
                width: 80
                height: 120
                radius: DesktopTheme.radius.sm
                picture: String(root.book.coverUrl || "")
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
}
