import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/** The issues of one title under their years, in the order that the member has chosen for all titles of its kind, or the unread ones alone. */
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
    /** `magazine` or `comic`, each with an order of its own. Most titles are the first, whose issues are asked for beside the title. */
    readonly property string kind: root.publication ? root.publication.kind : "magazine"
    /** How the account looks at the issues of such titles on this device, or null for a moment at the start. */
    readonly property var view: viewWatch.state || null
    /** A single issue has no order, but one that is left out has to come back. */
    readonly property bool offersView: root.view !== null && root.publication !== null && (root.publication.issueCount > 1 || root.view.unread)

    readonly property alias titleRead: titleRead
    readonly property alias issues: issuesRead
    readonly property alias years: years
    readonly property alias header: header
    readonly property alias continueButton: continueButton
    readonly property alias favoriteButton: favoriteButton
    readonly property alias moreButton: moreButton
    readonly property alias titleMenu: titleMenu
    readonly property alias orderBox: orderBox
    readonly property alias unreadButton: unreadButton
    readonly property alias showAllButton: showAllButton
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

    /** Changes the order or the filter, which begin at the first page. */
    function look(view) {
        actions.call("reading.setIssueView", Object.assign({ kind: root.kind }, view));
        root.show(1);
    }

    Component.onCompleted: root.readRoute()

    ClientWatch {
        id: viewWatch
        client: root.client
        name: "reading.issueView"
        parameters: ({ kind: root.kind })
    }

    ClientActions {
        id: actions
        client: root.client
    }

    PublicationMenu {
        id: titleMenu
        publication: root.publication || ({})
    }

    ClientRead {
        id: titleRead
        client: root.client
        name: "reading.publication"
        parameters: ({ publicationId: root.publicationId, dates: SystemDates.words })
    }

    ClientRead {
        id: issuesRead
        client: root.client
        name: root.view !== null ? "reading.issuesByYear" : ""
        parameters: ({ publicationId: root.publicationId, order: root.view?.order, unread: root.view?.unread, dates: SystemDates.words })
    }

    // The issue that the member read last, for a title of which one was begun.
    ClientWatch {
        id: begunWatch
        client: root.client
        name: root.publication ? "reading.begunIssue" : ""
        parameters: ({ publicationId: root.publicationId, startedCount: root.publication ? root.publication.startedCount : 0, dates: SystemDates.words })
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
        // The button that goes on with an issue can be what gets the focus back.
        ready: root.view !== null && !titleRead.loading && !issuesRead.loading && begunWatch.state?.loading !== true
            && (root.publication === null || begunWatch.state !== null)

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
                    onMenuRequested: (x, y) => {
                        if (!root.publication) return;
                        const at = header.mapToItem(moreButton, x, y);
                        titleMenu.openAt(moreButton, at.x, at.y);
                    }

                    DesktopButton {
                        id: continueButton
                        objectName: "titleContinue"
                        readonly property string positionKey: "continue"
                        readonly property var offer: begunWatch.state && begunWatch.state.value ? begunWatch.state.value.offer || null : null
                        visible: continueButton.offer !== null
                        text: continueButton.offer !== null ? continueButton.offer.text : ""
                        variant: "primary"
                        onClicked: root.router.navigate(ReadingRoutes.issue(continueButton.offer.issueId))
                    }

                    DesktopButton {
                        id: unreadButton
                        objectName: "titleUnread"
                        visible: root.offersView
                        text: root.view ? root.view.unreadLabel : ""
                        variant: "ghost"
                        twoState: true
                        checked: root.view !== null && root.view.unread
                        onClicked: root.look({ unread: !root.view.unread })
                    }

                    DesktopComboBox {
                        id: orderBox
                        objectName: "titleOrder"
                        visible: root.offersView
                        accessibleName: "Order"
                        width: 150
                        options: root.view ? root.view.orderChoices : []
                        value: root.view ? root.view.order : ""
                        onOptionSelected: value => root.look({ order: value })
                    }

                    DesktopButton {
                        id: favoriteButton
                        objectName: "titleFavorite"
                        visible: root.publication !== null
                        text: "Favorite"
                        variant: "ghost"
                        twoState: true
                        checked: root.publication !== null && root.publication.favorite === true
                        enabled: !ReadingTitles.busy
                        onClicked: ReadingTitles.setFavorite(root.publicationId, !favoriteButton.checked)
                    }

                    DesktopIconButton {
                        id: moreButton
                        objectName: "titleMore"
                        visible: root.publication !== null
                        iconName: "more"
                        tooltip: "Options for " + root.title
                        variant: "ghost"
                        onClicked: titleMenu.openAt(moreButton, 0, moreButton.height + 4)
                    }
                }
            }

            MediaStateView {
                id: stateView
                width: parent.width
                loading: root.view === null || titleRead.loading || issuesRead.loading
                errorTitle: titleRead.notFound ? "No longer there" : "Something went wrong"
                errorMessage: titleRead.errorMessage || issuesRead.errorMessage
                retryText: titleRead.notFound ? "" : "Try again"
                empty: issuesRead.empty
                emptyTitle: issuesRead.value ? issuesRead.value.message || "" : ""
                loadingText: "Loading issues…"
                onRetryRequested: {
                    if (titleRead.errorMessage.length > 0) titleRead.retry();
                    if (issuesRead.errorMessage.length > 0) issuesRead.retry();
                }
            }

            DesktopButton {
                id: showAllButton
                objectName: "titleShowAll"
                anchors.horizontalCenter: parent.horizontalCenter
                visible: issuesRead.empty && !stateView.loading && root.view !== null && root.view.unread
                text: "Show all issues"
                variant: "outline"
                onClicked: {
                    root.look({ unread: false });
                    root.focusInitial();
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

            MediaPager {
                id: pager
                anchors.horizontalCenter: parent.horizontalCenter
                read: issuesRead
                label: "Pages of issues"
                onPageRequested: page => root.show(page)
            }
        }
    }
}
