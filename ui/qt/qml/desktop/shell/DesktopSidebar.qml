import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * Web-like left navigation sidebar: logo, global search, media-type switcher, sectioned
 * navigation from the default web schemas, pinned footer links, and an optional collapsed state.
 */
Rectangle {
    id: root
    property var router: null
    property var controller: null
    property bool collapsed: false
    property bool isAdmin: false

    readonly property var model: sidebarModel
    readonly property var sections: sidebarModel.sectionsFor(root.router ? root.router.mediaMode : "music")
    readonly property string activeNavRoute: root.resolveActiveNavRoute()
    readonly property var footerItems: {
        const items = [
            { key: "partyRooms", label: "Party rooms", icon: "party", route: "/party/rooms" },
            { key: "settings", label: "Settings", icon: "settings", route: "/settings" },
            { key: "equalizer", label: "Equalizer", icon: "equalizer", route: "/equalizer" }
        ];
        if (root.isAdmin) items.push({ key: "admin", label: "Admin", icon: "admin", route: "/admin" });
        items.push({ key: "tvMode", label: "TV mode", icon: "tv", action: "switchMode" });
        return items;
    }

    property alias searchInput: searchInput
    property alias mediaRepeater: mediaRepeater
    property alias sectionsRepeater: sectionsRepeater
    property alias footerRepeater: footerRepeater
    property alias collapseButton: collapseButton
    property alias logo: logoItem
    property alias mediaSelector: mediaSelectorBox
    property alias footer: footerArea

    signal switchToTvRequested()

    implicitWidth: collapsed ? DesktopTheme.layout.sidebarCollapsedWidth : DesktopTheme.layout.sidebarWidth
    width: implicitWidth
    color: DesktopTheme.color.sidebar
    clip: true

    Rectangle {
        anchors.right: parent.right
        anchors.top: parent.top
        anchors.bottom: parent.bottom
        width: 1
        color: DesktopTheme.color.border
    }

    DesktopSidebarModel {
        id: sidebarModel
    }

    function routeMatches(route, path) {
        if (!route) return false;
        return path === route || path.indexOf(route + "/") === 0;
    }

    function resolveActiveNavRoute() {
        if (!root.router) return "";
        const path = root.router.path;
        let best = "";
        const list = root.sections;
        for (let s = 0; s < list.length; ++s) {
            const items = list[s].items || [];
            for (let i = 0; i < items.length; ++i) {
                const route = items[i].route;
                if (root.routeMatches(route, path) && route.length > best.length) best = route;
            }
        }
        return best;
    }

    function isRouteActive(route) {
        return route.length > 0 && route === root.activeNavRoute;
    }

    function toggleCollapsed() {
        root.collapsed = !root.collapsed;
    }

    function navigate(route) {
        if (root.router && typeof root.router.navigate === "function") root.router.navigate(route);
    }

    function activateMedia(media) {
        if (root.router && typeof root.router.switchMedia === "function") root.router.switchMedia(media);
    }

    function focusSearch() {
        if (root.collapsed) root.collapsed = false;
        Qt.callLater(function() { root.searchInput.focusInput(); });
    }

    Item {
        id: topContent
        anchors.left: parent.left
        anchors.right: parent.right
        anchors.top: parent.top
        height: topColumn.implicitHeight

        Column {
            id: topColumn
            width: parent.width
            spacing: 0

            Item {
                id: headerRow
                width: parent.width
                height: root.collapsed ? 84 : 48

                Item {
                    id: logoItem
                    objectName: "desktopLogo"
                    x: root.collapsed ? Math.round((headerRow.width - width) / 2) : 12
                    y: root.collapsed ? 12 : 10
                    width: root.collapsed ? 28 : logoRow.implicitWidth
                    height: 28

                    Row {
                        id: logoRow
                        spacing: 8
                        anchors.verticalCenter: parent.verticalCenter

                        Rectangle {
                            width: 28
                            height: 28
                            radius: 8
                            color: DesktopTheme.color.primary
                            DesktopText {
                                anchors.centerIn: parent
                                text: "B"
                                typeRole: DesktopTheme.text.subtitle
                                font.weight: 700
                                color: DesktopTheme.color.primaryForeground
                            }
                        }

                        DesktopText {
                            visible: !root.collapsed
                            anchors.verticalCenter: parent.verticalCenter
                            text: "Bånder"
                            typeRole: DesktopTheme.text.subtitle
                            font.weight: 600
                            color: DesktopTheme.color.sidebarForeground
                        }
                    }

                    MouseArea {
                        anchors.fill: parent
                        hoverEnabled: true
                        cursorShape: Qt.PointingHandCursor
                        onClicked: root.navigate("/music")
                    }
                }

                DesktopButton {
                    id: collapseButton
                    objectName: "desktopSidebarCollapse"
                    x: root.collapsed ? Math.round((headerRow.width - width) / 2) : headerRow.width - width - 8
                    y: root.collapsed ? 46 : 7
                    size: "iconSm"
                    iconOnly: true
                    iconName: root.collapsed ? "expand" : "collapse"
                    variant: "ghost"
                    onClicked: root.toggleCollapsed()
                    DesktopTooltip {
                        target: collapseButton
                        shown: collapseButton.hovered
                        text: root.collapsed ? "Expand navigation" : "Collapse navigation"
                    }
                }
            }

            Item {
                id: searchArea
                width: parent.width
                height: root.collapsed ? 38 : 50

                DesktopTextField {
                    id: searchInput
                    objectName: "desktopSearchInput"
                    visible: !root.collapsed
                    x: 10
                    y: 4
                    width: parent.width - 20
                    height: 34
                    placeholderText: "Search..."
                    onAccepted: {
                        if (root.router) root.navigate(root.router.searchPath(searchInput.text, root.router.mediaMode));
                        else root.navigate("/search");
                    }
                }

                DesktopIconButton {
                    objectName: "desktopSearchCollapsed"
                    visible: root.collapsed
                    anchors.horizontalCenter: parent.horizontalCenter
                    y: 2
                    size: "iconSm"
                    iconName: "search"
                    tooltip: "Search"
                    variant: "ghost"
                    onClicked: root.focusSearch()
                }
            }

            Item {
                id: mediaSelectorBox
                objectName: "desktopMediaSelector"
                width: parent.width
                height: root.collapsed ? (sidebarModel.mediaTypes.length * 28 + 8) : 48

                Rectangle {
                    anchors.left: parent.left
                    anchors.right: parent.right
                    anchors.top: parent.top
                    anchors.leftMargin: 8
                    anchors.rightMargin: 8
                    height: parent.height
                    radius: DesktopTheme.radius.lg
                    color: DesktopTheme.color.secondary
                    border.width: 1
                    border.color: DesktopTheme.color.border
                }

                Repeater {
                    id: mediaRepeater
                    model: sidebarModel.mediaTypes

                    delegate: DesktopIconButton {
                        readonly property string media: String(modelData)
                        readonly property string mediaLabel: sidebarModel.labelForMedia(media)
                        objectName: "desktopMedia" + media.charAt(0).toUpperCase() + media.slice(1)
                        x: root.collapsed ? Math.round((mediaSelectorBox.width - width) / 2) : 12 + index * 31
                        y: root.collapsed ? 4 + index * 28 : 10
                        width: root.collapsed ? 24 : 28
                        height: root.collapsed ? 24 : 28
                        size: root.collapsed ? "iconXs" : "iconSm"
                        iconOnly: true
                        iconName: sidebarModel.iconForMedia(media)
                        tooltip: mediaLabel
                        accessibleName: mediaLabel
                        variant: root.router && root.router.mediaMode === media ? "secondary" : "ghost"
                        onClicked: root.activateMedia(media)
                    }
                }
            }
        }
    }

    DesktopScrollArea {
        id: navScroll
        objectName: "desktopSidebarNav"
        anchors.left: parent.left
        anchors.right: parent.right
        anchors.top: topContent.bottom
        anchors.bottom: footerArea.top
        contentWidth: availableWidth

        Column {
            id: navColumn
            width: navScroll.availableWidth
            spacing: 4

            Item { width: 1; height: 2 }

            Repeater {
                id: sectionsRepeater
                model: root.sections

                delegate: Column {
                    width: parent.width
                    spacing: 2

                    DesktopText {
                        visible: !root.collapsed && String(modelData.label || "").length > 0
                        x: 12
                        width: Math.max(0, parent.width - 24)
                        height: 24
                        text: String(modelData.label || "").toUpperCase()
                        typeRole: DesktopTheme.text.label
                        color: DesktopTheme.color.mutedForeground
                        elide: Text.ElideNone
                    }

                    Repeater {
                        model: modelData.items || []

                        delegate: DesktopButton {
                            id: navItem
                            readonly property var entry: modelData
                            objectName: "desktopNavItem-" + entry.route
                            x: root.collapsed ? 4 : 8
                            width: parent.width - (root.collapsed ? 8 : 16)
                            height: 32
                            size: "sm"
                            variant: root.activeNavRoute === entry.route ? "secondary" : "ghost"
                            iconName: entry.icon || "disc"
                            text: root.collapsed ? "" : String(entry.label || "")
                            iconOnly: root.collapsed
                            alignment: Text.AlignLeft
                            horizontalPaddingOverride: root.collapsed ? -1 : 8
                            onClicked: root.navigate(entry.route)

                            DesktopTooltip {
                                target: navItem
                                shown: root.collapsed && navItem.hovered
                                text: String(entry.label || "")
                            }
                        }
                    }
                }
            }

            Item { width: 1; height: 12 }
        }
    }

    Rectangle {
        id: footerArea
        objectName: "desktopSidebarFooter"
        anchors.left: parent.left
        anchors.right: parent.right
        anchors.bottom: parent.bottom
        height: footerColumn.implicitHeight + 16
        color: "transparent"

        Rectangle {
            anchors.left: parent.left
            anchors.right: parent.right
            anchors.top: parent.top
            height: 1
            color: DesktopTheme.color.border
        }

        Column {
            id: footerColumn
            x: 8
            y: 8
            width: parent.width - 16
            spacing: 2

            Repeater {
                id: footerRepeater
                model: root.footerItems

                delegate: DesktopButton {
                    id: footerButton
                    readonly property var entry: modelData
                    objectName: "desktopFooter-" + entry.key
                    width: parent.width
                    height: 28
                    size: "sm"
                    variant: "ghost"
                    iconName: entry.icon
                    text: root.collapsed ? "" : String(entry.label)
                    iconOnly: root.collapsed
                    alignment: Text.AlignLeft
                    horizontalPaddingOverride: root.collapsed ? -1 : 8
                    onClicked: {
                        if (entry.action === "switchMode") root.switchToTvRequested();
                        else root.navigate(entry.route);
                    }

                    DesktopTooltip {
                        target: footerButton
                        shown: root.collapsed && footerButton.hovered
                        text: String(entry.label)
                    }
                }
            }
        }
    }
}
