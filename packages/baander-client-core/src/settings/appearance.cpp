#include "baander/client/settings/appearance.h"

namespace baander::client {

namespace {

constexpr std::string_view darkMood = "dark";
constexpr std::string_view plainLightMood = "balanced";

bool isLight(std::string_view mood)
{
    return !mood.empty() && mood != darkMood;
}

} // namespace

bool followsSystemTheme(std::optional<bool> choice, std::string_view accountMood)
{
    return choice.value_or(!isLight(accountMood));
}

std::string shownMood(bool followsSystem, std::string_view accountMood, bool systemIsLight)
{
    if (!followsSystem) return std::string(accountMood.empty() ? darkMood : accountMood);
    if (!systemIsLight) return std::string(darkMood);
    return std::string(isLight(accountMood) ? accountMood : plainLightMood);
}

} // namespace baander::client
