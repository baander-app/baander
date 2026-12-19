import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * Editor for smart playlist rules: field, operator and value per rule, combined with AND.
 * The component never mutates `rules`; it emits the complete next list through rulesEdited.
 */
Column {
    id: root
    property var rules: []
    property bool disabled: false

    readonly property alias addButton: addButton
    readonly property alias rulesRepeater: rulesRepeater

    readonly property var fieldOptions: [
        { value: "genre", label: "Genre" },
        { value: "year", label: "Year" },
        { value: "artist", label: "Artist" },
        { value: "album", label: "Album" },
        { value: "play_count", label: "Play Count" },
        { value: "date_added", label: "Date Added" },
        { value: "duration", label: "Duration" }
    ]
    readonly property var operatorOptions: [
        { value: "equals", label: "Equals" },
        { value: "not_equals", label: "Does not equal" },
        { value: "contains", label: "Contains" },
        { value: "greater_than", label: "Greater than" },
        { value: "less_than", label: "Less than" },
        { value: "is_empty", label: "Is empty" },
        { value: "is_not_empty", label: "Is not empty" }
    ]

    signal rulesEdited(var rules)

    spacing: 8

    function currentRules() {
        return Array.isArray(root.rules) ? root.rules : [];
    }

    function operatorNeedsValue(operator) {
        return operator !== "is_empty" && operator !== "is_not_empty";
    }

    function emitEdited(list) {
        root.rulesEdited(list);
    }

    function addRule() {
        const list = root.currentRules();
        if (list.length >= 50) return;
        const next = list.slice();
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
        rule.value = String(value).slice(0, 255);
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
            text: root.currentRules().length >= 50
                ? "A smart playlist holds at most 50 rules."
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
            enabled: !root.disabled && root.currentRules().length < 50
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
            model: root.rules

            delegate: Column {
                readonly property int ruleIndex: index
                readonly property var rule: modelData || ({ field: "genre", operator: "equals", value: "" })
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

                    DesktopComboBox {
                        objectName: "musicSmartField-" + ruleIndex
                        width: 122
                        options: root.fieldOptions
                        value: String(rule.field || "genre")
                        enabled: !root.disabled
                        onOptionSelected: function(value) { root.updateField(ruleIndex, value); }
                    }

                    DesktopComboBox {
                        objectName: "musicSmartOperator-" + ruleIndex
                        width: 142
                        options: root.operatorOptions
                        value: String(rule.operator || "equals")
                        enabled: !root.disabled
                        onOptionSelected: function(value) { root.updateOperator(ruleIndex, value); }
                    }

                    DesktopTextField {
                        id: valueField
                        objectName: "musicSmartValue-" + ruleIndex
                        visible: needsValue
                        width: Math.max(100, parent.width - 122 - 142 - 30 - 6)
                        maximumLength: 255
                        placeholderText: "Value..."
                        text: String(rule.value || "")
                        readOnly: root.disabled
                        onAccepted: root.updateValue(ruleIndex, text)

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
                        text: rule.operator === "is_empty" ? "Is empty" : "Is not empty"
                        variant: "outline"
                    }

                    DesktopIconButton {
                        objectName: "musicSmartRemove-" + ruleIndex
                        iconName: "trash"
                        tooltip: "Remove rule"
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
