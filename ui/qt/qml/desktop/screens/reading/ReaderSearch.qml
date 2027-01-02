import QtQuick
import QtQuick.Controls.Basic
import Baander.DesktopTheme
import Baander.Desktop.Components

/** Finds words in the open issue or book. With an empty field it lists what the account looked for last on this device. */
FocusScope {
    id: root
    /** The state of the search in the client core, `reading.readerSearch` or `books.readerSearch`. */
    required property var search
    property var client: null
    /** What it has found, each with the member `keyField` that names it. */
    property var finds: []
    property string keyField: "key"
    property string placeholder: ""
    property string loadingText: ""

    readonly property alias field: field
    readonly property alias submitButton: submitButton
    readonly property alias message: message
    readonly property alias retryButton: retryButton
    readonly property alias list: list
    readonly property alias lastSearches: lastSearches
    readonly property alias forgetButton: forgetButton

    /** The same words once more lead to the next find. */
    signal submitted(string words)
    signal chosen(var find)

    function takeFocus() {
        if (root.search.searchable) field.focusInput();
        else root.forceActiveFocus();
    }

    Component.onCompleted: field.text = root.search.words

    readonly property string searched: root.search.words
    // A search can begin and end elsewhere too.
    onSearchedChanged: if (field.text.trim() !== root.searched) field.text = root.searched

    ClientWatch {
        id: lastWatch
        client: root.client
        name: root.search.searchable ? "reader.lastSearches" : ""
    }

    ClientActions {
        id: actions
        client: root.client
    }

    // The finds on the pages go with the words that they are of.
    Connections {
        target: field.input
        function onTextEdited() { if (field.text.length === 0 && root.search.words.length > 0) root.submitted(""); }
    }

    Item {
        id: form
        x: 16
        width: parent.width - 32
        height: field.visible ? field.height + 16 : 0

        DesktopTextField {
            id: field
            objectName: "readerSearchField"
            y: 16
            anchors.left: parent.left
            anchors.right: submitButton.left
            anchors.rightMargin: 8
            visible: root.search.searchable
            placeholderText: root.placeholder
            onAccepted: root.submitted(field.text)
        }

        DesktopIconButton {
            id: submitButton
            objectName: "readerSearchSubmit"
            anchors.right: parent.right
            anchors.verticalCenter: field.verticalCenter
            visible: field.visible
            iconName: "search"
            tooltip: "Search"
            variant: "ghost"
            onClicked: root.submitted(field.text)
        }
    }

    Column {
        id: said
        anchors.top: form.bottom
        anchors.topMargin: 16
        x: 16
        width: parent.width - 32
        spacing: 8

        DesktopSkeleton {
            width: parent.width
            height: DesktopTheme.scaled(64)
            visible: root.search.loading
            Accessible.role: Accessible.StaticText
            Accessible.name: root.loadingText
        }

        DesktopErrorText {
            id: message
            objectName: "readerSearchMessage"
            width: parent.width
            text: root.search.message
            failed: root.search.failed
            typeRole: DesktopTheme.text.body

            DesktopAnnouncement {
                item: message
                text: message.failed ? "" : message.text
                urgent: false
            }
        }

        Column {
            id: last
            readonly property var words: lastWatch.state ? lastWatch.state.words : []
            width: parent.width
            visible: root.search.searchable && root.searched.length === 0 && last.words.length > 0
            spacing: 2

            DesktopText {
                text: lastWatch.state ? lastWatch.state.title : ""
                heading: true
                typeRole: DesktopTheme.text.caption
                fontWeight: 500
                color: DesktopTheme.color.mutedForeground
                bottomPadding: 6
            }

            Repeater {
                id: lastSearches
                model: last.words
                delegate: DesktopButton {
                    required property string modelData
                    x: -8
                    width: parent ? parent.width + 16 : 0
                    text: modelData
                    variant: "ghost"
                    alignment: Text.AlignLeft
                    horizontalPaddingOverride: 8
                    onClicked: root.submitted(modelData)
                }
            }

            DesktopButton {
                id: forgetButton
                objectName: "readerForgetSearches"
                x: -8
                horizontalPaddingOverride: 8
                text: lastWatch.state ? lastWatch.state.forgetText : ""
                size: "sm"
                variant: "ghost"
                onClicked: {
                    actions.call("reader.forgetSearches", {});
                    field.focusInput();
                }
            }
        }

        DesktopButton {
            id: retryButton
            objectName: "readerSearchRetry"
            visible: root.search.failed
            text: "Retry"
            size: "sm"
            onClicked: root.submitted(root.search.words)
        }
    }

    ListView {
        id: list
        anchors.top: said.bottom
        anchors.bottom: parent.bottom
        x: 8
        width: parent.width - 16
        topMargin: 8
        bottomMargin: 16
        clip: true
        spacing: 2
        boundsBehavior: Flickable.StopAtBounds
        keyNavigationEnabled: false
        Accessible.role: Accessible.List
        Accessible.name: "Finds"
        ScrollBar.vertical: ScrollBar { policy: ScrollBar.AsNeeded }

        ArrowGroup {}

        model: DesktopRowModel {
            items: root.finds
            keyField: root.keyField
        }
        delegate: FoundPage {
            width: ListView.view.width
            found: JSON.parse(model.json)
            stacked: true
            gap: 8
            onOpened: root.chosen(found)
        }
    }

    FocusReveal {
        view: list
        margin: 8
    }
}
