import QtQuick
import QtQuick.Layouts
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * One download: its state on the server until the file is here, then its state on this computer.
 * The row's buttons ask the page to act.
 */
Rectangle {
    id: root
    /** A row of the client core's `downloads.list`. */
    property var download: ({ id: "", title: "", state: "", stateText: "", statusText: "", factsText: "", actions: [] })
    /** Set anew only when they change, so that a button keeps the focus while bytes arrive. */
    property var actions: []

    readonly property bool narrow: root.width < 620

    /** One of the `name`s in `actions`. */
    signal requested(string action)

    implicitHeight: content.implicitHeight + 28
    height: implicitHeight
    radius: DesktopTheme.radius.lg
    color: DesktopTheme.color.card

    onDownloadChanged: root.takeActions()
    Component.onCompleted: root.takeActions()

    readonly property var variants: ({
        queued: "info", preparing: "info", paused: "warning", toFetch: "info", elsewhere: "secondary", transferring: "info",
        verifying: "info", transferPaused: "warning", transferFailed: "danger", missing: "danger", saved: "success",
        failed: "danger", expired: "secondary", cancelled: "secondary", released: "secondary"
    })

    function takeActions() {
        if (JSON.stringify(root.actions) !== JSON.stringify(root.download.actions)) root.actions = root.download.actions;
    }

    function dateTime(iso) {
        const date = new Date(String(iso || ""));
        return isNaN(date.getTime()) ? "" : date.toLocaleString(Qt.locale(), Locale.ShortFormat);
    }

    function factsText() {
        const deadline = root.dateTime(root.download.keptUntil);
        return [
            root.download.factsText,
            "added " + root.dateTime(root.download.addedAt),
            deadline.length > 0 ? "on the server until " + deadline : ""
        ].filter(part => part.length > 0).join(" · ");
    }

    GridLayout {
        id: content
        x: 14
        y: 14
        width: parent.width - 28
        columns: root.narrow ? 1 : 2
        columnSpacing: 16
        rowSpacing: 10

        Column {
            Layout.fillWidth: true
            Layout.minimumWidth: 0
            spacing: 6

            DesktopText {
                objectName: "downloadRowTitle"
                width: parent.width
                text: root.download.title
                typeRole: DesktopTheme.text.body
                fontWeight: DesktopTheme.font.weightMedium
                color: DesktopTheme.color.foreground
            }

            Flow {
                width: parent.width
                spacing: 8

                DesktopBadge {
                    objectName: "downloadRowState"
                    text: root.download.stateText
                    variant: root.variants[root.download.state] || ""
                }

                DesktopText {
                    objectName: "downloadRowStatus"
                    width: Math.min(implicitWidth, parent.width)
                    visible: text.length > 0
                    text: root.download.statusText
                    typeRole: DesktopTheme.text.bodySm
                    color: root.download.failed === true ? DesktopTheme.color.destructive : DesktopTheme.color.foreground
                    fit: "wrap"
                }
            }

            Rectangle {
                objectName: "downloadRowProgress"
                width: parent.width
                height: 4
                radius: 2
                visible: typeof root.download.progress === "number"
                color: DesktopTheme.color.muted

                Rectangle {
                    width: parent.width * Math.max(0, Math.min(1, root.download.progress || 0))
                    height: parent.height
                    radius: 2
                    color: DesktopTheme.color.primary
                }
            }

            DesktopText {
                objectName: "downloadRowFacts"
                width: parent.width
                text: root.factsText()
                typeRole: DesktopTheme.text.caption
                color: DesktopTheme.color.mutedForeground
                fit: "wrap"
            }
        }

        Row {
            Layout.alignment: root.narrow ? Qt.AlignLeft : Qt.AlignRight | Qt.AlignVCenter
            spacing: 6

            Repeater {
                model: root.actions
                delegate: DesktopButton {
                    objectName: "downloadAction-" + modelData.name
                    text: modelData.label
                    size: "sm"
                    variant: index === 0 && root.actions.length > 1 ? "secondary" : "ghost"
                    enabled: root.download.busy !== true
                    Accessible.name: modelData.label + ": " + root.download.title
                    onClicked: root.requested(modelData.name)
                }
            }
        }
    }
}
