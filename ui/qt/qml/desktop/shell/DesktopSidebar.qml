import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * Web-like left navigation sidebar: logo, notifications bell, global search, media-type
 * switcher, navigation from the default or saved web sidebar schemas per media type, the items
 * played last, pinned footer links, and an optional collapsed state.
 */
Rectangle {
    id: root
    property var router: null
    property var controller: null
    property var client: typeof desktopClient !== "undefined" ? desktopClient : null
    property var api: typeof desktopApi !== "undefined" ? desktopApi : null
    property var notificationCenter: null
    property bool collapsed: false
    property bool isAdmin: false
    property bool isSuperAdmin: false
    property bool ready: false
    property bool loadingConfig: false
    property bool configUnavailable: false
    property string configError: ""
    property string lastPath: ""
    property var fetchedMedia: ({})
    property var fetchingMedia: ({})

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
        sidebarModel.revision
        return sidebarModel.sectionsFor(root.router ? root.router.mediaMode : "music")
    }
    readonly property string activeNavRoute: root.resolveActiveNavRoute()
    readonly property int unreadCount: root.notificationCenter ? root.notificationCenter.badgeCount : 0
    readonly property var footerItems: {
        if (root.adminMode) {
            return [{ key: "backToApp", label: "Back to app", icon: "chevron-left", showIcon: true, action: "backToApp" }];
        }
        const items = [
            { key: "partyRooms", label: "Party rooms", icon: "party", route: "/party/rooms" },
            { key: "downloads", label: "Downloads", icon: "download", route: "/downloads" },
            { key: "settings", label: "Settings", icon: "settings", route: "/settings" },
            { key: "equalizer", label: "Equalizer", icon: "equalizer", route: "/equalizer" }
        ];
        if (root.isAdmin) items.push({ key: "admin", label: "Admin", icon: "admin", route: "/admin" });
        items.push({ key: "tvMode", label: "TV mode", icon: "tv", action: "switchMode" });
        return items;
    }

    property alias searchInput: searchInput
    property alias searchArea: searchArea
    property alias brandText: brandText
    property alias mediaRepeater: mediaRepeater
    property alias sectionsRepeater: sectionsRepeater
    property alias footerRepeater: footerRepeater
    property alias collapseButton: collapseButton
    property alias notificationsButton: notificationsButton
    property alias notificationsBell: notificationsButton
    property alias unreadBadge: unreadBadge
    property alias logo: logoItem
    property alias mediaSelector: mediaSelectorBox
    property alias footer: footerArea
    readonly property alias footerFlow: footerFlow
    readonly property alias navScroll: navScroll

    signal switchToTvRequested()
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
                const route = sidebarModel.routeForItem(items[i]);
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

    function resetNavScroll() {
        if (navScroll && navScroll.flickableItem) navScroll.flickableItem.contentY = 0;
    }

    function applyConfigResponse(media, response) {
        root.loadingConfig = false
        const pending = {}
        for (const key in root.fetchingMedia) {
            if (key !== String(media)) pending[key] = root.fetchingMedia[key]
        }
        root.fetchingMedia = pending
        // The request belongs to an account that has signed out since.
        if (response && response.errorCode === "session_changed") return
        if (!response || !response.ok) {
            const status = response ? Number(response.status || 0) : 0
            if (status === 403 || status === 404) {
                root.configUnavailable = true
                root.configError = "Sidebar access unavailable"
            } else {
                root.configError = response && response.error && String(response.error).length > 0
                    ? String(response.error) : "Unable to load sidebar configuration."
            }
            sidebarModel.resetSchema(media)
            return
        }
        const schema = response.data && response.data.data ? response.data.data : response.data
        const sections = schema && Array.isArray(schema.sections) ? schema.sections : []
        if (sections.length > 0) sidebarModel.applySchema(media, schema)
        else sidebarModel.resetSchema(media)
        root.configError = ""
        root.configUnavailable = false
        const fetched = {}
        for (const key in root.fetchedMedia) fetched[key] = root.fetchedMedia[key]
        fetched[String(media)] = true
        root.fetchedMedia = fetched
    }

    function loadConfig(media, force) {
        const target = media ? String(media) : (root.router ? root.router.mediaMode : "music")
        if (!root.api || typeof root.api.get !== "function") return
        if (!force && (root.fetchedMedia[target] || root.fetchingMedia[target])) return
        const pending = {}
        for (const key in root.fetchingMedia) pending[key] = root.fetchingMedia[key]
        pending[target] = true
        root.fetchingMedia = pending
        root.loadingConfig = true
        root.configError = ""
        root.api.get("/api/user/sidebar-config/" + encodeURIComponent(target), function(response) {
            root.applyConfigResponse(target, response)
        })
    }

    function reloadConfig(media) {
        root.loadConfig(media, true)
    }

    /** Drops what the sidebar read for the previous account and reads it for the one signed in. */
    function restart() {
        root.fetchedMedia = ({})
        root.fetchingMedia = ({})
        for (const media of sidebarModel.mediaTypes) sidebarModel.resetSchema(media)
        if (root.router) root.loadConfig(root.router.mediaMode, true)
        recentItems.restart()
    }

    Connections {
        target: root.router
        enabled: root.router !== null
        ignoreUnknownSignals: true
        function onMediaModeChanged() {
            root.resetNavScroll()
            if (root.router) root.loadConfig(root.router.mediaMode, false)
        }
        function onRouteChanged() {
            if (!root.router) return
            const path = root.router.path
            if (root.lastPath.indexOf("/settings") === 0 && path.indexOf("/settings") !== 0) {
                root.reloadConfig(root.router.mediaMode)
            }
            root.lastPath = path
        }
    }

    Component.onCompleted: {
        root.lastPath = root.router ? root.router.path : ""
        if (root.router && root.router.mediaMode) root.loadConfig(root.router.mediaMode, false)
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
                height: root.collapsed ? 116 : 48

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
                    id: notificationsButton
                    objectName: "desktopNotificationsButton"
                    x: root.collapsed ? Math.round((headerRow.width - width) / 2) : headerRow.width - width - 8 - 28 - 4
                    y: root.collapsed ? 82 : 10
                    width: 28
                    height: 28
                    size: "iconSm"
                    iconOnly: true
                    iconName: "bell"
                    tooltip: root.unreadCount > 0
                        ? root.unreadCount + " unread notifications"
                        : "Notifications"
                    accessibleName: root.unreadCount > 0
                        ? root.unreadCount + " unread notifications"
                        : "Notifications"
                    variant: "ghost"
                    onClicked: root.notificationsRequested()

                    Rectangle {
                        id: unreadBadge
                        objectName: "desktopNotificationsBadge"
                        visible: root.unreadCount > 0
                        anchors.right: parent.right
                        anchors.top: parent.top
                        anchors.rightMargin: -2
                        anchors.topMargin: -2
                        width: Math.max(14, badgeText.implicitWidth + 6)
                        height: Math.max(14, badgeText.implicitHeight)
                        radius: height / 2
                        color: DesktopTheme.color.destructive

                        DesktopText {
                            id: badgeText
                            anchors.centerIn: parent
                            text: root.unreadCount > 99 ? "99+" : String(root.unreadCount)
                            typeRole: DesktopTheme.text.caption
                            fontWeight: 600
                            color: DesktopTheme.color.destructiveForeground
                        }
                    }

                    DesktopTooltip {
                        target: notificationsButton
                        shown: notificationsButton.hovered
                        text: root.unreadCount > 0
                            ? root.unreadCount + " unread notifications"
                            : "Notifications"
                    }
                }

                DesktopIconButton {
                    id: collapseButton
                    objectName: "desktopSidebarCollapse"
                    x: root.collapsed ? Math.round((headerRow.width - width) / 2) : headerRow.width - width - 8
                    y: root.collapsed ? 46 : 10
                    size: "iconSm"
                    iconName: root.collapsed ? "expand" : "collapse"
                    tooltip: root.collapsed ? "Expand navigation" : "Collapse navigation"
                    variant: "ghost"
                    onClicked: root.toggleCollapsed()
                }
            }

            Item {
                id: searchArea
                visible: !root.adminMode
                width: parent.width
                height: root.collapsed ? 38 : 50

                DesktopTextField {
                    id: searchInput
                    objectName: "desktopSearchInput"
                    visible: !root.collapsed
                    x: 10
                    y: 6
                    width: parent.width - 20
                    height: 32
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

                Repeater {
                    id: mediaRepeater
                    model: sidebarModel.mediaTypes

                    delegate: DesktopIconButton {
                        id: mediaItem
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
                        foregroundOverride: root.router && root.router.mediaMode === media
                            ? DesktopTheme.color.foreground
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
                    size: "iconSm"
                    variant: "ghost"
                    onClicked: root.reloadConfig()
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
                        wrapMode: Text.WordWrap
                        elide: Text.ElideNone
                    }

                    DesktopButton {
                        objectName: "sidebarConfigRetry"
                        visible: !root.configUnavailable
                        text: "Try again"
                        size: "sm"
                        variant: "outline"
                        typeRoleOverride: DesktopTheme.text.caption
                        onClicked: root.reloadConfig()
                    }
                }
            }

            Repeater {
                id: sectionsRepeater
                model: root.sections

                delegate: Column {
                    readonly property var section: modelData
                    readonly property var sectionItems: section.items || []
                    property alias itemsRepeater: itemsRepeater
                    visible: sectionItems.length > 0
                    width: parent.width
                    spacing: 2

                    Item {
                        visible: !root.collapsed && String(section.label || "").length > 0
                        width: parent.width
                        height: 24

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

                        delegate: DesktopButton {
                            id: navItem
                            readonly property var entry: modelData
                            readonly property string entryRoute: sidebarModel.routeForItem(entry)
                            readonly property string entryLabel: String(entry.label || "")
                            readonly property string entryIcon: sidebarModel.displayIcon(entry.icon)
                            readonly property string entryId: entry.id !== undefined ? String(entry.id) : entryRoute
                            readonly property bool active: root.activeNavRoute === entryRoute && entryRoute.length > 0
                            objectName: "desktopNavItem-" + (entryRoute.length > 0 ? entryRoute : entryId)
                            x: root.collapsed ? 4 : 8
                            width: parent.width - (root.collapsed ? 8 : 16)
                            height: root.collapsed ? 32 : 34
                            size: "sm"
                            typeRoleOverride: DesktopTheme.text.body
                            fontWeightOverride: root.collapsed ? DesktopTheme.font.weightMedium : DesktopTheme.font.weightRegular
                            foregroundOverride: root.collapsed
                                ? (active || navItem.hovered ? DesktopTheme.color.highlightForeground : DesktopTheme.color.mutedForeground)
                                : (active ? DesktopTheme.color.highlightForeground
                                    : (navItem.hovered ? DesktopTheme.color.foreground : DesktopTheme.color.mutedForeground))
                            variant: active ? "secondary" : "ghost"
                            iconName: entryIcon
                            text: root.collapsed ? "" : entryLabel
                            iconOnly: root.collapsed
                            alignment: Text.AlignLeft
                            horizontalPaddingOverride: root.collapsed ? -1 : 10
                            enabled: entry.type !== "panel_action" || (entry.config && entry.config.tab !== undefined)
                            onClicked: {
                                if (entry.type === "panel_action") {
                                    const tab = entry.config && entry.config.tab !== undefined ? String(entry.config.tab) : ""
                                    if (tab.length > 0) root.panelActionRequested(tab)
                                    return
                                }
                                if (entryRoute.length > 0) root.navigate(entryRoute)
                            }

                            DesktopTooltip {
                                target: navItem
                                shown: root.collapsed && navItem.hovered
                                text: entryLabel
                            }
                        }
                    }
                }
            }

            DesktopRecentItems {
                id: recentItems
                width: parent.width
                visible: !root.adminMode && !root.collapsed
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
        height: root.collapsed ? 0 : footerFlow.implicitHeight + 16
        visible: !root.collapsed
        color: "transparent"

        Rectangle {
            anchors.left: parent.left
            anchors.right: parent.right
            anchors.top: parent.top
            height: 1
            color: DesktopTheme.color.border
        }

        Flow {
            id: footerFlow
            objectName: "desktopFooterFlow"
            x: 8
            y: 8
            width: parent.width - 16
            spacing: 1

            Repeater {
                id: footerRepeater
                model: root.footerItems

                delegate: DesktopButton {
                    id: footerButton
                    readonly property var entry: modelData
                    objectName: "desktopFooter-" + entry.key
                    width: implicitWidth
                    height: 24
                    size: "sm"
                    variant: "ghost"
                    typeRoleOverride: DesktopTheme.text.caption
                    fontWeightOverride: DesktopTheme.font.weightRegular
                    foregroundOverride: footerButton.hovered
                        ? DesktopTheme.color.foreground : DesktopTheme.color.mutedForeground
                    iconName: entry.showIcon === true && entry.icon !== undefined ? String(entry.icon) : ""
                    text: String(entry.label)
                    alignment: Text.AlignLeft
                    horizontalPaddingOverride: 3
                    onClicked: {
                        if (entry.action === "switchMode") root.switchToTvRequested();
                        else if (entry.action === "backToApp") root.navigate(root.router
                            ? root.router.routeForMedia(root.router.mediaMode) : "/music");
                        else root.navigate(entry.route);
                    }
                }
            }
        }
    }
}
