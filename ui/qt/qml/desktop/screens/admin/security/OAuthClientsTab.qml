import QtQuick
import QtQuick.Layouts
import Baander.DesktopTheme
import Baander.Desktop.Components

/** OAuth clients tab: list clients; super admins create, rotate secrets, replace keys and revoke. */
FocusScope {
    id: root
    property var client: null
    property var auth: null

    readonly property var clients: clientsRead.rows
    readonly property bool loading: clientsRead.loading
    readonly property string errorText: clientsRead.errorMessage
    property string noticeText: ""

    property string createName: ""
    property string createType: "public"
    property string createRedirectText: ""
    property string createAuthMethod: "client_secret_post"
    property string createKeyKind: "jwksUri"
    property string createKeyValue: ""
    property bool createBusy: false
    property string createError: ""
    property var createResult: null
    property string copyStatus: ""

    property var rotateTarget: null
    property bool rotateBusy: false
    property string rotateError: ""
    property string rotateSecret: ""

    property var replaceTarget: null
    property string replaceKind: "jwksUri"
    property string replaceValue: ""
    property bool replaceBusy: false
    property string replaceError: ""

    property var revokeTarget: null
    property bool revokeBusy: false
    property string revokeError: ""

    readonly property bool isSuperAdmin: root.auth !== null && root.auth.isSuperAdmin === true

    property alias clientRepeater: clientRepeater
    property alias createClientButton: createClientButton
    property alias createDialog: createDialog
    property alias rotateDialog: rotateDialog
    property alias replaceKeysDialog: replaceKeysDialog
    property alias revokeDialog: revokeDialog

    function formatDate(iso) {
        return DesktopRelativeTime.date(iso) || "—";
    }

    function copyText(value) {
        clipboardHelper.text = String(value || "");
        clipboardHelper.selectAll();
        clipboardHelper.copy();
        // The field would keep the secret.
        clipboardHelper.clear();
        root.copyStatus = "Copied to the clipboard.";
    }

    ClientRead {
        id: clientsRead
        client: root.client
        name: "admin.oauthClients"
        held: root.createBusy || root.rotateBusy || root.replaceBusy || root.revokeBusy
    }
    DialogActions { id: actions; client: root.client; page: root }
    DesktopRowModel { id: clientRows; items: root.clients; keyField: "clientId" }

    function reload() { clientsRead.retry(); }

    function succeeded(notice) {
        root.noticeText = notice;
        clientsRead.refresh();
    }

    function openCreate() {
        root.createName = "";
        root.createType = "public";
        root.createRedirectText = "";
        root.createAuthMethod = "client_secret_post";
        root.createKeyKind = "jwksUri";
        root.createKeyValue = "";
        root.createBusy = false;
        root.createError = "";
        root.createResult = null;
        root.copyStatus = "";
        createDialog.open();
    }

    function closeCreate() {
        root.createResult = null;
        root.copyStatus = "";
        createDialog.close();
    }

    function submitCreate() {
        actions.run(createDialog, "create", "oauthClients.create", {
            name: root.createName,
            type: root.createType,
            redirectUris: root.createRedirectText,
            authMethod: root.createAuthMethod,
            [root.createKeyKind]: root.createKeyValue
        }, function(created) {
            root.succeeded("OAuth client created.");
            if (!created.clientSecret) return;
            root.createResult = created;
            root.copyStatus = "";
            actions.reopen(createDialog);
        });
    }

    function openRotate(client) {
        if (!client) return;
        root.rotateTarget = client;
        root.rotateBusy = false;
        root.rotateError = "";
        root.rotateSecret = "";
        root.copyStatus = "";
        rotateDialog.open();
    }

    function submitRotate() {
        if (!root.rotateTarget) return;
        actions.run(rotateDialog, "rotate", "oauthClients.rotateSecret", { clientId: root.rotateTarget.clientId }, function(rotated) {
            root.succeeded("Client secret rotated.");
            if (!rotated.clientSecret) return;
            root.rotateSecret = rotated.clientSecret;
            root.copyStatus = "";
            actions.reopen(rotateDialog);
        });
    }

    function openReplace(client) {
        if (!client) return;
        root.replaceTarget = client;
        root.replaceKind = "jwksUri";
        root.replaceValue = "";
        root.replaceBusy = false;
        root.replaceError = "";
        replaceKeysDialog.open();
    }

    function submitReplace() {
        if (!root.replaceTarget) return;
        actions.run(replaceKeysDialog, "replace", "oauthClients.replaceKeys", {
            clientId: root.replaceTarget.clientId,
            [root.replaceKind]: root.replaceValue
        }, function() { root.succeeded("Client keys replaced."); });
    }

    function openRevoke(client) {
        if (!client) return;
        root.revokeTarget = client;
        root.revokeBusy = false;
        root.revokeError = "";
        revokeDialog.open();
    }

    function submitRevoke() {
        if (!root.revokeTarget) return;
        actions.run(revokeDialog, "revoke", "oauthClients.revoke", { clientId: root.revokeTarget.clientId }, function() {
            root.succeeded("Client revoked.");
        });
    }

    TextEdit {
        id: clipboardHelper
        objectName: "oauthClipboard"
        visible: false
        width: 1
        height: 1
        text: ""
    }

    Item {
        anchors.fill: parent

        Column {
            id: headerColumn
            anchors.left: parent.left
            anchors.right: parent.right
            anchors.top: parent.top
            spacing: 8

            RowLayout {
                width: parent.width
                spacing: 10

                DesktopText {
                    Layout.fillWidth: true
                    Layout.minimumWidth: 0
                    text: root.isSuperAdmin
                        ? "Apps that sign users in through OAuth. A client secret is shown once, when it is created or rotated."
                        : "Apps that sign users in through OAuth. Only super admins can create, rotate, or revoke clients, or replace their keys."
                    typeRole: DesktopTheme.text.bodySm
                    color: DesktopTheme.color.mutedForeground
                    wrapMode: Text.WordWrap
                    elide: Text.ElideNone
                }

                DesktopButton {
                    id: createClientButton
                    objectName: "oauthCreateClientButton"
                    Layout.alignment: Qt.AlignTop
                    visible: root.isSuperAdmin
                    text: "Create client"
                    iconName: "plus"
                    size: "sm"
                    variant: "primary"
                    onClicked: root.openCreate()
                }
            }

            DesktopText {
                width: parent.width
                visible: root.noticeText.length > 0
                text: root.noticeText
                typeRole: DesktopTheme.text.bodySm
                color: DesktopTheme.color.success
                wrapMode: Text.WordWrap
                elide: Text.ElideNone
            }
        }

        Item {
            anchors.left: parent.left
            anchors.right: parent.right
            anchors.top: parent.top
            anchors.topMargin: headerColumn.height + 10
            anchors.bottom: parent.bottom

            DesktopSkeleton {
                visible: root.loading
                width: parent.width
                height: 80
            }

            DesktopErrorState {
                anchors.fill: parent
                visible: !root.loading && root.errorText.length > 0
                title: "Unable to load OAuth clients"
                message: root.errorText
                retryText: "Retry"
                onRetryRequested: root.reload()
            }

            DesktopEmptyState {
                anchors.fill: parent
                visible: !root.loading && root.errorText.length === 0 && root.clients.length === 0
                title: "No OAuth clients yet."
                description: ""
                iconName: "shield"
            }

            DesktopScrollArea {
                anchors.fill: parent
                visible: !root.loading && root.errorText.length === 0 && root.clients.length > 0

                Column {
                    width: parent.width
                    spacing: 6
                    topPadding: 4
                    bottomPadding: 12

                    Repeater {
                        id: clientRepeater
                        model: clientRows
                        delegate: Rectangle {
                            readonly property var client: JSON.parse(model.json)
                            width: parent.width
                            implicitHeight: clientColumn.implicitHeight + 20
                            height: implicitHeight
                            radius: DesktopTheme.radius.md
                            color: DesktopTheme.color.card
                            border.color: DesktopTheme.color.border
                            border.width: 1

                            Column {
                                id: clientColumn
                                x: 10
                                y: 10
                                width: parent.width - 20
                                spacing: 8

                                RowLayout {
                                    width: parent.width
                                    spacing: 10

                                    Column {
                                        Layout.fillWidth: true
                                        Layout.minimumWidth: 80
                                        spacing: 2

                                        DesktopText {
                                            width: parent.width
                                            text: String(client.name || "")
                                            typeRole: DesktopTheme.text.bodySm
                                            color: DesktopTheme.color.foreground
                                            elide: Text.ElideRight
                                        }

                                        DesktopText {
                                            width: parent.width
                                            text: String(client.clientId || "")
                                            typeRole: DesktopTheme.text.caption
                                            color: DesktopTheme.color.mutedForeground
                                            elide: Text.ElideMiddle
                                        }
                                    }

                                    Column {
                                        Layout.preferredWidth: 150
                                        Layout.alignment: Qt.AlignTop
                                        spacing: 2

                                        DesktopText {
                                            width: parent.width
                                            text: client.typeLabel
                                            typeRole: DesktopTheme.text.bodySm
                                            color: DesktopTheme.color.foreground
                                            elide: Text.ElideRight
                                        }

                                        DesktopText {
                                            width: parent.width
                                            visible: client.type === "confidential"
                                            text: client.authMethodLabel
                                            typeRole: DesktopTheme.text.caption
                                            color: DesktopTheme.color.mutedForeground
                                            elide: Text.ElideRight
                                        }

                                        DesktopText {
                                            width: parent.width
                                            text: root.formatDate(client.createdAt)
                                            typeRole: DesktopTheme.text.caption
                                            color: DesktopTheme.color.mutedForeground
                                            elide: Text.ElideRight
                                        }
                                    }

                                    DesktopBadge {
                                        Layout.alignment: Qt.AlignTop
                                        text: client.revoked ? "Revoked" : "Active"
                                        variant: client.revoked ? "danger" : "success"
                                    }
                                }

                                Flow {
                                    width: parent.width
                                    spacing: 6
                                    visible: root.isSuperAdmin

                                    DesktopButton {
                                        visible: root.isSuperAdmin && client.canRotateSecret
                                        objectName: "oauthRotateButton-" + String(client.clientId)
                                        text: "Rotate secret"
                                        Accessible.name: text + ": " + String(client.name || "")
                                        size: "sm"
                                        variant: "outline"
                                        onClicked: root.openRotate(client)
                                    }

                                    DesktopButton {
                                        visible: root.isSuperAdmin && client.canReplaceKeys
                                        objectName: "oauthReplaceKeysButton-" + String(client.clientId)
                                        text: "Replace keys"
                                        Accessible.name: text + ": " + String(client.name || "")
                                        size: "sm"
                                        variant: "outline"
                                        onClicked: root.openReplace(client)
                                    }

                                    DesktopButton {
                                        visible: root.isSuperAdmin && client.canRevoke
                                        objectName: "oauthRevokeButton-" + String(client.clientId)
                                        text: "Revoke"
                                        Accessible.name: text + ": " + String(client.name || "")
                                        size: "sm"
                                        variant: "destructive"
                                        onClicked: root.openRevoke(client)
                                    }
                                }
                            }
                        }
                    }
                }
            }
        }
    }

    DesktopDialog {
        id: createDialog
        objectName: "createOAuthClientDialog"
        title: root.createResult !== null ? "Client created" : "Create OAuth client"
        message: root.createResult !== null
            ? String(root.createResult.name || "") + " has the client ID " + String(root.createResult.clientId || "") + "."
            : "Register an app that signs users in to Bånder."
        confirmText: root.createResult !== null ? "Done" : (root.createBusy ? "Creating..." : "Create")
        showCancel: root.createResult === null
        danger: false

        Binding {
            target: createDialog.confirmButton
            property: "enabled"
            value: root.createResult !== null || !root.createBusy
        }

        contentComponent: Component {
            Column {
                width: parent ? parent.width : 420
                spacing: 8

                DesktopText {
                    width: parent.width
                    visible: root.createError.length > 0
                    text: root.createError
                    typeRole: DesktopTheme.text.bodySm
                    color: DesktopTheme.color.destructive
                    wrapMode: Text.WordWrap
                    elide: Text.ElideNone
                }

                Column {
                    width: parent.width
                    spacing: 8
                    visible: root.createResult !== null

                    DesktopText {
                        width: parent.width
                        text: "Copy the secret for " + String(root.createResult ? root.createResult.name : "")
                            + " now. It will not be shown again; if you lose it, rotate the secret."
                        typeRole: DesktopTheme.text.bodySm
                        color: DesktopTheme.color.warning
                        wrapMode: Text.WordWrap
                        elide: Text.ElideNone
                    }

                    DesktopTextField {
                        objectName: "createdClientSecretField"
                        accessibleName: "Client secret"
                        width: parent.width
                        readOnly: true
                        text: root.createResult ? String(root.createResult.clientSecret || "") : ""
                    }

                    Row {
                        spacing: 8
                        DesktopButton {
                            text: "Copy secret"
                            size: "sm"
                            variant: "outline"
                            onClicked: root.copyText(root.createResult ? root.createResult.clientSecret : "")
                        }
                        DesktopText {
                            text: root.copyStatus
                            typeRole: DesktopTheme.text.caption
                            color: DesktopTheme.color.mutedForeground
                        }
                    }
                }

                Column {
                    width: parent.width
                    spacing: 8
                    visible: root.createResult === null

                    DesktopTextField {
                        objectName: "oauthClientNameField"
                        width: parent.width
                        label: "Name"
                        text: root.createName
                        onTextChanged: if (text !== root.createName) root.createName = text
                    }

                    DesktopComboBox {
                        objectName: "oauthClientTypeCombo"
                        width: parent.width
                        label: "Type"
                        options: [
                            { label: "Device", value: "device" },
                            { label: "Public", value: "public" },
                            { label: "Confidential", value: "confidential" }
                        ]
                        value: root.createType
                        onOptionSelected: function(optionValue) { root.createType = optionValue }
                    }

                    DesktopText {
                        width: parent.width
                        text: root.createType === "device"
                            ? "For devices without a browser, such as TV apps. Uses the device flow; no redirect URI."
                            : (root.createType === "public"
                                ? "For apps that cannot keep a secret, such as mobile and desktop apps. Uses PKCE."
                                : "For server-side apps. Authenticates with a client secret, shown once, or with its own signing keys.")
                        typeRole: DesktopTheme.text.caption
                        color: DesktopTheme.color.mutedForeground
                        wrapMode: Text.WordWrap
                        elide: Text.ElideNone
                    }

                    Column {
                        width: parent.width
                        spacing: 4
                        visible: root.createType !== "device"

                        DesktopTextArea {
                            objectName: "oauthClientRedirectField"
                            width: parent.width
                            label: "Redirect URIs"
                            placeholderText: "https://app.baander.app/callback"
                            text: root.createRedirectText
                            onTextChanged: if (text !== root.createRedirectText) root.createRedirectText = text
                        }

                        DesktopText {
                            width: parent.width
                            text: "One per line, up to 10, without a fragment: https, http on a loopback host (any port matches), or a private-use scheme such as app.baander.tv:/callback."
                            typeRole: DesktopTheme.text.caption
                            color: DesktopTheme.color.mutedForeground
                            wrapMode: Text.WordWrap
                            elide: Text.ElideNone
                        }
                    }

                    DesktopComboBox {
                        visible: root.createType === "confidential"
                        objectName: "oauthClientAuthMethodCombo"
                        width: parent.width
                        label: "Authentication"
                        options: [
                            { label: "Client secret", value: "client_secret_post" },
                            { label: "Signing keys", value: "private_key_jwt" }
                        ]
                        value: root.createAuthMethod
                        onOptionSelected: function(optionValue) { root.createAuthMethod = optionValue }
                    }

                    DesktopText {
                        visible: root.createType === "confidential"
                        width: parent.width
                        text: root.createAuthMethod === "client_secret_post"
                            ? "Bånder generates a secret and shows it once."
                            : "The app signs each request with its private key; Bånder keeps only the public keys. Fixed once the client exists."
                        typeRole: DesktopTheme.text.caption
                        color: DesktopTheme.color.mutedForeground
                        wrapMode: Text.WordWrap
                        elide: Text.ElideNone
                    }

                    Column {
                        width: parent.width
                        spacing: 8
                        visible: root.createType === "confidential" && root.createAuthMethod === "private_key_jwt"

                        DesktopComboBox {
                            objectName: "oauthClientKeyKindCombo"
                            width: parent.width
                            label: "Key source"
                            options: [
                                { label: "Key set URL", value: "jwksUri" },
                                { label: "Inline key set", value: "jwks" }
                            ]
                            value: root.createKeyKind
                            onOptionSelected: function(optionValue) {
                                root.createKeyKind = optionValue;
                                root.createKeyValue = "";
                            }
                        }

                        DesktopTextField {
                            visible: root.createKeyKind === "jwksUri"
                            objectName: "oauthClientJwksUriField"
                            width: parent.width
                            label: "Key set URL"
                            placeholderText: "https://app.baander.app/jwks.json"
                            text: root.createKeyValue
                            onTextChanged: if (text !== root.createKeyValue) root.createKeyValue = text
                        }

                        DesktopTextArea {
                            visible: root.createKeyKind === "jwks"
                            objectName: "oauthClientJwksField"
                            width: parent.width
                            label: "Key set (JWKS)"
                            placeholderText: "{\"keys\": [...]}"
                            text: root.createKeyValue
                            onTextChanged: if (text !== root.createKeyValue) root.createKeyValue = text
                        }

                        DesktopText {
                            width: parent.width
                            text: root.createKeyKind === "jwksUri"
                                ? "An https URL on the default port. Bånder fetches the keys from it, so the app can rotate them itself."
                                : "Up to 10 public keys as a JSON Web Key Set. Give each key a kid when there are several."
                            typeRole: DesktopTheme.text.caption
                            color: DesktopTheme.color.mutedForeground
                            wrapMode: Text.WordWrap
                            elide: Text.ElideNone
                        }
                    }
                }
            }
        }

        onAccepted: {
            if (root.createResult !== null) root.closeCreate();
            else root.submitCreate();
        }
        onRejected: root.createResult = null
    }

    DesktopDialog {
        id: rotateDialog
        objectName: "rotateOAuthSecretDialog"
        title: root.rotateSecret.length > 0 ? "New client secret" : "Rotate client secret"
        message: root.rotateSecret.length > 0
            ? "The previous secret of " + String(root.rotateTarget ? root.rotateTarget.name : "") + " no longer works."
            : "Replace the secret of " + String(root.rotateTarget ? root.rotateTarget.name : "")
                + "? The current secret stops working at once, so the app cannot sign anyone in until it is configured with the new one."
        confirmText: root.rotateSecret.length > 0 ? "Done" : (root.rotateBusy ? "Rotating..." : "Rotate secret")
        danger: root.rotateSecret.length === 0

        Binding {
            target: rotateDialog.confirmButton
            property: "enabled"
            value: root.rotateSecret.length > 0 || !root.rotateBusy
        }

        contentComponent: Component {
            Column {
                width: parent ? parent.width : 420
                spacing: 8

                DesktopText {
                    width: parent.width
                    visible: root.rotateError.length > 0
                    text: root.rotateError
                    typeRole: DesktopTheme.text.bodySm
                    color: DesktopTheme.color.destructive
                    wrapMode: Text.WordWrap
                    elide: Text.ElideNone
                }

                Column {
                    width: parent.width
                    spacing: 8
                    visible: root.rotateSecret.length > 0

                    DesktopText {
                        width: parent.width
                        text: "Copy the secret for " + String(root.rotateTarget ? root.rotateTarget.name : "")
                            + " now. It will not be shown again; if you lose it, rotate the secret."
                        typeRole: DesktopTheme.text.bodySm
                        color: DesktopTheme.color.warning
                        wrapMode: Text.WordWrap
                        elide: Text.ElideNone
                    }

                    DesktopTextField {
                        objectName: "rotatedClientSecretField"
                        accessibleName: "Client secret"
                        width: parent.width
                        readOnly: true
                        text: root.rotateSecret
                    }

                    Row {
                        spacing: 8
                        DesktopButton {
                            text: "Copy secret"
                            size: "sm"
                            variant: "outline"
                            onClicked: root.copyText(root.rotateSecret)
                        }
                        DesktopText {
                            text: root.copyStatus
                            typeRole: DesktopTheme.text.caption
                            color: DesktopTheme.color.mutedForeground
                        }
                    }
                }
            }
        }

        onAccepted: {
            if (root.rotateSecret.length > 0) {
                root.rotateSecret = "";
                rotateDialog.close();
            } else {
                root.submitRotate();
            }
        }
        onRejected: root.rotateSecret = ""
    }

    DesktopDialog {
        id: replaceKeysDialog
        objectName: "replaceOAuthKeysDialog"
        title: "Replace keys"
        message: "Give " + String(root.replaceTarget ? root.replaceTarget.name : "")
            + " new public keys? Assertions signed with the current keys stop working at once, so the app cannot sign anyone in until it signs with a new key."
        confirmText: root.replaceBusy ? "Replacing..." : "Replace keys"
        danger: true

        Binding {
            target: replaceKeysDialog.confirmButton
            property: "enabled"
            value: !root.replaceBusy
        }

        contentComponent: Component {
            Column {
                width: parent ? parent.width : 420
                spacing: 8

                DesktopText {
                    width: parent.width
                    visible: root.replaceError.length > 0
                    text: root.replaceError
                    typeRole: DesktopTheme.text.bodySm
                    color: DesktopTheme.color.destructive
                    wrapMode: Text.WordWrap
                    elide: Text.ElideNone
                }

                DesktopComboBox {
                    objectName: "replaceOAuthKeyKindCombo"
                    width: parent.width
                    label: "Key source"
                    options: [
                        { label: "Key set URL", value: "jwksUri" },
                        { label: "Inline key set", value: "jwks" }
                    ]
                    value: root.replaceKind
                    enabled: !root.replaceBusy
                    onOptionSelected: function(optionValue) {
                        root.replaceKind = optionValue;
                        root.replaceValue = "";
                        root.replaceError = "";
                    }
                }

                DesktopTextField {
                    visible: root.replaceKind === "jwksUri"
                    objectName: "replaceOAuthJwksUriField"
                    width: parent.width
                    label: "Key set URL"
                    placeholderText: "https://app.baander.app/jwks.json"
                    text: root.replaceValue
                    enabled: !root.replaceBusy
                    onTextChanged: if (text !== root.replaceValue) root.replaceValue = text
                }

                DesktopTextArea {
                    visible: root.replaceKind === "jwks"
                    objectName: "replaceOAuthJwksField"
                    width: parent.width
                    label: "Key set (JWKS)"
                    placeholderText: "{\"keys\": [...]}"
                    text: root.replaceValue
                    enabled: !root.replaceBusy
                    onTextChanged: if (text !== root.replaceValue) root.replaceValue = text
                }
            }
        }

        onAccepted: root.submitReplace()
    }

    DesktopDialog {
        id: revokeDialog
        objectName: "revokeOAuthClientDialog"
        title: "Revoke client"
        message: "Revoke " + String(root.revokeTarget ? root.revokeTarget.name : "")
            + "? Every token issued to it stops working and it cannot sign anyone in again. This cannot be undone."
        confirmText: root.revokeBusy ? "Revoking..." : "Revoke"
        danger: true

        Binding {
            target: revokeDialog.confirmButton
            property: "enabled"
            value: !root.revokeBusy
        }

        contentComponent: Component {
            DesktopText {
                width: parent ? parent.width : 420
                visible: root.revokeError.length > 0
                text: root.revokeError
                typeRole: DesktopTheme.text.bodySm
                color: DesktopTheme.color.destructive
                wrapMode: Text.WordWrap
                elide: Text.ElideNone
            }
        }

        onAccepted: root.submitRevoke()
    }
}
