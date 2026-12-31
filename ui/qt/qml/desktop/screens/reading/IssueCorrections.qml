import QtQuick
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
        { id: "title", label: "Correct title" },
        { id: "move", label: "Move to another title" },
        { id: "join", label: "Join with another issue" }
    ]

    /** `correct`, `title`, `move`, `join` or `separate`. */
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
    property string direction: ""
    property string searchText: ""
    /** The chosen title or issue, or `new` for a title that does not exist yet. */
    property string chosen: ""

    readonly property alias dialog: dialog
    readonly property Item saveButton: dialog.saveButton
    readonly property Item cancelButton: dialog.cancelButton
    readonly property Item refusalText: dialog.refusalText
    readonly property Item form: dialog.formItem

    /** The designation as the client core has checked it. */
    readonly property var designationForm: (root.issue !== null && root.kind === "correct" ? root.checked("reading.designationForm", {
        kind: root.issue.kind, designation: root.issue.designation, fields: root.designation
    }) : null) || { inputs: [], fields: {}, problems: {}, ready: false }
    /** As text, because another model would make the fields anew while somebody types in one. */
    readonly property string inputs: JSON.stringify(root.designationForm.inputs)
    /** The same for the title. */
    readonly property var titleForm: (root.issue !== null && root.kind === "title" ? root.checked("reading.titleForm", {
        publication: root.issue.publication, title: root.titleText, direction: root.direction
    }) : null) || { fields: {}, directionChoices: [], ready: false }

    readonly property string fullName: root.issue ? root.issue.fullName : ""
    readonly property string newTitle: root.searchText.trim()

    /** What the dialog says and does for each kind. */
    readonly property var words: ({
        correct: {
            title: "Correct issue", save: "Save", ready: root.designationForm.ready,
            text: root.fullName + ". The issue is named and sorted by what you enter here."
        },
        title: {
            title: "Correct title", save: "Save", ready: root.titleForm.ready,
            text: "The title and the direction count for all its issues. The files keep their names, and a scan does not change this back."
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

    /** What the client core says to an entered form, which it does at once. */
    function checked(name, parameters) {
        let answer = null;
        if (checks.client) checks.call(name, parameters, reply => { answer = reply.value; });
        return answer;
    }

    function start(kind, issue, copy) {
        root.issue = issue;
        root.copy = copy || null;
        root.designation = {};
        root.titleText = issue.publication.title;
        root.direction = "";
        root.searchText = "";
        root.chosen = "";
        root.refusal = "";
        root.kind = kind;
        dialog.open();
    }

    function save() {
        const issueId = root.issue.publicId;
        const requests = {
            correct: ["reading.correctIssue", { issueId: issueId, kind: root.issue.kind, designation: root.issue.designation, fields: root.designation }],
            title: ["reading.renamePublication", {
                publicationId: root.issue.publication.publicId, publication: root.issue.publication, title: root.titleText, direction: root.direction
            }],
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

    CorrectionDialog {
        id: dialog
        objectName: "issueCorrectionDialog"
        title: root.shownWords.title
        text: root.shownWords.text
        saveText: root.shownWords.save
        ready: root.shownWords.ready
        saving: root.saving
        refusal: root.refusal
        form: ({ correct: designationFields, title: titleFields, move: titleChoice, join: issueChoice, separate: copyPath })[root.kind]
        onSaveRequested: root.save()
        onCancelRequested: dialog.close()
    }

    Component {
        id: designationFields

        Column {
            id: designationColumn
            readonly property alias fields: fields
            spacing: 16

            Flow {
                width: parent.width
                spacing: 16

                Repeater {
                    id: fields
                    model: JSON.parse(root.inputs)
                    delegate: DesktopTextField {
                        id: designationField
                        required property var modelData
                        objectName: "issueDesignation-" + modelData.name
                        // The name of a story is longer than a number.
                        width: modelData.name === "name" ? designationColumn.width : (designationColumn.width - 16) / 2
                        label: modelData.label
                        placeholderText: modelData.example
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
        id: titleFields

        Column {
            id: titleFieldsColumn
            readonly property alias titleField: titleField
            readonly property alias directions: directions
            spacing: 16

            DesktopTextField {
                id: titleField
                objectName: "issueCorrectionTitle"
                width: parent.width
                label: "Title"
                enabled: !root.saving
                Component.onCompleted: text = root.titleText
                onTextChanged: root.titleText = text
            }

            Column {
                width: parent.width
                spacing: 4

                DesktopText {
                    text: "Reading direction"
                    typeRole: DesktopTheme.text.label
                    color: DesktopTheme.color.mutedForeground
                }

                Column {
                    width: parent.width
                    spacing: 2

                    ArrowGroup {}

                    Repeater {
                        id: directions
                        model: DesktopRowModel {
                            items: root.titleForm.directionChoices
                            keyField: "value"
                        }
                        delegate: CorrectionChoice {
                            readonly property var direction: JSON.parse(model.json)
                            objectName: "issueCorrectionDirection-" + direction.value
                            width: titleFieldsColumn.width
                            group: "Reading direction"
                            title: direction.label
                            selected: root.titleForm.fields.direction === direction.value
                            enabled: !root.saving
                            onClicked: root.direction = direction.value
                        }
                    }
                }
            }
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
                parameters: ({ library: root.issue.libraryPublicId, except: root.issue.publication.publicId, q: titleColumn.asked, limit: 20, dates: SystemDates.words })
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
                height: Math.min(titleRows.implicitHeight, DesktopTheme.scaled(240), dialog.listRoom)

                Column {
                    id: titleRows
                    width: titleColumn.width
                    spacing: 2

                    ArrowGroup {}

                    Repeater {
                        model: DesktopRowModel { items: titlesRead.rows }
                        delegate: CorrectionChoice {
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

                    CorrectionChoice {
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
                parameters: ({ publicationId: root.issue.publication.publicId, except: root.issue.publicId, kind: root.issue.kind, dates: SystemDates.words })
            }

            DesktopScrollArea {
                width: parent.width
                height: Math.min(issueRows.implicitHeight, DesktopTheme.scaled(280), dialog.listRoom)
                visible: othersRead.rows.length > 0

                Column {
                    id: issueRows
                    width: issueColumn.width
                    spacing: 2

                    ArrowGroup {}

                    Repeater {
                        model: DesktopRowModel { items: othersRead.rows }
                        delegate: CorrectionChoice {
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
                objectName: "issueCorrectionMessage"
                width: parent.width
                failed: othersRead.errorMessage.length > 0
                text: othersRead.loading ? "Loading issues…" : othersRead.errorMessage
                    || (othersRead.rows.length > 0 ? "" : othersRead.total <= 1
                        ? "This title has no other issue. Move the other issue to this title first."
                        : "A comic and a magazine cannot be one issue, and " + (othersRead.pages > 1 ? "this page" : "this title")
                            + " has no " + (othersRead.pages > 1 ? "" : "other ") + "issue of the same kind.")
            }

            DesktopButton {
                visible: othersRead.errorMessage.length > 0
                text: "Retry"
                size: "sm"
                variant: "ghost"
                onClicked: othersRead.retry()
            }

            MediaPager {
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
