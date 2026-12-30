import QtQuick
import Baander.Theme

/** The way back for a mouse, in the margin above the page, for as long as the pointer moves. A remote has a key for it. */
Item {
    id: root
    property bool canGoBack: false
    readonly property alias button: button

    signal backRequested()

    HoverHandler {
        onPointChanged: pointerRests.restart()
    }

    Timer {
        id: pointerRests
        interval: 3000
    }

    FocusButton {
        id: button
        objectName: "backControl"
        x: Theme.safeArea.horizontal
        y: Math.round((Theme.safeArea.vertical - height) / 2)
        height: 48
        horizontalPadding: Theme.space.sm
        activeFocusOnTab: false
        visible: root.canGoBack && (pointerRests.running || buttonHover.hovered)
        text: "Back"
        icon: "chevron-left"
        variant: "ghost"
        onActivated: root.backRequested()

        HoverHandler { id: buttonHover }
    }
}
