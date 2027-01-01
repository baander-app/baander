import QtQuick
import QtQuick.Controls.Basic
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * What is left of the lists from other apps, below the heading of a page: a line for the podcasts that are still to come and
 * one for those that could not be added. Without any it takes no room.
 */
Column {
    id: root
    property var client: null
    /** As `podcasts.subscriptions` has it. */
    property var list: ({})
    readonly property string waitingText: root.list.waitingText || ""
    readonly property string refusedText: root.list.refusedText || ""
    readonly property var refused: root.list.refused || []
    /** The part that has been ended, until the list says so as well. */
    property string ending: ""

    readonly property alias waitingLine: waitingLine
    readonly property alias refusedLine: refusedLine
    readonly property alias dialog: dialog

    spacing: 4

    function end(part) {
        if (root.ending === part) return;
        root.ending = part;
        actions.call("podcasts.endList", { part: part }, answer => {
            if (answer.ok) return;
            root.ending = "";
            DesktopToasts.refused(answer);
        });
    }

    onListChanged: if (!actions.busy) root.ending = ""
    // Another device can remove the note as well.
    onRefusedChanged: if (root.refused.length === 0) dialog.close()

    ClientActions { id: actions; client: root.client }

    DesktopAnnouncement {
        // Each podcast changes the numbers, which would interrupt a reader every few seconds.
        readonly property var texts: [root.list.waitingText, root.list.refusedText]
        readonly property string lines: texts.map(text => !!text).join()
        onLinesChanged: text = texts.filter(text => !!text).join(" ")
        item: root
        text: ""
        urgent: false
    }

    component Line: Item {
        id: line
        property string text: ""
        property string action: ""
        /** What the button is about, in words that stay while the numbers change. */
        property string actionHint: ""
        readonly property alias label: label
        readonly property alias button: button

        signal pressed()

        width: parent.width
        height: row.visible ? row.height : 0

        // It stays when the line goes, and leads the focus of the button to the control before it.
        ArrowGroup {}

        Row {
            id: row
            visible: line.text.length > 0
            spacing: 8

            DesktopText {
                id: label
                anchors.verticalCenter: parent.verticalCenter
                width: Math.min(implicitWidth, line.width - button.width - row.spacing)
                text: line.text
                typeRole: DesktopTheme.text.bodySm
                color: DesktopTheme.color.mutedForeground
                fit: "wrap"
            }

            DesktopTextLink {
                id: button
                anchors.verticalCenter: parent.verticalCenter
                text: line.action
                Accessible.description: line.actionHint
                onClicked: line.pressed()
            }
        }
    }

    Line {
        id: waitingLine
        text: root.waitingText
        action: "Stop"
        actionHint: "Ends what is still to come of your list"
        onPressed: root.end("waiting")
    }

    Line {
        id: refusedLine
        text: root.refusedText
        action: root.list.refusedAction || ""
        actionHint: dialog.title
        onPressed: dialog.open()
    }

    DesktopDialog {
        id: dialog
        /** How high the list may be, so that the buttons stay in sight in a low window. */
        readonly property real listRoom: Math.min(DesktopTheme.scaled(320), Math.max(DesktopTheme.scaled(96), (parent ? parent.height : 0) - DesktopTheme.scaled(240)))
        objectName: "refusedPodcastsDialog"
        parent: Overlay.overlay
        title: "Podcasts that could not be added"
        confirmText: "Close"
        alternativeText: "Remove this note"
        showCancel: false
        holdsInput: false
        returnAccepts: false
        contentComponent: refusedList
        onAlternativeChosen: root.end("refused")
    }

    Component {
        id: refusedList

        ListView {
            id: rows
            objectName: "refusedPodcasts"
            /** The height of all rows, as far as the view knows it. */
            property real fitted: dialog.listRoom
            height: Math.min(rows.fitted, dialog.listRoom)
            clip: true
            boundsBehavior: Flickable.StopAtBounds
            highlightFollowsCurrentItem: false
            keyNavigationEnabled: false
            Accessible.role: Accessible.List
            Accessible.name: dialog.title
            ScrollBar.vertical: ScrollBar { policy: ScrollBar.AsNeeded }
            model: DesktopRowModel {
                items: root.refused
                keyField: "name"
            }

            function fit() { rows.fitted = rows.contentHeight; }

            // A higher view makes more rows, which can change the height of all while the view still takes its own.
            onContentHeightChanged: Qt.callLater(rows.fit)

            ArrowGroup {}
            FocusReveal { view: rows }
            Connections {
                target: dialog
                // The first row gets the focus before the next frame would make it.
                function onOpened() { rows.forceLayout(); }
            }

            delegate: FocusScope {
                id: row
                required property var model
                readonly property var podcast: JSON.parse(model.json)
                width: ListView.view.width
                height: words.height + 16
                activeFocusOnTab: true
                Accessible.role: Accessible.ListItem
                Accessible.name: row.podcast.name + ". " + row.podcast.message

                Column {
                    id: words
                    x: 8
                    y: 8
                    width: parent.width - 2 * x
                    spacing: 2

                    DesktopText {
                        width: parent.width
                        text: row.podcast.name
                        fit: "wrap"
                        Accessible.ignored: true
                    }

                    DesktopText {
                        width: parent.width
                        text: row.podcast.message
                        typeRole: DesktopTheme.text.bodySm
                        color: DesktopTheme.color.mutedForeground
                        fit: "wrap"
                        Accessible.ignored: true
                    }
                }

                DesktopFocusRing { inset: true }
            }
        }
    }
}
