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

    property string currentTab: "general"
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
        if (root.router && typeof root.router.replace === "function") {
            root.router.replace("/admin/settings?tab=" + encodeURIComponent(key))
        }
    }

    Component.onCompleted: root.currentTab = root._tabFromRoute()
    onSuperAdminChanged: if (!root.superAdmin && root.currentTab === "config-health") root.currentTab = "general"

    Connections {
        target: root.router
        enabled: root.router !== null
        ignoreUnknownSignals: true
        function onRouteChanged() {
            const next = root._tabFromRoute()
            if (next !== root.currentTab) root.currentTab = next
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
        sourceComponent: root.currentTab === "config-health" && root.superAdmin ? configHealthComponent : generalComponent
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
