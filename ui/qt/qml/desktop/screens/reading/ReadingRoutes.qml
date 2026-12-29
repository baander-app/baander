pragma Singleton
import QtQuick

/** The routes of magazines and newspapers. */
QtObject {
    id: root
    readonly property string home: "/reading"
    readonly property string titles: "/reading/publications"

    function issue(issueId) { return "/reading/issues/" + encodeURIComponent(issueId); }

    /** Opens the issue at this page instead of where the member stopped. */
    function issuePage(issueId, page) { return root.issue(issueId) + "?page=" + page; }

    /** The issues of a title, or its only one. */
    function title(publication) {
        return publication.opensIssueId ? root.issue(publication.opensIssueId) : root.titles + "/" + encodeURIComponent(publication.publicId);
    }

    /** The pages that have the words. */
    function pagesWith(words) { return root.home + "?q=" + encodeURIComponent(words); }

    function titlesNamed(words) { return root.titles + "?q=" + encodeURIComponent(words); }
}
