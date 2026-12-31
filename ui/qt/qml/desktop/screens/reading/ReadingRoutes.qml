pragma Singleton
import QtQuick

/** The routes of magazines, newspapers and comics. */
QtObject {
    id: root
    readonly property string home: "/reading"
    readonly property string titles: "/reading/publications"
    /** The bookmarks in all issues. */
    readonly property string bookmarks: "/reading/bookmarks"

    function issue(issueId) { return "/reading/issues/" + encodeURIComponent(issueId); }

    /** Opens the issue at this page, or with 0 where the member stopped, and marks the searched words in it. */
    function issuePage(issueId, page, words) {
        const parts = (page > 0 ? ["page=" + page] : []).concat(words ? ["q=" + encodeURIComponent(words)] : []);
        return root.issue(issueId) + (parts.length > 0 ? "?" + parts.join("&") : "");
    }

    /** The issues of a title, or its only one. */
    function title(publication) {
        return publication.opensIssueId ? root.issue(publication.opensIssueId) : root.titles + "/" + encodeURIComponent(publication.publicId);
    }

    /** The pages that have the words. */
    function pagesWith(words) { return root.home + "?q=" + encodeURIComponent(words); }

    /** This page of the bookmarks whose notes have the words, those in issues or in books. */
    function bookmarksWith(words, page, inBooks) {
        const parts = (inBooks ? ["in=books"] : []).concat(words.length > 0 ? ["q=" + encodeURIComponent(words)] : []).concat(page > 1 ? ["page=" + page] : []);
        return root.bookmarks + (parts.length > 0 ? "?" + parts.join("&") : "");
    }

    function titlesNamed(words) { return root.titles + "?q=" + encodeURIComponent(words); }
}
