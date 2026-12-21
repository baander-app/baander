import QtQuick
import QtQuick.Layouts
import Baander.DesktopTheme
import Baander.Desktop.Components

/** OAuth clients tab: list clients; super admins create, rotate secrets, replace keys and revoke. */
FocusScope {
    id: root
    property var api: null
    property var auth: null

    property var clients: []
    property bool loading: false
    property string errorText: ""
    property string noticeText: ""
    property string actionError: ""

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

    readonly property bool isSuperAdmin: {
        if (!root.auth) return false;
        if (root.auth.isSuperAdmin === true) return true;
        const roles = root.auth.roles || root.auth.memberRoles || [];
        for (let i = 0; i < roles.length; ++i) {
            if (String(roles[i]) === "ROLE_SUPER_ADMIN") return true;
        }
        return false;
    }

    property alias clientRepeater: clientRepeater
    property alias createClientButton: createClientButton
    property alias createDialog: createDialog
    property alias rotateDialog: rotateDialog
    property alias replaceKeysDialog: replaceKeysDialog
    property alias revokeDialog: revokeDialog

    function apiError(response, fallback) {
        if (response && response.error && String(response.error).length > 0) return String(response.error);
        if (response && response.errorCode && String(response.errorCode).length > 0) return String(response.errorCode);
        return fallback;
    }

    function clientTypeLabel(type) {
        if (type === "device") return "Device";
        if (type === "public") return "Public";
        if (type === "confidential") return "Confidential";
        if (type === "first_party") return "First party";
        return String(type || "");
    }

    function authMethodLabel(method) {
        if (method === "client_secret_post") return "Client secret";
        if (method === "private_key_jwt") return "Signing keys";
        if (method === "none") return "None";
        return String(method || "");
    }

    function formatDate(iso) {
        if (!iso) return "—";
        const date = new Date(iso);
        return isNaN(date.getTime()) ? String(iso) : date.toLocaleDateString();
    }

    function parseRedirectUris(text) {
        const lines = String(text || "").split("\n");
        const out = [];
        for (let i = 0; i < lines.length; ++i) {
            const line = lines[i].trim();
            if (line.length > 0) out.push(line);
        }
        return out;
    }

    function authorityOf(uri, schemeLength) {
        const rest = uri.slice(schemeLength);
        const start = rest.indexOf("//") === 0 ? schemeLength + 2 : schemeLength;
        let end = uri.length;
        const slash = uri.indexOf("/", start);
        const query = uri.indexOf("?", start);
        const hash = uri.indexOf("#", start);
        if (slash >= 0) end = Math.min(end, slash);
        if (query >= 0) end = Math.min(end, query);
        if (hash >= 0) end = Math.min(end, hash);
        return uri.slice(start, end);
    }

    function redirectUriProblem(uri) {
        if (uri.length > 2000) return "Use at most 2000 characters: " + uri.slice(0, 40) + "…";
        if (uri.indexOf("#") >= 0) return "Remove the fragment: " + uri;
        const colon = uri.indexOf(":");
        if (colon <= 0) return "Not an absolute URI: " + uri;
        const scheme = uri.slice(0, colon).toLowerCase();
        const validScheme = /^[a-z][a-z0-9+.-]*$/.test(scheme);
        if (!validScheme) return "Not an absolute URI: " + uri;
        const authority = authorityOf(uri, colon + 1);
        if (authority.indexOf("@") >= 0) return "Remove the credentials: " + uri;
        if (scheme === "https") {
            if (uri.slice(colon + 1, colon + 3) !== "//" || authority.length === 0) return "Not an absolute URI: " + uri;
            return null;
        }
        if (scheme === "http") {
            if (uri.slice(colon + 1, colon + 3) !== "//" || authority.length === 0) return "Not an absolute URI: " + uri;
            let host = authority;
            if (host.charAt(0) === "[") {
                const close = host.indexOf("]");
                host = close >= 0 ? host.slice(0, close + 1) : host;
            } else {
                const portColon = host.lastIndexOf(":");
                if (portColon >= 0) host = host.slice(0, portColon);
            }
            host = host.toLowerCase();
            if (host === "localhost" || host === "127.0.0.1" || host === "[::1]") return null;
            return "Use https, or http only on a loopback host: " + uri;
        }
        if (scheme.indexOf(".") >= 0) return null;
        return "Use https, or a private-use scheme in reverse domain form such as app.baander.tv: " + uri;
    }

    function redirectUrisProblem(uris) {
        if (uris.length === 0) return "Add at least one redirect URI.";
        if (uris.length > 10) return "Use at most 10 redirect URIs.";
        for (let i = 0; i < uris.length; ++i) {
            const problem = redirectUriProblem(uris[i]);
            if (problem !== null) return problem;
        }
        return null;
    }

    function jwksUriProblem(uri) {
        const trimmed = String(uri || "").trim();
        if (!/^https:\/\//i.test(trimmed)) return "Use an https URL on the default port: " + trimmed;
        const authority = authorityOf(trimmed, 6);
        if (authority.length === 0) return "Not an absolute URL: " + trimmed;
        if (authority.indexOf("@") >= 0) return "Remove the credentials: " + trimmed;
        if (authority.indexOf("[") === 0) {
            if (authority.indexOf("]:") >= 0) return "Use an https URL on the default port: " + trimmed;
        } else if (authority.indexOf(":") >= 0) {
            return "Use an https URL on the default port: " + trimmed;
        }
        return null;
    }

    function parseJwks(text) {
        let parsed = null;
        try {
            parsed = JSON.parse(String(text || ""));
        } catch (error) {
            return null;
        }
        if (typeof parsed !== "object" || parsed === null || Array.isArray(parsed)) return null;
        if (!Array.isArray(parsed.keys) || parsed.keys.length === 0) return null;
        return parsed;
    }

    function keySourcePayload(kind, value) {
        const trimmed = String(value || "").trim();
        if (kind === "jwksUri") {
            if (trimmed.length === 0) return { payload: null, problem: "Enter the URL where the client publishes its keys." };
            const problem = jwksUriProblem(trimmed);
            return problem === null ? { payload: { jwksUri: trimmed }, problem: null } : { payload: null, problem: problem };
        }
        const jwks = parseJwks(trimmed);
        return jwks === null
            ? { payload: null, problem: "The key set must be a JSON object with a \"keys\" list." }
            : { payload: { jwks: jwks }, problem: null };
    }

    function copyText(value) {
        clipboardHelper.text = String(value || "");
        clipboardHelper.selectAll();
        clipboardHelper.copy();
        root.copyStatus = "Copied to the clipboard.";
    }

    function reload() {
        if (!root.api) {
            root.errorText = "Administrator API is not available.";
            root.loading = false;
            return;
        }
        root.loading = true;
        root.errorText = "";
        root.api.get("/api/admin/oauth/clients", function(response) {
            root.loading = false;
            if (!response || !response.ok) {
                root.clients = [];
                root.errorText = root.apiError(response, "Unable to load OAuth clients.");
                return;
            }
            const data = response.data && Array.isArray(response.data.data) ? response.data.data : [];
            root.clients = data;
        });
    }

    function reopen(dialog) {
        Qt.callLater(function() { if (!dialog.opened) dialog.open(); });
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
        if (root.createBusy) return;
        root.createError = "";
        const name = root.createName.trim();
        if (name.length === 0) {
            root.createError = "Enter a client name.";
            root.reopen(createDialog);
            return;
        }
        const payload = { name: name, type: root.createType };
        if (root.createType !== "device") {
            const uris = root.parseRedirectUris(root.createRedirectText);
            const uriProblem = root.redirectUrisProblem(uris);
            if (uriProblem !== null) {
                root.createError = uriProblem;
                root.reopen(createDialog);
                return;
            }
            payload.redirectUris = uris;
        }
        const usesKeys = root.createType === "confidential" && root.createAuthMethod === "private_key_jwt";
        if (usesKeys) {
            const source = root.keySourcePayload(root.createKeyKind, root.createKeyValue);
            if (source.payload === null) {
                root.createError = source.problem;
                root.reopen(createDialog);
                return;
            }
            payload.authMethod = "private_key_jwt";
            if (source.payload.jwksUri !== undefined) payload.jwksUri = source.payload.jwksUri;
            else payload.jwks = source.payload.jwks;
        }
        if (!root.api) {
            root.createError = "Administrator API is not available.";
            root.reopen(createDialog);
            return;
        }
        root.createBusy = true;
        root.api.post("/api/admin/oauth/clients", payload, function(response) {
            root.createBusy = false;
            if (!response || !response.ok) {
                root.createError = root.apiError(response, "Could not create the client.");
                root.reopen(createDialog);
                return;
            }
            const data = response.data && response.data.data ? response.data.data : null;
            root.noticeText = "OAuth client created.";
            root.actionError = "";
            root.reload();
            if (data && data.clientSecret !== null && data.clientSecret !== undefined) {
                root.createResult = data;
                root.copyStatus = "";
                root.reopen(createDialog);
            } else {
                createDialog.close();
            }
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
        if (root.rotateBusy || !root.rotateTarget) return;
        if (!root.api) {
            root.rotateError = "Administrator API is not available.";
            root.reopen(rotateDialog);
            return;
        }
        root.rotateBusy = true;
        root.rotateError = "";
        root.api.post("/api/admin/oauth/clients/" + encodeURIComponent(String(root.rotateTarget.clientId)) + "/rotate-secret", {}, function(response) {
            root.rotateBusy = false;
            if (!response || !response.ok) {
                root.rotateError = root.apiError(response, "Could not rotate the secret.");
                root.reopen(rotateDialog);
                return;
            }
            const data = response.data && response.data.data ? response.data.data : null;
            root.noticeText = "Client secret rotated.";
            root.actionError = "";
            root.reload();
            if (data && data.clientSecret !== null && data.clientSecret !== undefined) {
                root.rotateSecret = String(data.clientSecret);
                root.copyStatus = "";
                root.reopen(rotateDialog);
            } else {
                rotateDialog.close();
            }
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
        if (root.replaceBusy || !root.replaceTarget) return;
        const source = root.keySourcePayload(root.replaceKind, root.replaceValue);
        if (source.payload === null) {
            root.replaceError = source.problem;
            root.reopen(replaceKeysDialog);
            return;
        }
        if (!root.api) {
            root.replaceError = "Administrator API is not available.";
            root.reopen(replaceKeysDialog);
            return;
        }
        root.replaceBusy = true;
        root.replaceError = "";
        root.api.post("/api/admin/oauth/clients/" + encodeURIComponent(String(root.replaceTarget.clientId)) + "/keys", source.payload, function(response) {
            root.replaceBusy = false;
            if (!response || !response.ok) {
                root.replaceError = root.apiError(response, "Could not replace the keys.");
                root.reopen(replaceKeysDialog);
                return;
            }
            replaceKeysDialog.close();
            root.noticeText = "Client keys replaced.";
            root.actionError = "";
            root.reload();
        });
    }

    function openRevoke(client) {
        if (!client) return;
        root.revokeTarget = client;
        root.revokeBusy = false;
        root.revokeError = "";
        revokeDialog.open();
    }

    function submitRevoke() {
        if (root.revokeBusy || !root.revokeTarget) return;
        if (!root.api) {
            root.revokeError = "Administrator API is not available.";
            root.reopen(revokeDialog);
            return;
        }
        root.revokeBusy = true;
        root.revokeError = "";
        root.api.post("/api/admin/oauth/clients/" + encodeURIComponent(String(root.revokeTarget.clientId)) + "/revoke", {}, function(response) {
            root.revokeBusy = false;
            if (!response || !response.ok) {
                root.revokeError = root.apiError(response, "Could not revoke the client.");
                root.reopen(revokeDialog);
                return;
            }
            revokeDialog.close();
            root.noticeText = "Client revoked.";
            root.actionError = "";
            root.reload();
        });
    }

    Component.onCompleted: reload()

    TextEdit {
        id: clipboardHelper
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

            DesktopText {
                width: parent.width
                visible: root.actionError.length > 0
                text: root.actionError
                typeRole: DesktopTheme.text.bodySm
                color: DesktopTheme.color.destructive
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
                        model: root.clients
                        delegate: Rectangle {
                            readonly property var client: modelData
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
                                            text: root.clientTypeLabel(client.type)
                                            typeRole: DesktopTheme.text.bodySm
                                            color: DesktopTheme.color.foreground
                                            elide: Text.ElideRight
                                        }

                                        DesktopText {
                                            width: parent.width
                                            visible: client.type === "confidential"
                                            text: root.authMethodLabel(client.authMethod)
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
                                        visible: root.isSuperAdmin && client.authMethod === "client_secret_post" && client.revoked !== true
                                        objectName: "oauthRotateButton-" + String(client.clientId)
                                        text: "Rotate secret"
                                        size: "sm"
                                        variant: "outline"
                                        onClicked: root.openRotate(client)
                                    }

                                    DesktopButton {
                                        visible: root.isSuperAdmin && client.authMethod === "private_key_jwt" && client.revoked !== true
                                        objectName: "oauthReplaceKeysButton-" + String(client.clientId)
                                        text: "Replace keys"
                                        size: "sm"
                                        variant: "outline"
                                        onClicked: root.openReplace(client)
                                    }

                                    DesktopButton {
                                        visible: root.isSuperAdmin && client.type !== "first_party" && client.revoked !== true
                                        objectName: "oauthRevokeButton-" + String(client.clientId)
                                        text: "Revoke"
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
