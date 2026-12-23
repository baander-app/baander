.pragma library

/** What the client core's NowPlaying says while these stand-ins of its players and its session are there. */
function of(players) {
    const engine = players.musicEngine || {};
    const video = players.videoEngine || {};
    const session = players.playbackSession || {};
    const loaded = engine.currentTrack || {};
    const queue = players.playbackQueue || {};
    const track = loaded.title ? loaded : (queue.currentTrack || { title: queue.currentTitle, artistName: queue.currentSubtitle });
    const item = {
        kind: "", id: track.publicId || "", title: track.title || "", subtitle: track.artistName || "", album: track.albumName || "",
        artworkUrl: track.artworkUrl || "", remote: false, playing: false, duration: 0
    };
    const playsHere = track.isRadio === true || (!!players.party && players.party.playsHere === true);
    if (session.remote === true && !playsHere) {
        const isVideo = session.remoteKind === "video";
        return Object.assign(item, { kind: isVideo ? "video" : "song", remote: true, playing: session.playing, duration: session.duration },
                             isVideo ? { title: session.videoTitle, subtitle: "Video", album: "" } : {});
    }
    if (players.playerOpen === true) {
        return Object.assign(item, { kind: "video", title: video.title, subtitle: "Video", album: "", playing: video.state === "playing", duration: video.duration });
    }
    if (!item.title) return item;
    item.kind = track.isRadio === true ? "station" : "song";
    if (track.isRadio === true && engine.radio && engine.radio.station) item.subtitle = engine.radio.station.placeText || item.subtitle;
    item.playing = !players.musicEngine ? queue.playing === true
        : engine.paused !== true && (engine.state === undefined || engine.state === "playing" || engine.state === "loading");
    item.duration = engine.duration > 0 ? engine.duration : (track.length || 0);
    return item;
}
