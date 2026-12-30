import QtQuick
import Baander.Theme

/** What a page shows while it has nothing else: that it loads, that there is nothing, or why it cannot be read. */
FocusScope {
    id: root
    /** `loading`, `emptyHome`, `serverUnreachable`, `rowError`, `noResults` or `playbackFailure`. */
    property string state: "loading"
    property string heading: ""
    property string message: ""
    property string actionText: ""
    property string query: ""
    property int retryInterval: 5000
    property bool autoRetry: true
    property int retryCount: 0
    /** The tiles that a page loads, see TileSize. Without a kind, it loads rows as wide as the page. */
    property string tileKind: ""

    readonly property bool loading: state === "loading"
    readonly property bool showsRetry: state === "serverUnreachable" || state === "rowError" || state === "emptyHome"
    readonly property bool showsAction: actionText.length > 0
    readonly property string resolvedHeading: {
        if (heading.length > 0) return heading;
        if (state === "emptyHome") return "There is nothing here yet";
        if (state === "serverUnreachable") return "The server cannot be reached";
        if (state === "noResults") return "No results found";
        if (state === "playbackFailure") return "This video could not be played";
        return "";
    }
    readonly property string resolvedMessage: {
        if (message.length > 0) return message;
        if (state === "emptyHome") {
            return "Your account can see nothing of this kind on this server. Ask the person who runs it to add some, or to give you a library that has it.";
        }
        if (state === "serverUnreachable") {
            return root.autoRetry ? "Check the connection. This page tries again by itself." : "Check the connection, then try again.";
        }
        if (state === "rowError") return "This could not be loaded.";
        if (state === "noResults") {
            return query.length > 0
                ? "No results for “" + query + "”. Try another search."
                : "Check the spelling or try a different search.";
        }
        if (state === "playbackFailure") return "Try again, or choose something else.";
        return "";
    }

    property alias headingText: headingLabel
    property alias messageText: messageLabel
    property alias retryButton: retryButton
    property alias actionButton: actionButton
    property alias placeholderRepeater: placeholderRepeater
    property alias loadingContent: loadingContent
    property alias stateContent: stateColumn

    signal retryRequested()
    signal actionTriggered()

    function retry() {
        root.retryCount += 1;
        root.retryRequested();
    }

    /** While there is no button, the focus waits here for what comes. */
    function focusInitial() {
        if (root.showsRetry) retryButton.forceActiveFocus();
        else if (root.showsAction) actionButton.forceActiveFocus();
        else root.forceActiveFocus();
    }

    Item {
        id: loadingContent
        visible: root.loading
        anchors.fill: parent
        anchors.leftMargin: Theme.space.md
        anchors.rightMargin: Theme.space.md
        anchors.topMargin: Theme.space.md
        clip: true

        TileSize { id: tileSize; kind: root.tileKind }

        Repeater {
            id: placeholderRepeater
            model: root.tileKind.length > 0 ? Math.ceil(loadingContent.width / (tileSize.width + Theme.tile.gap)) : 4

            delegate: Rectangle {
                required property int index
                x: root.tileKind.length > 0 ? index * (tileSize.width + Theme.tile.gap) : 0
                y: root.tileKind.length > 0 ? 0 : index * (height + Theme.space.md)
                width: root.tileKind.length > 0 ? tileSize.pictureWidth : loadingContent.width
                height: root.tileKind.length > 0 ? tileSize.pictureHeight : Theme.row.listHeight
                radius: Theme.radius.lg
                color: Theme.color.muted
            }
        }
    }

    Column {
        id: stateColumn
        visible: !root.loading
        anchors.centerIn: parent
        width: Math.max(0, Math.min(root.width - 2 * Theme.space.md, Theme.space.xl3 * 8))
        spacing: Theme.space.md

        TypeText {
            id: headingLabel
            width: parent.width
            visible: text.length > 0
            text: root.resolvedHeading
            typeRole: Theme.text.title
            color: Theme.color.foreground
            horizontalAlignment: Text.AlignHCenter
            wrapMode: Text.WordWrap
            Accessible.role: Accessible.Heading
            Accessible.name: text
        }

        TypeText {
            id: messageLabel
            width: parent.width
            visible: text.length > 0
            text: root.resolvedMessage
            typeRole: Theme.text.body
            color: Theme.color.mutedForeground
            horizontalAlignment: Text.AlignHCenter
            wrapMode: Text.WordWrap
        }

        FocusButton {
            id: retryButton
            anchors.horizontalCenter: parent.horizontalCenter
            visible: root.showsRetry
            text: root.state === "emptyHome" ? "Check again" : "Try again"
            variant: "primary"
            onActivated: root.retry()
        }

        FocusButton {
            id: actionButton
            anchors.horizontalCenter: parent.horizontalCenter
            visible: root.showsAction
            text: root.actionText
            variant: "primary"
            onActivated: root.actionTriggered()
        }
    }

    Timer {
        id: retryTimer
        interval: root.retryInterval
        repeat: true
        running: root.state === "serverUnreachable" && root.autoRetry
        onTriggered: root.retry()
    }
}
