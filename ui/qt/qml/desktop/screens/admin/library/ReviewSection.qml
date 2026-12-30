import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/** Files of a library that an administrator should look at, each with its reason and a menu of corrections. */
Rectangle {
    id: root
    /** The `ClientRead` of the list. */
    required property var read
    /** What the reviews are of, such as "reading", and what no file needs a review of. */
    property string subject: ""
    property string emptyText: ""
    property string title: ""
    /** The rows as `{ key, lines, path, reasonText, choices, review }`. `choices` are the corrections, `{ id, label }`; one alone needs no menu. */
    property var entries: []

    readonly property alias rows: reviewRepeater
    readonly property alias pager: pager
    readonly property alias menu: menu
    readonly property alias message: message
    readonly property alias retryButton: retryButton

    /** A correction was chosen for a review of the list. */
    signal correctionRequested(string id, var review)

    implicitHeight: content.implicitHeight + 28
    radius: DesktopTheme.radius.lg
    color: DesktopTheme.color.card
    border.color: DesktopTheme.color.border
    border.width: 1

    DesktopMenu {
        id: menu
        objectName: root.subject + "ReviewMenu"
        /** The row whose button has opened it. */
        property var opener: null
        accessibleName: "Correct"
        model: menu.opener ? menu.opener.choices : []
        onTriggered: id => root.correctionRequested(id, menu.opener.review)
    }

    Column {
        id: content
        x: 14
        y: 14
        width: parent.width - 28
        spacing: 8

        DesktopText {
            text: root.title
            heading: true
            typeRole: DesktopTheme.text.subtitle
            color: DesktopTheme.color.cardForeground
        }

        DesktopErrorText {
            id: message
            objectName: root.subject + "ReviewMessage"
            width: parent.width
            failed: root.read.errorMessage.length > 0
            text: root.read.loading ? "Loading " + root.subject + " reviews…" : root.read.errorMessage || (root.read.empty ? root.emptyText : "")
        }

        DesktopButton {
            id: retryButton
            objectName: root.subject + "ReviewRetry"
            visible: !root.read.loading && root.read.errorMessage.length > 0
            text: "Retry " + root.subject + " reviews"
            size: "sm"
            variant: "ghost"
            onClicked: root.read.retry()
        }

        Column {
            width: parent.width
            spacing: 8

            ArrowGroup {}

            Repeater {
                id: reviewRepeater
                model: DesktopRowModel {
                    items: root.entries
                    keyField: "key"
                }

                delegate: Rectangle {
                    id: row
                    readonly property var entry: JSON.parse(model.json)
                    readonly property var review: row.entry.review
                    readonly property alias correctButton: correctButton
                    objectName: root.subject + "Review-" + row.entry.key
                    width: content.width
                    height: facts.implicitHeight + 16
                    radius: DesktopTheme.radius.md
                    color: DesktopTheme.color.background
                    border.color: DesktopTheme.color.border
                    border.width: 1

                    Column {
                        id: facts
                        x: 10
                        y: 8
                        width: parent.width - 20 - (correctButton.visible ? correctButton.width + 8 : 0)
                        spacing: 2

                        Repeater {
                            model: row.entry.lines.filter(line => line)
                            delegate: DesktopText {
                                required property string modelData
                                width: facts.width
                                text: modelData
                                typeRole: DesktopTheme.text.bodySm
                            }
                        }

                        DesktopText {
                            width: parent.width
                            text: row.entry.path
                            typeRole: DesktopTheme.text.monoSm
                            color: DesktopTheme.color.mutedForeground
                            fit: "wrap"
                        }

                        DesktopText {
                            width: parent.width
                            text: row.entry.reasonText
                            typeRole: DesktopTheme.text.caption
                            color: DesktopTheme.color.mutedForeground
                            fit: "wrap"
                        }
                    }

                    DesktopButton {
                        id: correctButton
                        anchors.right: parent.right
                        anchors.rightMargin: 10
                        anchors.verticalCenter: parent.verticalCenter
                        visible: row.entry.choices.length > 0
                        text: "Correct"
                        Accessible.name: "Correct " + row.entry.path
                        size: "sm"
                        variant: "outline"
                        onClicked: {
                            if (row.entry.choices.length === 1) return root.correctionRequested(row.entry.choices[0].id, row.review);
                            menu.opener = row.entry;
                            const at = root.mapFromItem(correctButton, 0, correctButton.height + 4);
                            menu.showAt(at.x, at.y);
                        }
                    }
                }
            }
        }

        MediaPager {
            id: pager
            read: root.read
            label: "Pages of " + root.subject + " reviews"
            onPageRequested: page => root.read.page = page
        }
    }
}
