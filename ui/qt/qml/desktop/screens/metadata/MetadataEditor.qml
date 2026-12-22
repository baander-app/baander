import QtQuick
import QtQuick.Controls.Basic
import QtQuick.Dialogs
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * The form that edits an album, artist or song. The edits live in `draft`, which saves them, so the form can close
 * at any time. `matched` reports that a MusicBrainz match was applied to the item.
 */
Item {
    id: root
    objectName: "metadataEditor"
    /** MetadataDraft */
    property var draft: null
    property string artworkSource: ""
    /** The artist to search MusicBrainz for. */
    property string artistName: ""

    readonly property alias matchDialog: matchDialog
    readonly property var schema: root.draft.fields
    readonly property string kind: root.draft.kind
    readonly property var lockFields: {
        const locked = root.draft.lockedFields;
        const fields = root.schema.fields(root.kind).filter(field => field.lockable || locked.includes(field.key));
        const unknown = locked.filter(key => root.schema.field(root.kind, key) === null);
        return fields.concat(unknown.map(key => ({ key: key, label: key })));
    }

    signal matched()

    component SectionLabel: DesktopText {
        typeRole: DesktopTheme.text.label
        color: DesktopTheme.color.mutedForeground
    }

    component Notice: Rectangle {
        default property alias content: noticeColumn.data
        width: parent ? parent.width : 0
        height: noticeColumn.implicitHeight + 20
        radius: DesktopTheme.radius.lg
        color: DesktopTheme.color.card
        border.color: DesktopTheme.color.border
        border.width: 1

        Column {
            id: noticeColumn
            x: 10
            y: 10
            width: parent.width - 20
            spacing: 8
        }
    }

    component NoticeText: DesktopText {
        width: parent ? parent.width : 0
        typeRole: DesktopTheme.text.bodySm
        color: DesktopTheme.color.cardForeground
        wrapMode: Text.WordWrap
        elide: Text.ElideNone
    }

    // Above the scrolled form, because nothing is saved until the user has answered them.
    Column {
        id: notices
        x: 12
        width: Math.max(0, root.width - 24)
        bottomPadding: root.draft.conflict || root.draft.failed ? 8 : 0
        spacing: 8

        Notice {
            objectName: "metadataConflict"
            visible: root.draft.conflict

            NoticeText {
                text: "This " + root.kind + " changed on the server. Your edits are kept. Choose the values to use before saving."
            }

            Repeater {
                model: Object.keys(root.draft.conflicts)
                delegate: Column {
                    readonly property string mine: root.schema.text(root.kind, modelData, root.draft.edits[modelData])
                    readonly property string theirs: root.schema.text(root.kind, modelData, root.draft.conflicts[modelData])
                    objectName: "metadataConflictField-" + modelData
                    width: parent.width
                    spacing: 2

                    SectionLabel { text: modelData === "lockedFields" ? "Protected Fields" : root.schema.field(root.kind, modelData).label }
                    NoticeText { text: "Yours: " + (mine.length > 0 ? mine : "—"); maximumLineCount: 3; elide: Text.ElideRight }
                    NoticeText { text: "Server: " + (theirs.length > 0 ? theirs : "—"); maximumLineCount: 3; elide: Text.ElideRight }
                }
            }

            Flow {
                width: parent.width
                spacing: 8

                DesktopButton {
                    objectName: "metadataKeepEdits"
                    text: "Keep my edits"
                    size: "sm"
                    onClicked: root.draft.resolve(true)
                }

                DesktopButton {
                    objectName: "metadataUseServer"
                    text: "Use server values"
                    size: "sm"
                    onClicked: root.draft.resolve(false)
                }
            }
        }

        Notice {
            objectName: "metadataSaveError"
            visible: root.draft.failed

            NoticeText {
                objectName: "metadataSaveErrorText"
                text: root.draft.saveError
                color: DesktopTheme.color.destructive
            }

            DesktopButton {
                objectName: "metadataRetry"
                text: "Save again"
                size: "sm"
                enabled: !root.draft.writing && !root.draft.conflict
                onClicked: root.draft.save()
            }
        }
    }

    DesktopScrollArea {
        anchors.fill: parent
        anchors.topMargin: notices.height

        Column {
            id: form
            x: 12
            width: Math.max(0, root.width - 24)
            topPadding: 4
            bottomPadding: 16
            spacing: 14

            Column {
                width: parent.width
                visible: root.kind !== "song"
                spacing: 8

                SectionLabel { text: root.kind === "album" ? "Cover Art" : "Photo" }

                DesktopArtwork {
                    anchors.horizontalCenter: parent.horizontalCenter
                    width: 140
                    height: 140
                    radius: DesktopTheme.radius.lg
                    source: root.artworkSource
                    iconName: "camera"
                    iconSize: 32

                    DesktopSpinner {
                        anchors.centerIn: parent
                        visible: root.draft.imageBusy
                        width: 24
                        height: 24
                    }
                }

                Row {
                    anchors.horizontalCenter: parent.horizontalCenter
                    spacing: 6

                    DesktopButton {
                        objectName: "metadataArtworkUpload"
                        text: "Upload image"
                        iconName: "camera"
                        size: "sm"
                        variant: "outline"
                        enabled: !root.draft.imageBusy
                        onClicked: fileDialog.open()
                    }

                    DesktopButton {
                        objectName: "metadataArtworkRemove"
                        visible: root.artworkSource.length > 0
                        text: "Remove"
                        iconName: "trash"
                        size: "sm"
                        variant: "ghost"
                        enabled: !root.draft.imageBusy
                        onClicked: root.draft.removeImage()
                    }
                }
            }

            Repeater {
                model: root.schema.sections(root.kind)
                delegate: Column {
                    id: section
                    readonly property var editable: modelData.fields.filter(field => !field.readOnly)
                    readonly property var facts: modelData.fields.filter(field => field.readOnly && root.draft.values[field.key])

                    width: form.width
                    visible: section.editable.length + section.facts.length > 0
                    spacing: 10

                    Rectangle { width: parent.width; height: 1; color: DesktopTheme.color.border }
                    SectionLabel { text: modelData.label }

                    Repeater {
                        model: section.editable
                        delegate: MetadataField {
                            objectName: "metadataField-" + modelData.key
                            width: section.width
                            field: modelData
                            value: root.draft.values[modelData.key]
                            placeholder: modelData.key in root.draft.stored ? modelData.placeholder || "" : "Saved value not shown"
                            locked: root.draft.lockedFields.includes(modelData.key)
                            errorText: root.draft.edits ? root.draft.problem(modelData.key) : ""
                            onEdited: value => root.draft.change(modelData.key, value)
                        }
                    }

                    Repeater {
                        model: section.facts
                        delegate: DesktopFact {
                            readonly property var fact: root.draft.values[modelData.key]
                            objectName: "metadataFact-" + modelData.key
                            width: section.width
                            label: modelData.label
                            value: modelData.format ? modelData.format(fact) : String(fact)
                        }
                    }
                }
            }

            Column {
                width: parent.width
                spacing: 10

                Rectangle { width: parent.width; height: 1; color: DesktopTheme.color.border }
                SectionLabel { text: "Protected Fields" }

                DesktopText {
                    width: parent.width
                    text: "A protected field keeps its value during sync and cannot be edited."
                    typeRole: DesktopTheme.text.caption
                    color: DesktopTheme.color.mutedForeground
                    wrapMode: Text.WordWrap
                    elide: Text.ElideNone
                }

                Repeater {
                    model: root.lockFields
                    delegate: DesktopSwitch {
                        id: lock
                        objectName: "metadataLock-" + modelData.key
                        width: form.width
                        text: modelData.label
                        onToggled: checked => root.draft.setLocked(modelData.key, checked)

                        // toggle() assigns `checked`, which would end a plain binding.
                        Binding {
                            target: lock
                            property: "checked"
                            value: root.draft.lockedFields.includes(modelData.key)
                        }
                    }
                }
            }

            DesktopButton {
                objectName: "metadataMusicBrainz"
                text: "Sync from MusicBrainz"
                iconName: "refresh"
                size: "sm"
                variant: "outline"
                onClicked: matchDialog.openWith(root.kind, root.draft.publicId,
                                                root.draft.values.title || root.draft.values.name, root.artistName)
            }
        }
    }

    FileDialog {
        id: fileDialog
        title: root.kind === "album" ? "Choose cover art" : "Choose photo"
        nameFilters: ["Images (*.jpg *.jpeg *.png *.webp)"]
        onAccepted: root.draft.uploadImage(selectedFile)
    }

    MusicBrainzMatchDialog {
        id: matchDialog
        parent: Overlay.overlay
        api: root.draft.api
        onApplied: root.matched()
    }
}
