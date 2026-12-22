import QtQuick
import QtQuick.Layouts
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * Desktop disc menu layer above the video player: shows the server's current overlay revision,
 * loading and error states, and routes arrow/OK keys and the pointer to the DiscMenuClient. Back
 * closes the menu, or a pop-up menu over a playing title. A failed menu offers the film itself.
 */
FocusScope {
    id: root
    objectName: "desktopDiscMenuOverlay"

    property var client: null
    property string title: ""
    /** Where the viewer is in the title under a pop-up menu, which a pop-up command carries. */
    property real titleSeconds: 0

    readonly property alias closeButton: closeControl
    readonly property alias skipButton: skipControl
    readonly property alias background: backdrop
    readonly property alias image: overlayImage
    readonly property alias loadingText: loadingLabel
    readonly property alias errorText: errorLabel
    readonly property alias errorPanel: errorPanelBox
    readonly property alias noticeText: noticeLabel
    readonly property alias playFeatureButton: playFeatureControl
    readonly property alias pointerArea: menuPointer

    // A menu that failed under a playing title leaves the title on screen; the player says so.
    readonly property bool shown: root.client !== null && root.client.overlayVisible === true
        && root.client.lostDuringTitle !== true
    readonly property bool popupOpen: root.client !== null && root.client.titlePlaying === true
        && root.client.overlay ? root.client.overlay.popup === true : false
    readonly property string menuState: root.client ? (root.client.state || "") : ""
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
    readonly property bool hasVideoBehind: root.hasPresentation
        || (root.client !== null && root.client.titlePlaying === true)
    /** The presentation the overlay is drawn on; null for a plane of its own, such as a pop-up. */
    readonly property var overlayPresentation: {
        const overlay = root.client ? root.client.overlay : null;
        const presentations = root.client && root.client.presentations ? root.client.presentations : [];
        if (!overlay || !overlay.presentation) return null;
        for (let i = 0; i < presentations.length; ++i) {
            if (presentations[i].sequence === overlay.presentation) return presentations[i];
        }
        return null;
    }
    readonly property real frameRatio: {
        // DVD pictures have non-square pixels, so the coded size does not give the shown shape.
        const aspect = root.overlayPresentation ? String(root.overlayPresentation.aspect) : "";
        if (aspect === "4:3") return 4 / 3;
        if (aspect === "16:9") return 16 / 9;
        const overlay = root.client ? root.client.overlay : null;
        if (overlay && overlay.width > 0 && overlay.height > 0) return overlay.width / overlay.height;
        return 16 / 9;
    }
    readonly property bool hasImage: root.imageSource.length > 0
    readonly property bool loading: root.shown && root.errorMessage.length === 0
        && !root.hasImage && !root.hasVideoBehind
    readonly property bool canSkip: root.client ? root.client.canSkip === true : false

    signal closeRequested()
    signal playFeatureRequested()

    /** Maps a point of the shown frame onto the menu's coded coordinates; null outside a menu. */
    function codedPoint(x, y) {
        const size = root.overlayPresentation || (root.client ? root.client.overlay : null);
        if (!size || !(size.width > 0) || !(size.height > 0)
                || menuPointer.width <= 0 || menuPointer.height <= 0) return null;
        const coded = (offset, extent, count) =>
            Math.min(count - 1, Math.max(0, Math.floor(offset / extent * count)));
        return Qt.point(coded(x, menuPointer.width, size.width), coded(y, menuPointer.height, size.height));
    }

    function pointTo(x, y) {
        const at = root.codedPoint(x, y);
        if (at && typeof root.client.pointTo === "function") root.client.pointTo(at.x, at.y);
    }

    function activateAt(x, y) {
        const at = root.codedPoint(x, y);
        if (at && typeof root.client.activate === "function") root.client.activate(at.x, at.y);
    }

    function close() {
        if (root.popupOpen && typeof root.client.togglePopup === "function") {
            root.client.togglePopup(Math.max(0, root.titleSeconds));
            return;
        }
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

    z: 40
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
        anchors.fill: parent
        color: root.hasVideoBehind ? "transparent" : DesktopTheme.color.background
    }

    RowLayout {
        x: 20
        y: 16
        width: parent.width - 40
        spacing: 10
        z: 2

        DesktopButton {
            id: closeControl
            objectName: "desktopDiscMenuCloseButton"
            Layout.alignment: Qt.AlignVCenter
            text: root.popupOpen ? "Close pop-up menu" : "Close"
            iconName: "close"
            variant: "ghost"
            size: "sm"
            onClicked: root.close()
        }

        DesktopText {
            Layout.fillWidth: true
            Layout.minimumWidth: 0
            Layout.alignment: Qt.AlignVCenter
            text: root.title.length > 0 ? root.title : "Disc menu"
            typeRole: DesktopTheme.text.title
            color: DesktopTheme.color.foreground
            elide: Text.ElideRight
        }
    }

    Item {
        anchors.centerIn: parent
        width: Math.min(root.width, root.height * root.frameRatio)
        height: width / Math.max(0.1, root.frameRatio)
        visible: root.hasImage && root.errorMessage.length === 0

        Image {
            id: overlayImage
            objectName: "desktopDiscMenuImage"
            anchors.fill: parent
            source: root.imageSource
            fillMode: Image.Stretch
            asynchronous: false
            cache: false
        }

        MouseArea {
            id: menuPointer
            objectName: "desktopDiscMenuPointer"
            anchors.fill: parent
            enabled: root.client !== null && root.client.accepting === true
            hoverEnabled: true
            acceptedButtons: Qt.LeftButton
            onPositionChanged: function(mouse) { root.pointTo(mouse.x, mouse.y); }
            onClicked: function(mouse) { root.activateAt(mouse.x, mouse.y); }
        }
    }

    Column {
        anchors.centerIn: parent
        spacing: 10
        visible: root.loading

        DesktopSpinner {
            anchors.horizontalCenter: parent.horizontalCenter
            width: 26
            height: 26
            running: root.loading
        }

        DesktopText {
            id: loadingLabel
            objectName: "desktopDiscMenuLoading"
            text: "Preparing the disc menu…"
            typeRole: DesktopTheme.text.bodySm
            color: DesktopTheme.color.mutedForeground
        }
    }

    Rectangle {
        id: errorPanelBox
        objectName: "desktopDiscMenuErrorPanel"
        visible: root.errorMessage.length > 0
        anchors.centerIn: parent
        width: Math.min(720, Math.max(0, root.width - 48))
        height: errorColumn.implicitHeight + 32
        radius: DesktopTheme.radius.lg
        color: DesktopTheme.color.popover
        border.color: DesktopTheme.color.border
        border.width: 1
        z: 3

        Column {
            id: errorColumn
            x: 16
            y: 16
            width: parent.width - 32
            spacing: 10

            DesktopText {
                id: errorLabel
                objectName: "desktopDiscMenuErrorMessage"
                width: parent.width
                text: root.errorMessage
                typeRole: DesktopTheme.text.bodySm
                color: DesktopTheme.color.destructive
                wrapMode: Text.WordWrap
                elide: Text.ElideNone
            }

            Row {
                spacing: 8

                DesktopButton {
                    id: playFeatureControl
                    objectName: "desktopDiscMenuPlayFeatureButton"
                    text: "Play the film"
                    iconName: "play"
                    variant: "primary"
                    size: "sm"
                    onClicked: root.playFeatureRequested()
                }

                DesktopButton {
                    objectName: "desktopDiscMenuErrorCloseButton"
                    text: "Close"
                    variant: "secondary"
                    size: "sm"
                    onClicked: root.close()
                }
            }
        }
    }

    DesktopButton {
        id: skipControl
        objectName: "desktopDiscMenuSkipButton"
        visible: root.canSkip && root.errorMessage.length === 0
        anchors.right: parent.right
        anchors.rightMargin: 20
        anchors.bottom: parent.bottom
        anchors.bottomMargin: 20
        text: "Skip to menu"
        variant: "secondary"
        size: "sm"
        onClicked: {
            if (root.client && typeof root.client.skipToMenu === "function") root.client.skipToMenu();
        }
    }

    DesktopText {
        id: noticeLabel
        objectName: "desktopDiscMenuNotice"
        visible: root.notice.length > 0 && root.errorMessage.length === 0
        anchors.horizontalCenter: parent.horizontalCenter
        anchors.bottom: parent.bottom
        anchors.bottomMargin: 20
        width: Math.max(0, parent.width
            - (skipControl.visible ? 2 * skipControl.width + 72 : 40))
        text: root.notice
        typeRole: DesktopTheme.text.bodySm
        color: DesktopTheme.color.foreground
        horizontalAlignment: Text.AlignHCenter
        wrapMode: Text.WordWrap
        elide: Text.ElideNone
    }
}
