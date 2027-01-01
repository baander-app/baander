import QtQuick

/** Has a screen reader speak `text` when it appears or changes while `item` is in sight. */
QtObject {
    id: root
    required property Item item
    required property string text
    /** Whether it interrupts what is being read. */
    property bool urgent: true
    /** Each change has the text spoken once more, also when that stays the same. */
    property int count: 0
    readonly property string heard: root.item !== null && root.item.visible ? root.text : ""

    // The text, the count and the visibility usually change together.
    onHeardChanged: Qt.callLater(root.speak)
    onCountChanged: Qt.callLater(root.speak)
    Component.onCompleted: Qt.callLater(root.speak)

    function speak() {
        if (root.heard.length > 0) root.item.Accessible.announce(root.heard, root.urgent ? Accessible.Assertive : Accessible.Polite);
    }
}
