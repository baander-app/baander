import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/** Shared loading, error/retry and empty presentation for the desktop media screens. */
Item {
    id: root
    property bool loading: false
    property string errorMessage: ""
    property bool empty: false
    property string loadingText: "Loading…"
    property string errorTitle: "Something went wrong"
    property string emptyTitle: "Nothing here yet"
    property string emptyDescription: ""
    /** The button that fills an empty page. */
    property string emptyActionText: ""
    property string retryText: "Try again"

    readonly property bool hasError: errorMessage.length > 0
    readonly property bool active: loading || hasError || empty
    readonly property alias loadingIndicator: loadingColumn
    readonly property alias loadingLabel: loadingLabel
    readonly property alias errorState: errorState
    readonly property alias emptyState: emptyState
    readonly property alias retryButton: errorState.retryButton

    signal retryRequested()
    signal emptyActionRequested()

    visible: active
    implicitHeight: active ? 220 : 0
    height: implicitHeight

    Column {
        id: loadingColumn
        anchors.centerIn: parent
        spacing: 10
        visible: root.loading && !root.hasError

        DesktopSpinner {
            anchors.horizontalCenter: parent.horizontalCenter
            width: 26
            height: 26
            running: root.loading
        }

        DesktopText {
            id: loadingLabel
            anchors.horizontalCenter: parent.horizontalCenter
            text: root.loadingText
            typeRole: DesktopTheme.text.bodySm
            color: DesktopTheme.color.mutedForeground
        }
    }

    DesktopErrorState {
        id: errorState
        anchors.fill: parent
        visible: root.hasError
        title: root.errorTitle
        message: root.errorMessage
        retryText: root.retryText
        onRetryRequested: root.retryRequested()
    }

    DesktopEmptyState {
        id: emptyState
        anchors.fill: parent
        visible: !root.loading && !root.hasError && root.empty
        title: root.emptyTitle
        description: root.emptyDescription
        actionText: root.emptyActionText
        onActionActivated: root.emptyActionRequested()
    }
}
