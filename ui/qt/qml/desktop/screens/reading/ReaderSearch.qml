import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/** Finds words on the pages of the open issue. The keys of the reader rest while the focus is in it. */
FocusScope {
    id: root
    /** The state `reading.readerSearch` of the client core. */
    required property var search
    /** Whether it lies over the pages instead of beside them. */
    property bool covers: false

    readonly property alias field: field
    readonly property alias closeButton: closeButton
    readonly property alias submitButton: submitButton
    readonly property alias message: message
    readonly property alias retryButton: retryButton
    readonly property alias rows: rows

    signal submitted(string words)
    signal pageChosen(int page)
    signal closeRequested()

    Accessible.role: Accessible.Pane
    Accessible.name: "Search this issue"

    Component.onCompleted: {
        field.text = root.search.words;
        if (root.search.searchable) field.focusInput();
        else root.forceActiveFocus();
    }

    Rectangle {
        anchors.fill: parent
        color: DesktopTheme.color.card

        // The pages below take no part in what is done here.
        MouseArea {
            anchors.fill: parent
            hoverEnabled: true
            onWheel: wheel => wheel.accepted = true
        }
    }

    Item {
        id: head
        width: parent.width
        height: Math.max(48, DesktopTheme.scaled(32) + 16)

        DesktopText {
            anchors.left: parent.left
            anchors.leftMargin: 16
            anchors.right: closeButton.left
            anchors.rightMargin: 8
            anchors.verticalCenter: parent.verticalCenter
            text: "Search this issue"
            heading: true
            fontWeight: DesktopTheme.font.weightSemiBold
        }

        DesktopIconButton {
            id: closeButton
            objectName: "readerSearchClose"
            anchors.right: parent.right
            anchors.rightMargin: 16
            anchors.verticalCenter: parent.verticalCenter
            iconName: "close"
            tooltip: "Close the search"
            variant: "ghost"
            onClicked: root.closeRequested()
        }

        Rectangle {
            anchors.bottom: parent.bottom
            width: parent.width
            height: 1
            color: DesktopTheme.color.border
        }
    }

    Item {
        id: form
        x: 16
        width: parent.width - 32
        anchors.top: head.bottom
        height: field.visible ? field.height + 16 : 0

        DesktopTextField {
            id: field
            objectName: "readerSearchField"
            y: 16
            anchors.left: parent.left
            anchors.right: submitButton.left
            anchors.rightMargin: 8
            visible: root.search.searchable
            placeholderText: "Words on the pages"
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

    DesktopScrollArea {
        id: area
        anchors.top: form.bottom
        anchors.bottom: parent.bottom
        width: parent.width

        Column {
            x: 8
            width: area.availableWidth - 16
            topPadding: 16
            bottomPadding: 16
            spacing: 8

            DesktopSkeleton {
                x: 8
                width: parent.width - 16
                height: DesktopTheme.scaled(64)
                visible: root.search.loading
                Accessible.role: Accessible.StaticText
                Accessible.name: "Searching the pages…"
            }

            DesktopErrorText {
                id: message
                objectName: "readerSearchMessage"
                x: 8
                width: parent.width - 16
                text: root.search.message
                failed: root.search.failed
                typeRole: DesktopTheme.text.body

                DesktopAnnouncement {
                    item: message
                    text: message.failed ? "" : message.text
                    urgent: false
                }
            }

            DesktopButton {
                id: retryButton
                objectName: "readerSearchRetry"
                x: 8
                visible: root.search.failed
                text: "Retry"
                size: "sm"
                onClicked: root.submitted(root.search.words)
            }

            Column {
                width: parent.width
                spacing: 2

                ArrowGroup {}

                Repeater {
                    id: rows
                    model: DesktopRowModel {
                        items: root.search.pages
                        keyField: "page"
                    }
                    delegate: FoundPage {
                        width: parent.width
                        found: JSON.parse(model.json)
                        stacked: true
                        gap: 8
                        onOpened: root.pageChosen(found.page)
                    }
                }
            }
        }
    }

    Rectangle {
        visible: !root.covers
        width: 1
        height: parent.height
        color: DesktopTheme.color.border
    }
}
