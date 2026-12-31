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
/** A book with what a search has found inside of it. */
void describeFoundBook(Json &found);
/** One of the finds in a book. */
void describeBookFind(Json &find);

/** `The first 500 of 1,234 finds. Add a word to find fewer.` or `17 finds` */
std::string foundInBookText(std::int64_t total, std::int64_t shown);

/** What stands in the place of a list of books without rows, for the parameters it was asked for with. Empty when it has some. */
std::string noBooksText(const Json &state, const Json &given);

/** The form that corrects a book, as correctionForm() makes it. */
Json bookForm(const Json &stored, const Json &entered);
/** What a correction sends of that form, or what is wrong with it. */
std::expected<Json, Failure> bookChanges(const Json &stored, const Json &entered);

} // namespace baander::client
