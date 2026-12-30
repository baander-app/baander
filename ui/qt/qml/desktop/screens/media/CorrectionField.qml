import QtQuick
import QtQuick.Layouts
import Baander.Desktop.Components

/**
 * A field of a correction whose form the client core checks. It begins with the text of the form and tells every change of
 * a person, so that what is stored can come again while they type.
 */
DesktopTextField {
    id: root
    required property string field
    /** What the core says of the form: `fields` and `problems` by the names of the fields. */
    required property var form

    signal entered(string field, string text)

    objectName: "correctionField-" + root.field
    Layout.fillWidth: true
    Layout.preferredWidth: 1
    Layout.alignment: Qt.AlignTop
    errorText: root.form.problems[root.field] || ""
    Component.onCompleted: root.text = root.form.fields[root.field] || ""

    Connections {
        target: root.input
        function onTextEdited() { root.entered(root.field, root.text); }
    }
}
