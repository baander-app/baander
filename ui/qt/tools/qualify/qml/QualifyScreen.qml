pragma ComponentBehavior: Bound

import QtQuick
import Baander.Theme
import Baander.Components

/**
 * Full-screen TV results screen for `baander-qualify`. Every row shows PASS, FAIL or SKIP
 * as both a coloured badge and a word, the human-readable check name and the detail the
 * probe reported. Up and Down move focus and scroll; Back or Escape closes the tool.
 */
FocusScope {
    id: root
    objectName: "qualifyScreen"

    property var results: []
    property string overallStatus: "PASS"
    property string summaryText: ""
    property bool showFooter: true
    property int currentIndex: 0

    readonly property int count: results ? results.length : 0
    readonly property bool hasFailures: overallStatus === "FAIL"
    readonly property string resolvedSummary: summaryText.length > 0
        ? summaryText : (count + (count === 1 ? " check" : " checks"))

    property alias titleText: titleLabel
    property alias overallText: overallLabel
    property alias summaryLabel: summaryLabel
    property alias footerText: footerLabel
    property alias rowRepeater: resultRepeater
    property alias flickable: resultFlickable
    property alias contentColumn: resultContentColumn

    signal dismissed()

    function statusColor(status) {
        if (status === "FAIL") return Theme.color.destructive;
        if (status === "SKIP") return Theme.color.warning;
        return Theme.color.success;
    }

    function statusForegroundColor(status) {
        if (status === "FAIL") return Theme.color.destructiveForeground;
        if (status === "SKIP") return Theme.color.warningForeground;
        return Theme.color.successForeground;
    }

    function overallColor() {
        return root.hasFailures ? Theme.color.destructive : Theme.color.success;
    }

    function overallForegroundColor() {
        return root.hasFailures ? Theme.color.destructiveForeground : Theme.color.successForeground;
    }

    function ensureRowVisible(index) {
        const row = resultRepeater.itemAt(index);
        if (!row) return;
        const margin = Theme.space.xs;
        const top = row.y;
        const bottom = top + row.height;
        const viewTop = resultFlickable.contentY;
        const viewBottom = viewTop + resultFlickable.height;
        if (top - margin < viewTop) {
            resultFlickable.contentY = Math.max(0, top - margin);
        } else if (bottom + margin > viewBottom) {
            const maxY = Math.max(0, resultContentColumn.height - resultFlickable.height);
            resultFlickable.contentY = Math.min(maxY, bottom + margin - resultFlickable.height);
        }
    }

    function focusRow(index) {
        if (root.count === 0) {
            root.forceActiveFocus();
            return;
        }
        const clamped = Math.max(0, Math.min(root.count - 1, index));
        root.currentIndex = clamped;
        const row = resultRepeater.itemAt(clamped);
        if (row) {
            row.forceActiveFocus();
            root.ensureRowVisible(clamped);
        }
    }

    function focusInitial() {
        if (root.count > 0) root.focusRow(Math.max(0, Math.min(root.count - 1, root.currentIndex)));
        else root.forceActiveFocus();
    }

    Component.onCompleted: root.focusInitial()

    onResultsChanged: {
        root.currentIndex = Math.max(0, Math.min(Math.max(0, root.count - 1), root.currentIndex));
        if (root.visible) root.focusInitial();
    }

    Keys.onPressed: function(event) {
        if (event.key === Qt.Key_Escape || event.key === Qt.Key_Back) {
            root.dismissed();
            event.accepted = true;
        } else if (event.key === Qt.Key_Up && root.count > 0) {
            root.focusRow(root.currentIndex - 1);
            event.accepted = true;
        } else if (event.key === Qt.Key_Down && root.count > 0) {
            root.focusRow(root.currentIndex + 1);
            event.accepted = true;
        }
    }

    Rectangle {
        anchors.fill: parent
        color: Theme.color.background
    }

    Column {
        id: headerColumn
        x: Theme.safeArea.horizontal
        y: Theme.safeArea.vertical
        width: Math.max(0, root.width - 2 * Theme.safeArea.horizontal)
        spacing: Theme.space.xs

        TypeText {
            id: titleLabel
            objectName: "qualifyTitle"
            width: parent.width
            text: "Bånder TV qualification"
            typeRole: Theme.text.title
            color: Theme.color.foreground
            horizontalAlignment: Text.AlignLeft
            wrapMode: Text.WordWrap
        }

        Item {
            width: parent.width
            height: Math.max(overallBadge.height, summaryLabel.implicitHeight)

            Rectangle {
                id: overallBadge
                objectName: "qualifyOverallBadge"
                width: Math.max(overallLabel.implicitWidth + 2 * Theme.space.md, 200)
                height: overallLabel.implicitHeight + Theme.space.xs
                radius: Theme.radius.md
                color: root.overallColor()

                TypeText {
                    id: overallLabel
                    objectName: "qualifyOverall"
                    anchors.centerIn: parent
                    text: root.overallStatus
                    typeRole: Theme.text.label
                    color: root.overallForegroundColor()
                }
            }

            TypeText {
                id: summaryLabel
                objectName: "qualifySummary"
                x: overallBadge.width + Theme.space.md
                width: parent.width - x
                height: parent.height
                text: root.resolvedSummary
                typeRole: Theme.text.bodySm
                color: Theme.color.mutedForeground
                horizontalAlignment: Text.AlignLeft
                verticalAlignment: Text.AlignVCenter
                wrapMode: Text.WordWrap
            }
        }
    }

    Flickable {
        id: resultFlickable
        objectName: "qualifyFlickable"
        anchors.left: parent.left
        anchors.right: parent.right
        anchors.top: headerColumn.bottom
        anchors.bottom: footerLabel.top
        anchors.leftMargin: Theme.safeArea.horizontal
        anchors.rightMargin: Theme.safeArea.horizontal
        anchors.topMargin: Theme.space.sm
        anchors.bottomMargin: Theme.space.xs
        contentWidth: width
        contentHeight: resultContentColumn.height
        clip: true
        boundsBehavior: Flickable.StopAtBounds

        Column {
            id: resultContentColumn
            objectName: "qualifyContent"
            width: resultFlickable.width
            spacing: Theme.space.xs

            Repeater {
                id: resultRepeater
                model: root.results

                delegate: FocusScope {
                    id: row
                    objectName: "qualifyRow"

                    required property int index
                    required property var modelData
                    property var rowItem: modelData && typeof modelData === "object" ? modelData : ({})
                    property string rowId: rowItem.id ? String(rowItem.id) : ""
                    property string rowStatus: rowItem.status ? String(rowItem.status) : "SKIP"

                    width: resultContentColumn.width
                    height: rowCard.implicitHeight + 2 * ring.extent
                    focus: index === root.currentIndex
                    activeFocusOnTab: true

                    property alias nameText: nameLabel
                    property alias statusText: statusLabel
                    property alias statusBadgeColor: statusBadge.color
                    property alias detailText: detailLabel
                    property alias focusRing: ring

                    onActiveFocusChanged: {
                        if (activeFocus) root.currentIndex = index;
                    }

                    Keys.onPressed: function(event) {
                        if (event.key === Qt.Key_Up) {
                            root.focusRow(root.currentIndex - 1);
                            event.accepted = true;
                        } else if (event.key === Qt.Key_Down) {
                            root.focusRow(root.currentIndex + 1);
                            event.accepted = true;
                        } else if (event.key === Qt.Key_PageUp) {
                            root.focusRow(root.currentIndex - 4);
                            event.accepted = true;
                        } else if (event.key === Qt.Key_PageDown) {
                            root.focusRow(root.currentIndex + 4);
                            event.accepted = true;
                        } else if (event.key === Qt.Key_Escape || event.key === Qt.Key_Back) {
                            root.dismissed();
                            event.accepted = true;
                        }
                    }

                    Rectangle {
                        id: rowCard
                        objectName: "qualifyRowCard"
                        anchors.fill: parent
                        anchors.margins: ring.extent
                        radius: Theme.radius.md
                        color: Theme.color.card
                        border.color: Theme.color.border
                        border.width: 2
                        implicitHeight: rowContent.implicitHeight + 2 * Theme.space.sm

                        Column {
                            id: rowContent
                            anchors.left: parent.left
                            anchors.right: parent.right
                            anchors.top: parent.top
                            anchors.leftMargin: Theme.space.sm
                            anchors.rightMargin: Theme.space.sm
                            anchors.topMargin: Theme.space.sm
                            spacing: Theme.space.xs

                            Item {
                                width: rowContent.width
                                height: Math.max(statusBadge.height, nameLabel.implicitHeight)

                                Rectangle {
                                    id: statusBadge
                                    width: Math.max(statusLabel.implicitWidth + 2 * Theme.space.sm, 128)
                                    height: statusLabel.implicitHeight + Theme.space.xs
                                    radius: Theme.radius.sm
                                    color: root.statusColor(row.rowStatus)

                                    TypeText {
                                        id: statusLabel
                                        objectName: "qualifyRowStatus"
                                        anchors.centerIn: parent
                                        text: row.rowStatus
                                        typeRole: Theme.text.label
                                        color: root.statusForegroundColor(row.rowStatus)
                                    }
                                }

                                TypeText {
                                    id: nameLabel
                                    objectName: "qualifyRowName"
                                    x: statusBadge.width + Theme.space.sm
                                    width: Math.max(0, parent.width - x)
                                    text: row.rowItem.name ? String(row.rowItem.name) : ""
                                    typeRole: Theme.text.bodySm
                                    color: Theme.color.foreground
                                    horizontalAlignment: Text.AlignLeft
                                    wrapMode: Text.WordWrap
                                    elide: Text.ElideNone
                                }
                            }

                            TypeText {
                                id: detailLabel
                                objectName: "qualifyRowDetail"
                                width: rowContent.width
                                visible: text.length > 0
                                text: row.rowItem.detail ? String(row.rowItem.detail) : ""
                                typeRole: Theme.text.caption
                                color: Theme.color.mutedForeground
                                horizontalAlignment: Text.AlignLeft
                                wrapMode: Text.WordWrap
                                elide: Text.ElideNone
                            }
                        }
                    }

                    FocusRing {
                        id: ring
                        objectName: "qualifyFocusRing"
                        // Inside the row, because the list cuts what lies beyond it.
                        anchors.fill: parent
                        target: row
                        radius: rowCard.radius
                    }
                }
            }
        }
    }

    TypeText {
        id: footerLabel
        objectName: "qualifyFooter"
        anchors.left: parent.left
        anchors.right: parent.right
        anchors.bottom: parent.bottom
        anchors.leftMargin: Theme.safeArea.horizontal
        anchors.rightMargin: Theme.safeArea.horizontal
        anchors.bottomMargin: Theme.safeArea.vertical
        visible: root.showFooter
        text: "Up / Down to scroll  ·  Back to close"
        typeRole: Theme.text.caption
        color: Theme.color.mutedForeground
        horizontalAlignment: Text.AlignHCenter
    }
}
