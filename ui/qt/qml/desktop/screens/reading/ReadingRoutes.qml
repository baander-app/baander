pragma Singleton
import QtQuick

/** The routes of magazines and newspapers. */
QtObject {
    id: root
    readonly property string home: "/reading"
    readonly property string titles: "/reading/publications"
    /** The bookmarks in all issues. */
    readonly property string bookmarks: "/reading/bookmarks"

    function issue(issueId) { return "/reading/issues/" + encodeURIComponent(issueId); }

    /** Opens the issue at this page instead of where the member stopped. */
    function issuePage(issueId, page) { return root.issue(issueId) + "?page=" + page; }

    /** The issues of a title, or its only one. */
    function title(publication) {
        return publication.opensIssueId ? root.issue(publication.opensIssueId) : root.titles + "/" + encodeURIComponent(publication.publicId);
    }

    /** The pages that have the words. */
    function pagesWith(words) { return root.home + "?q=" + encodeURIComponent(words); }

    /** This page of the bookmarks whose notes have the words. */
    function bookmarksWith(words, page) {
        const parts = (words.length > 0 ? ["q=" + encodeURIComponent(words)] : []).concat(page > 1 ? ["page=" + page] : []);
        return root.bookmarks + (parts.length > 0 ? "?" + parts.join("&") : "");
    }

    function titlesNamed(words) { return root.titles + "?q=" + encodeURIComponent(words); }
}
