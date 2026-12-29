import QtQuick
import QtQuick.Layouts
import Baander.DesktopTheme
import Baander.Desktop.Components

/** The titles and issues that the general search finds by name. */
Column {
    id: root
    /** The `ClientRead` of `search.reading`. */
    required property var read
    property string words: ""
    property var client: null
    property var router: null

    readonly property var found: !root.read.loading && root.read.errorMessage.length === 0 && root.read.value
        ? root.read.value : ({ titles: [], issues: [], message: "" })
    readonly property bool any: root.found.titles.length > 0 || root.found.issues.length > 0
    readonly property alias stateView: stateView
    readonly property alias titleCards: titleCards
    readonly property alias issueCards: issueCards
    readonly property alias message: message

    spacing: 14

    component Heading: RowLayout {
        id: heading
        property string title: ""
        property string linkText: ""
        property alias linkName: headingLink.objectName
        signal linked()

        width: parent.width
        spacing: 8

        DesktopText {
            Layout.fillWidth: true
            text: heading.title
            heading: true
            typeRole: DesktopTheme.text.subtitle
        }

        DesktopButton {
            id: headingLink
            text: heading.linkText
            variant: "link"
            size: "sm"
            onClicked: heading.linked()
        }
    }

    MediaStateView {
        id: stateView
        width: parent.width
        loading: root.read.loading
        errorMessage: root.read.errorMessage
        loadingText: "Searching titles and issues…"
        onRetryRequested: root.read.retry()
    }

    Column {
        width: parent.width
        spacing: 10
        visible: root.found.titles.length > 0

        Heading {
            title: "Titles"
            linkName: "searchAllTitlesLink"
            linkText: "All matching titles"
            onLinked: root.router.navigate(ReadingRoutes.titlesNamed(root.words))
        }

        Flow {
            width: parent.width
            spacing: 16

            ArrowGroup {}

            Repeater {
                id: titleCards
                model: DesktopRowModel { items: root.found.titles }
                delegate: PublicationCard {
                    publication: JSON.parse(model.json)
                    router: root.router
                }
            }
        }
    }

    Column {
        width: parent.width
        spacing: 10
        visible: !stateView.active

        Heading {
            visible: root.any
            title: "Issues"
            linkName: "searchPagesLink"
            linkText: "Search inside the issues"
            onLinked: root.router.navigate(ReadingRoutes.pagesWith(root.words))
        }

        DesktopText {
            id: message
            objectName: "searchReadingMessage"
            width: parent.width
            visible: text.length > 0
            text: root.found.message
            color: DesktopTheme.color.mutedForeground
            fit: "wrap"
        }

        DesktopTextLink {
            objectName: "searchPagesInstead"
            visible: !root.any
            text: "Search inside the issues"
            onClicked: root.router.navigate(ReadingRoutes.pagesWith(root.words))
        }

        Flow {
            width: parent.width
            spacing: 16

            ArrowGroup {}

            Repeater {
                id: issueCards
                model: DesktopRowModel { items: root.found.issues }
                delegate: IssueCard {
                    issue: JSON.parse(model.json)
                    namesTitle: true
                    client: root.client
                    router: root.router
                }
            }
        }
    }
}
