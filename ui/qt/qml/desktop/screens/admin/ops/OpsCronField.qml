import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/** Editor of a cron expression: the usual schedules as buttons, or the five fields, and what the expression means. */
Column {
    id: root
    property var client: null
    /** The expression. One that is no list of five fields stays as it is until a field is edited. */
    property string text: ""

    /** Return in one of the fields. */
    signal accepted()

    readonly property var presets: [
        { label: "Every minute", expression: "* * * * *" },
        { label: "Every 5 min", expression: "*/5 * * * *" },
        { label: "Every 15 min", expression: "*/15 * * * *" },
        { label: "Every 30 min", expression: "*/30 * * * *" },
        { label: "Hourly", expression: "0 * * * *" },
        { label: "Daily midnight", expression: "0 0 * * *" },
        { label: "Daily 06:00", expression: "0 6 * * *" },
        { label: "Weekly Mon", expression: "0 0 * * 1" },
        { label: "Monthly 1st", expression: "0 0 1 * *" }
    ]
    readonly property var fieldNames: ["minute", "hour", "day", "month", "weekday"]
    readonly property var fields: root.fieldsOf(root.text)

    spacing: 8

    function fieldsOf(expression) {
        const parts = expression.trim().split(/\s+/)
        return parts.length === 5 ? parts : ["*", "*", "*", "*", "*"]
    }

    function setField(index, value) {
        const parts = root.fields.slice()
        parts[index] = value.trim().replace(/\s+/g, "") || "*"
        root.text = parts.join(" ")
    }

    onTextChanged: actions.call("adminScheduler.explain", { expression: root.text },
        answer => description.text = answer.ok ? answer.value.text : root.text)

    ClientActions { id: actions; client: root.client }

    DesktopText {
        text: "Schedule"
        typeRole: DesktopTheme.text.label
        color: DesktopTheme.color.foreground
    }

    DesktopTabs {
        id: modes
        objectName: "cronModes"
        width: parent.width
        compact: true
        model: [{ key: "presets", label: "Presets" }, { key: "custom", label: "Custom" }]
        currentKey: "presets"
        onTabSelected: key => modes.currentKey = key
    }

    Flow {
        width: parent.width
        visible: modes.currentKey === "presets"
        spacing: 6
        ArrowGroup {}
        Repeater {
            model: root.presets
            delegate: DesktopButton {
                objectName: "cronPreset-" + modelData.expression
                text: modelData.label
                size: "sm"
                variant: "outline"
                twoState: true
                checked: root.text === modelData.expression
                onClicked: root.text = modelData.expression
            }
        }
    }

    Row {
        width: parent.width
        visible: modes.currentKey === "custom"
        spacing: 6
        Repeater {
            model: root.fieldNames
            delegate: DesktopTextField {
                id: field
                objectName: "cronField-" + modelData
                width: (root.width - 4 * parent.spacing) / 5
                label: modelData.charAt(0).toUpperCase() + modelData.slice(1)
                Component.onCompleted: field.text = root.fields[index]
                onAccepted: root.accepted()
                onTextChanged: if (field.text.trim() !== root.fields[index]) root.setField(index, field.text)

                Connections {
                    target: root
                    // An emptied field stands for "*" and stays empty while it is being typed in.
                    function onFieldsChanged() {
                        const value = root.fields[index]
                        if (field.text.trim() !== value && !(value === "*" && field.text.length === 0)) field.text = value
                    }
                }
            }
        }
    }

    Row {
        width: parent.width
        spacing: 10
        visible: root.text.length > 0
        DesktopText {
            id: expressionText
            text: root.text
            mono: true
            typeRole: DesktopTheme.text.bodySm
            color: DesktopTheme.color.foreground
        }
        DesktopText {
            id: description
            objectName: "cronDescription"
            width: parent.width - expressionText.width - parent.spacing
            typeRole: DesktopTheme.text.bodySm
            color: DesktopTheme.color.mutedForeground
            wrapMode: Text.WordWrap
            elide: Text.ElideNone
        }
    }
}
