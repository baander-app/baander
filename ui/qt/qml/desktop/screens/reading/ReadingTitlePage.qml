import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/** The issues of one title under their years, the newest first. */
FocusScope {
    id: root
    property var controller: typeof appController !== "undefined" ? appController : null
    property var client: typeof desktopClient !== "undefined" ? desktopClient : null
    property var router: null
    property var params: ({})
    property string route: ""
    property string routeName: "reading.publication"
    property bool selfNavigating: false

    readonly property string publicationId: String(root.params.publicId || "")
    readonly property var publication: titleRead.value
    readonly property string title: root.publication ? root.publication.title : "Title"

    readonly property alias titleRead: titleRead
    readonly property alias issues: issuesRead
    readonly property alias years: years
    readonly property alias header: header
    readonly property alias stateView: stateView
    readonly property alias pager: pager

    focus: false
    anchors.fill: parent

    function focusInitial() { root.forceActiveFocus(); }

    function readRoute() {
        const page = root.router ? Number(root.router.query.page) : 1;
        issuesRead.page = Math.max(1, Math.floor(page) || 1);
    }

    function show(page) {
        issuesRead.page = page;
        root.selfNavigating = true;
        try {
            root.router.navigate(root.router.path + (page > 1 ? "?page=" + page : ""));
        } finally {
            root.selfNavigating = false;
        }
    }

    Component.onCompleted: root.readRoute()

    ClientRead {
        id: titleRead
        client: root.client
        name: "reading.publication"
        parameters: ({ publicationId: root.publicationId, dates: ReadingDates.words })
    }

    ClientRead {
        id: issuesRead
        client: root.client
        name: "reading.issuesByYear"
        parameters: ({ publicationId: root.publicationId, dates: ReadingDates.words })
    }

    Connections {
        target: root.router
        ignoreUnknownSignals: true
        function onRouteChanged() { if (!root.selfNavigating) root.readRoute(); }
    }

    Rectangle {
        anchors.fill: parent
        color: DesktopTheme.color.background
    }

    DesktopPageScrollArea {
        anchors.fill: parent
        router: root.router
        ready: !titleRead.loading && !issuesRead.loading

        Column {
            x: DesktopTheme.layout.pageMargin
            y: DesktopTheme.layout.pageMargin
            width: Math.max(0, parent.width - 2 * x)
            spacing: 24

            Column {
                width: parent.width
                spacing: 8

                DesktopBackLink {
                    objectName: "readingBackToTitles"
                    text: "All titles"
                    path: "/reading/publications"
                    router: root.router
                }

                DesktopPageHeader {
                    id: header
                    width: parent.width
                    title: root.publication ? root.publication.title : ""
                    subtitle: root.publication ? root.publication.countsText : ""
                }
            }

            MediaStateView {
                id: stateView
                width: parent.width
                loading: titleRead.loading || issuesRead.loading
                errorTitle: titleRead.notFound ? "No longer there" : "Something went wrong"
                errorMessage: titleRead.errorMessage || issuesRead.errorMessage
                retryText: titleRead.notFound ? "" : "Try again"
                empty: issuesRead.empty
                emptyTitle: "This title has no issues"
                loadingText: "Loading issues…"
                onRetryRequested: {
                    if (titleRead.errorMessage.length > 0) titleRead.retry();
                    if (issuesRead.errorMessage.length > 0) issuesRead.retry();
                }
            }

            Repeater {
                id: years
                model: DesktopRowModel {
                    items: stateView.active ? [] : issuesRead.rows
                    keyField: "label"
                }

                delegate: Column {
                    id: year
                    readonly property var group: JSON.parse(model.json)
                    readonly property alias cards: cards
                    objectName: "readingYear-" + year.group.label
                    // Without a parent on its way out.
                    width: parent ? parent.width : 0
                    spacing: 16

                    DesktopText {
                        visible: text.length > 0
                        text: year.group.label
                        heading: true
                        typeRole: DesktopTheme.text.subtitle
                    }

                    Flow {
                        width: parent.width
                        spacing: 16

                        ArrowGroup {}

                        Repeater {
                            id: cards
                            model: DesktopRowModel { items: year.group.issues }
                            delegate: IssueCard {
                                issue: JSON.parse(model.json)
                                client: root.client
                                router: root.router
                            }
                        }
                    }
                }
            }

            ReadingPager {
                id: pager
                anchors.horizontalCenter: parent.horizontalCenter
                read: issuesRead
                label: "Pages of issues"
                onPageRequested: page => root.show(page)
            }
        }
    }
}
