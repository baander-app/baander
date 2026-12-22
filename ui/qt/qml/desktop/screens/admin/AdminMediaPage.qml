import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components
import "ops"

OpsPage {
    id: root
    routeName: "admin.media"
    title: "Media"
    subtitle: "Transcode sessions, storage usage, member downloads and missing-file maintenance."
    iconName: "admin"
    requiresSuperAdmin: false

    /** Empty until the route is read, so that no other tab is loaded first. */
    property string currentTab: ""
    readonly property var tabModel: [
        { key: "transcode", label: "Transcode" },
        { key: "storage", label: "Storage" },
        { key: "downloads", label: "Downloads" }
    ]
    readonly property alias tabs: tabs
    readonly property alias tabLoader: tabLoader

    function _tabFromRoute() {
        const query = root.router && root.router.query ? root.router.query : ({})
        const requested = query.tab !== undefined ? String(query.tab) : ""
        return requested === "storage" || requested === "downloads" ? requested : "transcode"
    }

    function selectTab(key) {
        root.currentTab = key
        root.showRoute("/admin/media?tab=" + encodeURIComponent(key))
    }

    Component.onCompleted: root.currentTab = root._tabFromRoute()

    Connections {
        target: root.router
        enabled: root.router !== null
        ignoreUnknownSignals: true
        function onRouteChanged() {
            // The page still hears of the route that leaves it.
            if (root.router.path === "/admin/media") root.currentTab = root._tabFromRoute()
        }
    }

    DesktopTabs {
        id: tabs
        objectName: "adminMediaTabs"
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
        objectName: "adminMediaTabLoader"
        anchors.left: parent.left
        anchors.right: parent.right
        anchors.top: parent.top
        anchors.bottom: parent.bottom
        anchors.topMargin: 56
        active: root.allowed
        sourceComponent: root.currentTab === "downloads" ? downloadsComponent
            : (root.currentTab === "storage" ? storageComponent
                : (root.currentTab === "transcode" ? transcodeComponent : null))
    }

    Component {
        id: transcodeComponent
        AdminMediaTranscodeTab {
            api: root.effectiveApi
        }
    }

    Component {
        id: storageComponent
        AdminMediaStorageTab {
            api: root.effectiveApi
            router: root.router
            superAuthorized: root.superAdmin
        }
    }

    Component {
        id: downloadsComponent
        AdminMediaDownloadsTab {
            api: root.effectiveApi
        }
    }
}
