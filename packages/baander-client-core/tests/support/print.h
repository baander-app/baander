#pragma once

#include "baander/client/base/json.h"

#include <doctest/doctest.h>

/** A failed check shows the JSON it compared. */
template<>
struct doctest::StringMaker<baander::client::Json>
{
    static doctest::String convert(const baander::client::Json &json) { return json.dump().c_str(); }
};
