import QtQuick
import QtTest
import Baander.Desktop.Components
import Baander.Desktop.Screens
import Baander.Test

/** Comparing an album with a MusicBrainz release: its fields, its tracks beside those of the release, and the result. */
TestCase {
    id: testCase
    name: "DesktopMusicBrainzMatch"
    when: windowShown
    width: 1280
    height: 900

    readonly property string base: "/api/admin/metadata/match/album/album-1/"

    Component { id: serverComponent; FakeServer {} }
    Component { id: clientComponent; ScriptedClient {} }
    Component { id: dialogComponent; MusicBrainzMatchDialog {} }
    Component {
        id: hostComponent
        QtObject {
            property var toasts: []
            function notify(text, kind) { toasts = toasts.concat([[text, kind]]) }
        }
    }

    function field(name, current, proposed, values) {
        const song = values && values.song ? values.song : null
        return Object.assign({ key: (song ? song + ":" : "") + name, field: name, songPublicId: song, current: current, proposed: proposed,
            ticked: false, locked: false, changes: JSON.stringify(current) !== JSON.stringify(proposed) }, values)
    }

    function pair(id, disc, track, title) {
        return {
            song: { publicId: id, title: title, disc: disc, track: track, lengthSeconds: 213.4 },
            release: { disc: disc, position: track, number: String(track), title: title, lengthMs: 213000, artistCredit: "Post Malone", recordingId: "rec-" + id },
            fields: [field("mbid", null, "rec-" + id, { song: id, ticked: true }), field("title", title, title, { song: id })],
            credits: null
        }
    }

    function comparison() {
        const duet = pair("duet", 1, 1, "Pour Me a Drink")
        duet.credits = { key: "duet:credits", songPublicId: "duet", ticked: true, changes: true,
            current: [{ artistPublicId: "both", artistName: "Post Malone, Luke Combs", role: "primary", creditedName: "Post Malone, Luke Combs" }],
            proposed: [{ role: "primary", creditedName: "Posty", musicbrainzArtistId: "a", artist: { publicId: "post", name: "Post Malone", takesId: true } },
                { role: "featured", creditedName: "Luke Combs", musicbrainzArtistId: "b", artist: { publicId: null, name: "Luke Combs", takesId: false } }] }
        const solo = pair("solo", 2, 1, "Wrong Ones")
        solo.fields = [field("title", "Wrong Ones", "Wrong Ones", { song: "solo" })]
        return {
            type: "album", publicId: "album-1", candidateId: "rel-1",
            fields: [field("title", "F-1 Trillion (Long Bed)", "F-1 Trillion", { locked: true }), field("year", 2023, 2024),
                field("genres", null, ["Country", "Pop"], { ticked: true }), field("label", "Mercury", "Mercury")],
            credits: null,
            tracks: [duet, solo,
                { song: null, release: { disc: 1, position: 3, number: "3", title: "Finer Things", lengthMs: null, artistCredit: "", recordingId: "r" }, fields: [], credits: null },
                { song: { publicId: "extra", title: "Bonus Demo", disc: 1, track: null, lengthSeconds: 95 }, release: null, fields: [], credits: null }],
            artistActions: [{ kind: "merge", artistPublicId: "both", artistName: "Post Malone, Luke Combs",
                target: { publicId: "post", name: "Post Malone", takesId: true }, requiredRows: ["duet:credits"], ticked: true }]
        }
    }

    function open(compared) {
        const server = createTemporaryObject(serverComponent, testCase)
        const routes = {}
        routes[base + "candidates"] = { type: "album", title: "F-1", artist: "Post Malone", candidates: [] }
        routes[base + "comparison"] = compared
        server.routes = routes
        const dialog = createTemporaryObject(dialogComponent, testCase.Window.window.contentItem, {
            client: createTemporaryObject(clientComponent, testCase, { server: server }) })
        dialog.openWith("album", "album-1", "F-1 Trillion", "Post Malone")
        tryCompare(dialog, "opened", true)
        tryVerify(() => dialog.match.candidates !== null)
        dialog.pickCandidate("rel-1")
        tryCompare(dialog, "compared", true)
        const list = findChild(dialog.contentItem, "mbComparisonList")
        tryVerify(() => list.count > 0)
        return { server: server, dialog: dialog, list: list }
    }

    /** What the list shows, one text per row. */
    function shown(list) {
        return list.entries.map(entry => {
            const side = part => part === null ? "none" : [part.position, part.title, part.length].join(" ")
            if (entry.kind === "track") return side(entry.song) + " > " + side(entry.release)
            if (entry.kind === "change") return entry.label + ": " + entry.current + " > " + entry.proposed + (entry.tag ? " (" + entry.tag + ")" : "")
            return entry.kind === "heads" ? "" : entry.text
        }).filter(text => text.length > 0)
    }

    function checkBox(list, key) {
        const index = list.entries.findIndex(entry => entry.key === key)
        list.positionViewAtIndex(index, ListView.Contain)
        tryVerify(() => findChild(list, "mbTick-" + key) !== null)
        return findChild(list, "mbTick-" + key)
    }

    function test_the_tracks_pair_with_those_of_the_release() {
        const { list } = open(comparison())
        compare(shown(list), [
            "Album",
            "Title: F-1 Trillion (Long Bed) > F-1 Trillion (Locked)",
            "Year: 2023 > 2024",
            "Genres: None > Country, Pop",
            "Label: Mercury > Mercury (Unchanged)",
            "Tracks",
            "2 paired tracks · 1 not in your library · 1 file without a track. Only paired tracks are written.",
            "1.1 Pour Me a Drink 3:33 > 1.1 Pour Me a Drink 3:33",
            "Recording ID: None > rec-duet",
            "Artist credits: Post Malone, Luke Combs · primary > Post Malone · primary · as “Posty” · takes the MusicBrainz ID\nLuke Combs · featured · new artist",
            "2.1 Wrong Ones 3:33 > 2.1 Wrong Ones 3:33",
            "No changes",
            "none > 1.3 Finer Things —",
            "1.— Bonus Demo 1:35 > none",
            "Artists merged or removed",
            "Merge “Post Malone, Luke Combs” into Post Malone"
        ])
    }

    function test_a_track_field_is_ticked_and_applied() {
        const { server, dialog, list } = open(comparison())
        checkBox(list, "duet:mbid").toggle()
        const credits = checkBox(list, "duet:credits")
        compare(dialog.artistActions.length, 1)
        credits.toggle()
        compare(dialog.artistActions.length, 0)
        compare(checkBox(list, "year").checked, false)
        checkBox(list, "year").toggle()
        verify(!checkBox(list, "title").enabled)
        dialog.applyMatch()
        tryVerify(() => server.last("POST", base + "apply") !== null)
        const body = server.last("POST", base + "apply").body
        compare(body.fields, [{ key: "year", current: 2023 }, { key: "genres", current: null }])
        compare(body.credits, [])
        compare(body.artistActions, [])
        compare(body.keptArtists, ["both"])
    }

    function test_a_reload_names_what_changed() {
        const { server, dialog, list } = open(comparison())
        checkBox(list, "year").toggle()
        const next = comparison()
        next.fields[1].current = 2022
        next.tracks[0].fields[0].current = "rec-old"
        const routes = Object.assign({}, server.routes)
        routes[base + "comparison"] = next
        server.routes = routes
        dialog.loadComparison()
        const notice = findChild(dialog.contentItem, "mbChangedNotice")
        tryCompare(notice, "text", "This item changed since you opened the comparison. Every tick is back to its default."
            + " Changed since then: Year, Recording ID for “Pour Me a Drink”.")
        compare(dialog.ticks.year, false)
    }

    function test_a_long_album_draws_only_the_tracks_in_view() {
        const long = comparison()
        long.tracks = Array.from({ length: 400 }, (_, i) => pair("song" + i, 1, i + 1, "Track " + (i + 1)))
        const { list } = open(long)
        verify(list.count > 800)
        verify(list.contentItem.children.length < 80, list.contentItem.children.length + " delegates")
    }

    function test_the_arrow_keys_go_from_change_to_change() {
        const long = comparison()
        long.credits = null
        long.artistActions = []
        long.tracks = Array.from({ length: 60 }, (_, i) => {
            const track = pair("song" + i, 1, i + 1, "Track " + (i + 1))
            if (i % 25 > 0) track.fields.shift()
            return track
        })
        const { list } = open(long)
        const window = testCase.Window.window
        const inSight = () => {
            const top = window.activeFocusItem.mapToItem(list, 0, 0).y
            return top >= 0 && top + window.activeFocusItem.height <= list.height
        }
        checkBox(list, "year").forceActiveFocus()
        for (const key of ["genres", "song0:mbid", "song25:mbid", "song50:mbid"]) {
            keyClick(Qt.Key_Down)
            compare(window.activeFocusItem.objectName, "mbTick-" + key)
            verify(inSight(), key + " is out of sight")
        }
        keyClick(Qt.Key_Tab)
        compare(window.activeFocusItem.objectName, "mbComparisonBackButton")
        keyClick(Qt.Key_Tab, Qt.ShiftModifier)
        compare(window.activeFocusItem.objectName, "mbTick-song50:mbid")
        compare(window.activeFocusItem.Accessible.description, "Current: None, MusicBrainz: rec-song50")
    }

    function test_a_late_answer_does_not_show_in_the_dialog_of_another_album() {
        const { server, dialog } = open(comparison())
        server.hold = true
        dialog.backToCandidates()
        dialog.pickCandidate("rel-1")
        tryVerify(() => server.held.length === 1)
        dialog.close()
        server.routes = { "/api/admin/metadata/match/album/album-2/candidates": { type: "album", title: "Other", artist: "", candidates: [] } }
        dialog.openWith("album", "album-2", "Other", "")
        tryVerify(() => server.held.length === 2)
        server.release()
        tryCompare(dialog, "candidatesLoading", false)
        compare(dialog.compared, false)
        compare(dialog.searchTitle, "Other")
    }

    function test_a_late_result_leaves_the_dialog_of_another_album_open() {
        const { server, dialog } = open(comparison())
        const other = { type: "album", title: "Other", artist: "", candidates: [] }
        server.routes = { "/api/admin/metadata/match/album/album-2/candidates": other }
        const applied = []
        dialog.applied.connect(result => applied.push(result))
        server.hold = true
        dialog.applyMatch()
        tryVerify(() => server.held.length === 1)
        dialog.close()
        dialog.openWith("album", "album-2", "Other", "")
        server.release()
        tryVerify(() => applied.length === 1)
        compare(dialog.opened, true)
        compare(dialog.itemTitle, "Other")
    }

    function test_the_result_names_what_was_written_data() {
        const nothing = { type: "album", fields: [], creditsChanged: false, songsChanged: 0, mergedArtists: [], removedArtists: [] }
        return [
            { tag: "nothing", result: nothing, text: "Matched with MusicBrainz; nothing needed to change." },
            { tag: "all", result: Object.assign({}, nothing, { fields: ["mbid", "genres"], creditsChanged: true, songsChanged: 26, mergedArtists: ["a", "b"], removedArtists: ["c"] }),
              text: "Matched with MusicBrainz: Release group ID, Genres, artist credits, 26 songs, 2 artists merged, 1 artist removed." }
        ]
    }

    function test_the_result_names_what_was_written(row) {
        const { server, dialog } = open(comparison())
        const before = DesktopToasts.host
        const host = createTemporaryObject(hostComponent, testCase)
        DesktopToasts.host = host
        const routes = Object.assign({}, server.routes)
        routes[base + "apply"] = row.result
        server.routes = routes
        dialog.applyMatch()
        tryCompare(dialog, "opened", false)
        DesktopToasts.host = before
        compare(host.toasts, [[row.text, "success"]])
    }

    function test_no_candidates_name_the_search() {
        const { dialog } = open(comparison())
        dialog.backToCandidates()
        compare(findChild(dialog.contentItem, "mbNoCandidates").text,
            "No MusicBrainz release matches “F-1” by “Post Malone”. Edit the title or artist below and search again.")
    }
}
