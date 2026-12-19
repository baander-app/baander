import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/** Horizontal extras shelf shared by movie and series detail pages. */
Item {
    id: root
    property var extras: []
    property string title: "Extras"

    readonly property int count: root.extras ? root.extras.length : 0
    readonly property alias repeater: extrasRepeater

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

    function extraDiscName(extra) {
        if (!extra || !extra.disc) return "";
        return String(extra.disc.name || "");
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
            title: root.extraLabel(extra),
            positionSeconds: position
        });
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
                model: root.extras || []
                delegate: Rectangle {
                    id: extraCard
                    width: 196
                    height: 158
                    radius: DesktopTheme.radius.lg
                    color: DesktopTheme.color.card
                    border.color: DesktopTheme.color.border
                    border.width: 1

                    readonly property var extra: modelData

                    Column {
                        anchors.fill: parent
                        anchors.margins: 12
                        spacing: 6

                        DesktopText {
                            width: parent.width
                            text: root.extraLabel(extraCard.extra)
                            typeRole: DesktopTheme.text.bodySm
                            font.weight: 500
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

                        DesktopButton {
                            objectName: "extraPlayButton"
                            text: Number(extraCard.extra && extraCard.extra.positionSeconds) > 0 ? "Resume" : "Play"
                            iconName: "play"
                            size: "sm"
                            variant: "secondary"
                            onClicked: root.activate(extraCard.extra)
                        }
                    }
                }
            }
        }
    }
}
