import QtQuick
import Baander.Desktop.Components
import Baander.DesktopTheme

AuthPage {
    id: root
    objectName: "oauthConsentScreen"
    property var auth: null
    property string clientId: ""
    property string requestUri: ""
    /** Until the server has answered. It refuses a second decision, which would hide that the first one was accepted. */
    property bool deciding: false
    signal doneRequested()
    property alias approveButton: approveButton
    property alias denyButton: denyButton
    property alias tryAgainButton: tryAgainButton
    property alias openLinkButton: openLinkButton

    readonly property string state: root.auth ? root.auth.authorizationState : "idle"
    readonly property var request: root.auth ? root.auth.authorizationRequest : ({})
    readonly property string redirectUri: root.auth ? root.auth.authorizationRedirectUri : ""

    title: "Allow access"
    step: root.state === "idle" || root.state === "loading" ? "" : root.state
    safeAnswer: denyButton
    contentItem: Column {
        spacing: 12

        // Checking the pushed request.
        AuthAlert {
            visible: root.state === "idle" || root.state === "loading"
            tone: "notice"
            text: "Checking the request…"
        }

        // Consent details.
        Column {
            visible: root.state === "consent"
            width: parent.width
            spacing: 10

            DesktopText {
                width: parent.width
                text: (root.request && root.request.clientName ? root.request.clientName : "This app")
                      + " wants to use your Bånder account."
                typeRole: DesktopTheme.text.body
                fontWeight: DesktopTheme.font.weightSemiBold
                color: DesktopTheme.color.foreground
                wrapMode: Text.WordWrap
                elide: Text.ElideNone
            }

            DesktopText {
                width: parent.width
                visible: text.length > 0
                text: root.clientTypeText(root.request ? root.request.clientType : "")
                typeRole: DesktopTheme.text.caption
                color: DesktopTheme.color.mutedForeground
                wrapMode: Text.WordWrap
                elide: Text.ElideNone
            }

            DesktopText {
                width: parent.width
                visible: root.request && root.request.clientType === "personal_access"
                text: "Returns to " + (root.request && root.request.redirectUri ? root.request.redirectUri : "")
                      + " on this device."
                typeRole: DesktopTheme.text.caption
                color: DesktopTheme.color.mutedForeground
                wrapMode: Text.WrapAnywhere
                elide: Text.ElideNone
            }

            DesktopText {
                width: parent.width
                text: "It will be able to:"
                typeRole: DesktopTheme.text.bodySm
                color: DesktopTheme.color.mutedForeground
            }

            Column {
                width: parent.width
                spacing: 4
                Repeater {
                    model: root.request && root.request.scopes ? root.request.scopes : []
                    delegate: DesktopText {
                        required property var modelData
                        width: parent.width
                        visible: root.scopeText(String(modelData)).length > 0
                        text: "• " + root.scopeText(String(modelData))
                        typeRole: DesktopTheme.text.bodySm
                        color: DesktopTheme.color.foreground
                        wrapMode: Text.WordWrap
                        elide: Text.ElideNone
                    }
                }
            }

            DesktopText {
                width: parent.width
                text: "Allow access only if you started this sign-in and trust this app."
                typeRole: DesktopTheme.text.caption
                color: DesktopTheme.color.mutedForeground
                wrapMode: Text.WordWrap
                elide: Text.ElideNone
            }

            AuthAlert {
                text: root.auth && root.auth.authorizationError ? root.auth.authorizationError : ""
            }

            AuthButton {
                id: approveButton
                objectName: "oauthApproveButton"
                text: "Allow"
                enabled: !root.deciding
                onClicked: root.decide("approve")
            }

            AuthButton {
                id: denyButton
                objectName: "oauthDenyButton"
                text: "Deny"
                primary: false
                enabled: !root.deciding
                onClicked: root.decide("deny")
            }
        }

        // Returning to the client.
        Column {
            visible: root.state === "leaving"
            width: parent.width
            spacing: 12

            AuthAlert {
                tone: "notice"
                text: "Returning you to the app…"
            }

            DesktopText {
                width: parent.width
                text: root.redirectUri
                typeRole: DesktopTheme.text.monoSm
                color: DesktopTheme.color.mutedForeground
                wrapMode: Text.WrapAnywhere
                elide: Text.ElideNone
            }

            AuthButton {
                id: openLinkButton
                objectName: "oauthOpenLinkButton"
                text: "Open return link"
                visible: root.redirectUri.length > 0
                onClicked: if (root.redirectUri.length > 0) Qt.openUrlExternally(root.redirectUri)
            }

            AuthLink {
                alignCenter: true
                text: "Continue to Bånder"
                onClicked: root.doneRequested()
            }
        }

        // Rejected, unsafe or failed lookup/decision.
        Column {
            visible: root.state === "rejected" || root.state === "unsafeRedirect" || root.state === "failed"
            width: parent.width
            spacing: 12

            AuthAlert {
                objectName: "oauthErrorAlert"
                text: root.state === "unsafeRedirect"
                      ? "The server answered with an unexpected return address, so you were not sent back to the app. Close this page and start signing in again from the app."
                      : root.rejectionText()
            }

            AuthButton {
                id: tryAgainButton
                objectName: "oauthTryAgainButton"
                text: "Try again"
                primary: false
                visible: root.state !== "rejected"
                onClicked: if (root.auth) root.auth.lookupAuthorization(root.clientId, root.requestUri)
            }
        }
    }

    Connections {
        target: root.auth
        ignoreUnknownSignals: true
        function onOperationFinished(operation) {
            if (operation === "decideAuthorization") root.deciding = false;
        }
    }

    function clientTypeText(type) {
        if (type === "public") return "App on your device";
        if (type === "confidential") return "Web service";
        if (type === "personal_access") return "Your personal access client";
        return "";
    }

    function scopeText(scope) {
        switch (scope) {
        case "profile": return "See your name and profile";
        case "email": return "See your email address";
        case "library": return "Browse and play your library, and control playback on your devices";
        case "playlist": return "See, create and change your playlists";
        case "preferences": return "See and change your playback, audio, equalizer and subtitle settings";
        case "live": return "Get live updates about your library and account as they happen";
        default: return "";
        }
    }

    function rejectionText() {
        if (root.auth === null) return "This sign-in request is not valid.";
        const code = root.auth.authorizationErrorCode;
        if (code === "invalid_request_uri") return "This sign-in request has expired or was already used. Start again from the app.";
        if (code === "invalid_scope") return "This sign-in request asks for no access Bånder can give. Start again from the app.";
        return root.auth.authorizationError && root.auth.authorizationError.length > 0
               ? root.auth.authorizationError
               : "This sign-in request is not valid, so you can't continue. Go back to the app and try again.";
    }

    function decide(decision) {
        if (!root.auth) return;
        root.deciding = true;
        root.auth.decideAuthorization(root.clientId, root.requestUri, decision);
    }

    onAuthChanged: maybeLookup()
    onClientIdChanged: maybeLookup()
    onRequestUriChanged: maybeLookup()
    Component.onCompleted: maybeLookup()

    function maybeLookup() {
        if (!root.auth || root.clientId.length === 0 || root.requestUri.length === 0) return;
        if (root.auth.authorizationState === "loading" || root.auth.authorizationState === "consent") return;
        root.auth.lookupAuthorization(root.clientId, root.requestUri);
    }
}
