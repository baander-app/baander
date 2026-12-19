import QtQuick
import Baander.Theme
import Baander.Components

/**
 * The disc menu layer above mpv and the player chrome. It shows the server's current overlay
 * revision image, the loading state, failures and notices from a DiscMenuClient. Remote keys are
 * routed here by the player while the client says the menu is shown; Back closes the session.
 */
FocusScope {
    id: root
    objectName: "discMenuOverlay"

    property var client: null
    property string title: ""
    property alias closeButton: closeControl
    property alias skipButton: skipControl
    property alias background: backdrop
    property alias image: overlayImage
    property alias loadingText: loadingLabel
    property alias errorText: errorLabel

    readonly property bool shown: root.client !== null && root.client.overlayVisible === true
    readonly property string menuState: root.client ? root.client.state : ""
    readonly property string errorMessage: root.client ? (root.client.errorMessage || "") : ""
    readonly property string notice: root.client ? (root.client.notice || "") : ""
    readonly property bool actionActive: root.client ? root.client.actionActive === true : false
    function urlString(value) {
        if (!value) return "";
        return typeof value === "string" ? value : String(value);
    }
    readonly property string imageSource: {
        if (!root.client) return "";
        if (root.actionActive) return root.urlString(root.client.overlayActionImage);
        return root.urlString(root.client.overlayImage);
    }
    readonly property bool hasPresentation: root.client !== null
        && root.urlString(root.client.presentationSource).length > 0
    // The presentation video (or a disc title under a pop-up) is drawn by mpv behind the overlay.
    readonly property bool hasVideoBehind: root.hasPresentation
        || (root.client !== null && root.client.titlePlaying === true)
    readonly property real frameRatio: {
        const overlay = root.client ? root.client.overlay : null;
        if (overlay && overlay.width > 0 && overlay.height > 0) return overlay.width / overlay.height;
        return 16 / 9;
    }
    readonly property bool hasImage: root.imageSource.length > 0
    readonly property bool loading: root.shown && root.errorMessage.length === 0
        && !root.hasImage && !root.hasVideoBehind
    readonly property bool canSkip: root.client ? root.client.canSkip === true : false

    signal closeRequested()

    function close() {
        if (root.client && typeof root.client.close === "function") root.client.close();
        root.closeRequested();
    }

    function handleKey(name) {
        if (!root.shown) return false;
        if (name === "escape" || name === "back") {
            root.close();
            return true;
        }
        if (root.client && root.client.accepting === true
                && typeof root.client.key === "function") {
            if (name === "enter" || name === "ok" || name === "space") {
                root.client.key("enter");
                return true;
            }
            if (name === "up" || name === "down" || name === "left" || name === "right") {
                root.client.key(name);
                return true;
            }
        }
        return root.shown;
    }

    z: 200
    anchors.fill: parent
    visible: root.shown
    enabled: root.shown
    focus: false

    Keys.onPressed: function(event) {
        let name = "";
        if (event.key === Qt.Key_Left) name = "left";
        else if (event.key === Qt.Key_Right) name = "right";
        else if (event.key === Qt.Key_Up) name = "up";
        else if (event.key === Qt.Key_Down) name = "down";
        else if (event.key === Qt.Key_Return || event.key === Qt.Key_Enter) name = "enter";
        else if (event.key === Qt.Key_Space) name = "space";
        else if (event.key === Qt.Key_Escape || event.key === Qt.Key_Back || event.key === Qt.Key_Backspace) name = "escape";
        if (name.length > 0 && root.handleKey(name)) event.accepted = true;
    }

    Rectangle {
        id: backdrop
        objectName: "discMenuBackdrop"
        anchors.fill: parent
        color: root.hasVideoBehind ? "transparent" : "#000000"
    }

    Row {
        id: headerRow
        x: Theme.safeArea.horizontal
        y: Theme.safeArea.vertical
        spacing: Theme.space.sm
        z: 2

        FocusButton {
            id: closeControl
            objectName: "discMenuCloseButton"
            text: "Close"
            variant: "ghost"
            onActivated: root.close()
        }

        TypeText {
            objectName: "discMenuTitle"
            height: closeControl.height
            text: root.title.length > 0 ? root.title : "Disc menu"
            typeRole: Theme.text.title
            color: Theme.color.foreground
            verticalAlignment: Text.AlignVCenter
        }
    }

    Item {
        id: frame
        objectName: "discMenuFrame"
        anchors.centerIn: parent
        width: Math.min(root.width, root.height * root.frameRatio)
        height: width / Math.max(0.1, root.frameRatio)
        visible: root.hasImage && root.errorMessage.length === 0

        Image {
            id: overlayImage
            objectName: "discMenuOverlayImage"
            anchors.fill: parent
            source: root.imageSource
            fillMode: Image.Stretch
            asynchronous: false
            cache: false
        }
    }

    TypeText {
        id: loadingLabel
        objectName: "discMenuLoading"
        anchors.centerIn: parent
        visible: root.loading
        text: "Preparing the disc menu…"
        typeRole: Theme.text.body
        color: Theme.color.mutedForeground
    }

    Rectangle {
        id: errorPanel
        objectName: "discMenuErrorPanel"
        visible: root.errorMessage.length > 0
        anchors.centerIn: parent
        width: Math.min(760, Math.max(360, root.width - 2 * Theme.safeArea.horizontal))
        height: errorColumn.implicitHeight + 2 * Theme.space.md
        radius: Theme.radius.lg
        color: Theme.color.popover
        border.color: Theme.color.border
        border.width: 2
        z: 3

        Column {
            id: errorColumn
            x: Theme.space.md
            y: Theme.space.md
            width: parent.width - 2 * Theme.space.md
            spacing: Theme.space.sm

            TypeText {
                id: errorLabel
                objectName: "discMenuErrorMessage"
                width: parent.width
                text: root.errorMessage
                typeRole: Theme.text.body
                color: Theme.color.destructive
                horizontalAlignment: Text.AlignLeft
                wrapMode: Text.WordWrap
            }

            FocusButton {
                id: errorCloseControl
                objectName: "discMenuErrorCloseButton"
                text: "Close"
                variant: "secondary"
                onActivated: root.close()
            }
        }
    }

    FocusButton {
        id: skipControl
        objectName: "discMenuSkipButton"
        visible: root.canSkip && root.errorMessage.length === 0
        anchors.right: parent.right
        anchors.rightMargin: Theme.safeArea.horizontal
        anchors.bottom: parent.bottom
        anchors.bottomMargin: Theme.safeArea.vertical
        text: "Skip to menu"
        variant: "secondary"
        onActivated: {
            if (root.client && typeof root.client.skipToMenu === "function") root.client.skipToMenu();
        }
    }

    TypeText {
        id: noticeLabel
        objectName: "discMenuNotice"
        visible: root.notice.length > 0 && root.errorMessage.length === 0
        anchors.horizontalCenter: parent.horizontalCenter
        anchors.bottom: parent.bottom
        anchors.bottomMargin: Theme.safeArea.vertical
        text: root.notice
        typeRole: Theme.text.bodySm
        color: Theme.color.foreground
    }
}
