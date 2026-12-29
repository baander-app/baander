import assert from 'node:assert/strict';
import test from 'node:test';

import { violations } from './check-includes.mjs';

const refused = (text, file = 'src/api/x.cpp') => violations(file, text).length;

test('the standard library and the core are allowed', () => {
    assert.equal(refused('#include <string>\n#include "baander/client/base/json.h"\n#include <utility>'), 0);
});

test('Qt, system and private headers are refused', () => {
    for (const line of ['#include <QString>', '#include <sys/stat.h>', '#include <openssl/evp.h>', '#include "core/api_client.h"']) {
        assert.equal(refused(line), 1, line);
    }
});

test('a third-party header is allowed only where it is wrapped', () => {
    assert.equal(refused('#include <nlohmann/json.hpp>', 'src/base/json.cpp'), 0);
    assert.equal(refused('#include <nlohmann/json.hpp>'), 1);
});

test('the audio core is allowed only for the loudness meter and the limiter', () => {
    assert.equal(refused('#include <aac.h>', 'src/media/loudness.cpp'), 0);
    assert.equal(refused('#include <decoder.h>', 'src/media/loudness.cpp'), 1);
    assert.equal(refused('#include <limiter.h>', 'src/media/sound_chain.cpp'), 0);
    assert.equal(refused('#include <aac.h>', 'src/media/equalizer_chain.cpp'), 1);
});

test('the C interface has its own headers', () => {
    assert.equal(refused('#include <stdint.h>', 'include/baander_client.h'), 0);
    assert.equal(refused('#include <stdint.h>'), 1);
    assert.equal(refused('#include "c/client.h"\n#include "baander_client.h"', 'src/c/interface.cpp'), 0);
    assert.equal(refused('#include "c/client.h"'), 1);
});

test('what reaches the system or is missing on Apple systems is refused', () => {
    for (const line of [
        '#include <fstream>', '  #  include <mutex>', 'const auto now = std::chrono::steady_clock::now();',
        'std::move_only_function<void()> task;', 'std::jthread worker;',
    ]) assert.equal(refused(line), 1, line);
});

test('a violation names its file and line', () => {
    assert.match(violations('src/a.cpp', '\n#include <future>')[0], /^src\/a\.cpp:2: <future>/);
});
