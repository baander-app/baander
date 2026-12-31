import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * What a note of the open book says, beside its number, and in a narrow window as a sheet at the lower edge. It has the keys
 * while it is there, and a press elsewhere closes it.
 */
FocusScope {
    id: root
    /** `note` of the reader's state, or null. */
    property var note: null
    property bool narrow: false
    readonly property var box: root.note ? root.note.box : ({ left: 0, top: 0, width: 0, height: 0 })

    readonly property alias goButton: goButton
    readonly property alias area: area
    readonly property alias paragraphs: paragraphs

    signal goRequested()
    /** It has gone while it had the keys. */
    signal vanished()

    visible: root.note !== null
    width: root.narrow ? parent.width : Math.min(DesktopTheme.scaled(360), parent.width - 16, Math.max(goButton.width, words.implicitWidth) + 32)
    height: Math.min(parent.height / 2, paragraphs.implicitHeight + goButton.height + 40)
    x: root.narrow ? 0 : Math.round(Math.max(8, Math.min(parent.width - width - 8, root.box.left + (root.box.width - width) / 2)))
    y: {
        if (root.narrow) return parent.height - height;
        const above = root.box.top - height - 12;
        const below = root.box.top + root.box.height + 12;
        return Math.round(above >= 8 ? above : Math.max(8, Math.min(parent.height - height - 8, below)));
    }

    Accessible.role: Accessible.Grouping
    Accessible.name: root.note ? root.note.title : ""

    onNoteChanged: {
        if (root.note === null) return;
        area.contentItem.contentY = 0;
        holder.forceActiveFocus();
    }
    onVisibleChanged: if (!root.visible && root.activeFocus) root.vanished()

    /** The keys that scroll go to a note that is longer than its card, instead of turning the page. */
    function takesKey(event) {
        const flickable = area.contentItem, end = flickable.contentHeight - flickable.height;
        const step = { [Qt.Key_Up]: -40, [Qt.Key_Down]: 40, [Qt.Key_PageUp]: -flickable.height, [Qt.Key_PageDown]: flickable.height }[event.key];
        if (!root.activeFocus || end <= 0 || step === undefined || DesktopKeys.modified(event)) return false;
        flickable.contentY = Math.max(0, Math.min(end, flickable.contentY + step));
        return true;
    }

    /** A paragraph of the engine as markup, whose text is escaped. */
    function markup(runs) {
        return runs.map(run => {
            const text = run.text.replace(/&/g, "&amp;").replace(/</g, "&lt;").replace(/>/g, "&gt;");
            const italic = run.italic ? "<i>" + text + "</i>" : text;
            const bold = run.bold ? "<b>" + italic + "</b>" : italic;
            return run.raised ? "<sup>" + bold + "</sup>" : bold;
        }).join("");
    }

    Rectangle {
        anchors.fill: parent
        anchors.bottomMargin: root.narrow ? -radius : 0
        radius: root.narrow ? DesktopTheme.radius.xl : DesktopTheme.radius.lg
        color: DesktopTheme.color.card
        border.width: 1
        border.color: DesktopTheme.color.border

        // The pages and the controls below take no part in what is done here.
        MouseArea {
            anchors.fill: parent
            hoverEnabled: true
            onWheel: wheel => wheel.accepted = true
        }
    }

    // Has the keys without being a stop of the Tab key.
    Item {
        id: holder
        focus: true
        KeyNavigation.tab: goButton
    }

    // As wide as the longest paragraph would be on one line.
    DesktopText {
        id: words
        visible: false
        text: root.note ? root.note.paragraphs.map(runs => runs.map(run => run.text).join("")).join("\n") : ""
    }

    DesktopAnnouncement {
        item: root
        text: root.note ? root.note.title + ". " + words.text : ""
    }

    DesktopScrollArea {
        id: area
        x: 16
        y: 16
        width: parent.width - 32
        height: Math.max(0, goButton.y - 8 - y)

        Column {
            id: paragraphs
            width: area.width
            spacing: 8

            Repeater {
                model: root.note ? root.note.paragraphs : []
                delegate: DesktopText {
                    required property var modelData
                    width: paragraphs.width
                    text: root.markup(modelData)
                    textFormat: Text.RichText
                    color: DesktopTheme.color.cardForeground
                    fit: "wrap"
                    Accessible.name: modelData.map(run => run.text).join("")
                }
            }
        }
    }

    DesktopButton {
        id: goButton
        objectName: "bookNoteGo"
        x: 16
        y: parent.height - height - 16
        text: root.note ? root.note.goText : ""
        size: "sm"
        variant: "outline"
        onClicked: root.goRequested()
    }
}
