#!/usr/bin/env node
/**
 * Keeps the client core free of everything an app supplies. The library may include the standard
 * library, its own headers and, in the files named here, third-party headers; it may not use the
 * parts of the standard library that reach the operating system or that Apple's platforms lack.
 *
 *   node scripts/check-includes.mjs [package directory]
 */
import { readdirSync, readFileSync } from 'node:fs';
import { dirname, join, relative, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const THIRD_PARTY = {
    'src/base/json.cpp': ['nlohmann/json.hpp'],
    // The loudness meter and the limiter of packages/baander-audio-core.
    'src/media/loudness.cpp': ['aac.h'],
    'src/media/sound_chain.cpp': ['limiter.h'],
    'src/base/qr_code.cpp': ['qrcodegen/qrcodegen.hpp'],
};

const FORBIDDEN_HEADERS = new Map([
    ...['filesystem', 'fstream', 'iostream', 'random', 'cstdlib', 'csignal', 'ctime'].map((name) => [
        name, 'files, clocks, random numbers and the process belong to the app',
    ]),
    ...['condition_variable', 'future', 'latch', 'mutex', 'semaphore', 'shared_mutex', 'stop_token'].map((name) => [
        name, 'the core runs on one thread',
    ]),
    ...['generator', 'print', 'stacktrace', 'execution', 'format'].map((name) => [
        name, "Apple's standard library lacks it on the oldest supported system",
    ]),
]);

const FORBIDDEN_NAMES = [
    [/\bstd::(?:move_only_function|copyable_function|function_ref|generator)\b/, "Apple's standard library lacks it"],
    [/\b(?:system|steady|high_resolution)_clock::now\b/, 'the time comes from the loop'],
    [/\bstd::(?:getenv|thread\s*\(|jthread|async)\b/, 'the core starts nothing and reads no environment'],
];

/** The headers a file may use although they are forbidden elsewhere: a debug build stops with abort(). */
const EXCEPTIONS = { 'src/base/loop.cpp': ['cstdlib'] };

/** The headers of the C interface, which is C itself. */
const C_HEADERS = { 'include/baander_client.h': ['stddef.h', 'stdint.h'] };

function sources(directory) {
    return readdirSync(directory, { recursive: true, withFileTypes: true })
        .filter((entry) => entry.isFile() && /\.(?:h|cpp|c)$/.test(entry.name))
        .map((entry) => join(entry.parentPath, entry.name))
        .sort();
}

/** The reasons why this file breaks the boundary, each with its line. */
export function violations(file, text) {
    const found = [];
    const allowed = [...(THIRD_PARTY[file] ?? []), ...(C_HEADERS[file] ?? [])];
    text.split('\n').forEach((line, index) => {
        const report = (reason) => found.push(`${file}:${index + 1}: ${reason}`);
        const include = /^\s*#\s*include\s*(?:<([^>]+)>|"([^"]+)")/.exec(line);
        if (include?.[1]) {
            const header = include[1];
            const reason = FORBIDDEN_HEADERS.get(header);
            if (reason && !EXCEPTIONS[file]?.includes(header)) report(`<${header}> is not allowed: ${reason}`);
            else if (!/^[a-z0-9_]+$/.test(header) && !allowed.includes(header)) report(`<${header}> is neither the standard library nor the core`);
        } else if (include && !/^(?:baander\/client\/|baander_client\.h$)/.test(include[2]) && !(file.startsWith('src/c/') && include[2].startsWith('c/'))) {
            report(`"${include[2]}" is not a header of the core`);
        }
        for (const [pattern, reason] of FORBIDDEN_NAMES) {
            const match = pattern.exec(line);
            if (match) report(`${match[0]} is not allowed: ${reason}`);
        }
    });
    return found;
}

function main() {
    const root = resolve(process.argv[2] ?? join(dirname(fileURLToPath(import.meta.url)), '..'));
    const files = ['include', 'src'].flatMap((part) => sources(join(root, part)));
    const found = files.flatMap((file) => violations(relative(root, file).replaceAll('\\', '/'), readFileSync(file, 'utf8')));
    for (const line of found) console.error(line);
    if (files.length === 0 || found.length > 0) process.exit(1);
    console.log(`The boundary of the client core holds in ${files.length} files.`);
}

if (process.argv[1] && resolve(process.argv[1]) === fileURLToPath(import.meta.url)) main();
