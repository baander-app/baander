import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/** Horizontal extras shelf shared by movie and series detail pages, with a download menu per extra. */
Item {
    id: root
    property var extras: []
    property string title: "Extras"
    /** The movie or series, which names a downloaded extra. */
    property string ownerTitle: ""
    property var client: typeof desktopClient !== "undefined" ? desktopClient : null
    property var downloads: typeof desktopDownloads !== "undefined" ? desktopDownloads : null
    /** The extra whose menu is open or was opened last. */
    property var menuExtra: null

    readonly property int count: root.extras ? root.extras.length : 0
    readonly property alias repeater: extrasRepeater
    readonly property alias menu: extraMenu
    readonly property alias download: downloadHelper

    signal playRequested(var extra)

    visible: root.count > 0
    height: root.count > 0 ? column.implicitHeight : 0

    function activate(extra) {
        if (!extra) return;
        const position = Number(extra.positionSeconds) > 0 ? Number(extra.positionSeconds) : 0;
        root.playRequested({
            titleKind: "extra",
            titleId: extra.placementPublicId ? String(extra.placementPublicId) : String(extra.publicId || ""),
            videoId: extra.videoPublicId ? String(extra.videoPublicId) : String(extra.publicId || ""),
            title: extra.fullName,
            positionSeconds: position
        });
    }

    function openMenu(extra, source, x, y) {
        root.menuExtra = extra;
        if (!downloadHelper.available) return;
        const point = root.mapFromItem(source, x, y);
        downloadHelper.prepare();
        extraMenu.showAt(point.x, point.y);
    }

    DownloadActions {
        id: downloadHelper
        client: root.client
        downloads: root.downloads
        videoId: root.menuExtra ? String(root.menuExtra.videoPublicId || root.menuExtra.publicId || "") : ""
        title: root.menuExtra ? [root.ownerTitle, root.menuExtra.fullName].filter(part => part.length > 0).join(" · ") : ""
        titleKind: "extra"
        titleId: root.menuExtra ? String(root.menuExtra.placementPublicId || root.menuExtra.publicId || "") : ""
    }

    DesktopMenu {
        id: extraMenu
        objectName: "extraMenu"
        accessibleName: root.menuExtra ? root.menuExtra.fullName : ""
        model: downloadHelper.entries
        onTriggered: function(id) { downloadHelper.trigger(id); }
    }

    Column {
        id: column
        width: parent.width
        spacing: 10

        DesktopText {
            text: root.title
            heading: true
            typeRole: DesktopTheme.text.subtitle
            color: DesktopTheme.color.foreground
        }

        Flow {
            width: parent.width
            spacing: 14

            ArrowGroup {}

            Repeater {
                id: extrasRepeater
                model: DesktopRowModel { items: root.extras || []; keyField: "placementPublicId" }
                delegate: Rectangle {
                    id: extraCard
                    width: 196
                    height: 158
                    radius: DesktopTheme.radius.lg
                    color: DesktopTheme.color.card
                    border.color: DesktopTheme.color.border
                    border.width: 1

                    readonly property var extra: JSON.parse(model.json)

                    MouseArea {
                        anchors.fill: parent
                        acceptedButtons: Qt.RightButton
                        onPressed: function(mouse) { root.openMenu(extraCard.extra, extraCard, mouse.x, mouse.y); }
                    }

                    Column {
                        anchors.fill: parent
                        anchors.margins: 12
                        spacing: 6

                        DesktopText {
                            width: parent.width
                            text: extraCard.extra.label
                            typeRole: DesktopTheme.text.bodySm
                            fontWeight: 500
                            color: DesktopTheme.color.foreground
                            elide: Text.ElideRight
                        }

                        DesktopText {
                            width: parent.width
                            visible: text.length > 0
                            text: extraCard.extra.discName
                            typeRole: DesktopTheme.text.caption
                            color: DesktopTheme.color.mutedForeground
                            elide: Text.ElideRight
                        }

                        Rectangle {
                            width: parent.width
                            height: 4
                            radius: 2
                            visible: extraCard.extra.progress > 0
                            color: DesktopTheme.color.muted

                            Rectangle {
                                width: parent.width * extraCard.extra.progress
                                height: parent.height
                                radius: 2
                                color: DesktopTheme.color.primary
                            }
                        }

                        Item { width: 1; height: 4 }

                        Row {
                            spacing: 4

                            DesktopButton {
                                objectName: "extraPlayButton"
                                text: extraCard.extra.resumes ? "Resume" : "Play"
                                Accessible.name: text + ": " + extraCard.extra.label
                                iconName: "play"
                                size: "sm"
                                variant: "secondary"
                                onClicked: root.activate(extraCard.extra)
                            }

                            DesktopIconButton {
                                id: extraMenuButton
                                objectName: "extraMenuButton"
                                visible: root.downloads !== null
                                iconName: "more"
                                size: "iconSm"
                                variant: "ghost"
                                tooltip: "Options for " + extraCard.extra.label
                                onClicked: root.openMenu(extraCard.extra, extraMenuButton, 0, extraMenuButton.height + 4)
                            }
                        }
                    }
                }
            }
        }
    }
}
