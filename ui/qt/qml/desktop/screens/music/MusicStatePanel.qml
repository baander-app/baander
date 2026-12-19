import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/** Loading, error/retry and empty state panel for the music screens. */
FocusScope {
    id: root
    objectName: "musicStatePanel"
    property string state: "loading"
    property string errorMessage: ""
    property string emptyTitle: "Nothing here yet"
    property string emptyDescription: ""
    property string loadingText: "Loading..."

    readonly property alias errorState: errorState
    readonly property alias emptyState: emptyState
    readonly property alias spinner: spinner

    signal retryRequested()

    function focusInitial() {
        if (root.state === "error") errorState.focusInitial();
        else if (root.state === "empty") root.forceActiveFocus();
        else root.forceActiveFocus();
    }

    Rectangle {
        anchors.fill: parent
        color: DesktopTheme.color.background
    }

    Column {
        anchors.centerIn: parent
        visible: root.state === "loading"
        spacing: 10

        DesktopSpinner {
            id: spinner
            anchors.horizontalCenter: parent.horizontalCenter
            width: 24
            height: 24
            running: root.visible
        }

        DesktopText {
            anchors.horizontalCenter: parent.horizontalCenter
            text: root.loadingText
            typeRole: DesktopTheme.text.bodySm
            color: DesktopTheme.color.mutedForeground
        }
    }

    DesktopErrorState {
        id: errorState
        anchors.centerIn: parent
        width: Math.min(420, Math.max(240, parent.width - 48))
        visible: root.state === "error"
        title: "Could not load music"
        message: root.errorMessage
        retryText: "Retry"
        onRetryRequested: root.retryRequested()
    }

    DesktopEmptyState {
        id: emptyState
        anchors.centerIn: parent
        width: Math.min(420, Math.max(240, parent.width - 48))
        visible: root.state === "empty"
        title: root.emptyTitle
        description: root.emptyDescription
        iconName: "music"
    }
}
