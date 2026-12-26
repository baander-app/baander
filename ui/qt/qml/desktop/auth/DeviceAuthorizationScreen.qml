import QtQuick
import Baander.Desktop.Components
import Baander.DesktopTheme

AuthPage {
    id: root
    objectName: "deviceAuthorizationScreen"
    property var auth: null
    property string initialUserCode: ""
    property string code: ""
    property string localError: ""
    /** Until the server has answered. It refuses a second decision, which would hide that the first one was accepted. */
    property bool deciding: false
    signal doneRequested()
    property alias codeInput: codeField
    property alias continueButton: continueButton
    property alias approveButton: approveButton
    property alias denyButton: denyButton
    property alias startOverButton: startOverButton

    readonly property string state: root.auth ? root.auth.deviceState : "idle"
    readonly property var request: root.auth ? root.auth.deviceRequest : ({})
    readonly property string errorText: root.localError.length > 0 ? root.localError
                                        : (root.auth && root.auth.deviceError ? root.auth.deviceError : "")

    title: "Connect a device"
    step: root.state === "lookingUp" ? "idle" : root.state
    safeAnswer: denyButton
    contentItem: Column {
        spacing: 12

        // Code entry and lookup.
        Column {
            visible: root.state === "idle" || root.state === "lookingUp"
            width: parent.width
            spacing: 12

            DesktopText {
                width: parent.width
                text: "Enter the code shown on your device."
                typeRole: DesktopTheme.text.bodySm
                color: DesktopTheme.color.mutedForeground
                wrapMode: Text.WordWrap
                elide: Text.ElideNone
            }

            AuthAlert {
                objectName: "deviceErrorAlert"
                text: root.errorText.length > 0 ? root.deviceErrorText() : ""
            }

            DesktopTextField {
                id: codeField
                objectName: "deviceCodeField"
                width: parent.width
                label: "Device code"
                placeholderText: "XXXX-XXXX"
                inputMethodHints: Qt.ImhUppercaseOnly | Qt.ImhNoPredictiveText
                text: root.formatCode(root.code)
                onAccepted: root.submit()

                Connections {
                    target: codeField.input
                    function onTextEdited() { root.code = root.normalize(codeField.text); }
                }
            }

            AuthButton {
                id: continueButton
                objectName: "deviceContinueButton"
                text: root.state === "lookingUp" ? "Looking up the code…" : "Continue"
                enabled: root.code.length === 8 && root.state !== "lookingUp"
                onClicked: root.submit()
            }
        }

        // Confirm which client asks for access.
        Column {
            visible: root.state === "confirm"
            width: parent.width
            spacing: 10

            DesktopText {
                width: parent.width
                text: (root.request && root.request.clientName ? root.request.clientName : "This device")
                      + " wants to use your Bånder account."
                typeRole: DesktopTheme.text.body
                fontWeight: DesktopTheme.font.weightSemiBold
                color: DesktopTheme.color.foreground
                wrapMode: Text.WordWrap
                elide: Text.ElideNone
            }

            AuthAlert {
                tone: "notice"
                text: "Check that your device shows this code: "
                      + root.formatCode(root.normalize(root.request && root.request.userCode
                                                       ? root.request.userCode : root.code))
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

            AuthAlert {
                text: root.errorText.length > 0 ? root.deviceErrorText() : ""
            }

            AuthButton {
                id: approveButton
                objectName: "deviceApproveButton"
                text: "Approve"
                enabled: !root.deciding
                onClicked: root.decide("approve")
            }

            AuthButton {
                id: denyButton
                objectName: "deviceDenyButton"
                text: "Deny"
                primary: false
                enabled: !root.deciding
                onClicked: root.decide("deny")
            }
        }

        // Approved or denied.
        Column {
            visible: root.state === "approved" || root.state === "denied"
            width: parent.width
            spacing: 12

            AuthAlert {
                tone: "success"
                text: root.state === "approved"
                      ? "Your device is connected. You can return to your device."
                      : "You denied the request. The device was not connected."
            }

            AuthButton {
                id: startOverButton
                objectName: "deviceStartOverButton"
                visible: root.state === "denied"
                text: "Enter another code"
                primary: false
                onClicked: root.startOver()
            }

            AuthLink {
                alignCenter: true
                text: "Continue to Bånder"
                onClicked: root.doneRequested()
            }
        }
    }

    Connections {
        target: root.auth
        ignoreUnknownSignals: true
        function onOperationFinished(operation) {
            if (operation === "decideDeviceAuthorization") root.deciding = false;
        }
        function onDeviceChanged() {
            if (root.auth && root.auth.deviceState === "confirm"
                    && root.auth.deviceRequest && root.auth.deviceRequest.userCode) {
                root.code = root.normalize(root.auth.deviceRequest.userCode);
            }
        }
    }

    onAuthChanged: adoptInitialCode()
    onInitialUserCodeChanged: adoptInitialCode()
    Component.onCompleted: adoptInitialCode()

    function adoptInitialCode() {
        if (root.initialUserCode.length === 0) return;
        root.code = root.normalize(root.initialUserCode);
        if (root.code.length === 8 && root.auth && (root.state === "idle" || root.state === "lookingUp")) {
            root.auth.verifyDeviceCode(root.code);
        }
    }

    function normalize(value) {
        return String(value || "").toUpperCase().replace(/[^A-Z0-9]/g, "").slice(0, 8);
    }

    function formatCode(value) {
        if (value.length <= 4) return value;
        return value.slice(0, 4) + "-" + value.slice(4);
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

    function deviceErrorText() {
        if (root.localError.length > 0) return root.localError;
        const reason = root.auth ? root.auth.deviceErrorReason : "";
        if (reason === "device_already_processed") return "This request was already approved or denied. Start again on your device if you need a new code.";
        if (reason === "invalid_user_code" || reason === "user_code_required") return "This code is unknown or has expired. Check the code on your device, or start again there.";
        return root.errorText;
    }

    function submit() {
        if (root.state === "lookingUp") return;
        root.localError = "";
        if (root.code.length !== 8) {
            root.localError = "Enter the 8-character code shown on your device.";
            return;
        }
        if (root.auth) root.auth.verifyDeviceCode(root.code);
    }

    function decide(decision) {
        if (!root.auth) return;
        const userCode = root.request && root.request.userCode ? root.request.userCode : root.code;
        root.deciding = true;
        root.auth.decideDeviceAuthorization(userCode, decision);
    }

    function startOver() {
        root.code = "";
        root.localError = "";
        if (root.auth) root.auth.resetDeviceAuthorization();
    }
}
