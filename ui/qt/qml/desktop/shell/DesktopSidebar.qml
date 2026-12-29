import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * Web-like left navigation sidebar: logo, global search, media-type switcher, navigation from the
 * default or saved sidebar per media type, the items played last, and a footer with the pinned links
 * and the notifications bell. Collapsed, it is a rail that shows every entry as an icon.
 */
Rectangle {
    id: root
    Accessible.role: Accessible.Pane
    Accessible.name: "Navigation"

    property var router: null
    property var controller: null
    property var client: typeof desktopClient !== "undefined" ? desktopClient : null
    property var notificationCenter: null
    property bool collapsed: false
    property bool isAdmin: false
    property bool isSuperAdmin: false
    property bool isGuest: false
    property bool ready: false
    property string lastPath: ""
    /** Why the sections of this media type are the default ones, or empty. */
    readonly property string configError: sidebarModel.errorMessage
    readonly property bool configUnavailable: sidebarModel.refused

    readonly property bool adminMode: {
        const path = root.router ? String(root.router.path || "") : "";
        return path === "/admin" || path.indexOf("/admin/") === 0;
    }
    readonly property var adminSectionItems: {
        const items = [
            { id: "admin-overview", type: "page_link", label: "Overview", icon: "home", config: { route: "/admin" } },
            { id: "admin-library", type: "page_link", label: "Library", icon: "albums", config: { route: "/admin/library" } },
            { id: "admin-security", type: "page_link", label: "Security", icon: "shield", config: { route: "/admin/security" } },
            { id: "admin-media", type: "page_link", label: "Media", icon: "movies", config: { route: "/admin/media" } },
            { id: "admin-radio", type: "page_link", label: "Radio", icon: "radio", config: { route: "/admin/radio" } },
            { id: "admin-analytics", type: "page_link", label: "Analytics", icon: "trending-up", config: { route: "/admin/analytics" } }
        ];
        if (root.isSuperAdmin) {
            items.push({ id: "admin-parties", type: "page_link", label: "Parties", icon: "party", config: { route: "/admin/parties" } });
            items.push({ id: "admin-logs", type: "page_link", label: "Logs", icon: "terminal", config: { route: "/admin/logs" } });
            items.push({ id: "admin-spans", type: "page_link", label: "Spans", icon: "activity", config: { route: "/admin/spans" } });
            items.push({ id: "admin-settings", type: "page_link", label: "Settings", icon: "settings", config: { route: "/admin/settings" } });
        }
        return items;
    }
    readonly property var adminSections: [
        { id: "admin-navigation", label: "", type: "navigation", items: root.adminSectionItems }
    ]
    readonly property var model: sidebarModel
    readonly property var sections: {
        if (root.adminMode) return root.adminSections;
        return sidebarModel.sectionsFor(sidebarModel.mediaMode)
    }
    readonly property var activeNavEntry: root.resolveActiveNavEntry()
    readonly property string activeNavRoute: root.activeNavEntry.route
    readonly property int unreadCount: root.notificationCenter ? root.notificationCenter.badgeCount : 0
    readonly property string bellLabel: root.unreadCount === 0 ? "Notifications"
        : root.unreadCount === 1 ? "1 unread notification" : root.unreadCount + " unread notifications"
    readonly property var footerLinks: root.adminMode
        ? [{ key: "backToApp", label: "Back to app", icon: "chevron-left", route: root.router.routeForMedia(root.router.mediaMode) }]
        : sidebarModel.pinnedLinks(root.isAdmin)

    /** What the header, the search button and the navigation of the rail share. */
    readonly property real railRoom: root.height - footerArea.height - (root.adminMode ? 0 : mediaSelectorBox.height)
    /** The rail of a low window has no logo, once the navigation would have less room than six entries need. */
    readonly property bool low: root.collapsed && root.railRoom - 82 - (root.adminMode ? 0 : 38) < 6 * 36
    /** In the lowest windows it has no search button either, which the open sidebar and a key have too. */
    readonly property bool lowest: root.low && !root.adminMode && root.railRoom - 48 - 38 < 2 * 36
    /** The upper edge of the bell, over which its panel opens. */
    readonly property real bellTop: footerArea.y + footerRow.y + notificationsButton.y

    property alias searchInput: searchInput
    property alias searchArea: searchArea
    property alias brandText: brandText
    property alias mediaRepeater: mediaRepeater
    property alias sectionsRepeater: sectionsRepeater
    property alias footerRepeater: footerRepeater
    property alias collapseButton: collapseButton
    property alias notificationsButton: notificationsButton
    property alias unreadBadge: unreadBadge
    property alias unreadDot: unreadDot
    property alias logo: logoItem
    property alias mediaSelector: mediaSelectorBox
    property alias footer: footerArea
    readonly property alias footerRow: footerRow
    readonly property alias navScroll: navScroll

    signal notificationsRequested()
    signal panelActionRequested(string tab)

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

    /** A place to go, with the fill while the window shows it. The rail has its icon alone. */
    component Entry: DesktopButton {
        id: entryItem
        property bool current: false
        property bool rail: false
        /** What scrolls it, if anything does. */
        property Flickable list: null

        size: "sm"
        variant: "ghost"
        alignment: Text.AlignLeft
        iconOnly: entryItem.rail
        checked: entryItem.current
        typeRoleOverride: DesktopTheme.text.body
        fontWeightOverride: entryItem.current ? DesktopTheme.font.weightSemiBold : DesktopTheme.font.weightRegular
        foregroundOverride: entryItem.current ? null
            : (entryItem.hovered ? DesktopTheme.color.foreground : DesktopTheme.color.mutedForeground)
        horizontalPaddingOverride: entryItem.rail ? -1 : 10

        Accessible.role: Accessible.Link
        // Qt has no state for the current page.
        Accessible.description: entryItem.current ? "Current page" : ""
        Accessible.selectable: true
        Accessible.selected: entryItem.current

        DesktopTooltip {
            target: entryItem
            beside: true
            list: entryItem.list
            shown: entryItem.rail && (entryItem.hovered || DesktopKeys.showsFocus(entryItem))
            text: entryItem.text
        }
    }

    DesktopSidebarModel {
        id: sidebarModel
        client: root.client
        isGuest: root.isGuest
        mediaMode: root.router && root.router.mediaMode ? root.router.mediaMode : "music"
    }

    function routeMatches(route, path) {
        if (!route) return false;
        return path === route || path.indexOf(route + "/") === 0;
    }

    /**
     * The one entry that stands for the page shown: `route`, and `place` as the numbers of its section and of itself.
     * It has the longest route at or above that page. Of entries with the same route it is the last, because the quick
     * links come before the library that they shorten the way to.
     */
    function resolveActiveNavEntry() {
        let best = { route: "", place: "" };
        if (!root.router) return best;
        const path = root.router.path;
        const list = root.sections;
        for (let s = 0; s < list.length; ++s) {
            const items = list[s].items || [];
            for (let i = 0; i < items.length; ++i) {
                const route = sidebarModel.routeForItem(items[i]);
                const library = items[i].config && items[i].config.library;
                const matches = library ? path === "/tv/shows" && root.router.query.library === library : root.routeMatches(route, path);
                if (matches && route.length >= best.route.length) best = { route: route, place: s + "/" + i };
            }
        }
        return best;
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

    function resetNavScroll() {
        if (navScroll && navScroll.flickableItem) navScroll.flickableItem.contentY = 0;
    }

    /** Drops what the sidebar read for the previous account and reads it for the one signed in. */
    function restart() {
        sidebarModel.restart()
        recentItems.restart()
    }

    Connections {
        target: root.router
        enabled: root.router !== null
        ignoreUnknownSignals: true
        function onMediaModeChanged() {
            root.resetNavScroll()
            sidebarModel.load(root.router.mediaMode)
        }
        function onRouteChanged() {
            if (!root.router) return
            const path = root.router.path
            if (root.lastPath.indexOf("/settings") === 0 && path.indexOf("/settings") !== 0) {
                sidebarModel.reload()
            }
            root.lastPath = path
        }
    }

    Component.onCompleted: {
        root.lastPath = root.router ? root.router.path : ""
        if (root.router) sidebarModel.load(sidebarModel.mediaMode)
    }
    onAdminModeChanged: root.resetNavScroll()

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
                /** The button of the rail moves up into the place of the logo. */
                readonly property int raised: root.low ? 34 : 0
                height: root.collapsed ? 82 - raised : 48

                Item {
                    id: logoItem
                    objectName: "desktopLogo"
                    visible: !root.low
                    x: root.collapsed ? Math.round((headerRow.width - width) / 2) : 12
                    y: root.collapsed ? 12 : 10
                    width: root.collapsed ? 28 : logoRow.implicitWidth
                    height: 28

                    Row {
                        id: logoRow
                        spacing: 8
                        anchors.verticalCenter: parent.verticalCenter

                        Image {
                            width: 28
                            height: 28
                            sourceSize: Qt.size(56, 56)
                            source: "qrc:/qt/qml/Baander/Desktop/Components/logo.svg"
                            fillMode: Image.PreserveAspectFit
                            smooth: true
                            mipmap: true
                        }

                        DesktopText {
                            id: brandText
                            visible: !root.collapsed
                            anchors.verticalCenter: parent.verticalCenter
                            text: root.adminMode ? "Admin" : "Bånder"
                            typeRole: DesktopTheme.text.subtitle
                            fontWeight: 600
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

                DesktopIconButton {
                    id: collapseButton
                    objectName: "desktopSidebarCollapse"
                    x: root.collapsed ? Math.round((headerRow.width - width) / 2) : headerRow.width - width - 8
                    y: root.collapsed ? 46 - headerRow.raised : 10
                    size: "iconSm"
                    iconName: root.collapsed ? "expand" : "collapse"
                    tooltip: root.collapsed ? "Expand navigation" : "Collapse navigation"
                    inRail: root.collapsed
                    variant: "ghost"
                    onClicked: root.toggleCollapsed()
                }
            }

            Item {
                id: searchArea
                visible: !root.adminMode && !root.lowest
                width: parent.width
                height: root.collapsed ? 38 : 18 + DesktopTheme.scaled(32)

                DesktopTextField {
                    id: searchInput
                    objectName: "desktopSearchInput"
                    visible: !root.collapsed
                    x: 10
                    y: 6
                    width: parent.width - 20
                    height: DesktopTheme.scaled(32)
                    leadingIconName: "search"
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
                    inRail: true
                    variant: "ghost"
                    onClicked: root.focusSearch()
                }
            }

            Item {
                id: mediaSelectorBox
                objectName: "desktopMediaSelector"
                visible: !root.adminMode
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

                ArrowGroup {}

                Repeater {
                    id: mediaRepeater
                    model: sidebarModel.mediaTypes

                    delegate: DesktopIconButton {
                        id: mediaItem
                        readonly property real slot: (mediaSelectorBox.width - 16) / mediaRepeater.count
                        readonly property string media: String(modelData)
                        readonly property string mediaLabel: sidebarModel.labelForMedia(media)
                        objectName: "desktopMedia" + media.charAt(0).toUpperCase() + media.slice(1)
                        x: root.collapsed ? Math.round((mediaSelectorBox.width - width) / 2)
                            : Math.round(8 + index * slot + 4)
                        y: root.collapsed ? 4 + index * 28 : 10
                        width: root.collapsed ? 24 : Math.round(slot - 8)
                        height: root.collapsed ? 24 : 28
                        size: root.collapsed ? "iconXs" : "iconSm"
                        iconOnly: true
                        iconName: sidebarModel.iconForMedia(media)
                        tooltip: mediaLabel
                        accessibleName: mediaLabel
                        inRail: root.collapsed
                        variant: "ghost"
                        twoState: true
                        checked: root.router ? root.router.mediaMode === media : false
                        foregroundOverride: mediaItem.checked ? null
                            : (mediaItem.hovered ? DesktopTheme.color.foreground : DesktopTheme.color.mutedForeground)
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

            Item {
                id: configNotice
                objectName: "sidebarConfigError"
                visible: !root.adminMode && root.configError.length > 0
                width: parent.width
                height: root.collapsed ? 28 : noticeColumn.implicitHeight + 8

                DesktopIconButton {
                    visible: root.collapsed
                    anchors.horizontalCenter: parent.horizontalCenter
                    iconName: "warning"
                    tooltip: root.configError
                    inRail: true
                    size: "iconSm"
                    variant: "ghost"
                    onClicked: sidebarModel.reload()
                }

                DesktopIcon {
                    visible: !root.collapsed
                    x: 12
                    y: 3
                    name: "warning"
                    size: 14
                    tone: "warning"
                }

                Column {
                    id: noticeColumn
                    visible: !root.collapsed
                    x: 34
                    width: parent.width - 46
                    spacing: 4

                    DesktopText {
                        objectName: "sidebarConfigErrorText"
                        width: parent.width
                        text: root.configError
                        typeRole: DesktopTheme.text.caption
                        color: DesktopTheme.color.mutedForeground
                        wrapMode: Text.Wrap
                        elide: Text.ElideNone
                    }

                    DesktopButton {
                        objectName: "sidebarConfigRetry"
                        visible: !root.configUnavailable
                        text: "Try again"
                        size: "sm"
                        variant: "outline"
                        typeRoleOverride: DesktopTheme.text.caption
                        onClicked: sidebarModel.reload()
                    }
                }
            }

            ArrowGroup {}

            Repeater {
                id: sectionsRepeater
                model: root.sections

                delegate: Column {
                    readonly property var section: modelData
                    readonly property int sectionIndex: index
                    readonly property var sectionItems: section.items || []
                    property alias itemsRepeater: itemsRepeater
                    visible: sectionItems.length > 0
                    // Without a parent on its way out, when other sections replace it.
                    width: parent ? parent.width : 0
                    spacing: 2

                    Item {
                        visible: !root.collapsed && String(section.label || "").length > 0
                        width: parent.width
                        height: DesktopTheme.scaled(24)

                        DesktopText {
                            x: 12
                            width: Math.max(0, parent.width - 24)
                            anchors.verticalCenter: parent.verticalCenter
                            text: String(section.label || "").toUpperCase()
                            typeRole: DesktopTheme.text.label
                            color: DesktopTheme.color.mutedForeground
                            elide: Text.ElideRight
                        }
                    }

                    Repeater {
                        id: itemsRepeater
                        model: sectionItems

                        delegate: Entry {
                            readonly property var entry: modelData
                            readonly property string entryRoute: sidebarModel.routeForItem(entry)
                            readonly property string entryLabel: String(entry.label || "")
                            readonly property string entryIcon: sidebarModel.displayIcon(entry.icon)
                            readonly property string entryId: entry.id !== undefined ? String(entry.id) : entryRoute
                            readonly property bool opensPanel: entry.type === "panel_action"
                            objectName: "desktopNavItem-" + (entryRoute.length > 0 ? entryRoute : entryId)
                            x: root.collapsed ? 4 : 8
                            width: parent.width - 2 * x
                            height: root.collapsed ? 32 : DesktopTheme.scaled(34)
                            rail: root.collapsed
                            list: navScroll.flickableItem
                            current: root.activeNavEntry.place === sectionIndex + "/" + index
                            iconName: entryIcon
                            text: entryLabel
                            enabled: !opensPanel || (entry.config && entry.config.tab !== undefined)
                            Accessible.role: opensPanel ? Accessible.Button : Accessible.Link
                            Accessible.selectable: !opensPanel
                            onClicked: {
                                if (opensPanel) {
                                    const tab = entry.config && entry.config.tab !== undefined ? String(entry.config.tab) : ""
                                    if (tab.length > 0) root.panelActionRequested(tab)
                                    return
                                }
                                if (entryRoute.length > 0) root.navigate(entryRoute)
                            }
                        }
                    }
                }
            }

            DesktopRecentItems {
                id: recentItems
                width: parent.width
                // Nothing is played in Reading.
                visible: !root.adminMode && !root.collapsed && media !== "ebooks"
                client: root.client
                media: root.router ? root.router.mediaMode : "music"
                onOpenRequested: path => root.navigate(path)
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
        height: footerRow.height + 16
        color: "transparent"

        Rectangle {
            anchors.left: parent.left
            anchors.right: parent.right
            anchors.top: parent.top
            height: 1
            color: DesktopTheme.color.border
        }

        Item {
            id: footerRow
            x: root.collapsed ? 4 : 8
            y: 8
            width: parent.width - 2 * x
            height: root.collapsed ? footerGrid.height + 1 + notificationsButton.height : DesktopTheme.scaled(34)

            ArrowGroup {}

            Grid {
                id: footerGrid
                columns: root.collapsed ? 1 : Math.max(1, root.footerLinks.length)
                spacing: root.collapsed ? 1 : 2

                Repeater {
                    id: footerRepeater
                    model: root.footerLinks

                    delegate: Entry {
                        readonly property var entry: modelData
                        objectName: "desktopFooter-" + entry.key
                        horizontalPaddingOverride: root.collapsed ? -1 : 8
                        // As wide as the current entry is, so that nothing beside it moves.
                        width: root.collapsed ? footerRow.width : Math.ceil(currentLabel.implicitWidth) + 2 * horizontalPadding
                        height: root.collapsed ? 28 : footerRow.height
                        rail: root.collapsed
                        current: root.router !== null && root.routeMatches(entry.route, root.router.path)
                        iconName: root.collapsed ? entry.icon : ""
                        text: entry.label
                        onClicked: root.navigate(entry.route)

                        DesktopText {
                            id: currentLabel
                            visible: false
                            text: parent.text
                            typeRole: parent.typeRole
                            fontWeight: DesktopTheme.font.weightSemiBold
                        }
                    }
                }
            }

            DesktopButton {
                id: notificationsButton
                objectName: "desktopNotificationsButton"
                /** The number has room beside the bell, which stays in its place when it comes. */
                readonly property bool counts: !root.collapsed && root.unreadCount > 0
                    && footerGrid.width + 28 + unreadBadge.width + 8 <= footerRow.width
                x: footerRow.width - width
                y: root.collapsed ? footerGrid.height + 1 : (footerRow.height - height) / 2
                width: root.collapsed ? footerRow.width : 28 + (counts ? unreadBadge.width + 6 : 0)
                height: 28
                size: "iconSm"
                iconName: "bell"
                alignment: root.collapsed ? Text.AlignHCenter : Text.AlignLeft
                horizontalPaddingOverride: root.collapsed ? -1 : width - 22
                variant: "ghost"
                foregroundOverride: hovered || root.unreadCount > 0 ? DesktopTheme.color.foreground : DesktopTheme.color.mutedForeground
                Accessible.name: root.bellLabel
                onClicked: root.notificationsRequested()

                Rectangle {
                    id: unreadBadge
                    objectName: "desktopNotificationsBadge"
                    visible: notificationsButton.counts
                    x: 6
                    anchors.verticalCenter: parent.verticalCenter
                    width: Math.max(height, badgeText.implicitWidth + 6)
                    height: Math.max(16, badgeText.implicitHeight)
                    radius: height / 2
                    color: DesktopTheme.color.destructive

                    DesktopText {
                        id: badgeText
                        objectName: "desktopNotificationsCount"
                        anchors.centerIn: parent
                        text: root.unreadCount > 99 ? "99+" : String(root.unreadCount)
                        Accessible.ignored: true
                        typeRole: DesktopTheme.text.caption
                        fontWeight: 600
                        color: DesktopTheme.color.destructiveForeground
                    }
                }

                Rectangle {
                    id: unreadDot
                    objectName: "desktopNotificationsDot"
                    visible: root.unreadCount > 0 && !notificationsButton.counts
                    x: root.collapsed ? parent.width / 2 + 8 : parent.width - 6
                    y: 4
                    width: 6
                    height: 6
                    radius: 3
                    color: DesktopTheme.color.destructive
                }

                DesktopTooltip {
                    target: notificationsButton
                    beside: root.collapsed
                    // The panel opens over the place of the label.
                    shown: !(root.notificationCenter && root.notificationCenter.panelOpen)
                        && (notificationsButton.hovered || DesktopKeys.showsFocus(notificationsButton))
                    text: root.bellLabel
                }
            }
        }
    }
}
