import QtQuick
import Baander.Theme

FocusScope {
    id: root
    property string state: "loading"
    property string heading: ""
    property string message: ""
    property string actionText: ""
    property string query: ""
    property int retryInterval: 5000
    property bool autoRetry: true
    property int retryCount: 0

    readonly property bool loading: state === "loading"
    readonly property bool showsRetry: state === "serverUnreachable" || state === "rowError"
    readonly property bool showsAction: state === "emptyHome"
    readonly property string resolvedHeading: {
        if (heading.length > 0) return heading;
        if (state === "emptyHome") return "Your library is empty";
        if (state === "serverUnreachable") return "The server cannot be reached";
        if (state === "noResults") return "No results found";
        if (state === "playbackFailure") return "This video could not be played";
        return "";
    }
    readonly property string resolvedMessage: {
        if (message.length > 0) return message;
        if (state === "emptyHome") return "Open the A–Z grids to browse the whole library.";
        if (state === "serverUnreachable") return "Check the connection and try again. Retrying…";
        if (state === "rowError") return "This row could not be loaded. Try again.";
        if (state === "noResults") {
            return query.length > 0
                ? "No results for “" + query + "”. Try another search."
                : "Check the spelling or try a different search.";
        }
        if (state === "playbackFailure") return "Try again, or choose something else.";
        return "";
    }
    readonly property string resolvedAction: {
        if (actionText.length > 0) return actionText;
        return state === "emptyHome" ? "Browse A–Z grids" : "";
    }

    property alias headingText: headingLabel
    property alias messageText: messageLabel
    property alias retryButton: retryButton
    property alias actionButton: actionButton
    property alias placeholderRepeater: placeholderRepeater
    property alias loadingContent: loadingColumn
    property alias stateContent: stateColumn

    signal retryRequested()
    signal actionTriggered()

    function retry() {
        root.retryCount += 1;
        root.retryRequested();
    }

    function focusInitial() {
        if (root.showsRetry) retryButton.forceActiveFocus();
        else if (root.showsAction) actionButton.forceActiveFocus();
    }

    Column {
        id: loadingColumn
        visible: root.loading
        anchors.left: parent.left
        anchors.right: parent.right
        anchors.top: parent.top
        anchors.leftMargin: Theme.space.md
        anchors.rightMargin: Theme.space.md
        anchors.topMargin: Theme.space.md
        spacing: Theme.space.md

        Repeater {
            id: placeholderRepeater
            model: 4

            delegate: Rectangle {
                width: loadingColumn.width
                height: Theme.row.listHeight
                radius: Theme.radius.md
                color: Theme.color.muted
            }
        }
    }

    Column {
        id: stateColumn
        visible: !root.loading
        anchors.centerIn: parent
        width: Math.max(0, Math.min(root.width, Theme.space.xl3 * 8))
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
            text: "Retry"
            variant: "primary"
            onActivated: root.retry()
        }

        FocusButton {
            id: actionButton
            anchors.horizontalCenter: parent.horizontalCenter
            visible: root.showsAction
            text: root.resolvedAction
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
