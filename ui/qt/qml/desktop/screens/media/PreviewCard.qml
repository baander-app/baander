import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * A card with a cover and lines of text. A click on the cover previews its item in the context panel, and the name or
 * Return, Enter or Space opens what the card stands for. When it `acts`, the cover and the keys do something with the item instead.
 */
FocusScope {
    id: root
    /** What the cover previews, as `DesktopSelection` names it. An empty id previews nothing. */
    property string kind: ""
    property string itemId: ""
    property string coverSource: ""
    property string coverIcon: ""
    property color coverColor: DesktopTheme.color.card
    /** The height of the cover for its width. */
    property real coverRatio: 1.5
    property string name: ""
    property int nameLines: 1
    /** Further lines, of which the empty ones are left out. */
    property var lines: []
    /** What `DoneMark` says of the item, or empty for one without a mark. */
    property string doneText: ""
    /** Names the card on its page, to `DesktopPageScrollArea` and to the mark of the one that was clicked. */
    property string positionKey: ""
    /** What a press of the card or its cover does instead of opening or previewing, such as "Continue", or empty. */
    property string actText: ""
    /** Also set without a text by a card whose cover does the same as its name. */
    property bool acts: root.actText.length > 0

    readonly property bool selected: !root.acts && DesktopSelection.shows(root.kind, root.itemId, root.positionKey)
    readonly property var shownLines: root.lines.filter(line => line)
    readonly property alias cover: cover
    readonly property alias nameText: nameLabel

    signal opened()
    signal acted()
    signal menuRequested(real x, real y)

    width: 168
    implicitHeight: cover.height + 8 + texts.height + 8
    height: implicitHeight
    activeFocusOnTab: true

    Accessible.role: Accessible.ListItem
    Accessible.name: [root.name].concat(root.shownLines, root.doneText).filter(part => part).join(", ")
    Accessible.description: root.actText
    Accessible.selectable: !root.acts
    Accessible.selected: root.selected
    Accessible.onPressAction: root.press()

    function press() { root.acts ? root.acted() : root.opened(); }

    function preview() {
        root.forceActiveFocus();
        if (root.acts) root.acted();
        else if (root.itemId.length > 0) DesktopSelection.select(root.kind, root.itemId, root.positionKey);
    }

    Keys.onPressed: event => {
        if (DesktopKeys.presses(event)) root.press();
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

        DesktopArtwork {
            id: cover
            width: parent.width
            height: Math.round(width * root.coverRatio)
            source: root.coverSource
            whole: true
            radius: 0
            color: root.coverColor
            iconName: root.coverIcon
            iconSize: 28
            topLeftRadius: surface.radius
            topRightRadius: surface.radius

            MouseArea {
                anchors.fill: parent
                enabled: root.acts || root.itemId.length > 0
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
                objectName: "cardName"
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

            DoneMark {
                visible: root.doneText.length > 0
                text: root.doneText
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
