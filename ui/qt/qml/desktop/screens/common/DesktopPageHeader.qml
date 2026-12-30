import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * Page heading shared by the screens: optional back button and cover, title, subtitle and a
 * right-aligned action row supplied as children. A right click on it asks for the menu of the page's item.
 */
Item {
    id: root
    property string title: ""
    property string subtitle: ""
    property bool backVisible: false
    /** The icon that stands in for a missing cover. The header shows a cover only when this is set. */
    property string artworkIcon: ""
    property string artworkSource: ""
    /** Several covers in place of the one, as a `DesktopMosaic` shows them. */
    property var artworkSources: root.artworkSource.length > 0 ? [root.artworkSource] : []
    property bool artworkRound: false
    /** The cover is as tall or as wide as its picture, and not cut to a square. */
    property alias artworkWhole: artwork.whole
    /** A link before the subtitle, such as an album's artist. */
    property string linkText: ""
    default property alias actions: actionRow.data

    signal backRequested()
    signal linkRequested()
    signal menuRequested(real x, real y)

    readonly property alias titleRow: titleRow
    readonly property alias actionRow: actionRow
    readonly property alias titleText: titleText
    readonly property alias artwork: artwork
    readonly property alias link: link
    readonly property alias actionRowWidth: actionRow.width
    readonly property real actionsNaturalWidth: {
        let total = 0
        let count = 0
        for (let i = 0; i < actionRow.children.length; ++i) {
            const child = actionRow.children[i]
            if (!child || child.visible === false) continue
            const childWidth = child.width > 0 ? child.width : child.implicitWidth
            total += childWidth + (count > 0 ? actionRow.spacing : 0)
            count += 1
        }
        return total
    }
    /** What stands before the title. */
    readonly property real leadWidth: (backSlot.visible ? backSlot.width + titleRow.spacing : 0)
        + (artwork.visible ? artwork.width + titleRow.spacing : 0)
    /** They stand beside the title while its two lines have the room for it there, and below it otherwise. */
    readonly property bool actionsInline: titleProbe.width >= 180 && !titleProbe.truncated

    implicitHeight: root.actionsInline
        ? Math.max(44, titleRow.implicitHeight, actionRow.implicitHeight)
        : titleRow.implicitHeight + 10 + actionRow.implicitHeight

    Keys.onPressed: event => {
        if (!DesktopKeys.opensMenu(event)) return;
        root.menuRequested(0, root.height);
        event.accepted = true;
    }

    // The title as it would be beside the actions.
    DesktopText {
        id: titleProbe
        visible: false
        width: Math.max(0, root.width - root.leadWidth - root.actionsNaturalWidth - 12)
        text: root.title
        typeRole: titleText.typeRole
        fit: titleText.fit
        maxLines: titleText.maxLines
    }

    MouseArea {
        anchors.fill: parent
        acceptedButtons: Qt.RightButton
        onPressed: mouse => root.menuRequested(mouse.x, mouse.y)
    }

    Row {
        id: titleRow
        x: 0
        y: root.actionsInline ? Math.max(0, (root.height - height) / 2) : 0
        width: root.actionsInline
            ? Math.max(0, root.width - actionRow.width - 12)
            : root.width
        spacing: 10

        // With a cover it is as wide as the number of a song row, so covers and titles stand in line with those below.
        Item {
            id: backSlot
            visible: root.backVisible
            anchors.verticalCenter: parent.verticalCenter
            width: root.artworkIcon.length > 0 ? 38 : backButton.width
            height: backButton.height

            DesktopIconButton {
                id: backButton
                objectName: "pageBackButton"
                iconName: "chevron-left"
                tooltip: "Back"
                size: "iconSm"
                variant: "ghost"
                onClicked: root.backRequested()
            }
        }

        DesktopMosaic {
            id: artwork
            objectName: "pageArtwork"
            visible: root.artworkIcon.length > 0
            anchors.verticalCenter: parent.verticalCenter
            width: 36
            height: 36
            radius: root.artworkRound ? width / 2 : DesktopTheme.radius.sm
            sources: root.artworkSources
            iconName: root.artworkIcon
            iconSize: 16
        }

        Column {
            id: titleColumn
            width: Math.max(0, titleRow.width - root.leadWidth)
            anchors.verticalCenter: parent.verticalCenter
            spacing: 2

            DesktopText {
                id: titleText
                objectName: "pageTitle"
                width: parent.width
                heading: true
                text: root.title
                typeRole: DesktopTheme.text.title
                color: DesktopTheme.color.foreground
                fit: "wrap"
                maxLines: 2
            }

            Row {
                id: subtitleRow
                width: parent.width
                visible: root.subtitle.length > 0 || root.linkText.length > 0
                spacing: 6

                DesktopTextLink {
                    id: link
                    objectName: "pageHeaderLink"
                    visible: root.linkText.length > 0
                    anchors.verticalCenter: parent.verticalCenter
                    width: Math.min(implicitWidth, subtitleRow.width / 2)
                    text: root.linkText
                    onClicked: root.linkRequested()
                }

                DesktopText {
                    anchors.verticalCenter: parent.verticalCenter
                    width: subtitleRow.width - (link.visible ? link.width + subtitleRow.spacing : 0)
                    visible: root.subtitle.length > 0
                    text: (link.visible ? "· " : "") + root.subtitle
                    typeRole: DesktopTheme.text.bodySm
                    color: DesktopTheme.color.mutedForeground
                    fit: "wrap"
                }
            }
        }
    }

    Flow {
        id: actionRow
        x: root.actionsInline ? Math.max(0, root.width - width) : root.leadWidth
        y: root.actionsInline ? Math.max(0, (root.height - height) / 2)
            : titleRow.y + titleRow.height + 10
        width: root.actionsInline ? root.actionsNaturalWidth : root.width - root.leadWidth
        spacing: 8
    }
}
