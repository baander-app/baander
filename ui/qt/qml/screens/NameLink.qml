import QtQuick
import Baander.Theme
import Baander.Components

/** A name that leads to a page of its own, such as the author of a book, in the line where it stands. */
FocusButton {
    id: root
    /** What a screen reader says in place of the text. */
    property string name: root.text

    variant: "link"
    alignment: Text.AlignLeft
    horizontalPadding: 0
    grows: false
    implicitHeight: 52
    radius: Theme.radius.sm
    Accessible.role: Accessible.Link
    Accessible.name: root.name
}
