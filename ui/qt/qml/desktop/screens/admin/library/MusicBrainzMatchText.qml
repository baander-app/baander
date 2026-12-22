import QtQuick

/** The names, values and rows in which a comparison with MusicBrainz is shown. */
QtObject {
    id: root

    readonly property var fieldLabels: ({
        releaseMbid: "Release ID", title: "Title", year: "Year", label: "Label", catalogNumber: "Catalog number",
        barcode: "Barcode", country: "Country", disambiguation: "Disambiguation", genres: "Genres", cover: "Cover",
        track: "Track", disc: "Disc", name: "Name", sortName: "Sort name", type: "Type", lifeSpanBegin: "Began",
        lifeSpanEnd: "Ended"
    })
    readonly property var mbidLabels: ({ album: "Release group ID", song: "Recording ID", artist: "Artist ID" })

    /** A MusicBrainz ID is named after what it identifies. */
    function fieldLabel(field, owner) {
        return field === "mbid" ? root.mbidLabels[owner] : (root.fieldLabels[field] || field)
    }

    function actionKey(action) { return "artist:" + action.artistPublicId }

    /** The name of every field and credits row, by key. */
    function rowLabels(comparison) {
        const labels = {}
        for (const row of comparison.fields) labels[row.key] = root.fieldLabel(row.field, comparison.type)
        if (comparison.credits) labels[comparison.credits.key] = "Artist credits"
        for (const track of comparison.tracks) {
            if (!track.song) continue
            const ofSong = " for “" + track.song.title + "”"
            for (const row of track.fields) labels[row.key] = root.fieldLabel(row.field, "song") + ofSong
            if (track.credits) labels[track.credits.key] = "Artist credits" + ofSong
        }
        return labels
    }

    function length(seconds) {
        if (seconds === null || seconds === undefined) return "—"
        const whole = Math.floor(seconds)
        return Math.floor(whole / 60) + ":" + String(whole % 60).padStart(2, "0")
    }

    function valueText(row, value, current) {
        if (value === null || value === undefined || value.length === 0) return "None"
        if (row.field === "cover" || typeof value === "boolean") return current ? "Current cover" : "Front cover from MusicBrainz"
        return Array.isArray(value) ? value.join(", ") : String(value)
    }

    function creditLines(credits) {
        const lines = credits.map(credit => {
            const artist = credit.artist
            const name = artist ? artist.name : credit.artistName
            return [name, credit.role, credit.creditedName !== name ? "as “" + credit.creditedName + "”" : "",
                artist && !artist.publicId ? "new artist" : "",
                artist && artist.takesId ? "takes the MusicBrainz ID" : ""].filter(part => part).join(" · ")
        })
        return lines.length > 0 ? lines.join("\n") : "None"
    }

    /**
     * The rows of the comparison list, by `kind`: section, heads, note, track, change and action. A change has the
     * `key` of its tick and the two values; `ofTrack` marks what stands under a track.
     */
    function rowsOf(comparison) {
        const list = []
        const change = (row, label, name, current, proposed, ofTrack) => list.push({
            kind: "change", key: row.key, label: label, name: name, current: current, proposed: proposed, ofTrack: ofTrack,
            mono: ["mbid", "releaseMbid", "barcode", "catalogNumber"].indexOf(row.field) >= 0,
            tag: row.locked ? "Locked" : (row.changes ? "" : "Unchanged")
        })
        const labels = root.rowLabels(comparison)
        const addField = (row, owner) => change(row, root.fieldLabel(row.field, owner), labels[row.key],
            root.valueText(row, row.current, true), root.valueText(row, row.proposed, false), owner === "song" && comparison.type !== "song")
        const addCredits = (row, ofTrack) => change(row, "Artist credits", labels[row.key],
            root.creditLines(row.current), root.creditLines(row.proposed), ofTrack)

        if (comparison.fields.length > 0 || comparison.credits) {
            list.push({ kind: "section", text: ({ album: "Album", song: "Song", artist: "Artist" })[comparison.type] })
            list.push({ kind: "heads", left: "Current", right: "MusicBrainz", ofTrack: false })
            for (const row of comparison.fields) addField(row, comparison.type)
            if (comparison.credits) addCredits(comparison.credits, false)
        }

        const tracks = comparison.tracks
        if (tracks.length > 0) {
            const count = (n, one, many) => n === 0 ? "" : n + " " + (n === 1 ? one : many)
            const songOnly = tracks.filter(track => !track.release).length
            const releaseOnly = tracks.filter(track => !track.song).length
            const paired = tracks.length - songOnly - releaseOnly
            list.push({ kind: "section", text: "Tracks" })
            list.push({ kind: "note", text: [paired + (paired === 1 ? " paired track" : " paired tracks"),
                count(releaseOnly, "not in your library", "not in your library"),
                count(songOnly, "file without a track", "files without a track")].filter(part => part).join(" · ")
                + ". Only paired tracks are written." })
            list.push({ kind: "heads", left: "Your files", right: "MusicBrainz", ofTrack: true })
            const discs = tracks.some(track => (track.song && track.song.disc > 1) || (track.release && track.release.disc > 1))
            for (const track of tracks) {
                const song = track.song
                const release = track.release
                const place = (disc, number) => (discs && disc ? disc + "." : "") + number
                list.push({
                    kind: "track",
                    song: song ? { position: place(song.disc, song.track === null ? "—" : song.track), title: song.title,
                        length: root.length(song.lengthSeconds) } : null,
                    release: release ? { position: place(release.disc, release.number), title: release.title,
                        length: root.length(release.lengthMs === null ? null : release.lengthMs / 1000) } : null
                })
                if (!song || !release) continue
                const before = list.length
                for (const row of track.fields) if (row.changes) addField(row, "song")
                if (track.credits && track.credits.changes) addCredits(track.credits, true)
                if (list.length === before) list.push({ kind: "note", text: "No changes", ofTrack: true })
            }
        }

        if (comparison.artistActions.length > 0) {
            list.push({ kind: "section", text: "Artists merged or removed", actions: true })
            for (const action of comparison.artistActions) {
                const target = action.target
                list.push({
                    kind: "action", key: root.actionKey(action),
                    text: target ? "Merge “" + action.artistName + "” into " + target.name + (target.publicId ? "" : " (new artist)")
                        : "Remove “" + action.artistName + "”",
                    note: target ? "Its credits, favorites and play history move to that artist."
                        : "No artist takes over its credits, so it is removed with its favorites."
                })
            }
        }
        return list
    }
}
