pragma Singleton
import QtQuick

/** The words and units of offline downloads: codes of the server and the transfer service in plain text. */
QtObject {
    id: root

    readonly property var codecLabels: ({ h264: "H.264", hevc: "HEVC", av1: "AV1", vvc: "VVC" })
    readonly property var rateModeLabels: ({ quality: "Quality", bitrate: "Average bitrate", size: "Target size" })
    readonly property var qualityLevels: [
        { value: "1", label: "1 — lowest" },
        { value: "2", label: "2 — low" },
        { value: "3", label: "3 — standard" },
        { value: "4", label: "4 — high" },
        { value: "5", label: "5 — highest" }
    ]

    /** Why the server does not offer a choice, or refuses a request. */
    readonly property var refusals: ({
        above_source: "This option is larger than the source",
        server_cannot_encode: "This server cannot encode this choice",
        device_cannot_decode: "This device cannot play this choice",
        quality_policy: "The quality policy does not allow this choice",
        user_cap: "Your download quality limit does not allow this choice",
        disc_title: "Disc titles are always converted",
        dolby_vision_profile: "This Dolby Vision title cannot be converted on this server",
        downloads_disabled: "Downloads are turned off for your account",
        no_download_slots: "This server does not prepare downloads",
        image_subtitle: "Image subtitles can only be burned in",
        active_limit: "You already have as many active downloads as your limit allows",
        name_taken: "A preset with that name already exists",
        guest_account: "Guest accounts cannot download",
        account_disabled: "Your account is turned off",
        media_unavailable: "This video is no longer in your libraries",
        not_retryable: "This download cannot be retried",
        unknown_device: "This device is no longer registered",
        unknown_preset: "This preset no longer exists"
    })

    /** Why a download waits or ended on the server. */
    readonly property var serverReasons: ({
        slot: "Waiting for a slot",
        storage: "Waiting for storage",
        live_playback: "Paused for live playback",
        estimate: "Paused for an estimate",
        source_unavailable: "Source unavailable",
        source_changed: "Source changed",
        encoder_unavailable: "Encoder unavailable",
        server_storage_full: "The server’s download storage is full",
        encode_failed: "Encoding failed",
        run_time_exceeded: "Encoding took too long",
        target_exceeded: "The file exceeded its target size",
        member: "Cancelled by you",
        permission_revoked: "Download permission was revoked",
        access_revoked: "Library access was revoked",
        account_departed: "The account was removed",
        admin: "Cancelled by an administrator"
    })

    readonly property var stages: ({
        sampling: "Measuring quality",
        audio: "Encoding audio",
        video: "Encoding video",
        finishing: "Finishing the file",
        checksum: "Verifying the file"
    })

    readonly property var pauseReasons: ({
        low_space: "Paused because the downloads folder is low on space",
        interrupted: "Paused after an interruption",
        user: "Paused"
    })

    readonly property var transferFailures: ({
        checksum_mismatch: "The downloaded file does not match the server’s checksum",
        url_refused: "The server refused the transfer",
        source_changed: "The source file changed on the server",
        released: "The server no longer keeps the file",
        http_error: "The server did not answer with the file",
        network_error: "The transfer was interrupted",
        storage_error: "The file could not be written to the downloads folder"
    })

    /** The words for `code`, or the code itself when it is newer than this client. */
    function textOf(texts, code) {
        const key = String(code || "");
        return texts[key] || key.replace(/_/g, " ");
    }

    function reason(code) {
        return root.refusals[String(code || "")] || root.textOf(root.serverReasons, code);
    }

    /** Why a request failed: the server's reason, its message, or `fallback`. */
    function failure(response, fallback) {
        if (response && response.errorReason) return root.reason(response.errorReason) + ".";
        return response && response.error ? String(response.error) : fallback;
    }

    function codec(name) {
        return root.codecLabels[name] || String(name || "").toUpperCase();
    }

    function resolution(choice) {
        const frame = choice.width + " × " + choice.height;
        return (choice.id === "source" ? "Source" : String(choice.id)) + " (" + frame + ")";
    }

    function bytes(value) {
        let size = Number(value);
        if (value === null || value === undefined || !isFinite(size) || size < 0) return "Unknown";
        const units = ["B", "KB", "MB", "GB", "TB"];
        let unit = 0;
        while (size >= 1024 && unit < units.length - 1) {
            size /= 1024;
            unit += 1;
        }
        return (unit === 0 ? String(size) : size.toFixed(1)) + " " + units[unit];
    }

    function rate(mode, value) {
        if (mode === "quality") return "quality " + value;
        if (mode === "bitrate") return (Number(value) / 1e6).toFixed(1) + " Mbps";
        return root.bytes(value) + " target";
    }

    function selection(chosen) {
        if (!chosen) return "";
        if (chosen.original === true) return "Original";
        return [
            chosen.resolution === "source" ? "Source size" : chosen.resolution,
            chosen.videoCodec ? root.codec(chosen.videoCodec) : "",
            chosen.rateMode ? root.rate(chosen.rateMode, chosen.rateValue) : "",
            chosen.keepHdr === true ? "HDR" : ""
        ].filter(part => !!part).join(" · ");
    }

    function dateTime(iso) {
        const date = new Date(String(iso || ""));
        return isNaN(date.getTime()) ? "" : date.toLocaleString(Qt.locale(), Locale.ShortFormat);
    }

    function audioTrack(track) {
        return [
            track.title || track.language || "Track " + (Number(track.streamIndex) + 1),
            track.title && track.language ? track.language : "",
            track.codec ? root.codec(track.codec) : "unknown codec",
            track.channels ? track.channels + (Number(track.channels) === 1 ? " channel" : " channels") : "",
            track.action === "copy" ? "copied" : "converted to AAC",
            track.default === true ? "default" : ""
        ].filter(part => !!part).join(" · ");
    }

    function subtitleTrack(track) {
        return [
            track.language || track.key,
            track.title,
            track.delivery === "burn_in" ? "burn in only" : "",
            track.default === true ? "default" : ""
        ].filter(part => !!part).join(" · ");
    }
}
