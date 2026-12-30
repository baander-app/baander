.pragma library

// What a MediaTile shows of the client core's rows, and which page it opens.

function album(row) {
    return { kind: "album", publicId: row.publicId, title: row.title || "", subtitle: row.artistName || "", artworkUrl: row.artworkUrl || "" };
}

function artist(row) {
    return { kind: "artist", publicId: row.publicId, title: row.name || "", artworkUrl: row.artworkUrl || "" };
}

function playlist(row) {
    return { kind: "playlist", publicId: row.publicId, title: row.name || "", subtitle: row.songsText || "", artworkUrls: row.artworkUrls || [] };
}

/** An album of which something was played, or a song that belongs to none. */
function played(row) {
    const isAlbum = row.openKind === "album";
    return {
        kind: row.openKind, publicId: row.openId, title: isAlbum ? row.albumTitle || row.title : row.title, subtitle: row.subtitle || "",
        artistName: row.subtitle || "", artworkUrl: row.artworkUrl || ""
    };
}

/** The same for what was played last, where an album comes once for each of its songs. What the member can no longer open is left out. */
function playedOnce(rows) {
    const seen = new Set([""]);
    return rows.filter(row => !seen.has(row.openId || "") && seen.add(row.openId)).map(played);
}
