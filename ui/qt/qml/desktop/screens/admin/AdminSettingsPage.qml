import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components
import "ops"

OpsPage {
    id: root
    routeName: "admin.settings"
    title: "Settings"
    subtitle: "Server-wide system settings and configuration health."
    iconName: "admin"
    requiresSuperAdmin: false

    /** Empty until the route is read, so that no other tab is loaded first. */
    property string currentTab: ""
    readonly property var tabModel: {
        const tabs = [{ key: "general", label: "General" }]
        if (root.superAdmin) tabs.push({ key: "config-health", label: "Config Health" })
        return tabs
    }
    readonly property alias tabs: tabs
    readonly property alias tabLoader: tabLoader

    function _tabFromRoute() {
        const query = root.router && root.router.query ? root.router.query : ({})
        const requested = String(query.tab || "")
        if (requested === "config-health" && root.superAdmin) return "config-health"
        return "general"
    }

    function selectTab(key) {
        root.currentTab = key
        root.showRoute("/admin/settings?tab=" + encodeURIComponent(key))
    }

    onSuperAdminChanged: if (!root.superAdmin && root.currentTab === "config-health") root.currentTab = "general"

    Component.onCompleted: root.currentTab = root._tabFromRoute()

    Connections {
        target: root.router
        enabled: root.router !== null
        ignoreUnknownSignals: true
        function onRouteChanged() {
            // The page still hears of the route that leaves it.
            if (root.router.path === "/admin/settings") root.currentTab = root._tabFromRoute()
        }
    }

    DesktopTabs {
        id: tabs
        objectName: "adminSettingsTabs"
        anchors.left: parent.left
        anchors.right: parent.right
        anchors.leftMargin: 24
        anchors.rightMargin: 24
        y: 12
        model: root.tabModel
        currentKey: root.currentTab
        onTabSelected: function(key) { root.selectTab(key) }
    }

    Loader {
        id: tabLoader
        objectName: "adminSettingsTabLoader"
        anchors.left: parent.left
        anchors.right: parent.right
        anchors.top: parent.top
        anchors.bottom: parent.bottom
        anchors.topMargin: 56
        active: root.allowed
        sourceComponent: root.currentTab === "config-health" && root.superAdmin ? configHealthComponent
            : (root.currentTab.length > 0 ? generalComponent : null)
    }

    Component {
        id: generalComponent
        AdminSettingsGeneralTab {
            api: root.effectiveApi
            superAuthorized: root.superAdmin
        }
    }

    Component {
        id: configHealthComponent
        AdminSettingsConfigHealthTab {
            api: root.effectiveApi
            superAuthorized: root.superAdmin
        }
    }
}
