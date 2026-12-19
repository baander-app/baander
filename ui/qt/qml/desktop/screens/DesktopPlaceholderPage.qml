import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * Foundation placeholder for a web-parity desktop route. Each route screen file inherits this
 * page for now; feature workers replace the file with the real screen while keeping the
 * `controller`, `params` and `route` properties and the optional `focusInitial()` function.
 */
FocusScope {
    id: root
    property var controller: null
    property var router: null
    property var params: ({})
    property string route: ""
    property string routeName: ""
    property string title: "Page"
    property string subtitle: ""
    property string iconName: "browse"
    property string badgeText: "Desktop foundation placeholder"
    property alias headingText: headingLabel
    property alias routeText: routeLabel
    property alias paramsText: paramsLabel
    property alias bodyText: bodyLabel
    property alias actionButton: actionButton

    signal actionRequested()

    focus: false
    activeFocusOnTab: true
    anchors.fill: parent

    function param(name) {
        if (!root.params || root.params[name] === undefined) return "";
        return String(root.params[name]);
    }

    function focusInitial() {
        root.forceActiveFocus();
    }

    Rectangle {
        anchors.fill: parent
        color: DesktopTheme.color.background
    }

    DesktopScrollArea {
        anchors.fill: parent

        Column {
            x: 28
            y: 24
            width: Math.max(0, parent.width - 56)
            spacing: 16

            Row {
                width: parent.width
                spacing: 14

                Rectangle {
                    width: 48
                    height: 48
                    radius: DesktopTheme.radius.lg
                    color: DesktopTheme.color.secondary
                    border.color: DesktopTheme.color.border
                    border.width: 1
                    DesktopIcon {
                        anchors.centerIn: parent
                        name: root.iconName
                        size: 22
                        color: DesktopTheme.color.foreground
                    }
                }

                Column {
                    width: Math.max(0, parent.width - 62)
                    anchors.verticalCenter: parent.verticalCenter
                    spacing: 4

                    DesktopText {
                        id: headingLabel
                        objectName: "placeholderHeading"
                        width: parent.width
                        text: root.title
                        typeRole: DesktopTheme.text.title
                        color: DesktopTheme.color.foreground
                        elide: Text.ElideRight
                    }

                    DesktopText {
                        width: parent.width
                        visible: root.subtitle.length > 0
                        text: root.subtitle
                        typeRole: DesktopTheme.text.bodySm
                        color: DesktopTheme.color.mutedForeground
                        wrapMode: Text.WordWrap
                        elide: Text.ElideNone
                    }
                }
            }

            Row {
                spacing: 6
                DesktopBadge { text: root.badgeText; variant: "default" }
                DesktopBadge { visible: root.route.length > 0; text: root.route; variant: "outline" }
            }

            Rectangle {
                width: parent.width
                height: 1
                color: DesktopTheme.color.border
            }

            DesktopCard {
                width: parent.width
                title: "Route foundation is wired"

                Column {
                    width: parent.width
                    spacing: 8

                    DesktopText {
                        id: bodyLabel
                        objectName: "placeholderBody"
                        width: parent.width
                        text: "This page is a placeholder in the desktop shell. The route resolver, sidebar, context panel, now-playing bar and shared AppController are already connected; the full web-parity screen replaces this file next."
                        typeRole: DesktopTheme.text.bodySm
                        color: DesktopTheme.color.cardForeground
                        wrapMode: Text.WordWrap
                        elide: Text.ElideNone
                    }

                    DesktopText {
                        id: routeLabel
                        objectName: "placeholderRoute"
                        width: parent.width
                        text: root.route.length > 0 ? "Route: " + root.route : ""
                        typeRole: DesktopTheme.text.caption
                        color: DesktopTheme.color.mutedForeground
                        elide: Text.ElideMiddle
                    }

                    DesktopText {
                        id: paramsLabel
                        objectName: "placeholderParams"
                        width: parent.width
                        visible: root.params && Object.keys(root.params).length > 0
                        text: visible ? "Parameters: " + JSON.stringify(root.params) : ""
                        typeRole: DesktopTheme.text.caption
                        color: DesktopTheme.color.mutedForeground
                        wrapMode: Text.WordWrap
                        elide: Text.ElideNone
                    }
                }
            }

            DesktopButton {
                id: actionButton
                objectName: "placeholderAction"
                text: "Go to Music home"
                variant: "secondary"
                size: "sm"
                onClicked: {
                    if (root.router && typeof root.router.navigate === "function") root.router.navigate("/music");
                    else root.actionRequested();
                }
            }

            Item { width: 1; height: 24 }
        }
    }

    Rectangle {
        anchors.fill: parent
        anchors.margins: 8
        color: "transparent"
        border.width: DesktopTheme.focus.ringWidth
        border.color: DesktopTheme.focus.ringColor
        radius: DesktopTheme.radius.md
        visible: root.activeFocus
        z: 1000
    }
}
