import QtQuick
import Baander.Desktop.Components
import QtQuick.Layouts
import Baander.DesktopTheme

/**
 * Shared desktop authentication card: brand, title, subtitle and a 460 px form card that
 * scrolls when the window is short. Screens assign their form to `contentItem`. `focusInitial()` focuses the first
 * empty field, or the main button when there is none; a page that asks for a decision names its `safeAnswer` instead.
 */
Item {
    id: root
    property string heading: "Bånder"
    property string title: ""
    property string subtitle: ""
    property Item contentItem: null
    /**
     * Names the form in sight on a page that shows several. The next one takes the focus when the one that had it goes.
     * Empty while the page only waits: the focus stays, so that a second Return follows no link.
     */
    property string step: "form"
    /** The button with the focus while a decision is asked for, so that a second Return does not grant what nobody read. */
    property Item safeAnswer: null

    onStepChanged: Qt.callLater(root.followStep)
    Keys.onPressed: event => event.accepted = DesktopKeys.scrolls(event, root)

    function followStep() {
        const focused = root.Window.activeFocusItem;
        if (!focused || !focused.visible || !DesktopKeys.holds(root.contentItem, focused)) root.focusInitial();
    }

    function focusInitial() {
        if (root.step.length === 0) return;
        const control = root.safeAnswer && root.safeAnswer.visible && root.safeAnswer.enabled ? root.safeAnswer
            : root.firstControl(root.contentItem, item => item instanceof DesktopTextField && item.text.length === 0)
            || root.firstControl(root.contentItem, item => item instanceof AuthButton && item.primary)
            || root.firstControl(root.contentItem, item => item.activeFocusOnTab);
        if (control) control.forceActiveFocus();
    }

    /** The first item in and below `item` that is in sight, enabled and `wanted`. */
    function firstControl(item, wanted) {
        if (!item || !item.visible || !item.enabled) return null;
        if (wanted(item)) return item;
        for (const child of item.children) {
            const found = root.firstControl(child, wanted);
            if (found) return found;
        }
        return null;
    }

    Rectangle {
        anchors.fill: parent
        color: DesktopTheme.color.background
    }

    Flickable {
        id: flick
        anchors.fill: parent
        contentWidth: width
        contentHeight: Math.max(height, card.height + 64)
        clip: true

        FocusReveal {
            view: flick
            margin: 24
        }

        Rectangle {
            id: card
            width: Math.min(flick.width - 48, 460)
            height: Math.max(120, column.implicitHeight + 48)
            x: (flick.width - width) / 2
            y: Math.max(24, (flick.height - height) / 2)
            color: DesktopTheme.color.card
            radius: DesktopTheme.radius.xl
            border.color: DesktopTheme.color.border
            border.width: 1

            Column {
                id: column
                anchors.left: parent.left
                anchors.right: parent.right
                anchors.top: parent.top
                anchors.margins: 24
                spacing: 12

                DesktopText {
                    width: parent.width
                    text: root.heading
                    typeRole: DesktopTheme.text.body
                    fontWeight: DesktopTheme.font.weightSemiBold
                    color: DesktopTheme.color.accentText
                    horizontalAlignment: Text.AlignHCenter
                }

                DesktopText {
                    width: parent.width
                    visible: root.title.length > 0
                    text: root.title
                    heading: true
                    typeRole: DesktopTheme.text.title
                    color: DesktopTheme.color.foreground
                    horizontalAlignment: Text.AlignHCenter
                    wrapMode: Text.WordWrap
                    elide: Text.ElideNone
                }

                DesktopText {
                    width: parent.width
                    visible: root.subtitle.length > 0
                    text: root.subtitle
                    typeRole: DesktopTheme.text.bodySm
                    color: DesktopTheme.color.mutedForeground
                    horizontalAlignment: Text.AlignHCenter
                    wrapMode: Text.WordWrap
                    elide: Text.ElideNone
                }

                Item {
                    id: slotHost
                    width: parent.width
                    height: root.contentItem ? root.contentItem.implicitHeight : 0

                    onWidthChanged: if (root.contentItem) root.contentItem.width = width

                    function adopt() {
                        if (!root.contentItem) return;
                        root.contentItem.parent = slotHost;
                        root.contentItem.width = Qt.binding(function() { return slotHost.width; });
                    }
                }
            }
        }
    }

    onContentItemChanged: {
        if (contentItem) {
            contentItem.parent = slotHost;
            contentItem.width = Qt.binding(function() { return slotHost.width; });
        }
    }
    Component.onCompleted: {
        if (contentItem) {
            contentItem.parent = slotHost;
            contentItem.width = Qt.binding(function() { return slotHost.width; });
        }
    }
}
