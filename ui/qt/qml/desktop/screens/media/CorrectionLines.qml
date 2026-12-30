import QtQuick
import QtQuick.Layouts
import Baander.Desktop.Components

/** As `CorrectionField`, for a text of several lines. */
ColumnLayout {
    id: root
    required property string field
    required property var form
    property string label: ""
    property string hint: ""
    readonly property alias area: area

    signal entered(string field, string text)

    Layout.fillWidth: true
    Layout.preferredWidth: 1
    Layout.alignment: Qt.AlignTop
    spacing: 4

    DesktopTextArea {
        id: area
        objectName: "correctionField-" + root.field
        label: root.label
        Layout.fillWidth: true
        Component.onCompleted: {
            area.text = root.form.fields[root.field] || "";
            // The text of the start is no entry.
            area.textChanged.connect(() => root.entered(root.field, area.text));
        }
    }

    CorrectionHint {
        Layout.fillWidth: true
        visible: root.hint.length > 0
        text: root.hint
    }
}
