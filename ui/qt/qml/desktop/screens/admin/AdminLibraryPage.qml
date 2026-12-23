import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components
import "library"

/**
 * Admin library surface with Libraries, Metadata, Genres, Duplicates and Lyrics tabs.
 * Route access requires an administrator role; the server enforces each action as well.
 */
FocusScope {
    id: root
    property var controller: null
    property var router: null
    property var params: ({})
    property string route: ""
    property string routeName: "admin.library"
    property string title: "Library"
    property var api: typeof desktopApi !== "undefined" ? desktopApi : null
    property var client: typeof desktopClient !== "undefined" ? desktopClient : null
    property var auth: typeof desktopAuth !== "undefined" ? desktopAuth : null
    /** Empty until the route is read, so that no other tab is loaded first. */
    property string currentTab: ""
    /** The album whose duplicates the route asks for. */
    property string duplicatesAlbum: ""
    /** With this property the page stays loaded while only the query of its route changes. True while it navigates itself. */
    property bool selfNavigating: false

    readonly property var tabModel: [
        { key: "libraries", label: "Libraries", icon: "layers" },
        { key: "metadata", label: "Metadata", icon: "album" },
        { key: "genres", label: "Genres", icon: "genres" },
        { key: "duplicates", label: "Duplicates", icon: "browse" },
        { key: "lyrics", label: "Lyrics", icon: "lyrics" }
    ]

    readonly property bool isAdmin: {
        if (!root.auth) return false;
        if (root.auth.isAdmin === true || root.auth.isSuperAdmin === true) return true;
        const roles = root.auth.roles || root.auth.memberRoles || [];
        for (let i = 0; i < roles.length; ++i) {
            const role = String(roles[i]);
            if (role === "ROLE_ADMIN" || role === "ROLE_SUPER_ADMIN") return true;
        }
        if (typeof root.auth.hasRole === "function") {
            return root.auth.hasRole("ROLE_ADMIN") === true || root.auth.hasRole("ROLE_SUPER_ADMIN") === true;
        }
        return false;
    }

    property alias tabs: tabsBar
    property alias contentLoader: contentLoader
    property alias accessDeniedState: accessDeniedState
    property alias unavailableState: unavailableState

    function validTab(key) {
        return key === "libraries" || key === "metadata" || key === "genres"
            || key === "duplicates" || key === "lyrics";
    }

    function readRoute() {
        const query = root.router && root.router.query ? root.router.query : ({});
        const tab = query.tab === "matching" ? "metadata" : String(query.tab || "");
        root.duplicatesAlbum = String(query.album || "");
        root.currentTab = root.validTab(tab) ? tab : "libraries";
    }

    function selectTab(key) {
        let tab = String(key);
        if (tab === "matching") tab = "metadata";
        if (!root.validTab(tab)) return;
        root.duplicatesAlbum = "";
        root.currentTab = tab;
        if (!root.router) return;
        root.selfNavigating = true;
        try {
            root.router.replace("/admin/library?tab=" + tab);
        } finally {
            root.selfNavigating = false;
        }
    }

    function focusInitial() {
        if (root.contentLoader.item && typeof root.contentLoader.item.focusInitial === "function") {
            root.contentLoader.item.focusInitial();
        } else {
            root.forceActiveFocus();
        }
    }

    anchors.fill: parent
    focus: true

    Component.onCompleted: root.readRoute()

    Connections {
        target: root.router
        enabled: root.router !== null
        ignoreUnknownSignals: true
        function onRouteChanged() {
            // The page still hears of the route that leaves it.
            if (root.router.path === "/admin/library") root.readRoute();
        }
    }

    Rectangle {
        anchors.fill: parent
        color: DesktopTheme.color.background

        Column {
            anchors.fill: parent

            Item {
                width: parent.width
                height: 58

                DesktopText {
                    x: 24
                    anchors.verticalCenter: parent.verticalCenter
                    text: root.title
                    typeRole: DesktopTheme.text.title
                    color: DesktopTheme.color.foreground
                }
            }

            Item {
                width: parent.width
                height: 44

                DesktopTabs {
                    id: tabsBar
                    objectName: "adminLibraryTabs"
                    anchors.left: parent.left
                    anchors.right: parent.right
                    anchors.leftMargin: 24
                    anchors.rightMargin: 24
                    anchors.verticalCenter: parent.verticalCenter
                    model: root.tabModel
                    currentKey: root.currentTab
                    onTabSelected: function(key) { root.selectTab(key) }
                }

                Rectangle {
                    anchors.left: parent.left
                    anchors.right: parent.right
                    anchors.bottom: parent.bottom
                    height: 1
                    color: DesktopTheme.color.border
                }
            }

            Item {
                width: parent.width
                height: parent.height - 102

                DesktopEmptyState {
                    id: accessDeniedState
                    objectName: "adminLibraryAccessDenied"
                    anchors.fill: parent
                    visible: !root.isAdmin
                    title: "Administrator access required"
                    description: "This page is only available to administrator accounts."
                    iconName: "admin"
                }

                DesktopErrorState {
                    id: unavailableState
                    objectName: "adminLibraryUnavailableState"
                    anchors.fill: parent
                    visible: root.isAdmin && root.api === null
                    title: "Administrator API is not available"
                    message: "The desktop session is not connected to a server."
                    retryText: ""
                }

                Loader {
                    id: contentLoader
                    objectName: "adminLibraryContentLoader"
                    anchors.fill: parent
                    anchors.leftMargin: 24
                    anchors.rightMargin: 24
                    anchors.topMargin: 12
                    anchors.bottomMargin: 12
                    visible: root.isAdmin && root.api !== null
                    active: root.isAdmin && root.api !== null
                    sourceComponent: {
                        if (root.currentTab === "metadata") return metadataComponent;
                        if (root.currentTab === "genres") return genresComponent;
                        if (root.currentTab === "duplicates") return duplicatesComponent;
                        if (root.currentTab === "lyrics") return lyricsComponent;
                        return root.currentTab === "libraries" ? librariesComponent : null;
                    }
                }
            }
        }
    }

    Component {
        id: librariesComponent
        LibraryListTab {
            client: root.client
            auth: root.auth
            router: root.router
        }
    }

    Component {
        id: metadataComponent
        MetadataTab {
            api: root.api
            client: root.client
            auth: root.auth
        }
    }

    Component {
        id: genresComponent
        GenresTab {
            client: root.client
            auth: root.auth
        }
    }

    Component {
        id: duplicatesComponent
        DuplicatesTab {
            api: root.api
            auth: root.auth
            albumId: root.duplicatesAlbum
            onShowAllRequested: root.selectTab("duplicates")
        }
    }

    Component {
        id: lyricsComponent
        LyricsTab {
            client: root.client
            auth: root.auth
        }
    }
}
