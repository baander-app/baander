.pragma library

// Playback that has to read its songs first starts only while nothing else has been asked to play since.
let latest = 0

function begin() {
    return ++latest
}

function isLatest(request) {
    return request === latest
}
