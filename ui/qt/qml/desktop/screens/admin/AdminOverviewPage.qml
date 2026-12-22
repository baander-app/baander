import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components
import "ops"

OpsPage {
    id: root
    routeName: "admin.overview"
    title: "Overview"
    subtitle: "Administration overview, jobs, scheduler, rate limits and diagnostics."
    iconName: "admin"
    requiresSuperAdmin: false

    /** Empty until the route is read, so that no other tab is loaded first. */
    property string currentTab: ""
    readonly property var tabModel: {
        const tabs = [
            { key: "dashboard", label: "Dashboard" },
            { key: "jobs", label: "Jobs" },
            { key: "scheduler", label: "Scheduler" },
            { key: "rate-limits", label: "Rate Limits" }
        ]
        if (root.superAdmin) tabs.push({ key: "diagnostics", label: "Diagnostics" })
        return tabs
    }
    readonly property alias tabs: tabs
    readonly property alias tabLoader: tabLoader

    function _tabFromRoute() {
        const query = root.router && root.router.query ? root.router.query : ({})
        const requested = query.tab !== undefined ? String(query.tab) : ""
        if (requested.length > 0) {
            for (let i = 0; i < root.tabModel.length; ++i) {
                if (root.tabModel[i].key === requested) return requested
            }
        }
        return "dashboard"
    }

    function selectTab(key) {
        root.currentTab = String(key)
        root.showRoute("/admin?tab=" + encodeURIComponent(key))
    }

    onSuperAdminChanged: {
        if (!root.superAdmin && root.currentTab === "diagnostics") root.currentTab = "dashboard"
    }

    Component.onCompleted: root.currentTab = root._tabFromRoute()

    Connections {
        target: root.router
        enabled: root.router !== null
        ignoreUnknownSignals: true
        function onRouteChanged() {
            // The page still hears of the route that leaves it.
            if (root.router.path === "/admin") root.currentTab = root._tabFromRoute()
        }
    }

    DesktopTabs {
        id: tabs
        objectName: "adminOverviewTabs"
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
        objectName: "adminOverviewTabLoader"
        anchors.left: parent.left
        anchors.right: parent.right
        anchors.top: parent.top
        anchors.bottom: parent.bottom
        anchors.topMargin: 56
        active: root.allowed
        sourceComponent: root.currentTab === "dashboard" ? dashboardComponent
            : (root.currentTab === "jobs" ? jobsComponent
                : (root.currentTab === "scheduler" ? schedulerComponent
                    : (root.currentTab === "rate-limits" ? rateLimitsComponent
                        : (root.currentTab === "diagnostics" && root.superAdmin ? diagnosticsComponent : null))))

        onLoaded: if (item && typeof item.focusInitial === "function") item.focusInitial()
    }

    Component {
        id: dashboardComponent
        AdminDashboardTab {
            api: root.effectiveApi
            router: root.router
            controller: root.controller
            superAuthorized: root.superAdmin
        }
    }

    Component {
        id: jobsComponent
        AdminJobsTab {
            api: root.effectiveApi
            router: root.router
            controller: root.controller
        }
    }

    Component {
        id: schedulerComponent
        AdminSchedulerTab {
            api: root.effectiveApi
            router: root.router
            controller: root.controller
        }
    }

    Component {
        id: rateLimitsComponent
        AdminRateLimitsTab {
            api: root.effectiveApi
            router: root.router
            controller: root.controller
            superAuthorized: root.superAdmin
        }
    }

    Component {
        id: diagnosticsComponent
        AdminDiagnosticsTab {
            api: root.effectiveApi
            router: root.router
            controller: root.controller
            superAuthorized: root.superAdmin
        }
    }
}
