import QtQuick
import Baander.Theme
import Baander.Components

/** What somebody needs who looks for a fault: how this device plays, and where it keeps what it knows. */
FocusScope {
    id: root
    objectName: "technicalDetailsScreen"

    /** Objects with `title` and `value`. One without a value is left out. */
    property var facts: []
    readonly property var shownFacts: root.facts.filter(fact => String(fact.value || "").length > 0)
    property int activeIndex: 0

    readonly property alias factRepeater: factRepeater

    function valueOf(title: string): string {
        return String(root.shownFacts.find(fact => fact.title === title)?.value ?? "");
    }

    function focusFact(index: int) {
        root.activeIndex = Math.max(0, Math.min(factRepeater.count - 1, index));
        const row = factRepeater.itemAt(root.activeIndex);
        if (!row) return root.forceActiveFocus();
        row.forceActiveFocus();
        const from = page.contentY;
        // The page reaches beyond the safe area, where nothing with the focus rests.
        const top = root.activeIndex === 0 ? 0 : facts.y + row.y;
        const bottom = facts.y + row.y + row.height + 2 * Theme.safeArea.vertical - page.height;
        page.contentY = Math.max(0, Math.min(page.contentHeight - page.height, Math.max(bottom, Math.min(top, page.contentY))));
        glide.movedY(page.contentY - from);
    }

    function focusInitial() {
        root.focusFact(root.activeIndex);
    }

    Flickable {
        id: page
        y: -Theme.safeArea.vertical
        width: root.width
        height: root.height + 2 * Theme.safeArea.vertical
        contentWidth: width
        contentHeight: content.y + content.height + Theme.safeArea.vertical
        clip: true
        // The page moves the focus and scrolls by itself.
        interactive: false

        Column {
            id: content
            x: Theme.space.md
            y: Theme.safeArea.vertical
            width: Math.min(1400, root.width - Theme.space.md - Theme.space.xs)
            transform: Glide { id: glide; limit: page.height }

            TypeText {
                height: Theme.row.listHeight
                text: "Technical details"
                typeRole: Theme.text.titleLg
                Accessible.role: Accessible.Heading
                Accessible.name: text
            }

            Column {
                id: facts
                x: -Theme.space.sm
                width: parent.width + Theme.space.sm

                Repeater {
                    id: factRepeater
                    // By number, so that a fact which changes keeps its row and the focus.
                    model: root.shownFacts.length

                    delegate: Focusable {
                        id: factRow
                        required property int index
                        readonly property var fact: root.shownFacts[factRow.index] ?? ({ title: "", value: "" })

                        objectName: "technicalFact" + factRow.index
                        width: facts.width
                        height: texts.height + 2 * 12
                        radius: Theme.radius.md
                        grows: false

                        Accessible.role: Accessible.StaticText
                        Accessible.name: factRow.fact.title + ": " + factRow.fact.value

                        onActiveFocusChanged: if (activeFocus && root.activeIndex !== factRow.index) Qt.callLater(root.focusFact, factRow.index)

                        Column {
                            id: texts
                            x: Theme.space.sm
                            y: 12
                            width: factRow.width - 2 * x

                            TypeText {
                                width: parent.width
                                text: factRow.fact.title
                                typeRole: Theme.text.bodySm
                                color: Theme.color.mutedForeground
                            }

                            TypeText {
                                width: parent.width
                                text: factRow.fact.value
                                typeRole: Theme.text.body
                                wrapMode: Text.Wrap
                            }
                        }
                    }
                }
            }
        }
    }

    Keys.onPressed: function(event) {
        const step = event.key === Qt.Key_Down ? 1 : event.key === Qt.Key_Up ? -1 : 0;
        if (step === 0) return;
        root.focusFact(root.activeIndex + step);
        event.accepted = true;
    }
}
