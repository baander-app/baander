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
    property var api: typeof desktopApi !== "undefined" ? desktopApi : null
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

    function extraLabel(extra) {
        if (!extra) return "Extra";
        if (extra.disc) {
            const title = "Title " + String(extra.disc.title);
            return extra.duration ? title + " (" + formatDuration(extra.duration) + ")" : title;
        }
        const kind = String(extra.kind || "extra").replace(/_/g, " ");
        return kind.charAt(0).toUpperCase() + kind.slice(1);
    }

    /** The disc of a title, when the extras come from several: their titles share numbers. */
    function extraDiscName(extra) {
        const names = (root.extras || []).filter(entry => entry.disc).map(entry => entry.disc.name);
        return extra.disc && new Set(names).size > 1 ? String(extra.disc.name) : "";
    }

    function titleOf(owners, extra) {
        return owners.concat(root.extraLabel(extra), root.extraDiscName(extra)).filter(part => part.length > 0).join(" · ");
    }

    function formatDuration(seconds) {
        const value = Number(seconds);
        if (!isFinite(value) || value <= 0) return "";
        const total = Math.round(value);
        const hours = Math.floor(total / 3600);
        const minutes = Math.floor((total % 3600) / 60);
        const secs = total % 60;
        const pad = v => v < 10 ? "0" + v : String(v);
        if (hours > 0) return hours + ":" + pad(minutes) + ":" + pad(secs);
        return minutes + ":" + pad(secs);
    }

    function activate(extra) {
        if (!extra) return;
        const position = Number(extra.positionSeconds) > 0 ? Number(extra.positionSeconds) : 0;
        root.playRequested({
            titleKind: "extra",
            titleId: extra.placementPublicId ? String(extra.placementPublicId) : String(extra.publicId || ""),
            videoId: extra.videoPublicId ? String(extra.videoPublicId) : String(extra.publicId || ""),
            title: root.titleOf([], extra),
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
        api: root.api
        downloads: root.downloads
        videoId: root.menuExtra ? String(root.menuExtra.videoPublicId || root.menuExtra.publicId || "") : ""
        title: root.menuExtra ? root.titleOf([root.ownerTitle], root.menuExtra) : ""
        titleKind: "extra"
        titleId: root.menuExtra ? String(root.menuExtra.placementPublicId || root.menuExtra.publicId || "") : ""
    }

    DesktopMenu {
        id: extraMenu
        objectName: "extraMenu"
        width: 220
        model: downloadHelper.entries
        onTriggered: function(id) { downloadHelper.trigger(id); }
    }

    Column {
        id: column
        width: parent.width
        spacing: 10

        DesktopText {
            text: root.title
            typeRole: DesktopTheme.text.subtitle
            color: DesktopTheme.color.foreground
        }

        Flow {
            width: parent.width
            spacing: 14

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
                            text: root.extraLabel(extraCard.extra)
                            typeRole: DesktopTheme.text.bodySm
                            fontWeight: 500
                            color: DesktopTheme.color.foreground
                            elide: Text.ElideRight
                        }

                        DesktopText {
                            width: parent.width
                            visible: text.length > 0
                            text: root.extraDiscName(extraCard.extra)
                            typeRole: DesktopTheme.text.caption
                            color: DesktopTheme.color.mutedForeground
                            elide: Text.ElideRight
                        }

                        Rectangle {
                            width: parent.width
                            height: 4
                            radius: 2
                            visible: Number(extraCard.extra && extraCard.extra.positionSeconds) > 0
                                     && Number(extraCard.extra && extraCard.extra.duration) > 0
                            color: DesktopTheme.color.muted

                            Rectangle {
                                width: parent.width * Math.max(0, Math.min(1,
                                    Number(extraCard.extra && extraCard.extra.positionSeconds)
                                    / Math.max(1, Number(extraCard.extra && extraCard.extra.duration))))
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
                                text: Number(extraCard.extra && extraCard.extra.positionSeconds) > 0 ? "Resume" : "Play"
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
                                tooltip: "Options for " + root.extraLabel(extraCard.extra)
                                onClicked: root.openMenu(extraCard.extra, extraMenuButton, 0, extraMenuButton.height + 4)
                            }
                        }
                    }
                }
            }
        }
    }
}
