import QtQuick

/** Formatting and response helpers shared by the desktop admin screens. */
QtObject {
    id: root

    function payload(response) {
        if (response === null || response === undefined) return null
        if (response.data === undefined || response.data === null) return null
        const value = response.data
        if (typeof value === "object" && !Array.isArray(value)
                && Object.prototype.hasOwnProperty.call(value, "data")) {
            return value.data
        }
        return value
    }

    function envelope(response) {
        if (response === null || response === undefined) return null
        return response.data
    }

    function apiError(response) {
        if (response === null || response === undefined) return "Request failed."
        if (response.error !== undefined && response.error !== null && String(response.error).length > 0)
            return String(response.error)
        if (response.errorReason !== undefined && response.errorReason !== null && String(response.errorReason).length > 0)
            return String(response.errorReason)
        if (response.errorCode !== undefined && response.errorCode !== null && String(response.errorCode).length > 0)
            return String(response.errorCode)
        if (response.networkError === true) return "Network request failed."
        return "Request failed (status " + String(response.status || 0) + ")."
    }

    function _pad(value, width) {
        let text = String(value)
        while (text.length < width) text = "0" + text
        return text
    }

    function _date(value) {
        if (value === null || value === undefined || value === "") return null
        const date = new Date(value)
        if (isNaN(date.getTime())) return null
        return date
    }

    function dateTime(value) {
        if (value === null || value === undefined || value === "") return "—"
        const date = root._date(value)
        if (date === null) return String(value)
        return date.getFullYear() + "-" + root._pad(date.getMonth() + 1, 2) + "-" + root._pad(date.getDate(), 2)
            + " " + root._pad(date.getHours(), 2) + ":" + root._pad(date.getMinutes(), 2)
    }

    function time(value) {
        if (value === null || value === undefined || value === "") return "—"
        const date = root._date(value)
        if (date === null) return String(value)
        return root._pad(date.getHours(), 2) + ":" + root._pad(date.getMinutes(), 2)
            + ":" + root._pad(date.getSeconds(), 2)
    }

    function relative(value) {
        const date = root._date(value)
        if (date === null) return "—"
        const seconds = Math.max(0, Math.floor((Date.now() - date.getTime()) / 1000))
        if (seconds < 60) return "just now"
        if (seconds < 3600) return Math.floor(seconds / 60) + "m ago"
        if (seconds < 86400) return Math.floor(seconds / 3600) + "h ago"
        return Math.floor(seconds / 86400) + "d ago"
    }

    function bytes(value) {
        let size = Number(value)
        if (!isFinite(size) || size < 0) size = 0
        if (size < 1024) return Math.round(size) + " B"
        const units = ["KB", "MB", "GB", "TB"]
        let unit = -1
        while (size >= 1024 && unit < units.length - 1) {
            size /= 1024
            unit += 1
        }
        const rounded = size >= 100 ? size.toFixed(0) : size.toFixed(1)
        return rounded + " " + units[unit]
    }

    function durationSeconds(value) {
        let total = Number(value)
        if (!isFinite(total) || total < 0) total = 0
        total = Math.floor(total)
        if (total < 60) return total + "s"
        const days = Math.floor(total / 86400)
        const hours = Math.floor((total % 86400) / 3600)
        const minutes = Math.floor((total % 3600) / 60)
        const seconds = total % 60
        if (days > 0) return days + "d " + hours + "h " + minutes + "m"
        if (hours > 0) return hours + "h " + minutes + "m"
        return minutes + "m " + seconds + "s"
    }

    function durationMs(value) {
        if (value === null || value === undefined) return "—"
        const ms = Number(value)
        if (!isFinite(ms)) return "—"
        if (ms < 1000) return Math.round(ms) + "ms"
        const seconds = ms / 1000
        if (seconds < 60) return seconds.toFixed(1) + "s"
        const minutes = Math.floor(seconds / 60)
        return minutes + "m " + Math.round(seconds % 60) + "s"
    }

    function uptime(seconds) {
        let total = Number(seconds)
        if (!isFinite(total) || total < 0) return "—"
        total = Math.floor(total)
        const days = Math.floor(total / 86400)
        const hours = Math.floor((total % 86400) / 3600)
        const minutes = Math.floor((total % 3600) / 60)
        if (days > 0) return days + "d " + hours + "h " + minutes + "m"
        if (hours > 0) return hours + "h " + minutes + "m"
        return minutes + "m"
    }

    function micros(value) {
        const us = Number(value)
        if (!isFinite(us)) return "—"
        if (us >= 1000) return (us / 1000).toFixed(1) + " ms"
        return us.toFixed(0) + " µs"
    }

    function count(value) {
        if (value === null || value === undefined) return "—"
        const number = Number(value)
        if (!isFinite(number)) return String(value)
        return String(number)
    }

    function json(value) {
        if (value === undefined) return "null"
        try { return JSON.stringify(value, null, 2) } catch (error) { return String(value) }
    }

    function text(value) {
        if (value === null || value === undefined) return ""
        return String(value)
    }

    function safeText(value) {
        return root.text(value)
            .replace(/\x1b\][^\x07]*(?:\x07|\x1b\\)/g, "")
            .replace(/\x1b\[[0-?]*[ -/]*[@-~]/g, "")
            .replace(/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/g, "")
    }

    function todayIso() {
        const date = new Date()
        return date.getFullYear() + "-" + root._pad(date.getMonth() + 1, 2) + "-" + root._pad(date.getDate(), 2)
    }

    function daysAgoIso(days) {
        const date = new Date(Date.now() - Number(days || 0) * 86400000)
        return date.getFullYear() + "-" + root._pad(date.getMonth() + 1, 2) + "-" + root._pad(date.getDate(), 2)
    }

    function isoNow() {
        return new Date().toISOString().slice(0, 19) + "Z"
    }

    function isoHoursAgo(hours) {
        return new Date(Date.now() - Number(hours || 0) * 3600000).toISOString().slice(0, 19) + "Z"
    }

    function truncate(value, length) {
        const string = root.text(value)
        const limit = length || 8
        return string.length > limit ? string.slice(0, limit) : string
    }
}
