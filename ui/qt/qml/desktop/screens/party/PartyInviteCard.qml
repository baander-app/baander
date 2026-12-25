import QtQuick
import QtQuick.Layouts
import Baander.DesktopTheme
import Baander.Desktop.Components

/** The link of a party, which every member may pass on, and for its host a search of people to invite by name. */
DesktopCard {
    id: root
    property var client: typeof desktopClient !== "undefined" ? desktopClient : null
    property string partyId: ""
    property bool isHost: false
    /** The name that is searched, which follows the field once the typing pauses. */
    property string searched: ""
    /** Each person who was invited here, `pending`, `invited` or `failed` by the user's ID. */
    property var invitations: ({})
    readonly property alias link: link
    readonly property alias searchField: searchField
    readonly property alias people: peopleRepeater
    readonly property string searchState: people.loading ? "loading" : people.failureCode === "search_too_short" ? "short"
        : people.errorMessage.length > 0 ? "failed" : people.empty ? "nobody" : "found"

    title: "Invite"

    function invite(userId) {
        root.mark(userId, "pending");
        actions.call("party.invite", { publicId: root.partyId, userId: userId }, function(reply) {
            root.mark(userId, reply.ok ? "invited" : "failed");
        });
    }

    function mark(userId, status) {
        root.invitations = Object.assign({}, root.invitations, { [userId]: status });
    }

    onPartyIdChanged: root.invitations = {}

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
                    readonly property string status: root.invitations[person.userId] || ""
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
                            text: person.status === "invited" ? "Invited" : "Invite"
                            Accessible.name: text + ": " + modelData.displayName
                            size: "sm"
                            variant: "outline"
                            enabled: person.status !== "pending" && person.status !== "invited"
                            onClicked: root.invite(person.userId)
                        }
                    }

                    DesktopText {
                        width: parent.width
                        visible: person.status === "failed"
                        text: modelData.displayName + " could not be invited. Try again."
                        typeRole: DesktopTheme.text.caption
                        color: DesktopTheme.color.destructive
                        wrapMode: Text.WordWrap
                        elide: Text.ElideNone
                    }
                }
            }
        }
    }
}
