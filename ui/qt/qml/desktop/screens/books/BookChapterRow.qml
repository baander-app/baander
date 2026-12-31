import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * A chapter of a book with its share, further in for each level. A heading that leads nowhere is muted and takes no press.
 * `current` is the chapter in sight, or on the page of the book the one that the member stopped in.
 */
FocusScope {
    id: root
    /** The chapter as the client core describes it. */
    property var chapter: ({})
    readonly property bool current: root.chapter.current === true
    readonly property bool leads: !!root.chapter.place
    /** The room beside the fill, which a list view leaves to its rows. */
    readonly property int margin: 8

    signal pressed()

    implicitHeight: Math.max(DesktopTheme.scaled(38), titleText.height + 16)
    height: implicitHeight
    activeFocusOnTab: root.leads
    Accessible.role: root.leads ? Accessible.ListItem : Accessible.StaticText
    Accessible.name: [root.chapter.title, root.chapter.shareText].filter(part => part).join(", ")
    Accessible.selectable: root.leads
    Accessible.selected: root.current
    Accessible.onPressAction: if (root.leads) root.pressed()

    Keys.onPressed: event => {
        if (!root.leads || !DesktopKeys.presses(event)) return;
        root.pressed();
        event.accepted = true;
    }

    Rectangle {
        anchors.fill: parent
        anchors.leftMargin: root.margin
        anchors.rightMargin: root.margin
        radius: DesktopTheme.radius.md
        color: root.current ? DesktopTheme.color.selected : pointer.containsMouse ? DesktopTheme.color.hover : "transparent"

        DesktopFocusRing {
            control: root
            inset: true
        }
    }

    DesktopText {
        id: titleText
        x: root.margin + 8 + 16 * (root.chapter.level || 0)
        anchors.verticalCenter: parent.verticalCenter
        width: Math.max(0, share.x - 16 - x)
        text: String(root.chapter.title || "")
        typeRole: DesktopTheme.text.bodySm
        color: root.leads ? DesktopTheme.color.foreground : DesktopTheme.color.mutedForeground
        fit: "wrap"
        Accessible.ignored: true
    }

    DesktopText {
        id: share
        anchors.right: parent.right
        anchors.rightMargin: root.margin + 8
        anchors.baseline: titleText.baseline
        text: String(root.chapter.shareText || "")
        typeRole: DesktopTheme.text.caption
        font.features: ({ "tnum": 1 })
        color: root.current || pointer.containsMouse ? DesktopTheme.color.stateMutedForeground : DesktopTheme.color.mutedForeground
        Accessible.ignored: true
    }

    MouseArea {
        id: pointer
        anchors.fill: parent
        enabled: root.leads
        hoverEnabled: true
        cursorShape: root.leads ? Qt.PointingHandCursor : Qt.ArrowCursor
        onClicked: {
            root.forceActiveFocus();
            root.pressed();
        }
    }
}
