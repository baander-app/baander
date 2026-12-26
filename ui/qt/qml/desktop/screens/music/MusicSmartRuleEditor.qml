import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * Editor for smart playlist rules: field, operator and value per rule, combined with AND.
 * The component never mutates `rules`; it emits the complete next list through rulesEdited.
 */
Column {
    id: root
    property var client: typeof desktopClient !== "undefined" ? desktopClient : null
    property var rules: []
    property bool disabled: false

    readonly property alias addButton: addButton
    readonly property alias rulesRepeater: rulesRepeater

    /** The fields, the comparisons and the limits of a rule. */
    readonly property var choices: choicesRead.value || ({ fields: [], operators: [] })
    readonly property bool full: root.currentRules().length >= root.choices.most

    signal rulesEdited(var rules)
    /** Return in the value of a rule, which `rulesEdited` has told by then. */
    signal accepted()

    spacing: 8

    ClientRead {
        id: choicesRead
        client: root.client
        name: "playlists.rules"
    }

    function currentRules() {
        return Array.isArray(root.rules) ? root.rules : [];
    }

    function operatorNeedsValue(operator) {
        const known = root.choices.operators.find(choice => choice.value === operator);
        return !known || known.needsValue;
    }

    function emitEdited(list) {
        root.rulesEdited(list);
    }

    function addRule() {
        if (root.full) return;
        const next = root.currentRules().slice();
        next.push({ field: "genre", operator: "equals", value: "" });
        root.emitEdited(next);
    }

    function updateField(index, value) {
        const list = root.currentRules();
        if (index < 0 || index >= list.length) return;
        const next = list.slice();
        const rule = Object.assign({}, next[index]);
        rule.field = value;
        next[index] = rule;
        root.emitEdited(next);
    }

    function updateOperator(index, value) {
        const list = root.currentRules();
        if (index < 0 || index >= list.length) return;
        const next = list.slice();
        const rule = Object.assign({}, next[index]);
        rule.operator = value;
        if (!root.operatorNeedsValue(value)) rule.value = "";
        next[index] = rule;
        root.emitEdited(next);
    }

    function updateValue(index, value) {
        const list = root.currentRules();
        if (index < 0 || index >= list.length) return;
        const next = list.slice();
        const rule = Object.assign({}, next[index]);
        rule.value = String(value).slice(0, root.choices.longest);
        next[index] = rule;
        root.emitEdited(next);
    }

    function removeRule(index) {
        const list = root.currentRules();
        if (index < 0 || index >= list.length) return;
        const next = list.slice();
        next.splice(index, 1);
        root.emitEdited(next);
    }

    Row {
        width: parent.width
        spacing: 8

        DesktopText {
            width: Math.max(0, parent.width - addButton.width - 8)
            anchors.verticalCenter: parent.verticalCenter
            text: root.full
                ? root.choices.full
                : "Rules are combined with AND logic. Songs must match all rules."
            typeRole: DesktopTheme.text.caption
            color: DesktopTheme.color.mutedForeground
            wrapMode: Text.WordWrap
            elide: Text.ElideNone
        }

        DesktopButton {
            id: addButton
            objectName: "musicSmartAddRuleButton"
            text: "Add rule"
            iconName: "plus"
            size: "sm"
            variant: "ghost"
            enabled: !root.disabled && !root.full
            onClicked: root.addRule()
        }
    }

    DesktopText {
        visible: root.currentRules().length === 0
        width: parent.width
        text: "No rules yet. Add a rule to filter songs automatically."
        typeRole: DesktopTheme.text.bodySm
        color: DesktopTheme.color.mutedForeground
        horizontalAlignment: Text.AlignHCenter
    }

    Column {
        width: parent.width
        spacing: 6

        Repeater {
            id: rulesRepeater
            // Rows by their number keep their focus while their rule changes.
            model: root.currentRules().length

            delegate: Column {
                readonly property int ruleIndex: index
                readonly property var rule: root.currentRules()[index] || ({ field: "genre", operator: "equals", value: "" })
                readonly property bool needsValue: root.operatorNeedsValue(rule.operator)
                width: parent ? parent.width : 0
                spacing: 2

                DesktopText {
                    visible: ruleIndex > 0
                    text: "AND"
                    typeRole: DesktopTheme.text.caption
                    color: DesktopTheme.color.mutedForeground
                }

                Row {
                    width: parent.width
                    spacing: 6

                    // A choice sets the value of the box, which ends its binding, while the row stays for another rule in its place.
                    DesktopComboBox {
                        id: fieldBox
                        objectName: "musicSmartField-" + ruleIndex
                        accessibleName: "Field of rule " + (ruleIndex + 1)
                        width: 122
                        options: root.choices.fields
                        value: String(rule.field || "genre")
                        enabled: !root.disabled
                        onOptionSelected: function(value) {
                            fieldBox.value = Qt.binding(() => String(rule.field || "genre"));
                            root.updateField(ruleIndex, value);
                        }
                    }

                    DesktopComboBox {
                        id: operatorBox
                        objectName: "musicSmartOperator-" + ruleIndex
                        accessibleName: "Condition of rule " + (ruleIndex + 1)
                        width: 142
                        options: root.choices.operators
                        value: String(rule.operator || "equals")
                        enabled: !root.disabled
                        onOptionSelected: function(value) {
                            operatorBox.value = Qt.binding(() => String(rule.operator || "equals"));
                            root.updateOperator(ruleIndex, value);
                        }
                    }

                    DesktopTextField {
                        id: valueField
                        objectName: "musicSmartValue-" + ruleIndex
                        visible: needsValue
                        width: Math.max(100, parent.width - 122 - 142 - 30 - 6)
                        maximumLength: root.choices.longest || 32767
                        placeholderText: "Value..."
                        text: String(rule.value || "")
                        readOnly: root.disabled
                        onAccepted: {
                            root.updateValue(ruleIndex, text);
                            root.accepted();
                        }

                        Connections {
                            target: valueField.input
                            function onEditingFinished() {
                                if (valueField.text !== String(rule.value || "")) {
                                    root.updateValue(ruleIndex, valueField.text);
                                }
                            }
                        }
                    }

                    DesktopBadge {
                        visible: !needsValue
                        anchors.verticalCenter: parent.verticalCenter
                        text: (root.choices.operators.find(choice => choice.value === rule.operator) || ({})).label || ""
                        variant: "outline"
                    }

                    DesktopIconButton {
                        objectName: "musicSmartRemove-" + ruleIndex
                        iconName: "trash"
                        tooltip: "Remove rule"
                        accessibleName: "Remove rule " + (ruleIndex + 1)
                        size: "iconXs"
                        variant: "ghost"
                        enabled: !root.disabled
                        onClicked: root.removeRule(ruleIndex)
                    }
                }
            }
        }
    }
}
