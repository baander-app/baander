import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * Movie list row: a click on the poster shows the movie in the context panel, and the title or
 * Return, Enter or Space opens it. Right-click and the More button open its action menu.
 */
FocusScope {
    id: root
    property var movie: ({})
    property var client: typeof desktopClient !== "undefined" ? desktopClient : null
    property var controller: typeof appController !== "undefined" ? appController : null
    property var router: null
    /** Names the row to `DesktopPageScrollArea`. */
    property string positionKey: videoMenu.titleId

    readonly property bool selected: DesktopSelection.shows("movie", videoMenu.titleId)

    readonly property alias poster: posterBox
    readonly property alias titleText: titleLabel
    readonly property alias menu: videoMenu
    readonly property alias menuButton: menuButtonItem

    signal changed()
    signal addToCollectionRequested(var movie)

    implicitWidth: 240
    implicitHeight: DesktopTheme.scaled(72)
    activeFocusOnTab: true

    Accessible.role: Accessible.ListItem
    Accessible.name: [videoMenu.title, String(root.movie.listLine || ""), videoMenu.isWatched ? "Watched" : ""].filter(part => part.length > 0).join(", ")
    Accessible.selectable: true
    Accessible.selected: root.selected
    Accessible.onPressAction: root.activate()

    function activate() { videoMenu.openDetails(); }

    Rectangle {
        anchors.fill: parent
        radius: DesktopTheme.radius.md
        color: pointer.hovered ? DesktopTheme.color.secondary : "transparent"
    }

    HoverHandler { id: pointer }

    MouseArea {
        anchors.fill: parent
        acceptedButtons: Qt.RightButton
        onPressed: function(mouse) {
            root.forceActiveFocus();
            videoMenu.openAt(root, mouse.x, mouse.y);
        }
    }

    DesktopSelectionMark {
        visible: root.selected
        radius: DesktopTheme.radius.md
    }

    Rectangle {
        id: posterBox
        x: 10
        anchors.verticalCenter: parent.verticalCenter
        width: 40
        height: 60
        radius: DesktopTheme.radius.sm
        color: DesktopTheme.color.muted
        clip: true

        DesktopArtwork {
            anchors.fill: parent
            source: root.movie.posterUrl ? String(root.movie.posterUrl) : ""
            iconName: "movies"
            iconSize: 16
        }

        MouseArea {
            anchors.fill: parent
            cursorShape: Qt.PointingHandCursor
            onClicked: {
                root.forceActiveFocus();
                DesktopSelection.select("movie", videoMenu.titleId);
            }
        }
    }

    Column {
        anchors.left: posterBox.right
        anchors.leftMargin: 12
        anchors.right: watchedBadge.visible ? watchedBadge.left : menuButtonItem.left
        anchors.rightMargin: 8
        anchors.verticalCenter: parent.verticalCenter
        spacing: 2

        DesktopText {
            id: titleLabel
            width: Math.min(implicitWidth, parent.width)
            text: videoMenu.title
            typeRole: DesktopTheme.text.bodySm
            fontWeight: 500
            font.underline: titlePointer.containsMouse
            color: DesktopTheme.color.foreground
            elide: Text.ElideRight

            MouseArea {
                id: titlePointer
                anchors.fill: parent
                hoverEnabled: true
                cursorShape: Qt.PointingHandCursor
                onClicked: {
                    root.forceActiveFocus();
                    root.activate();
                }
            }
        }

        DesktopText {
            objectName: "movieRowMeta"
            width: parent.width
            visible: text.length > 0
            text: String(root.movie.listLine || "")
            typeRole: DesktopTheme.text.caption
            color: DesktopTheme.color.mutedForeground
            elide: Text.ElideRight
        }
    }

    DesktopBadge {
        id: watchedBadge
        anchors.right: menuButtonItem.left
        anchors.rightMargin: 8
        anchors.verticalCenter: parent.verticalCenter
        visible: videoMenu.isWatched
        text: "Watched"
        variant: "success"
    }

    DesktopIconButton {
        id: menuButtonItem
        objectName: "movieRowMenu"
        anchors.right: parent.right
        anchors.rightMargin: 10
        anchors.verticalCenter: parent.verticalCenter
        iconName: "more"
        tooltip: "Options for " + videoMenu.title
        size: "iconSm"
        variant: "ghost"
        enabled: !videoMenu.busy
        onClicked: videoMenu.openAt(menuButtonItem, 0, menuButtonItem.height + 4)
    }

    Rectangle {
        anchors.fill: parent
        radius: DesktopTheme.radius.md
        color: "transparent"
        border.width: DesktopTheme.focus.ringWidth
        border.color: DesktopTheme.focus.ringColor
        visible: root.activeFocus
    }

    Keys.onPressed: event => {
        if (DesktopKeys.activates(event)) root.activate();
        else if (DesktopKeys.opensMenu(event)) videoMenu.openAt(root, root.width / 2, root.height);
        else return;
        event.accepted = true;
    }

    DesktopVideoMenu {
        id: videoMenu
        client: root.client
        controller: root.controller
        router: root.router
        item: root.movie
        onChanged: root.changed()
        onAddToCollectionRequested: function(movie) { root.addToCollectionRequested(movie); }
    }
}
