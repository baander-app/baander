import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/** The files of magazines and newspapers that an administrator should look at, with the corrections of their issues. */
Rectangle {
    id: root
    property var client: null

    readonly property alias reviews: reviewsRead
    readonly property alias rows: reviewRepeater
    readonly property alias corrections: corrections
    readonly property alias pager: pager

    implicitHeight: content.implicitHeight + 28
    radius: DesktopTheme.radius.lg
    color: DesktopTheme.color.card
    border.color: DesktopTheme.color.border
    border.width: 1

    ClientRead {
        id: reviewsRead
        client: root.client
        name: "reading.review"
        parameters: ({ dates: ReadingDates.words })
    }

    IssueCorrections {
        id: corrections
        client: root.client
    }

    DesktopMenu {
        id: menu
        objectName: "readingReviewMenu"
        property var issue: null
        accessibleName: "Correct"
        model: corrections.choices
        onTriggered: id => corrections.start(id, menu.issue)
    }

    Column {
        id: content
        x: 14
        y: 14
        width: parent.width - 28
        spacing: 8

        DesktopText {
            text: "Reading reviews"
            heading: true
            typeRole: DesktopTheme.text.subtitle
            color: DesktopTheme.color.cardForeground
        }

        DesktopErrorText {
            objectName: "readingReviewMessage"
            width: parent.width
            failed: reviewsRead.errorMessage.length > 0
            text: reviewsRead.loading ? "Loading reading reviews…" : reviewsRead.errorMessage
                || (reviewsRead.empty ? "No magazine or newspaper needs review." : "")
        }

        DesktopButton {
            objectName: "readingReviewRetry"
            visible: !reviewsRead.loading && reviewsRead.errorMessage.length > 0
            text: "Retry reading reviews"
            size: "sm"
            variant: "ghost"
            onClicked: reviewsRead.retry()
        }

        Column {
            width: parent.width
            spacing: 8

            ArrowGroup {}

            Repeater {
                id: reviewRepeater
                model: DesktopRowModel {
                    // A copy can have two reasons, and its issue several copies.
                    items: reviewsRead.rows.map(review => Object.assign({ key: review.copy.publicId + ":" + review.reason }, review))
                    keyField: "key"
                }

                delegate: Rectangle {
                    id: row
                    readonly property var review: JSON.parse(model.json)
                    readonly property alias correctButton: correctButton
                    objectName: "readingReview-" + row.review.copy.publicId
                    width: content.width
                    height: facts.implicitHeight + 16
                    radius: DesktopTheme.radius.md
                    color: DesktopTheme.color.background
                    border.color: DesktopTheme.color.border
                    border.width: 1

                    Column {
                        id: facts
                        x: 10
                        y: 8
                        width: parent.width - correctButton.width - 28
                        spacing: 2

                        DesktopText {
                            width: parent.width
                            text: row.review.issue.publication.title
                            typeRole: DesktopTheme.text.bodySm
                        }

                        DesktopText {
                            width: parent.width
                            visible: text.length > 0
                            text: row.review.issue.issueLine
                            typeRole: DesktopTheme.text.bodySm
                        }

                        DesktopText {
                            width: parent.width
                            text: row.review.copy.path
                            typeRole: DesktopTheme.text.monoSm
                            color: DesktopTheme.color.mutedForeground
                            fit: "wrap"
                        }

                        DesktopText {
                            width: parent.width
                            text: row.review.reasonText
                            typeRole: DesktopTheme.text.caption
                            color: DesktopTheme.color.mutedForeground
                            fit: "wrap"
                        }
                    }

                    DesktopButton {
                        id: correctButton
                        anchors.right: parent.right
                        anchors.rightMargin: 10
                        anchors.verticalCenter: parent.verticalCenter
                        text: "Correct"
                        Accessible.name: "Correct " + row.review.copy.path
                        size: "sm"
                        variant: "outline"
                        onClicked: {
                            menu.issue = row.review.issue;
                            const at = root.mapFromItem(correctButton, 0, correctButton.height + 4);
                            menu.showAt(at.x, at.y);
                        }
                    }
                }
            }
        }

        ReadingPager {
            id: pager
            read: reviewsRead
            label: "Pages of reading reviews"
            onPageRequested: page => reviewsRead.page = page
        }
    }
}
