import QtQuick

/** An issue among the others of its title, or among those of several titles. */
ReadingCard {
    id: root
    property var client: null
    property var router: null
    /** Whether the issues around it are of several titles. */
    property bool namesTitle: false

    readonly property alias actions: actions

    name: root.namesTitle ? root.issue.publication.title : root.issue.name
    // The year would be the part that an ellipsis cuts off.
    nameLines: root.namesTitle ? 1 : 2
    lines: [root.namesTitle ? root.issue.issueLine : "", root.issue.caption, root.issue.problemText, root.issue.progressText]
    isRead: root.issue.isRead
    positionKey: "issue:" + root.itemId

    onOpened: actions.open()
    onMenuRequested: (x, y) => actions.openMenu(root, x, y)

    IssueActions {
        id: actions
        client: root.client
        router: root.router
        issue: root.issue
    }
}
