import QtQuick
import Baander.Theme
import Baander.Components

/** The way to a server, at the first start and from the settings: those of the network at the left, and the keys for an address at the right. */
FocusScope {
    id: root
    objectName: "serverSetupScreen"

    /** The server of this TV, empty before the first one. */
    property string serverBaseUrl: ""
    property string errorMessage: ""
    property var uiMode: typeof uiModeController !== "undefined" ? uiModeController : null
    property var discovery: typeof serverDiscovery !== "undefined" ? serverDiscovery : null

    readonly property bool canGoBack: root.serverBaseUrl.length > 0
    readonly property var foundServers: root.discovery ? root.discovery.servers : []
    // A hidden window leaves its items visible, so both are needed.
    readonly property bool onScreen: root.visible && root.Window.window !== null && root.Window.window.visible

    readonly property alias keyboard: keyboard
    readonly property alias typedText: typedText
    readonly property alias headingText: headingLabel
    readonly property alias instructionText: instructionLabel
    readonly property alias errorText: errorLabel
    readonly property alias serverRepeater: serverRepeater
    readonly property alias connectButton: connectButton
    readonly property alias switchToDesktopButton: switchToDesktopButton

    signal submitted(string url)
    signal backRequested()
    signal switchToDesktopRequested()

    function switchToDesktop() {
        if (root.uiMode && typeof root.uiMode.switchToDesktop === "function") root.uiMode.switchToDesktop();
        else root.switchToDesktopRequested();
    }

    function serverItems(): var {
        return Array.from({ length: serverRepeater.count }, (_, index) => serverRepeater.itemAt(index));
    }

    function focusInitial() {
        if (serverRepeater.count > 0) serverRepeater.itemAt(0).forceActiveFocus();
        else keyboard.focusInitial();
    }

    function submit() {
        const address = keyboard.text.trim();
        if (address.length > 0) root.submitted(address);
    }

    function choose(server) {
        keyboard.text = server.url;
        root.submit();
    }

    function goBack() {
        if (root.canGoBack) root.backRequested();
    }

    function items(): var {
        return root.serverItems().concat(keyboard.keyItems(), [connectButton, switchToDesktopButton]);
    }

    /** The first server that is found takes the focus, unless somebody uses the keys already. */
    function serversChanged() {
        if (!root.activeFocus) return;
        const untouched = keyboard.activeFocus && keyboard.activeKeyIndex === 0 && keyboard.text.length === 0;
        if (untouched && serverRepeater.count > 0 || Arrows.focused(root.items()) === null) root.focusInitial();
    }

    /** The desktop mode looks for servers with the same object, and stops it when its window goes. */
    function syncDiscovery() {
        if (!root.discovery) return;
        if (root.onScreen) root.discovery.start();
        else root.discovery.stop();
    }

    onOnScreenChanged: {
        if (!root.onScreen) {
            keyboard.clear();
            keyboard.activeKeyIndex = 0;
        }
        root.syncDiscovery();
    }
    onDiscoveryChanged: root.syncDiscovery()
    onFoundServersChanged: Qt.callLater(root.serversChanged)
    Component.onCompleted: root.syncDiscovery()
    Component.onDestruction: if (root.discovery && root.onScreen) root.discovery.stop()

    Connections {
        target: root.discovery
        ignoreUnknownSignals: true
        function onSearchingChanged() {
            if (root.onScreen && root.discovery.searching === false) Qt.callLater(root.syncDiscovery);
        }
    }

    Rectangle {
        anchors.fill: parent
        color: Theme.color.background
    }

    Column {
        id: serverColumn
        x: Theme.safeArea.horizontal
        width: Math.min(1100, addressColumn.x - 96 - x)
        anchors.verticalCenter: parent.verticalCenter

        TypeText {
            id: headingLabel
            objectName: "serverSetupHeading"
            width: parent.width
            text: "Your servers"
            typeRole: Theme.text.hero
            Accessible.role: Accessible.Heading
            Accessible.name: text
        }

        TypeText {
            id: instructionLabel
            objectName: "serverSetupInstruction"
            width: parent.width
            topPadding: 20
            bottomPadding: 40
            text: root.foundServers.length > 0 ? "Found in this network" : "Looking for servers in this network…"
            typeRole: Theme.text.body
            color: Theme.color.mutedForeground
        }

        Repeater {
            id: serverRepeater
            // As many as there is room for beside the head of the page.
            model: root.foundServers.slice(0, 6)

            delegate: SettingRow {
                required property int index
                required property var modelData
                objectName: "serverSetupServer" + index
                // Its text stands below the title of the page.
                x: -Theme.space.sm
                width: serverColumn.width + Theme.space.sm
                title: modelData.name
                subtitle: modelData.url
                subtitleLines: 1
                onActivated: root.choose(modelData)
            }
        }
    }

    Column {
        id: addressColumn
        x: root.width - Theme.safeArea.horizontal - width
        width: 840
        anchors.verticalCenter: parent.verticalCenter
        spacing: 24

        TypeText {
            text: root.discovery ? "Or type an address" : "Server address"
            typeRole: Theme.text.subtitle
        }

        TypedText {
            id: typedText
            objectName: "serverSetupAddress"
            width: parent.width
            text: keyboard.text
            placeholder: "https://"
        }

        TypeText {
            id: errorLabel
            objectName: "serverSetupError"
            width: parent.width
            visible: text.length > 0
            text: root.errorMessage
            typeRole: Theme.text.body
            color: Theme.color.destructive
            wrapMode: Text.Wrap
            maximumLineCount: 3
            Accessible.role: Accessible.AlertMessage
            Accessible.name: text
        }

        OnScreenKeyboard {
            id: keyboard
            objectName: "serverSetupKeyboard"
            width: parent.width
            layout: "address"
            columns: 9
            // Enter then sends what somebody types, and presses no key on the screen.
            onTyped: connectButton.forceActiveFocus()
        }

        Row {
            spacing: 24

            FocusButton {
                id: connectButton
                objectName: "serverSetupConnectButton"
                text: "Connect"
                variant: "primary"
                onActivated: root.submit()
            }

            FocusButton {
                id: switchToDesktopButton
                objectName: "serverSetupSwitchToDesktopButton"
                text: "Switch to desktop mode"
                onActivated: root.switchToDesktop()
            }
        }
    }

    Keys.onPressed: function(event) {
        if (event.key === Qt.Key_Escape || event.key === Qt.Key_Back) {
            root.goBack();
            event.accepted = root.canGoBack;
            return;
        }
        const items = root.items();
        const next = Arrows.next(Arrows.focused(items), items, event.key);
        if (next) next.forceActiveFocus();
        event.accepted = next !== null || keyboard.type(event);
    }
}
