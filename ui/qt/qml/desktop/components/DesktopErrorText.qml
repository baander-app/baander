import QtQuick
import Baander.DesktopTheme

/** What went wrong, beside the form, list or control it concerns. A screen reader speaks it when it appears or changes. */
DesktopText {
    id: root
    /** False while the same line tells something else, which is muted and not spoken. */
    property bool failed: true

    visible: root.text.length > 0
    typeRole: DesktopTheme.text.bodySm
    color: root.failed ? DesktopTheme.color.destructive : DesktopTheme.color.mutedForeground
    fit: "wrap"
    Accessible.role: root.failed ? Accessible.AlertMessage : Accessible.StaticText

    DesktopAnnouncement {
        item: root
        text: root.failed ? root.text : ""
    }
}
