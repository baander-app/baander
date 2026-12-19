import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/** Shared movie/series/episode credits list with paging and person links. */
Item {
    id: root
    property var credits: []
    property bool loading: false
    property string errorMessage: ""
    property var meta: ({})
    property string title: "Credits"
    property bool showPaging: true

    readonly property bool hasError: errorMessage.length > 0
    readonly property int count: credits ? credits.length : 0
    readonly property alias stateView: stateViewItem
    readonly property alias repeater: creditsRepeater
    readonly property alias previousButton: previousButtonItem
    readonly property alias nextButton: nextButtonItem
    readonly property alias titleText: titleLabel

    signal retryRequested()
    signal pageRequested(int page)
    signal personRequested(string publicId)

    visible: true

    function creditName(credit) {
        return credit && credit.name ? String(credit.name) : "Unknown";
    }

    function creditRoleText(credit) {
        if (!credit) return "";
        const role = credit.role && typeof credit.role === "object" ? credit.role : credit;
        const job = role.job ? String(role.job) : "";
        const roleName = role.role && typeof role.role === "string" ? role.role : "";
        const character = role.characterName ? String(role.characterName) : "";
        const credited = role.creditedName ? String(role.creditedName) : "";
        let label = job || roleName;
        if (character.length > 0) label += (label.length > 0 ? " as " : "") + character;
        if (credited.length > 0) label += " (credited as " + credited + ")";
        return label;
    }

    function creditLabelWithRole(credit) {
        const role = credit && credit.role && typeof credit.role === "object" ? credit.role : {};
        const job = role.job ? String(role.job) : (role.role ? String(role.role) : "");
        const character = role.characterName ? " as " + String(role.characterName) : "";
        const credited = role.creditedName ? " (credited as " + String(role.creditedName) + ")" : "";
        return job + character + credited;
    }

    function openPerson(publicId) {
        if (!publicId) return;
        root.personRequested(String(publicId));
    }

    implicitHeight: column.implicitHeight
    height: implicitHeight

    Column {
        id: column
        width: parent.width
        spacing: 10

        DesktopText {
            id: titleLabel
            text: root.title
            typeRole: DesktopTheme.text.subtitle
            color: DesktopTheme.color.foreground
        }

        MediaStateView {
            id: stateViewItem
            width: parent.width
            loading: root.loading
            errorMessage: root.errorMessage
            empty: !root.loading && !root.hasError && root.count === 0
            emptyTitle: "No credits available."
            loadingText: "Loading credits…"
            onRetryRequested: root.retryRequested()
        }

        Flow {
            width: parent.width
            spacing: 12
            visible: !root.loading && !root.hasError && root.count > 0

            Repeater {
                id: creditsRepeater
                model: root.credits || []
                delegate: Rectangle {
                    id: creditCard
                    width: 240
                    height: 64
                    radius: DesktopTheme.radius.md
                    color: creditMouse.containsMouse ? DesktopTheme.color.highlight : "transparent"

                    readonly property var credit: modelData
                    readonly property string personId: credit && credit.personPublicId
                        ? String(credit.personPublicId) : ""

                    MouseArea {
                        id: creditMouse
                        anchors.fill: parent
                        hoverEnabled: true
                        cursorShape: Qt.PointingHandCursor
                        onClicked: root.openPerson(creditCard.personId)
                    }

                    Row {
                        anchors.fill: parent
                        anchors.margins: 6
                        spacing: 10

                        DesktopArtwork {
                            width: 38
                            height: 52
                            radius: DesktopTheme.radius.sm
                            source: creditCard.credit && creditCard.credit.profileUrl
                                ? String(creditCard.credit.profileUrl) : ""
                            iconName: "artists"
                            iconSize: 16
                        }

                        Column {
                            width: Math.max(0, parent.width - 48)
                            anchors.verticalCenter: parent.verticalCenter
                            spacing: 2

                            DesktopText {
                                width: parent.width
                                text: root.creditName(creditCard.credit)
                                typeRole: DesktopTheme.text.bodySm
                                font.weight: 500
                                color: DesktopTheme.color.foreground
                                elide: Text.ElideRight
                            }

                            DesktopText {
                                width: parent.width
                                text: root.creditLabelWithRole(creditCard.credit)
                                typeRole: DesktopTheme.text.caption
                                color: DesktopTheme.color.mutedForeground
                                elide: Text.ElideRight
                            }
                        }
                    }
                }
            }
        }

        Row {
            width: parent.width
            spacing: 8
            visible: root.showPaging && !root.loading && !root.hasError
                     && Number(root.meta && root.meta.last_page) > 1

            DesktopButton {
                id: previousButtonItem
                text: "Previous"
                size: "sm"
                variant: "ghost"
                enabled: Number(root.meta.current_page || 1) > 1
                onClicked: root.pageRequested(Number(root.meta.current_page || 1) - 1)
            }

            DesktopText {
                anchors.verticalCenter: parent.verticalCenter
                text: String(Number(root.meta && root.meta.current_page) || 1)
                    + " / " + String(Number(root.meta && root.meta.last_page) || 1)
                typeRole: DesktopTheme.text.caption
                color: DesktopTheme.color.mutedForeground
            }

            DesktopButton {
                id: nextButtonItem
                text: "Next"
                size: "sm"
                variant: "ghost"
                enabled: Number(root.meta.current_page || 1) < Number(root.meta.last_page || 1)
                onClicked: root.pageRequested(Number(root.meta.current_page || 1) + 1)
            }
        }
    }
}
