#pragma once

#include "baander/client/api/failure.h"
#include "baander/client/base/json.h"

#include <expected>
#include <functional>
#include <span>
#include <string>

namespace baander::client {

/** A field of a form that corrects something of the catalog. A person fills in text, whatever the server stores. */
struct CorrectionField
{
    enum class Kind {
        Text,
        /** A list, one name on each line. */
        Names,
        Number,
    };

    const char *name;
    Kind kind = Kind::Text;
};

/** The entry of a field without white space around it. */
using CorrectionEntry = std::function<std::string(const char *field)>;
/** Says in `problems` what is wrong with the entries, by field, and takes from `changes` what the server is not to get. */
using CorrectionCheck = std::function<void(const CorrectionEntry &entry, Json &problems, Json &changes)>;

/**
 * The form over what is `stored`. `entered` has the fields that a person has changed; the others are as they are stored. The
 * answer has the texts as `fields`, a sentence for each wrong one in `problems`, in `changes` what differs from what is
 * stored, null or an empty list for a field that was emptied, and whether it is `ready` to be saved.
 */
Json correctionForm(std::span<const CorrectionField> fields, const Json &stored, const Json &entered, const CorrectionCheck &check);

/** What a correction sends of a form, or the first thing that is wrong with it. */
std::expected<Json, Failure> correctionChanges(std::span<const CorrectionField> fields, const Json &form);

} // namespace baander::client
