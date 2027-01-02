import QtQuick
import QtQuick.Controls.Basic
import Baander.DesktopTheme

/**
 * Slider styled for the desktop kit. Bind `value`; drag or keyboard changes emit `moved(real)`
 * and `committed(real)` on release (or immediately for keyboard steps). `pressed` is true while
 * dragging, and `control` exposes the underlying Controls Slider. A drag that ends without a release,
 * because the slider was disabled, hidden or lost the pointer, commits with `canceled` set.
 */
Item {
    id: root
    property real from: 0
    property real to: 100
    property real value: 0
    property real stepSize: 1
    property int orientation: Qt.Horizontal
    property bool live: false
    /** Begins at the right and fills to the left. The keys left and right then go the way they point, too. */
    property bool mirrored: false
    /** Says what the slider sets, since no label belongs to it. */
    property string accessibleName: ""
    /** The value in words where the number alone says too little, such as a time. */
    property string valueText: ""
    /** Takes a key from the slider, for one whose keys mean something else: gets the event and returns whether it did. */
    property var takesKey: null

    readonly property alias pressed: control.pressed
    readonly property alias hovered: control.hovered
    readonly property alias canceled: pointer.canceled
    readonly property alias control: control
    readonly property alias groove: groove
    readonly property alias filling: filling

    signal moved(real value)
    signal committed(real value)

    implicitWidth: orientation === Qt.Horizontal ? 160 : 24
    implicitHeight: orientation === Qt.Horizontal ? 22 : 160
    width: implicitWidth
    height: implicitHeight

    Binding {
        target: control
        property: "value"
        value: root.value
        // A key press counts as pressed too, and its step starts from the value that is shown.
        when: !control.pressed
        restoreMode: Binding.RestoreNone
    }

    Slider {
        id: control
        anchors.fill: parent
        LayoutMirroring.enabled: root.mirrored
        from: root.from
        to: root.to
        stepSize: root.stepSize
        orientation: root.orientation
        enabled: root.enabled
        // A value that came before its range was cut to the range of before.
        onFromChanged: if (!pressed) value = root.value
        onToChanged: if (!pressed) value = root.value
        Accessible.name: root.accessibleName
        Accessible.description: root.valueText
        Keys.onPressed: event => { event.accepted = root.takesKey !== null && root.takesKey(event); }
        onMoved: {
            root.moved(value)
            if (root.live || !pressed) {
                if (!pressed) root.committed(value)
            }
        }
        onPressedChanged: {
            if (pressed) return
            // The handler gets a release before the slider does, so that it still holds a lost point.
            if (pointer.active) pointer.canceled = true
            root.committed(value)
        }

        HoverHandler {
            enabled: root.enabled
            cursorShape: Qt.PointingHandCursor
        }

        PointHandler {
            id: pointer
            property bool canceled: false
            onActiveChanged: if (active) canceled = false
            onCanceled: canceled = true
        }

        // No two colours of a mood differ enough from each other and from the surface, so the thickness tells what is filled.
        background: Item {
            readonly property bool isLevel: control.orientation === Qt.Horizontal
            x: isLevel ? control.leftPadding : control.leftPadding + (control.availableWidth - width) / 2
            y: isLevel ? control.topPadding + (control.availableHeight - height) / 2 : control.topPadding
            width: isLevel ? control.availableWidth : 4
            height: isLevel ? 4 : control.availableHeight

            Rectangle {
                id: groove
                anchors.centerIn: parent
                width: parent.isLevel ? parent.width : 2
                height: parent.isLevel ? 2 : parent.height
                radius: 1
                color: DesktopTheme.color.input
            }

            Rectangle {
                id: filling
                x: control.mirrored ? parent.width - width : 0
                y: parent.height - height
                width: parent.isLevel ? control.position * parent.width : parent.width
                height: parent.isLevel ? parent.height : control.position * parent.height
                radius: 2
                color: DesktopTheme.color.accentText
            }
        }

        handle: Rectangle {
            x: control.orientation === Qt.Horizontal
                ? control.leftPadding + control.visualPosition * (control.availableWidth - width)
                : control.leftPadding + control.availableWidth / 2 - width / 2
            y: control.orientation === Qt.Horizontal
                ? control.topPadding + control.availableHeight / 2 - height / 2
                : control.topPadding + control.visualPosition * (control.availableHeight - height)
            width: 12
            height: 12
            radius: 6
            color: DesktopTheme.color.foreground
            border.width: 1
            border.color: DesktopTheme.color.ring
            opacity: root.enabled ? 1.0 : 0.5

            DesktopFocusRing {
                control: parent.parent
                controlRadius: parent.radius
            }
        }
    }
}
