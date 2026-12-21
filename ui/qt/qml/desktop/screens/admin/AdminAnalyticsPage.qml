import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components
import "ops"

OpsPage {
    id: root
    routeName: "admin.analytics"
    title: "Analytics"
    subtitle: "Playback activity and recommendation job analytics."
    iconName: "admin"
    requiresSuperAdmin: false

    property string currentTab: "activity"
    readonly property var tabModel: [
        { key: "activity", label: "Activity" },
        { key: "recommendations", label: "Recommendations" }
    ]
    readonly property alias tabs: tabs
    readonly property alias tabLoader: tabLoader

    function _tabFromRoute() {
        const query = root.router && root.router.query ? root.router.query : ({})
        return String(query.tab || "") === "recommendations" ? "recommendations" : "activity"
    }

    function selectTab(key) {
        root.currentTab = key
        if (root.router && typeof root.router.replace === "function") {
            root.router.replace("/admin/analytics?tab=" + encodeURIComponent(key))
        }
    }

    Component.onCompleted: root.currentTab = root._tabFromRoute()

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
        objectName: "adminAnalyticsTabs"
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
        objectName: "adminAnalyticsTabLoader"
        anchors.left: parent.left
        anchors.right: parent.right
        anchors.top: parent.top
        anchors.bottom: parent.bottom
        anchors.topMargin: 56
        active: root.allowed
        sourceComponent: root.currentTab === "recommendations" ? recommendationsComponent : activityComponent
    }

    Component {
        id: activityComponent
        AdminAnalyticsActivityTab {
            api: root.effectiveApi
            router: root.router
            controller: root.controller
        }
    }

    Component {
        id: recommendationsComponent
        AdminAnalyticsRecommendationsTab {
            api: root.effectiveApi
            router: root.router
            controller: root.controller
        }
    }
}
