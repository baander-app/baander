import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/** An ended party's recap, with saving a jam's songs as the caller's own playlist. */
FocusScope {
    id: root
    property var client: typeof desktopClient !== "undefined" ? desktopClient : null
    property string sessionId: ""
    property bool endedByAdministrator: false
    property string playlistName: ""

    readonly property string state: root.sessionId.length === 0 ? "idle"
        : recapRead.loading ? "loading" : root.recap !== null ? "ready" : "error"
    readonly property alias errorMessage: recapRead.errorMessage
    property string actionError: ""
    property string notice: ""
    readonly property alias recap: recapRead.value
    /** What `party.saveRecap` answered, or null while the recap is not saved. */
    property var savedResult: null
    property string pendingAction: ""

    readonly property alias items: recapRead.rows
    readonly property bool canSavePlaylist: root.recap !== null && root.recap.canSave && root.savedResult === null

    readonly property alias titleText: titleText
    readonly property alias playlistNameInput: playlistNameInput
    readonly property alias saveButton: saveButton
    readonly property alias closeButton: closeButton
    readonly property alias errorState: errorState
    readonly property alias itemsRepeater: itemsRepeater
    /** What the panel takes to show all of it. */
    readonly property real contentHeight: content.y + content.implicitHeight

    signal closeRequested()

    function focusInitial() {
        if (root.playlistNameInput.visible) root.playlistNameInput.focusInput();
        else if (root.closeButton.visible) root.closeButton.forceActiveFocus();
        else root.forceActiveFocus();
    }

    function reload() {
        root.forget();
        recapRead.retry();
    }

    function forget() {
        root.savedResult = null;
        root.actionError = "";
        root.notice = "";
    }

    function savePlaylist(name) {
        if (!root.canSavePlaylist || root.pendingAction.length > 0) return;
        root.actionError = "";
        root.notice = "";
        root.pendingAction = "save";
        actions.call("party.saveRecap", { publicId: root.sessionId, name: name }, function(reply) {
            root.pendingAction = "";
            if (!reply.ok) {
                root.actionError = reply.code === "name_missing" ? reply.error : "The playlist could not be saved: " + reply.error;
                return;
            }
            root.savedResult = reply.value;
            root.notice = reply.value.message;
        });
    }

    /** Saving also leaves out the songs that the user cannot see. */
    function markText(item) {
        return root.savedResult !== null && root.savedResult.unavailable.indexOf(item.publicId) >= 0 ? "Unavailable" : item.mark;
    }

    SettingsDates { id: dates }

    ClientRead {
        id: recapRead
        client: root.client
        name: root.sessionId.length > 0 ? "party.recap" : ""
        parameters: ({ publicId: root.sessionId })
        // A name that the person has begun stays.
        onDataChanged: if (root.recap !== null && root.playlistName.length === 0) root.playlistName = "Jam on " + dates.day(root.recap.endedAt)
    }

    ClientActions {
        id: actions
        client: root.client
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
            id: content
            x: 24
            y: 20
            width: Math.max(0, parent.width - 48)
            spacing: 12

            DesktopText {
                id: titleText
                width: parent.width
                text: root.endedByAdministrator ? "An administrator ended the party." : "The party has ended."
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
                title: "What played could not be loaded."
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
                    text: "What played"
                    typeRole: DesktopTheme.text.label
                    color: DesktopTheme.color.mutedForeground
                }

                DesktopText {
                    width: parent.width
                    visible: root.items.length === 0
                    text: "Nothing played in this party."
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
                                visible: text.length > 0
                                text: itemData.addedByLine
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
                anchors.right: parent.right
                text: "Close"
                size: "sm"
                variant: "ghost"
                onClicked: root.closeRequested()
            }

            Item { width: 1; height: 16 }
        }
    }

    onSessionIdChanged: {
        root.forget();
        root.playlistName = "";
    }
}
