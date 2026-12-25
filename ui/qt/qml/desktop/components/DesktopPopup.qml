import QtQuick
import QtQuick.Controls.Basic

/** A popup that a screen reader announces by `accessibleName` and `accessibleRole` when it opens. */
Popup {
    id: root
    property string accessibleName: ""
    property int accessibleRole: Accessible.Dialog

    // `Accessible` attaches to items only, and the item that draws a popup has no other name in QML.
    readonly property Item frame: root.contentItem ? root.contentItem.parent : null
    readonly property list<QtObject> naming: [
        Binding { target: root.frame ? root.frame.Accessible : null; property: "name"; value: root.accessibleName },
        Binding { target: root.frame ? root.frame.Accessible : null; property: "role"; value: root.accessibleRole }
    ]
}
