import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/** One editable field of the metadata form. `edited(value)` reports the user's edits only. */
Item {
    id: root
    /** An entry of MetadataFields. */
    property var field: ({})
    property var value
    property string placeholder: ""
    property string errorText: ""
    /** A protected field shows its value and takes no edits. */
    property bool locked: false

    readonly property bool editable: !root.locked
    readonly property Item input: loader.item
    property bool showing: false

    signal edited(var value)

    implicitHeight: loader.implicitHeight

    onValueChanged: root.show()

    function show() {
        const input = loader.item;
        if (input === null) return;
        root.showing = true;
        if (root.field.type === "toggle") input.checked = root.value === true;
        else if (root.field.type === "select") input.value = String(root.value ?? "");
        else {
            const text = String(root.value ?? "");
            // The server trims, and the user may still be typing after a space.
            if (input.text.trim() !== text.trim()) input.text = text;
        }
        root.showing = false;
    }

    function report(value) {
        if (!root.showing) root.edited(value);
    }

    Loader {
        id: loader
        width: parent.width
        opacity: root.editable ? 1 : 0.5
        sourceComponent: root.field.type === "toggle" ? toggle
            : root.field.type === "select" ? choice
            : root.field.type === "textarea" ? longText : text
        onLoaded: root.show()
    }

    DesktopIcon {
        anchors.right: parent.right
        y: 1
        visible: root.locked
        name: "lock"
        size: 11
        tone: "muted"
    }

    RegularExpressionValidator {
        id: digits
        regularExpression: /[0-9]{0,6}/
    }

    Component {
        id: text
        DesktopTextField {
            label: root.field.label
            placeholderText: root.placeholder
            errorText: root.errorText
            readOnly: root.locked
            validator: root.field.type === "number" ? digits : null
            onTextChanged: root.report(root.field.type !== "number" ? text : text.length > 0 ? Number(text) : null)
        }
    }

    Component {
        id: longText
        DesktopTextArea {
            label: root.field.label
            placeholderText: root.placeholder
            errorText: root.errorText
            readOnly: root.locked
            onTextChanged: root.report(text)
        }
    }

    Component {
        id: choice
        DesktopComboBox {
            label: root.field.label
            options: root.field.options
            enabled: root.editable
            onOptionSelected: value => root.report(value)
        }
    }

    Component {
        id: toggle
        DesktopSwitch {
            text: root.field.label
            enabled: root.editable
            onToggled: checked => root.report(checked)
        }
    }
}
