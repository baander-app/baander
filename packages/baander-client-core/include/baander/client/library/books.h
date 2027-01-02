#pragma once

#include "baander/client/api/failure.h"
#include "baander/client/base/json.h"
#include "baander/client/library/resource.h"

#include <cstdint>
#include <expected>
#include <string>
#include <string_view>

namespace baander::client {

/** Why a book with this state of the server cannot be read, or an empty text when it can. */
std::string bookProblem(std::string_view state);

/** Each adds what a page says about the row or the value to the server's members; the package's README lists them. */
void describeBook(Json &book);
/** An author or a series. */
void describeBookGroup(Json &group);
void describeBookReview(Json &review);
/** A book with what a search for these words has found inside of it. */
void describeFoundBook(Json &found, std::string_view sought);
/** One of the finds in a book. Its `words` are the parts of the text that it marks then. */
void describeBookFind(Json &find, std::string_view sought);
/**
 * The parts of a text that a find marks, of the `words` that the server names, each with its first character and the one after
 * it. These are all sought words within a line or so. Where they stand one after the other as somebody has typed them, the
 * phrase is meant, and not the same small words beside it.
 */
Json soughtParts(const Json &words, std::string_view sought);

/** `The first 500 of 1,234 finds. Add a word to find fewer.` or `17 finds` */
std::string foundInBookText(std::int64_t total, std::int64_t shown);

/** What stands in the place of a list of books without rows, for the parameters it was asked for with. Empty when it has some. */
std::string noBooksText(const Json &state, const Json &given);

/** The form that corrects a book, as correctionForm() makes it. */
Json bookForm(const Json &stored, const Json &entered);
/** What a correction sends of that form, or what is wrong with it. */
std::expected<Json, Failure> bookChanges(const Json &stored, const Json &entered);

} // namespace baander::client
