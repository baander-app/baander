import QtQuick
import Baander.Theme

/** The parts of a page as words beside each other, with a line under the open one. Left and right open the one beside. */
FocusScope {
    id: root
    /** Objects with `key` and `label`. */
    property var tabs: []
    property string current: ""

    readonly property int currentIndex: root.tabs.findIndex(tab => tab.key === root.current)
    readonly property alias repeater: words

    signal chosen(string key)

    implicitHeight: 88
    height: implicitHeight

    function focusInitial() {
        root.focusTab(Math.max(0, root.currentIndex));
    }

    function focusTab(index) {
        const tab = words.itemAt(index);
        if (tab) tab.forceActiveFocus();
    }

    onCurrentIndexChanged: Qt.callLater(root.showCurrent)

    /** Scrolls until the open tab is seen with some of the next one. */
    function showCurrent() {
        const tab = words.itemAt(root.currentIndex);
        if (!tab) return;
        const room = strip.width, margin = Theme.space.xl;
        const from = strip.contentX;
        const to = Math.max(tab.x + tab.width + margin - room, Math.min(tab.x - margin, from));
        strip.contentX = Math.max(0, Math.min(strip.contentWidth - room, to));
        glide.movedX(strip.contentX - from);
    }

    Glide { id: glide; limit: strip.width }

    Flickable {
        id: strip
        readonly property int ringSpace: Theme.focus.ringOffset + Theme.focus.ringWidth
        x: -ringSpace
        y: -ringSpace
        width: root.width + 2 * ringSpace
        height: root.height + 2 * ringSpace
        contentWidth: line.width + 2 * ringSpace
        clip: true
        interactive: false

        Row {
            id: line
            x: strip.ringSpace
            y: strip.ringSpace
            transform: glide

            Repeater {
                id: words
                model: root.tabs

                Focusable {
                    id: tab
                    required property int index
                    required property var modelData
                    readonly property bool isOpen: modelData.key === root.current
                    objectName: "tab-" + modelData.key
                    width: word.implicitWidth + 40
                    height: root.height
                    radius: Theme.radius.md
                    grows: false
                    Accessible.role: Accessible.PageTab
                    Accessible.name: modelData.label
                    Accessible.selected: tab.isOpen
                    Accessible.onPressAction: tab.activated()
                    onActivated: root.chosen(modelData.key)

                    TypeText {
                        id: word
                        x: 20
                        height: parent.height
                        text: tab.modelData.label
                        typeRole: Theme.text.bodySm
                        fontWeight: Theme.font.weightSemiBold
                        color: tab.isOpen ? Theme.color.foreground : Theme.color.mutedForeground
                    }

                    Rectangle {
                        visible: tab.isOpen
                        x: 20
                        y: parent.height - 16
                        width: word.width
                        height: 4
                        radius: 2
                        color: Theme.color.accentText
                    }
                }
            }
        }
    }

    Keys.onPressed: function(event) {
        const step = event.key === Qt.Key_Left ? -1 : event.key === Qt.Key_Right ? 1 : 0;
        const next = root.tabs[root.currentIndex + step];
        if (step === 0 || next === undefined) return;
        root.focusTab(root.currentIndex + step);
        root.chosen(next.key);
        event.accepted = true;
    }
}
