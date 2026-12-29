import QtQuick
import QtQuick.Controls.Basic
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * The corrections that an administrator makes to an issue or its title, each in the same dialog with a form of its own.
 * The dialog stays open until the server has taken the correction, and shows a refusal beside what was entered.
 */
Item {
    id: root
    property var client: null

    /** Those of an issue, as a menu or a row of buttons offers them. */
    readonly property var choices: [
        { id: "correct", label: "Correct issue" },
        { id: "rename", label: "Rename title" },
        { id: "move", label: "Move to another title" },
        { id: "join", label: "Join with another issue" }
    ]

    /** `correct`, `rename`, `move`, `join` or `separate`. */
    property string kind: "correct"
    /** The issue as it was when the dialog opened. */
    property var issue: null
    /** The copy that `separate` is about. */
    property var copy: null
    property bool saving: false
    property string refusal: ""

    /** What was entered, by the kind of correction. */
    property var designation: ({})
    property string titleText: ""
    property string searchText: ""
    /** The chosen title or issue, or `new` for a title that does not exist yet. */
    property string chosen: ""

    readonly property alias dialog: dialog
    readonly property alias saveButton: saveButton
    readonly property alias cancelButton: cancelButton
    readonly property alias refusalText: refusalText
    readonly property Item form: formLoader.item

    /** The designation as the client core has checked it. */
    readonly property var designationForm: {
        let answer = null;
        if (root.issue !== null && root.kind === "correct" && actions.client) {
            checks.call("reading.designationForm", { designation: root.issue.designation, fields: root.designation }, reply => { answer = reply.value; });
        }
        return answer || { fields: {}, problems: {}, ready: false };
    }

    readonly property string fullName: root.issue ? root.issue.fullName : ""
    readonly property string oldTitle: root.issue ? root.issue.publication.title : ""
    readonly property string newTitle: root.searchText.trim()

    /** What the dialog says and does for each kind. */
    readonly property var words: ({
        correct: {
            title: "Correct issue", save: "Save", ready: root.designationForm.ready,
            text: root.fullName + ". The issue is named and sorted by what you enter here."
        },
        rename: {
            title: "Rename title", save: "Rename",
            ready: root.titleText.trim().length > 0 && root.titleText.trim() !== root.oldTitle,
            text: "All issues of this title take the new name. The files keep theirs, and a scan does not change it back."
        },
        move: {
            title: "Move to another title", save: "Move issue",
            ready: root.chosen.length > 0 && (root.chosen !== "new" || root.newTitle.length > 0),
            text: root.fullName + " moves to the title you choose, in the same library."
        },
        join: {
            title: "Join with another issue", save: "Join issues", ready: root.chosen.length > 0,
            text: "The files and reading positions of the issue you choose move into " + root.fullName + ". The chosen issue then leaves the list."
        },
        separate: {
            title: "Separate copy", save: "Separate copy", ready: true,
            text: "This file becomes an issue of its own, beside " + root.fullName + "."
        }
    })
    readonly property var shownWords: root.words[root.kind]

    function start(kind, issue, copy) {
        root.issue = issue;
        root.copy = copy || null;
        root.designation = {};
        root.titleText = issue.publication.title;
        root.searchText = "";
        root.chosen = "";
        root.refusal = "";
        root.kind = kind;
        dialog.open();
    }

    function save() {
        if (root.saving || !root.shownWords.ready) return;
        const issueId = root.issue.publicId;
        const requests = {
            correct: ["reading.correctIssue", { issueId: issueId, designation: root.issue.designation, fields: root.designation }],
            rename: ["reading.renamePublication", { publicationId: root.issue.publication.publicId, title: root.titleText }],
            move: ["reading.moveIssue", root.chosen === "new" ? { issueId: issueId, newPublicationTitle: root.newTitle }
                : { issueId: issueId, publication: root.chosen }],
            join: ["reading.joinIssue", { issueId: issueId, issue: root.chosen }],
            separate: ["reading.separateCopy", { issueId: issueId, copy: root.copy ? root.copy.publicId : "" }]
        };
        const [name, parameters] = requests[root.kind];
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

    DesktopPopup {
        id: dialog
        objectName: "issueCorrectionDialog"
        accessibleName: root.shownWords.title
        parent: Overlay.overlay
        width: parent ? Math.min(480, parent.width - 48) : 480
        x: parent ? Math.round((parent.width - width) / 2) : 0
        y: parent ? Math.max(24, Math.round((parent.height - height) / 2)) : 24
        padding: 20
        modal: true
        focus: true
        closePolicy: root.saving ? Popup.NoAutoClose : Popup.CloseOnEscape
        background: Rectangle {
            color: DesktopTheme.color.popover
            border.color: DesktopTheme.color.border
            border.width: 1
            radius: DesktopTheme.radius.xl
        }

        contentItem: Column {
            spacing: 16
            Keys.onReturnPressed: event => {
                event.accepted = !event.isAutoRepeat;
                if (event.accepted) root.save();
            }

            Column {
                width: parent.width
                spacing: 8

                DesktopText {
                    width: parent.width
                    text: root.shownWords.title
                    heading: true
                    typeRole: DesktopTheme.text.title
                    fit: "wrap"
                }

                DesktopText {
                    objectName: "issueCorrectionText"
                    width: parent.width
                    text: root.shownWords.text
                    typeRole: DesktopTheme.text.bodySm
                    color: DesktopTheme.color.mutedForeground
                    fit: "wrap"
                }
            }

            Loader {
                id: formLoader
                width: parent.width
                active: dialog.visible
                sourceComponent: ({ correct: designationFields, rename: titleField, move: titleChoice, join: issueChoice, separate: copyPath })[root.kind]
            }

            DesktopErrorText {
                id: refusalText
                objectName: "issueCorrectionRefusal"
                width: parent.width
                text: root.refusal
            }

            Row {
                anchors.right: parent.right
                spacing: 8

                DesktopButton {
                    id: cancelButton
                    text: "Cancel"
                    variant: "ghost"
                    enabled: !root.saving
                    onClicked: dialog.close()
                }

                DesktopButton {
                    id: saveButton
                    objectName: "issueCorrectionSave"
                    text: root.saving ? "Saving…" : root.shownWords.save
                    variant: "primary"
                    enabled: !root.saving && root.shownWords.ready
                    onClicked: root.save()
                }
            }
        }
    }

    Component {
        id: designationFields

        Column {
            id: designationColumn
            readonly property alias fields: fields
            spacing: 16

            Grid {
                width: parent.width
                columns: 2
                spacing: 16

                Repeater {
                    id: fields
                    model: [
                        { name: "date", label: "Date", placeholder: "2026-12-17" },
                        { name: "week", label: "Week", placeholder: "" },
                        { name: "number", label: "Number", placeholder: "" },
                        { name: "year", label: "Year", placeholder: "" }
                    ]
                    delegate: DesktopTextField {
                        id: designationField
                        required property var modelData
                        objectName: "issueDesignation-" + modelData.name
                        width: (designationColumn.width - 16) / 2
                        label: modelData.label
                        placeholderText: modelData.placeholder
                        errorText: root.designationForm.problems[modelData.name] || ""
                        enabled: !root.saving

                        Component.onCompleted: designationField.text = root.designationForm.fields[modelData.name] || ""

                        Connections {
                            target: designationField.input
                            function onTextEdited() {
                                root.designation = Object.assign({}, root.designation, { [designationField.modelData.name]: designationField.text });
                            }
                        }
                    }
                }
            }

            DesktopText {
                width: parent.width
                text: "Leave a field empty when it is not known. A month without a day is written 2026-12."
                typeRole: DesktopTheme.text.caption
                color: DesktopTheme.color.mutedForeground
                fit: "wrap"
            }
        }
    }

    Component {
        id: titleField

        DesktopTextField {
            objectName: "issueCorrectionTitle"
            label: "Title"
            enabled: !root.saving
            Component.onCompleted: text = root.titleText
            onTextChanged: root.titleText = text
        }
    }

    Component {
        id: titleChoice

        Column {
            id: titleColumn
            readonly property alias searchField: searchField
            readonly property alias rows: titleRows
            spacing: 16

            ClientRead {
                id: titlesRead
                client: root.client
                name: "reading.publications"
                parameters: ({ library: root.issue.libraryPublicId, except: root.issue.publication.publicId, q: titleColumn.asked, limit: 20, dates: ReadingDates.words })
            }
            /** What the list is asked for, which follows the typing a moment later. */
            property string asked: ""

            Timer {
                id: typing
                interval: 200
                onTriggered: titleColumn.asked = root.newTitle
            }

            DesktopTextField {
                id: searchField
                objectName: "issueCorrectionSearch"
                width: parent.width
                label: "Find a title, or enter a new one"
                enabled: !root.saving
                onTextChanged: {
                    root.searchText = text;
                    root.chosen = "";
                    typing.restart();
                }
            }

            DesktopScrollArea {
                width: parent.width
                height: Math.min(titleRows.implicitHeight, DesktopTheme.scaled(240))

                Column {
                    id: titleRows
                    width: titleColumn.width
                    spacing: 2

                    ArrowGroup {}

                    Repeater {
                        model: DesktopRowModel { items: titlesRead.rows }
                        delegate: ReadingChoice {
                            readonly property var publication: JSON.parse(model.json)
                            objectName: "issueCorrectionChoice-" + publication.publicId
                            width: titleRows.width
                            group: "Move to"
                            title: publication.title
                            trailingText: publication.issueCountText
                            selected: root.chosen === publication.publicId
                            onClicked: root.chosen = publication.publicId
                        }
                    }

                    ReadingChoice {
                        objectName: "issueCorrectionChoice-new"
                        width: titleRows.width
                        visible: root.newTitle.length > 0
                        group: "Move to"
                        title: root.newTitle
                        trailingText: "New title"
                        selected: root.chosen === "new"
                        onClicked: root.chosen = "new"
                    }
                }
            }

            DesktopErrorText {
                width: parent.width
                failed: titlesRead.errorMessage.length > 0
                text: titlesRead.loading ? "Loading titles…" : titlesRead.errorMessage
                    || (titlesRead.rows.length === 0 && root.newTitle.length === 0 ? "This library has no other title yet." : "")
            }

            DesktopButton {
                visible: titlesRead.errorMessage.length > 0
                text: "Retry"
                size: "sm"
                variant: "ghost"
                onClicked: titlesRead.retry()
            }
        }
    }

    Component {
        id: issueChoice

        Column {
            id: issueColumn
            readonly property alias rows: issueRows
            readonly property alias pager: issuePager
            spacing: 16

            ClientRead {
                id: othersRead
                client: root.client
                name: "reading.issues"
                parameters: ({ publicationId: root.issue.publication.publicId, except: root.issue.publicId, dates: ReadingDates.words })
            }

            DesktopScrollArea {
                width: parent.width
                height: Math.min(issueRows.implicitHeight, DesktopTheme.scaled(280))
                visible: othersRead.rows.length > 0

                Column {
                    id: issueRows
                    width: issueColumn.width
                    spacing: 2

                    ArrowGroup {}

                    Repeater {
                        model: DesktopRowModel { items: othersRead.rows }
                        delegate: ReadingChoice {
                            readonly property var other: JSON.parse(model.json)
                            objectName: "issueCorrectionChoice-" + other.publicId
                            width: issueRows.width
                            group: "The same issue as"
                            title: other.name
                            trailingText: other.caption
                            selected: root.chosen === other.publicId
                            onClicked: root.chosen = other.publicId
                        }
                    }
                }
            }

            DesktopErrorText {
                width: parent.width
                failed: othersRead.errorMessage.length > 0
                text: othersRead.loading ? "Loading issues…" : othersRead.errorMessage
                    || (othersRead.rows.length === 0 ? "This title has no other issue. Move the other issue to this title first." : "")
            }

            DesktopButton {
                visible: othersRead.errorMessage.length > 0
                text: "Retry"
                size: "sm"
                variant: "ghost"
                onClicked: othersRead.retry()
            }

            ReadingPager {
                id: issuePager
                anchors.horizontalCenter: parent.horizontalCenter
                read: othersRead
                label: "Pages of issues"
                onPageRequested: page => othersRead.page = page
            }
        }
    }

    Component {
        id: copyPath

        DesktopText {
            text: root.copy ? root.copy.path : ""
            typeRole: DesktopTheme.text.monoSm
            fit: "wrap"
        }
    }
}
