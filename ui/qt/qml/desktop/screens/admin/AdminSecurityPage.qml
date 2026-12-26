import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components
import "security"

/**
 * Admin security surface with Users, Login Blocks and OAuth Clients tabs. Route access
 * requires an administrator role; super-admin-only actions are gated per server rules.
 */
FocusScope {
    id: root
    property var controller: null
    property var router: null
    property var params: ({})
    property string route: ""
    property string routeName: "admin.security"
    property string title: "Security"
    property var client: typeof desktopClient !== "undefined" ? desktopClient : null
    property var auth: typeof desktopAuth !== "undefined" ? desktopAuth : null
    /** Empty until the route is read, so that no other tab is loaded first. */
    property string currentTab: ""
    /** With this property the page stays loaded while only the query of its route changes. True while it navigates itself. */
    property bool selfNavigating: false

    readonly property var tabModel: [
        { key: "users", label: "Users", icon: "users" },
        { key: "login-blocks", label: "Login Blocks", icon: "shield" },
        { key: "oauth-clients", label: "OAuth Clients", icon: "admin" }
    ]

    readonly property bool isAdmin: root.auth !== null && root.auth.isAdmin === true

    property alias tabs: tabsBar
    property alias contentLoader: contentLoader
    property alias accessDeniedState: accessDeniedState
    property alias unavailableState: unavailableState

    function validTab(key) {
        return key === "users" || key === "login-blocks" || key === "oauth-clients";
    }

    function tabFromRoute() {
        const query = root.router && root.router.query ? root.router.query : ({});
        const tab = String(query.tab || "");
        return root.validTab(tab) ? tab : "users";
    }

    function selectTab(key) {
        const tab = String(key);
        if (!root.validTab(tab)) return;
        root.currentTab = tab;
        if (!root.router) return;
        root.selfNavigating = true;
        try {
            root.router.replace("/admin/security?tab=" + tab);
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

    Component.onCompleted: root.currentTab = root.tabFromRoute();

    Connections {
        target: root.router
        enabled: root.router !== null
        ignoreUnknownSignals: true
        function onRouteChanged() {
            // The page still hears of the route that leaves it.
            if (root.router.path === "/admin/security") root.currentTab = root.tabFromRoute();
        }
    }

    Rectangle {
        anchors.fill: parent
        color: DesktopTheme.color.background

        Column {
            anchors.fill: parent

            Item {
                width: parent.width
                height: DesktopTheme.scaled(58)

                DesktopText {
                    x: 24
                    anchors.verticalCenter: parent.verticalCenter
                    text: root.title
                    heading: true
                    typeRole: DesktopTheme.text.title
                    color: DesktopTheme.color.foreground
                }
            }

            Item {
                width: parent.width
                height: DesktopTheme.scaled(44)

                DesktopTabs {
                    id: tabsBar
                    objectName: "adminSecurityTabs"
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
                height: parent.height - y

                DesktopEmptyState {
                    id: accessDeniedState
                    objectName: "adminSecurityAccessDenied"
                    anchors.fill: parent
                    visible: !root.isAdmin
                    title: "Administrator access required"
                    description: "This page is only available to administrator accounts."
                    iconName: "admin"
                }

                DesktopErrorState {
                    id: unavailableState
                    objectName: "adminSecurityUnavailableState"
                    anchors.fill: parent
                    visible: root.isAdmin && root.client === null
                    title: "Administrator API is not available"
                    message: "The desktop session is not connected to a server."
                    retryText: ""
                }

                Loader {
                    id: contentLoader
                    objectName: "adminSecurityContentLoader"
                    anchors.fill: parent
                    anchors.leftMargin: 24
                    anchors.rightMargin: 24
                    anchors.topMargin: 12
                    anchors.bottomMargin: 12
                    visible: root.isAdmin && root.client !== null
                    active: root.isAdmin && root.client !== null
                    sourceComponent: {
                        if (root.currentTab === "login-blocks") return loginBlocksComponent;
                        if (root.currentTab === "oauth-clients") return oauthClientsComponent;
                        return root.currentTab === "users" ? usersComponent : null;
                    }
                }
            }
        }
    }

    Component {
        id: usersComponent
        UsersTab {
            client: root.client
            auth: root.auth
        }
    }

    Component {
        id: loginBlocksComponent
        LoginBlocksTab {
            client: root.client
            auth: root.auth
        }
    }

    Component {
        id: oauthClientsComponent
        OAuthClientsTab {
            client: root.client
            auth: root.auth
        }
    }
}
