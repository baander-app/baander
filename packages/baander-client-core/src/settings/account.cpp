#include "baander/client/settings/account.h"

#include "baander/client/base/text.h"

#include <utility>

namespace baander::client {

bool isShortText(const std::string &text)
{
    const std::size_t count = characterCount(trimmed(text));
    return count > 0 && count <= 255;
}

std::optional<Failure> confirmationProblem(const Account &account, Json &parameters, const char *withoutPassword)
{
    if (!account.hasPassword) return failure("passkey_confirmation_unavailable", withoutPassword);
    if (parameters["currentPassword"].string().empty()) return failure("password_missing", "Enter your current password.");
    std::string code(trimmed(parameters["totpCode"].string()));
    parameters.remove("totpCode");
    if (!account.totpEnabled) return std::nullopt;
    if (code.empty()) return failure("second_factor_missing", "Enter the authentication code from your authenticator app.");
    parameters.set("totpCode", std::move(code));
    return std::nullopt;
}

std::optional<Failure> newEmailProblem(const Account &account, Json &parameters)
{
    std::string email(trimmed(parameters["email"].string()));
    const auto at = email.find('@');
    if (at == 0 || at == std::string::npos) return failure("email_invalid", "Enter a valid email address.");
    parameters.set("email", std::move(email));
    return confirmationProblem(account, parameters,
                               "Passkey confirmation is not available in the desktop client. Use the web app to change this account's email.");
}

std::optional<Failure> newPasswordProblem(const Account &account, Json &parameters)
{
    const std::string password = parameters["newPassword"].string();
    if (characterCount(password) < 8) return failure("password_length", "Password must be at least 8 characters.");
    if (parameters["repeatedPassword"].string() != password) return failure("password_mismatch", "The new passwords do not match.");
    parameters.remove("repeatedPassword");
    return confirmationProblem(account, parameters,
                               "Passkey confirmation is not available in the desktop client. Use the web app to set a password for this account.");
}

bool isOnlyWayIn(const Account &account, std::size_t passkeys)
{
    return passkeys == 1 && !account.hasPassword;
}

} // namespace baander::client
