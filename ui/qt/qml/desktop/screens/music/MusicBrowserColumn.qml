import QtQuick
import QtQuick.Controls.Basic
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * One column of the music column browser: an "All" option, then a row per item with its cover and second name. Up,
 * Down, Home and End choose a row while the column has the focus.
 */
FocusScope {
    id: root
    property string title: ""
    property var items: []
    property string selectedId: ""
    property bool loading: false
    property string errorMessage: ""

    readonly property var rows: [{ id: "", label: "All", isAll: true }].concat(root.items)
    readonly property alias listView: list

    signal itemSelected(string id)
    signal retryRequested()

    implicitWidth: 220
    implicitHeight: 220

    onLoadingChanged: if (root.loading) list.positionViewAtBeginning()
    onSelectedIdChanged: root.followSelected()

    function followSelected() {
        list.currentIndex = Math.max(0, root.rows.findIndex(row => row.id === root.selectedId));
    }

    function selectIndex(index) {
        if (index < 0 || index >= root.rows.length) return;
        const item = root.rows[index];
        root.itemSelected(String(item && item.id !== undefined ? item.id : ""));
    }

    function focusList() {
        list.forceActiveFocus();
    }

    Rectangle {
        anchors.fill: parent
        color: "transparent"

        Rectangle {
            anchors.right: parent.right
            anchors.top: parent.top
            anchors.bottom: parent.bottom
            width: 1
            color: DesktopTheme.color.border
        }

        Column {
            anchors.fill: parent
            spacing: 0

            Rectangle {
                width: parent.width
                height: DesktopTheme.scaled(32)
                color: Qt.rgba(DesktopTheme.color.muted.r, DesktopTheme.color.muted.g,
                               DesktopTheme.color.muted.b, 0.3)

                Rectangle {
                    anchors.left: parent.left
                    anchors.right: parent.right
                    anchors.bottom: parent.bottom
                    height: 1
                    color: DesktopTheme.color.border
                }

                DesktopText {
                    anchors.left: parent.left
                    anchors.leftMargin: 12
                    anchors.right: countText.left
                    anchors.rightMargin: 8
                    anchors.verticalCenter: parent.verticalCenter
                    text: root.title
                    typeRole: DesktopTheme.text.label
                    color: DesktopTheme.color.mutedForeground
                    elide: Text.ElideRight
                }

                DesktopText {
                    id: countText
                    anchors.right: parent.right
                    anchors.rightMargin: 12
                    anchors.verticalCenter: parent.verticalCenter
                    visible: root.items && root.items.length > 0
                    text: root.items ? String(root.items.length) : ""
                    typeRole: DesktopTheme.text.caption
                    color: DesktopTheme.color.mutedForeground
                }
            }

            Item {
                width: parent.width
                height: parent.height - y

                Column {
                    x: 8
                    y: 8
                    width: parent.width - 16
                    spacing: 6
                    visible: root.loading && root.errorMessage.length === 0

                    Repeater {
                        model: 8
                        DesktopSkeleton {
                            width: 60 + (index % 3) * 28
                            height: 20
                            animated: true
                        }
                    }
                }

                Column {
                    anchors.centerIn: parent
                    width: Math.min(parent.width - 24, 190)
                    spacing: 6
                    visible: !root.loading && root.errorMessage.length > 0

                    DesktopText {
                        width: parent.width
                        text: root.errorMessage
                        typeRole: DesktopTheme.text.caption
                        color: DesktopTheme.color.destructive
                        wrapMode: Text.WordWrap
                        elide: Text.ElideNone
                        horizontalAlignment: Text.AlignHCenter
                    }

                    DesktopButton {
                        anchors.horizontalCenter: parent.horizontalCenter
                        text: "Retry"
                        size: "sm"
                        variant: "ghost"
                        onClicked: root.retryRequested()
                    }
                }

                ListView {
                    id: list
                    anchors.fill: parent
                    visible: !root.loading && root.errorMessage.length === 0
                    clip: true
                    spacing: 0
                    activeFocusOnTab: true
                    keyNavigationEnabled: false
                    highlightMoveDuration: 0
                    onCountChanged: root.followSelected()

                    Accessible.role: Accessible.List
                    Accessible.name: root.title

                    Keys.onPressed: event => {
                        const target = DesktopKeys.rowFor(event, list.currentIndex, root.rows.length);
                        if (target < 0) return;
                        root.selectIndex(target);
                        event.accepted = true;
                    }

                    model: DesktopRowModel {
                        items: root.rows
                        keyField: "id"
                    }
                    boundsBehavior: Flickable.StopAtBounds
                    ScrollBar.vertical: ScrollBar { policy: ScrollBar.AsNeeded }

                    delegate: FocusScope {
                        id: entry
                        readonly property var entryData: JSON.parse(model.json)
                        readonly property string entryId: String(entryData.id !== undefined ? entryData.id : "")
                        readonly property bool isAll: entryData.isAll === true
                        readonly property bool selected: isAll ? root.selectedId.length === 0
                            : root.selectedId === entryId
                        readonly property string artwork: entryData.artworkUrl !== undefined
                            ? String(entryData.artworkUrl || "") : ""
                        readonly property string secondary: entryData.sublabel !== undefined
                            ? String(entryData.sublabel || "") : ""
                        width: list.width
                        height: DesktopTheme.scaled(32)

                        Accessible.role: Accessible.ListItem
                        Accessible.name: [String(entry.entryData.label || ""), entry.secondary]
                            .filter(part => part.length > 0).join(", ")
                        Accessible.focusable: true
                        Accessible.selectable: true
                        Accessible.selected: entry.selected
                        Accessible.onPressAction: root.selectIndex(index)

                        Rectangle {
                            anchors.fill: parent
                            color: entry.selected ? DesktopTheme.color.selected
                                : (entryMouse.containsMouse
                                    ? DesktopTheme.color.highlight
                                    : "transparent")
                            border.width: entry.activeFocus ? DesktopTheme.focus.ringWidth : 0
                            border.color: DesktopTheme.focus.ringColor
                        }

                        DesktopArtwork {
                            id: coverThumb
                            visible: entry.artwork.length > 0
                            x: 12
                            anchors.verticalCenter: parent.verticalCenter
                            width: 20
                            height: 20
                            radius: 2
                            source: entry.artwork
                            iconName: "music"
                            iconSize: 8
                        }

                        DesktopText {
                            anchors.left: coverThumb.visible ? coverThumb.right : parent.left
                            anchors.leftMargin: coverThumb.visible ? 6 : 12
                            anchors.right: secondaryText.left
                            anchors.rightMargin: 8
                            anchors.verticalCenter: parent.verticalCenter
                            text: String(entry.entryData.label || "")
                            typeRole: DesktopTheme.text.bodySm
                            color: entry.selected ? DesktopTheme.color.highlightForeground
                                : DesktopTheme.color.foreground
                            elide: Text.ElideRight
                        }

                        DesktopText {
                            id: secondaryText
                            anchors.right: parent.right
                            anchors.rightMargin: 12
                            anchors.verticalCenter: parent.verticalCenter
                            visible: entry.secondary.length > 0
                            text: entry.secondary
                            typeRole: DesktopTheme.text.caption
                            color: entry.selected ? DesktopTheme.color.stateMutedForeground
                                : DesktopTheme.color.mutedForeground
                            elide: Text.ElideRight
                            width: Math.min(implicitWidth, Math.max(0, parent.width * 0.45))
                        }

                        MouseArea {
                            id: entryMouse
                            anchors.fill: parent
                            hoverEnabled: true
                            cursorShape: Qt.PointingHandCursor
                            onClicked: {
                                entry.forceActiveFocus();
                                root.selectIndex(index);
                            }
                        }
                    }
                }
            }
        }
    }
}
