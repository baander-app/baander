#pragma once

#include "books/book_view_module.h"

#include <QString>

#include <expected>
#include <optional>

namespace baander::desktop {

/**
 * The module that shows books. It is loaded when the first book opens and stays. A failure is a sentence for the member, who
 * may have installed the module by the next try.
 */
std::expected<books::ViewModule *, QString> bookViewModule();

/** Tests give their own module, null for an installation without one, or nothing for the one of the installation. */
void setBookViewModule(std::optional<books::ViewModule *> module);

} // namespace baander::desktop
