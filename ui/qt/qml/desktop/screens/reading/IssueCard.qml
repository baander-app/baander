import QtQuick

/** An issue among the others of its title, or under Continue Reading, where a click on the cover goes on reading. */
ReadingCard {
    id: root
    property var client: null
    property var router: null
    /** Whether the issue stands among those of other titles. */
    property bool continues: false
    /** Whether the issues around it are of several titles, though a click only previews it. */
    property bool namesTitle: false

    readonly property alias actions: actions

    name: root.continues || root.namesTitle ? root.issue.publication.title : root.issue.name
    // The year would be the part that an ellipsis cuts off.
    nameLines: root.continues || root.namesTitle ? 1 : 2
    lines: root.continues ? [root.issue.issueLine, root.issue.progressText]
        : [root.namesTitle ? root.issue.issueLine : "", root.issue.caption, root.issue.problemText, root.issue.progressText]
    isRead: root.issue.isRead
    actText: root.continues ? root.issue.openText : ""
    positionKey: (root.continues ? "continue:" : "issue:") + root.itemId

    onOpened: actions.open()
    onActed: actions.open()
    onMenuRequested: (x, y) => actions.openMenu(root, x, y)

    IssueActions {
        id: actions
        client: root.client
        router: root.router
        issue: root.issue
    }
}
