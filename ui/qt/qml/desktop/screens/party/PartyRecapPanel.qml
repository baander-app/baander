import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/** An ended party's recap, with saving a jam's songs as the caller's own playlist. */
FocusScope {
    id: root
    property var api: typeof desktopApi !== "undefined" ? desktopApi : null
    property var controller: null
    property var auth: typeof desktopAuth !== "undefined" ? desktopAuth : null
    property var router: null
    property string sessionId: ""
    property bool endedByAdministrator: false
    property string playlistName: "Party recap"

    property string state: "idle"
    property string errorMessage: ""
    property string actionError: ""
    property string notice: ""
    property var recap: null
    property var savedResult: null
    property string pendingAction: ""
    property int loadGeneration: 0

    readonly property var items: root.recap && root.recap.items && Array.isArray(root.recap.items) ? root.recap.items : []
    readonly property bool canSavePlaylist: root.recap !== null && root.recap.kind === "jam"
        && root.items.length > 0 && root.savedResult === null

    readonly property alias titleText: titleText
    readonly property alias playlistNameInput: playlistNameInput
    readonly property alias saveButton: saveButton
    readonly property alias closeButton: closeButton
    readonly property alias errorState: errorState
    readonly property alias itemsRepeater: itemsRepeater

    signal closeRequested()

    function focusInitial() {
        if (root.playlistNameInput.visible) root.playlistNameInput.focusInput();
        else if (root.closeButton.visible) root.closeButton.forceActiveFocus();
        else root.forceActiveFocus();
    }

    function responseError(response) {
        if (!response) return "The request failed.";
        if (response.errorReason && String(response.errorReason).length > 0) {
            return root.reasonMessage(String(response.errorReason));
        }
        if (response.error && String(response.error).length > 0) return String(response.error);
        if (response.status) return "The server answered with status " + response.status + ".";
        return "The request failed.";
    }

    function reasonMessage(reason) {
        switch (String(reason || "")) {
        case "party_ended": return "This party has ended.";
        case "playlist_limit": return "You already own as many playlists as you may keep.";
        default: return reason ? String(reason) : "The party request failed.";
        }
    }

    function load() {
        if (!root.sessionId || String(root.sessionId).length === 0) {
            root.state = "idle";
            return;
        }
        if (!root.api) {
            root.state = "error";
            root.errorMessage = "The desktop API bridge is not connected.";
            return;
        }
        root.loadGeneration += 1;
        const generation = root.loadGeneration;
        root.state = "loading";
        root.errorMessage = "";
        root.savedResult = null;
        root.actionError = "";
        root.notice = "";
        root.api.get("/api/party/sessions/" + encodeURIComponent(root.sessionId) + "/recap", function(response) {
            if (generation !== root.loadGeneration) return;
            if (!response || response.ok !== true) {
                root.state = "error";
                root.errorMessage = root.responseError(response);
                return;
            }
            const payload = response.data && response.data.data ? response.data.data : response.data;
            if (!payload || typeof payload !== "object") {
                root.state = "error";
                root.errorMessage = "The recap answer was empty.";
                return;
            }
            root.recap = payload;
            root.state = "ready";
        });
    }

    function reload() { root.load(); }

    function savePlaylist(name) {
        if (!root.canSavePlaylist || root.pendingAction.length > 0) return;
        if (!root.api) {
            root.actionError = "The desktop API bridge is not connected.";
            return;
        }
        const playlist = String(name !== undefined && name !== null ? name : root.playlistName).trim();
        if (playlist.length === 0) {
            root.actionError = "Enter a playlist name.";
            return;
        }
        root.actionError = "";
        root.notice = "";
        root.pendingAction = "save";
        root.api.post("/api/party/sessions/" + encodeURIComponent(root.sessionId) + "/recap/playlist",
                      { name: playlist }, function(response) {
            root.pendingAction = "";
            if (!response || response.ok !== true) {
                root.actionError = "Could not save the playlist: " + root.responseError(response);
                return;
            }
            const payload = response.data && response.data.data ? response.data.data : null;
            root.savedResult = payload && typeof payload === "object"
                ? payload : { playlistId: "", saved: [], unavailable: [] };
            const savedCount = Array.isArray(root.savedResult.saved) ? root.savedResult.saved.length : 0;
            const unavailableCount = Array.isArray(root.savedResult.unavailable) ? root.savedResult.unavailable.length : 0;
            root.notice = "Saved " + savedCount + (savedCount === 1 ? " song" : " songs") + " as a playlist."
                + (unavailableCount > 0 ? " " + unavailableCount + " unavailable."
                    + (unavailableCount === 1 ? "" : "") : "");
        });
    }

    function markText(item) {
        if (!item) return "";
        if (item.mediaId === null || item.mediaId === undefined) return "Unavailable";
        if (root.savedResult && Array.isArray(root.savedResult.unavailable)
                && root.savedResult.unavailable.indexOf(String(item.publicId || "")) >= 0) {
            return "Unavailable";
        }
        if (String(item.state || "") === "skipped") return "Skipped";
        return "";
    }

    anchors.fill: parent
    focus: false
    activeFocusOnTab: true

    Rectangle {
        anchors.fill: parent
        color: DesktopTheme.color.background
    }

    DesktopScrollArea {
        anchors.fill: parent

        Column {
            x: 24
            y: 20
            width: Math.max(0, parent.width - 48)
            spacing: 12

            DesktopText {
                id: titleText
                width: parent.width
                text: root.endedByAdministrator ? "Party ended by an administrator" : "Party recap"
                typeRole: DesktopTheme.text.title
                color: DesktopTheme.color.foreground
                elide: Text.ElideRight
            }

            DesktopSpinner {
                visible: root.state === "loading"
                running: visible
                anchors.horizontalCenter: parent.horizontalCenter
            }

            DesktopErrorState {
                id: errorState
                width: parent.width
                height: Math.max(160, implicitHeight)
                visible: root.state === "error"
                title: "Could not load the recap"
                message: root.errorMessage
                onRetryRequested: root.reload()
            }

            Rectangle {
                width: parent.width
                height: actionErrorText.implicitHeight + 18
                visible: root.actionError.length > 0
                radius: DesktopTheme.radius.md
                color: DesktopTheme.color.secondary
                border.width: 1
                border.color: DesktopTheme.color.destructive

                DesktopText {
                    id: actionErrorText
                    anchors.fill: parent
                    anchors.margins: 9
                    text: root.actionError
                    typeRole: DesktopTheme.text.bodySm
                    color: DesktopTheme.color.destructive
                    wrapMode: Text.WordWrap
                    elide: Text.ElideNone
                }
            }

            Rectangle {
                width: parent.width
                height: noticeText.implicitHeight + 18
                visible: root.notice.length > 0
                radius: DesktopTheme.radius.md
                color: DesktopTheme.color.secondary
                border.width: 1
                border.color: DesktopTheme.color.border

                DesktopText {
                    id: noticeText
                    anchors.fill: parent
                    anchors.margins: 9
                    text: root.notice
                    typeRole: DesktopTheme.text.bodySm
                    color: DesktopTheme.color.foreground
                    wrapMode: Text.WordWrap
                    elide: Text.ElideNone
                }
            }

            Column {
                width: parent.width
                spacing: 8
                visible: root.state === "ready" && root.recap !== null

                DesktopText {
                    width: parent.width
                    visible: root.items.length === 0
                    text: "The party's recap is empty."
                    typeRole: DesktopTheme.text.bodySm
                    color: DesktopTheme.color.mutedForeground
                }

                Repeater {
                    id: itemsRepeater
                    model: root.items

                    delegate: Rectangle {
                        readonly property var itemData: modelData
                        width: parent.width
                        height: itemColumn.implicitHeight + 16
                        radius: DesktopTheme.radius.md
                        color: DesktopTheme.color.card
                        border.width: 1
                        border.color: DesktopTheme.color.border

                        Column {
                            id: itemColumn
                            x: 10
                            y: 8
                            width: parent.width - 20
                            spacing: 2

                            Row {
                                width: parent.width
                                spacing: 8

                                DesktopText {
                                    width: Math.max(0, parent.width - markLabel.width - 8)
                                    text: itemData ? String(itemData.title || "Item") : "Item"
                                    typeRole: DesktopTheme.text.bodySm
                                    color: DesktopTheme.color.foreground
                                    elide: Text.ElideRight
                                }

                                DesktopText {
                                    id: markLabel
                                    text: root.markText(itemData)
                                    typeRole: DesktopTheme.text.caption
                                    color: markLabel.text.length > 0 ? DesktopTheme.color.mutedForeground : "transparent"
                                }
                            }

                            DesktopText {
                                width: parent.width
                                visible: itemData && itemData.subtitle && String(itemData.subtitle).length > 0
                                text: itemData && itemData.subtitle ? String(itemData.subtitle) : ""
                                typeRole: DesktopTheme.text.caption
                                color: DesktopTheme.color.mutedForeground
                                elide: Text.ElideRight
                            }

                            DesktopText {
                                width: parent.width
                                visible: itemData && itemData.addedByName && String(itemData.addedByName).length > 0
                                text: itemData && itemData.addedByName
                                    ? (itemData.addedBy === null || itemData.addedBy === undefined
                                        ? "Added by a former member" : "Added by " + String(itemData.addedByName))
                                    : ""
                                typeRole: DesktopTheme.text.caption
                                color: DesktopTheme.color.mutedForeground
                                elide: Text.ElideRight
                            }
                        }
                    }
                }

                DesktopCard {
                    width: parent.width
                    title: "Save as playlist"
                    visible: root.canSavePlaylist

                    Row {
                        width: parent.width
                        spacing: 8

                        DesktopTextField {
                            id: playlistNameInput
                            objectName: "partyRecapPlaylistName"
                            width: Math.max(0, parent.width - saveButton.width - 8)
                            placeholderText: "Playlist name"
                            text: root.playlistName
                            maximumLength: 255
                            onTextChanged: root.playlistName = text
                        }

                        DesktopButton {
                            id: saveButton
                            objectName: "partyRecapSaveButton"
                            text: root.pendingAction === "save" ? "Saving…" : "Save"
                            size: "sm"
                            variant: "primary"
                            enabled: root.pendingAction.length === 0 && root.playlistName.trim().length > 0
                            onClicked: root.savePlaylist(root.playlistName)
                        }
                    }
                }
            }

            DesktopButton {
                id: closeButton
                objectName: "partyRecapCloseButton"
                text: "Close recap"
                size: "sm"
                variant: "ghost"
                onClicked: root.closeRequested()
            }

            Item { width: 1; height: 16 }
        }
    }

    onSessionIdChanged: {
        root.recap = null;
        root.savedResult = null;
        root.state = "idle";
        if (root.sessionId.length > 0) root.load();
    }

    Component.onCompleted: {
        if (root.sessionId.length > 0) root.load();
    }
}
