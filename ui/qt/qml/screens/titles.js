.pragma library

/** What a poster of a movie or a series shows. */
function tileOf(title) {
    return {
        title: title.title || title.name || "",
        subtitle: title.seasonCountText ?? (title.year ? String(title.year) : ""),
        artworkUrl: title.posterUrl || "",
        source: title
    };
}

/**
 * What the wide tile of something that was begun shows: of a movie its backdrop, or else the upper part of its poster,
 * where the faces are. The picture of an episode is a still.
 */
function begunTileOf(item) {
    const backdrop = item.backdropUrl || "";
    return {
        title: item.cardTitle,
        subtitle: item.cardLine || item.resumeText,
        detail: item.cardLine ? item.resumeText : "",
        progress: item.progress ?? 0,
        artworkUrl: backdrop || item.posterUrl || "",
        cropY: item.titleKind === "movie" && !backdrop ? 0.22 : 0.5,
        source: item
    };
}
