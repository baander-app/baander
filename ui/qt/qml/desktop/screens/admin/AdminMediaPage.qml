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

    property string currentTab: "transcode"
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
        if (root.router && typeof root.router.replace === "function") {
            root.router.replace("/admin/media?tab=" + encodeURIComponent(key))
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
            : (root.currentTab === "storage" ? storageComponent : transcodeComponent)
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
