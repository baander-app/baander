import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * Shared admin page frame. Resolves the API bridge and auth store from injected properties or
 * the desktop shell context, exposes the screen contract and gates the content by role.
 */
FocusScope {
    id: root

    property var controller: null
    property var router: null
    property var params: ({})
    property string route: ""
    property string routeName: ""
    property string title: ""
    property string subtitle: ""
    property string iconName: "admin"
    property var api: null
    property var auth: null
    property bool requiresSuperAdmin: false
    /** With this property the page stays loaded while only the query of its route changes. True while it navigates itself. */
    property bool selfNavigating: false
    default property alias content: contentArea.data

    readonly property var effectiveApi: api !== null && api !== undefined
        ? api
        : (typeof desktopApi !== "undefined" ? desktopApi : null)
    readonly property var effectiveAuth: auth !== null && auth !== undefined
        ? auth
        : (typeof desktopAuth !== "undefined" ? desktopAuth : null)
    readonly property bool authPresent: effectiveAuth !== null && effectiveAuth !== undefined

    function _rolesOf(object) {
        if (object === null || object === undefined) return []
        let value = object.roles
        if (value === undefined || value === null) value = object.memberRoles
        if (value === undefined || value === null) return []
        if (typeof value === "string") return [value]
        const result = []
        for (let i = 0; i < value.length; ++i) result.push(String(value[i]))
        return result
    }

    readonly property bool superAdmin: authPresent
        && (effectiveAuth.isSuperAdmin === true || _rolesOf(effectiveAuth).indexOf("ROLE_SUPER_ADMIN") >= 0)
    readonly property bool admin: authPresent
        && (effectiveAuth.isAdmin === true || superAdmin || _rolesOf(effectiveAuth).indexOf("ROLE_ADMIN") >= 0)
    readonly property bool allowed: requiresSuperAdmin ? superAdmin : admin
    readonly property string denialTitle: requiresSuperAdmin ? "Super admin access required" : "Admin access required"
    readonly property alias contentItem: contentArea
    property alias headingText: headingLabel
    property alias subtitleText: subtitleLabel

    anchors.fill: parent
    focus: false
    activeFocusOnTab: true

    /** Writes the shown tab or filter into the route, without a history entry. */
    function showRoute(path) {
        if (!root.router) return
        root.selfNavigating = true
        try {
            root.router.replace(path)
        } finally {
            root.selfNavigating = false
        }
    }

    function focusInitial() {
        if (root.allowed) root.forceActiveFocus()
    }

    Rectangle {
        anchors.fill: parent
        color: DesktopTheme.color.background
    }

    Item {
        id: header
        anchors.left: parent.left
        anchors.right: parent.right
        anchors.top: parent.top
        height: 72

        DesktopIcon {
            anchors.left: parent.left
            anchors.leftMargin: 24
            anchors.verticalCenter: parent.verticalCenter
            name: root.iconName
            size: 18
            tone: "muted"
        }

        Column {
            anchors.left: parent.left
            anchors.leftMargin: 54
            anchors.right: parent.right
            anchors.rightMargin: 24
            anchors.verticalCenter: parent.verticalCenter
            spacing: 2

            DesktopText {
                id: headingLabel
                objectName: "adminPageTitle"
                width: parent.width
                text: root.title
                typeRole: DesktopTheme.text.title
                color: DesktopTheme.color.foreground
                elide: Text.ElideRight
            }

            DesktopText {
                id: subtitleLabel
                width: parent.width
                visible: root.subtitle.length > 0
                text: root.subtitle
                typeRole: DesktopTheme.text.body
                color: DesktopTheme.color.mutedForeground
                elide: Text.ElideRight
            }
        }
    }

    Rectangle {
        id: divider
        anchors.left: parent.left
        anchors.right: parent.right
        anchors.top: header.bottom
        height: 1
        color: DesktopTheme.color.border
    }

    Item {
        id: contentArea
        anchors.left: parent.left
        anchors.right: parent.right
        anchors.top: divider.bottom
        anchors.bottom: parent.bottom
        visible: root.allowed
    }

    DesktopEmptyState {
        objectName: "accessDeniedState"
        anchors.centerIn: parent
        width: Math.min(parent.width - 48, 460)
        visible: !root.allowed
        iconName: "shield"
        title: root.denialTitle
        description: root.requiresSuperAdmin
            ? "This administration page is available to super administrators only."
            : "Administration pages are available to administrators only."
    }
}
