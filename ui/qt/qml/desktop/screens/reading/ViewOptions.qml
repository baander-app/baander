import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/** Choices in even columns below their heading, one of which is on. They are one stop of the Tab key, and the arrows choose. */
Column {
    id: root
    property string heading: ""
    /** Each with `value` and `label`. */
    property var choices: []
    /** The one that is on, or null while none says how the pages look. */
    property var value: null
    /** The colour before the name of a choice, by its value, for papers. */
    property var swatches: null

    readonly property alias buttons: buttons
    /** As text, because the reader reports more than the choices, and another model would take the focus from them. */
    readonly property string entries: JSON.stringify(root.choices)
    readonly property var model: JSON.parse(root.entries)
    readonly property int current: root.model.findIndex(choice => choice.value === root.value)

    signal chosen(var value)

    spacing: 8
    Accessible.role: Accessible.Grouping
    Accessible.name: root.heading

    function choose(index) {
        const button = buttons.itemAt(index);
        button.forceActiveFocus(Qt.TabFocusReason);
        if (index !== root.current) root.chosen(root.model[index].value);
    }

    Keys.onPressed: event => {
        const step = event.key === Qt.Key_Right || event.key === Qt.Key_Down ? 1 : event.key === Qt.Key_Left || event.key === Qt.Key_Up ? -1 : 0;
        if (step === 0 || DesktopKeys.modified(event)) return;
        const count = root.model.length;
        for (let at = 0; at < count; ++at) {
            if (!buttons.itemAt(at).activeFocus) continue;
            root.choose((at + step + count) % count);
            event.accepted = true;
            return;
        }
    }

    DesktopText {
        text: root.heading
        typeRole: DesktopTheme.text.caption
        fontWeight: 500
        color: DesktopTheme.color.mutedForeground
        Accessible.ignored: true
    }

    EvenColumns {
        width: parent.width
        rowSpacing: root.spacing

        Repeater {
            id: buttons
            model: root.model
            delegate: DesktopButton {
                required property int index
                required property var modelData
                text: modelData.label
                swatch: root.swatches !== null ? root.swatches[modelData.value] : null
                // The samples stand below each other.
                alignment: root.swatches !== null ? Text.AlignLeft : Text.AlignHCenter
                marked: true
                twoState: true
                checked: index === root.current
                activeFocusOnTab: index === Math.max(0, root.current)
                Accessible.role: Accessible.RadioButton
                Accessible.description: root.heading
                onClicked: if (!checked) root.chosen(modelData.value)
            }
        }
    }
}
