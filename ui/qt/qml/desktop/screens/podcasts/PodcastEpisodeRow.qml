import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * An episode in a list: a button that plays it, its title with a line about it, and what is left of it. A click previews it
 * in the context panel, and its title or Return opens it.
 */
FocusScope {
    id: root
    property var client: null
    property var controller: null
    property var router: null
    property var corrections: null
    property var episode: ({})
    /** The list has episodes of several shows, so that the row names its show and has a cover. */
    property bool namesShow: false

    readonly property string positionKey: "episode:" + root.episode.publicId
    readonly property bool selected: DesktopSelection.shows("podcastEpisode", String(root.episode.publicId || ""), root.positionKey)
    readonly property color quietColor: pointer.containsMouse ? DesktopTheme.color.stateMutedForeground : DesktopTheme.color.mutedForeground
    readonly property alias actions: actions
    readonly property alias playButton: playButton
    readonly property alias titleText: titleText
    readonly property alias lineText: lineText

    implicitHeight: DesktopTheme.scaled(56)
    activeFocusOnTab: true

    Accessible.role: Accessible.ListItem
    Accessible.name: [root.episode.title, lineText.text, root.episode.progressText].filter(part => part).join(", ")
    Accessible.selectable: true
    Accessible.selected: root.selected
    Accessible.onPressAction: actions.open()

    Keys.onPressed: event => {
        if (DesktopKeys.presses(event)) actions.open();
        else if (DesktopKeys.opensMenu(event)) actions.openMenu(root, root.width / 2, root.height);
        else return;
        event.accepted = true;
    }

    PodcastEpisodeActions {
        id: actions
        client: root.client
        controller: root.controller
        router: root.router
        episode: root.episode
        corrections: root.corrections
    }

    Rectangle {
        anchors.fill: parent
        radius: DesktopTheme.radius.md
        color: pointer.containsMouse ? DesktopTheme.color.hover : "transparent"
    }

    DesktopSelectionMark {
        visible: root.selected
        radius: DesktopTheme.radius.md
    }

    MouseArea {
        id: pointer
        anchors.fill: parent
        acceptedButtons: Qt.LeftButton | Qt.RightButton
        hoverEnabled: true
        onClicked: mouse => {
            root.forceActiveFocus();
            if (mouse.button === Qt.RightButton) actions.openMenu(root, mouse.x, mouse.y);
            else DesktopSelection.select("podcastEpisode", root.episode.publicId, root.positionKey);
        }
    }

    DesktopIconButton {
        id: playButton
        objectName: "episodePlay"
        x: 8
        anchors.verticalCenter: parent.verticalCenter
        iconName: actions.playIcon
        tooltip: actions.playText
        accessibleName: actions.playText + " " + root.episode.title
        variant: "ghost"
        size: "icon"
        onClicked: actions.play()
    }

    SpokenCover {
        id: cover
        visible: root.namesShow
        anchors.left: playButton.right
        anchors.leftMargin: 8
        anchors.verticalCenter: parent.verticalCenter
        width: 40
        height: 40
        radius: DesktopTheme.radius.sm
        source: root.namesShow ? String(root.episode.coverUrl || "") : ""
        iconName: "podcasts"
        iconSize: 18
    }

    Column {
        anchors.left: root.namesShow ? cover.right : playButton.right
        anchors.leftMargin: root.namesShow ? 12 : 8
        anchors.right: stateRow.left
        anchors.rightMargin: 16
        anchors.verticalCenter: parent.verticalCenter
        spacing: 2

        DesktopText {
            id: titleText
            objectName: "episodeTitle"
            width: Math.min(implicitWidth, parent.width)
            text: String(root.episode.title || "")
            Accessible.ignored: true
            typeRole: DesktopTheme.text.bodySm
            fontWeight: 500
            font.underline: titlePointer.containsMouse

            MouseArea {
                id: titlePointer
                anchors.fill: parent
                hoverEnabled: true
                cursorShape: Qt.PointingHandCursor
                onClicked: {
                    root.forceActiveFocus();
                    actions.open();
                }
            }
        }

        DesktopText {
            id: lineText
            width: parent.width
            text: String((root.namesShow ? root.episode.showLineText : root.episode.lineText) || "")
            Accessible.ignored: true
            typeRole: DesktopTheme.text.caption
            color: root.quietColor
        }
    }

    Row {
        id: stateRow
        anchors.right: parent.right
        anchors.rightMargin: 12
        anchors.verticalCenter: parent.verticalCenter

        DoneMark {
            visible: root.episode.isFinished === true
            text: String(root.episode.progressText || "")
            silent: true
        }

        DesktopText {
            id: stateText
            visible: root.episode.isFinished !== true
            text: String(root.episode.progressText || "")
            Accessible.ignored: true
            typeRole: DesktopTheme.text.caption
            color: root.quietColor
        }
    }

    DesktopFocusRing { inset: true }
}
