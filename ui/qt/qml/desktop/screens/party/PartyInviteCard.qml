import QtQuick
import QtQuick.Layouts
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * The link of a party, which every member may pass on, and for its host a search of people to invite by name,
 * over the invited people who are not in the party.
 */
DesktopCard {
    id: root
    property var client: typeof desktopClient !== "undefined" ? desktopClient : null
    property string partyId: ""
    property bool isHost: false
    /** The name that is searched, which follows the field once the typing pauses. */
    property string searched: ""
    /** An invitation is being sent or withdrawn, or the list does not have it yet. */
    readonly property bool busy: actions.busy || sentRead.refreshing
    /** Why the last invitation was not sent, and to whom. */
    property string inviteError: ""
    property string refusedUserId: ""
    property string withdrawError: ""
    readonly property alias sent: sentRead.rows
    readonly property string sentError: sentRead.errorMessage.length > 0 ? sentRead.errorMessage : sentRead.refreshError
    readonly property alias link: link
    readonly property alias searchField: searchField
    readonly property alias people: peopleRepeater
    readonly property alias sentList: sentRepeater
    readonly property string searchState: people.loading ? "loading" : people.failureCode === "search_too_short" ? "short"
        : people.errorMessage.length > 0 ? "failed" : people.empty ? "nobody" : "found"

    title: "Invite"

    /** Reads the people who were invited again. */
    function refresh() { sentRead.refresh(); }

    /** `failed` gets the reason of a refusal. The list is read again after one too, for the person may have joined. */
    function act(name, userId, failed) {
        root.clearErrors();
        actions.call(name, { publicId: root.partyId, userId: userId }, function(reply) {
            if (!reply.ok) failed(reply.error);
            root.refresh();
        });
    }

    function invite(userId) {
        root.act("party.invite", userId, error => {
            root.inviteError = error;
            root.refusedUserId = userId;
        });
    }

    function withdraw(userId) {
        root.act("party.withdrawInvitation", userId, error => root.withdrawError = error);
    }

    function clearErrors() {
        root.inviteError = "";
        root.refusedUserId = "";
        root.withdrawError = "";
    }

    /** A changed list makes every row anew, and the Withdraw that had the keyboard is gone with its row. */
    function keepWithdrawFocus() {
        if (!sentPeople.activeFocus) return;
        const kept = root.sent.findIndex(person => person.userId === sentPeople.userId);
        const row = sentRepeater.itemAt(kept >= 0 ? kept : Math.min(sentPeople.index, sentRepeater.count - 1));
        (row ? row.withdrawButton : searchField).forceActiveFocus();
    }

    onPartyIdChanged: root.clearErrors()
    onSentChanged: Qt.callLater(root.keepWithdrawFocus)

    ClientActions {
        id: actions
        client: root.client
    }

    Timer {
        id: pause
        interval: 250
        onTriggered: root.searched = searchField.text
    }

    Column {
        width: parent.width
        spacing: 8

        PartyLinkField {
            id: link
            width: parent.width
            client: root.client
            partyId: root.partyId
            label: "Party link"
        }

        Column {
            width: parent.width
            spacing: 8
            visible: root.isHost

            ClientRead {
                id: people
                client: root.client
                name: "party.people"
                parameters: ({ q: root.searched, publicId: root.partyId })
                active: root.isHost
            }

            ClientRead {
                id: sentRead
                client: root.client
                name: "party.sentInvitations"
                parameters: ({ publicId: root.partyId })
                active: root.isHost && root.partyId.length > 0
            }

            DesktopText {
                width: parent.width
                text: "Find people by name"
                typeRole: DesktopTheme.text.caption
                color: DesktopTheme.color.mutedForeground
            }

            DesktopTextField {
                id: searchField
                objectName: "partyPeopleSearch"
                width: parent.width
                Accessible.name: "Find people by name"
                onTextChanged: pause.restart()
            }

            DesktopText {
                objectName: "partyPeopleState"
                width: parent.width
                visible: root.searchState !== "found"
                text: root.searchState === "loading" ? "Searching…"
                    : root.searchState === "nobody" ? "Nobody has a name like that." : people.errorMessage
                typeRole: DesktopTheme.text.bodySm
                color: root.searchState === "failed" ? DesktopTheme.color.destructive : DesktopTheme.color.mutedForeground
                wrapMode: Text.WordWrap
                elide: Text.ElideNone
            }

            Repeater {
                id: peopleRepeater
                model: root.searchState === "found" ? people.rows : []

                delegate: Column {
                    id: person
                    readonly property string userId: modelData.userId
                    width: parent.width
                    spacing: 2

                    RowLayout {
                        width: parent.width
                        spacing: 8

                        DesktopText {
                            Layout.fillWidth: true
                            Layout.minimumWidth: 0
                            text: modelData.displayName
                            typeRole: DesktopTheme.text.bodySm
                            color: DesktopTheme.color.cardForeground
                            elide: Text.ElideRight
                        }

                        DesktopText {
                            Layout.preferredHeight: DesktopTheme.scaled(28)
                            verticalAlignment: Text.AlignVCenter
                            visible: modelData.inParty
                            text: "In the party"
                            typeRole: DesktopTheme.text.caption
                            color: DesktopTheme.color.mutedForeground
                        }

                        DesktopButton {
                            objectName: "partyInvite-" + person.userId
                            visible: !modelData.inParty
                            text: modelData.invited ? "Invited" : "Invite"
                            Accessible.name: text + ": " + modelData.displayName
                            size: "sm"
                            variant: "outline"
                            enabled: !root.busy && !modelData.invited
                            onClicked: root.invite(person.userId)
                        }
                    }

                    DesktopText {
                        width: parent.width
                        visible: root.refusedUserId === person.userId
                        text: "Could not invite " + modelData.displayName + ": " + root.inviteError
                        typeRole: DesktopTheme.text.caption
                        color: DesktopTheme.color.destructive
                        wrapMode: Text.WordWrap
                        elide: Text.ElideNone
                    }
                }
            }

            DesktopText {
                objectName: "partySentInvitationsLabel"
                width: parent.width
                visible: root.sent.length > 0
                text: "Invited"
                typeRole: DesktopTheme.text.caption
                color: DesktopTheme.color.mutedForeground
            }

            FocusScope {
                id: sentPeople
                /** Whose Withdraw had the keyboard last, and where in the list. */
                property string userId: ""
                property int index: 0
                width: parent.width
                height: sentColumn.height

                Column {
                    id: sentColumn
                    width: parent.width
                    spacing: 8

                    Repeater {
                        id: sentRepeater
                        model: root.sent

                        delegate: RowLayout {
                            readonly property alias withdrawButton: withdrawButton
                            width: parent.width
                            spacing: 8

                            DesktopText {
                                Layout.fillWidth: true
                                Layout.minimumWidth: 0
                                text: modelData.displayName
                                typeRole: DesktopTheme.text.bodySm
                                color: DesktopTheme.color.cardForeground
                                elide: Text.ElideRight
                            }

                            DesktopText {
                                objectName: "partyInvitationMark-" + modelData.userId
                                visible: text.length > 0
                                text: modelData.mark
                                typeRole: DesktopTheme.text.caption
                                color: DesktopTheme.color.mutedForeground
                            }

                            DesktopButton {
                                id: withdrawButton
                                objectName: "partyWithdraw-" + modelData.userId
                                text: "Withdraw"
                                Accessible.name: text + ": " + modelData.displayName
                                size: "sm"
                                variant: "ghost"
                                enabled: !root.busy
                                onClicked: root.withdraw(modelData.userId)
                                onActiveFocusChanged: {
                                    if (!activeFocus) return;
                                    sentPeople.userId = modelData.userId;
                                    sentPeople.index = index;
                                }
                            }
                        }
                    }
                }
            }

            DesktopText {
                objectName: "partySentInvitationsError"
                width: parent.width
                visible: root.sentError.length > 0
                text: "Could not read whom you invited: " + root.sentError
                typeRole: DesktopTheme.text.caption
                color: DesktopTheme.color.destructive
                wrapMode: Text.WordWrap
                elide: Text.ElideNone
            }

            DesktopText {
                objectName: "partyWithdrawError"
                width: parent.width
                visible: root.withdrawError.length > 0
                text: "Could not withdraw the invitation: " + root.withdrawError
                typeRole: DesktopTheme.text.caption
                color: DesktopTheme.color.destructive
                wrapMode: Text.WordWrap
                elide: Text.ElideNone
            }
        }
    }
}
