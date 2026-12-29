import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * A card with a cover and lines of text. A click on the cover previews its issue in the context panel, and the name or
 * Return, Enter or Space opens what the card stands for.
 */
FocusScope {
    id: root
    /** The issue on the cover, or null for a title that has none. */
    property var issue: null
    property string name: ""
    property int nameLines: 1
    /** Further lines, of which the empty ones are left out. */
    property var lines: []
    property bool isRead: false
    /** Names the card on its page, to `DesktopPageScrollArea` and to the mark of the one that was clicked. */
    property string positionKey: ""
    /** Whether a click on the cover opens too, instead of previewing. */
    property bool coverOpens: false

    readonly property string issueId: root.issue ? String(root.issue.publicId) : ""
    readonly property bool selected: !root.coverOpens && DesktopSelection.shows("issue", root.issueId, root.positionKey)
    readonly property var shownLines: root.lines.filter(line => line)
    readonly property alias cover: cover
    readonly property alias nameText: nameLabel

    signal opened()
    signal menuRequested(real x, real y)

    width: 168
    implicitHeight: cover.height + 8 + texts.height + 8
    height: implicitHeight
    activeFocusOnTab: true

    Accessible.role: Accessible.ListItem
    Accessible.name: [root.name].concat(root.shownLines, root.isRead ? ["Read"] : []).join(", ")
    Accessible.selectable: !root.coverOpens
    Accessible.selected: root.selected
    Accessible.onPressAction: root.opened()

    function preview() {
        root.forceActiveFocus();
        if (root.coverOpens) root.opened();
        else if (root.issueId.length > 0) DesktopSelection.select("issue", root.issueId, root.positionKey);
    }

    Keys.onPressed: event => {
        if (DesktopKeys.presses(event)) root.opened();
        else if (DesktopKeys.opensMenu(event)) root.menuRequested(root.width / 2, root.width / 2);
        else return;
        event.accepted = true;
    }

    MouseArea {
        anchors.fill: parent
        acceptedButtons: Qt.RightButton
        onPressed: mouse => {
            root.forceActiveFocus();
            root.menuRequested(mouse.x, mouse.y);
        }
    }

    Rectangle {
        id: surface
        anchors.fill: parent
        radius: DesktopTheme.radius.lg
        color: DesktopTheme.color.card

        IssueCover {
            id: cover
            width: parent.width
            height: Math.round(width * 3 / 2)
            issue: root.issue
            topLeftRadius: surface.radius
            topRightRadius: surface.radius

            MouseArea {
                anchors.fill: parent
                enabled: root.coverOpens || root.issueId.length > 0
                cursorShape: enabled ? Qt.PointingHandCursor : Qt.ArrowCursor
                onClicked: root.preview()
            }
        }

        Column {
            id: texts
            x: 8
            y: cover.height + 8
            width: parent.width - 16
            // The cards of a row end in line, with one line of text or with three.
            height: Math.max(implicitHeight, nameLabel.height + 2 * (DesktopTheme.scaled(17) + spacing))
            spacing: 4

            DesktopText {
                id: nameLabel
                objectName: "readingCardName"
                width: parent.width
                text: root.name
                fit: "wrap"
                maxLines: root.nameLines
                Accessible.ignored: true
                typeRole: DesktopTheme.text.bodySm
                fontWeight: 500
                font.underline: namePointer.containsMouse

                MouseArea {
                    id: namePointer
                    anchors.fill: parent
                    hoverEnabled: true
                    cursorShape: Qt.PointingHandCursor
                    onClicked: {
                        root.forceActiveFocus();
                        root.opened();
                    }
                }
            }

            Repeater {
                model: root.shownLines
                delegate: DesktopText {
                    required property string modelData
                    width: texts.width
                    text: modelData
                    Accessible.ignored: true
                    typeRole: DesktopTheme.text.caption
                    color: DesktopTheme.color.mutedForeground
                }
            }

            ReadMark {
                visible: root.isRead
                silent: true
            }
        }

        DesktopSelectionMark {
            visible: root.selected
            radius: surface.radius
        }
    }

    DesktopFocusRing { controlRadius: DesktopTheme.radius.lg }
}
