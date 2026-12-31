import QtQuick

/** The pages of all issues that have the searched words, under their issues. */
FoundInFiles {
    id: root

    entries: root.answered ? root.read.value.issues.map(({ issue, pages }) => ({
        publicId: issue.publicId, name: issue.fullName, title: issue.publication.title, line: issue.designationLine, coverUrl: issue.coverUrl, finds: pages
    })) : []
    loadingText: "Searching the pages…"
    findKey: "page"
    onTitleOpened: entry => root.router.navigate(ReadingRoutes.issue(entry.publicId))
    onFindOpened: (entry, find) => root.router.navigate(ReadingRoutes.issuePage(entry.publicId, find.page, root.words))
}
