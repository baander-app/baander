import QtQuick
import Baander.Theme
import Baander.Components

/**
 * The menu of a disc above mpv's picture: the image of the server's current overlay revision, the wait for it, notices and
 * failures from a DiscMenuClient. The player hands it the keys while it is shown.
 */
Item {
    id: root
    objectName: "discMenuOverlay"

    property var client: null
    property bool shown: root.client?.overlayVisible === true
    readonly property alias skipButton: skipControl
    readonly property alias background: backdrop
    readonly property alias image: overlayImage
    readonly property alias loadingText: loadingLabel
    readonly property alias failure: failureItem

    readonly property string errorMessage: root.client?.errorMessage || ""
    readonly property string notice: root.client?.notice || ""
    readonly property bool failed: root.shown && root.errorMessage.length > 0
    readonly property string imageSource: String((root.client?.actionActive === true ? root.client.overlayActionImage : root.client?.overlayImage) || "")
    readonly property bool hasPresentation: String(root.client?.presentationSource || "").length > 0
    /** mpv draws the menu's own film, or the title below a pop-up, behind this. */
    readonly property bool hasVideoBehind: root.hasPresentation || root.client?.titlePlaying === true
    readonly property real frameRatio: {
        const overlay = root.client?.overlay;
        return overlay?.width > 0 && overlay.height > 0 ? overlay.width / overlay.height : 16 / 9;
    }
    readonly property bool hasImage: root.imageSource.length > 0
    readonly property bool loading: root.shown && !root.failed && !root.hasImage && !root.hasVideoBehind
    readonly property bool accepting: root.client?.accepting === true
    readonly property bool canSkip: root.client?.canSkip === true && !root.failed

    signal closeRequested()
    signal featureRequested()

    function focusInitial() {
        failureItem.focusInitial();
    }

    /** True for every key while the menu is shown: none of them is for the film below it. */
    function handleKey(name: string): bool {
        const pressed = name === "space" ? "enter" : name;
        if (root.failed) failureItem.handleKey(name);
        else if (name === "escape") root.closeRequested();
        else if (root.accepting && ["up", "down", "left", "right", "enter"].includes(pressed)) root.client.key(pressed);
        else if (root.canSkip && pressed === "enter") root.client.skipToMenu();
        return true;
    }

    visible: root.shown
    enabled: root.shown

    Rectangle {
        id: backdrop
        objectName: "discMenuBackdrop"
        anchors.fill: parent
        color: root.hasVideoBehind ? "transparent" : "black"
    }

    Image {
        id: overlayImage
        objectName: "discMenuOverlayImage"
        anchors.centerIn: parent
        width: Math.min(root.width, root.height * root.frameRatio)
        height: width / Math.max(0.1, root.frameRatio)
        visible: root.hasImage && !root.failed
        source: root.imageSource
        fillMode: Image.Stretch
        asynchronous: false
        cache: false
    }

    TypeText {
        id: loadingLabel
        objectName: "discMenuLoading"
        anchors.centerIn: parent
        visible: root.loading
        text: "Preparing the disc menu…"
        color: Theme.color.mutedForeground
    }

    Rectangle {
        anchors.horizontalCenter: parent.horizontalCenter
        anchors.bottom: parent.bottom
        anchors.bottomMargin: Theme.safeArea.vertical
        width: noticeLabel.width + 2 * 24
        height: noticeLabel.height + 2 * Theme.space.sm
        radius: Theme.radius.md
        color: Theme.color.card
        visible: root.notice.length > 0 && !root.failed

        TypeText {
            id: noticeLabel
            objectName: "discMenuNotice"
            anchors.centerIn: parent
            // Beside the button at the right.
            width: Math.min(implicitWidth, root.width - 2 * (Theme.safeArea.horizontal + skipControl.width + 2 * 24))
            text: root.notice
            typeRole: Theme.text.bodySm
        }
    }

    FocusButton {
        id: skipControl
        objectName: "discMenuSkipButton"
        visible: root.canSkip
        // OK presses it until the disc has a menu that takes the keys, so it looks like what has the focus.
        focusRing.visible: !root.accepting
        activeFocusOnTab: false
        anchors.right: parent.right
        anchors.rightMargin: Theme.safeArea.horizontal
        anchors.bottom: parent.bottom
        anchors.bottomMargin: Theme.safeArea.vertical
        text: "Skip to menu"
        icon: "next"
        onActivated: root.client.skipToMenu()
    }

    FilmFailure {
        id: failureItem
        objectName: "discMenuFailure"
        anchors.fill: parent
        visible: root.failed
        enabled: visible
        heading: "This disc menu does not play"
        message: root.errorMessage
        actionText: "Play the film"
        onActionRequested: root.featureRequested()
        onBackRequested: root.closeRequested()
    }
}
