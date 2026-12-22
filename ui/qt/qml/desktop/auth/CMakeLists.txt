qt_add_library(desktopauth STATIC)
qt_add_qml_module(desktopauth
    URI Baander.Desktop.Auth
    VERSION 1.0
    QML_FILES
        AuthAlert.qml
        AuthButton.qml
        AuthLink.qml
        AuthPage.qml
        AuthTextField.qml
        DesktopAuthRoot.qml
        DeviceAuthorizationScreen.qml
        DiscoveredServerRow.qml
        ForgotPasswordScreen.qml
        GuestSetupScreen.qml
        LoginScreen.qml
        OAuthConsentScreen.qml
        RegisterScreen.qml
        ResetPasswordScreen.qml
        ServerSetupScreen.qml
        VerificationGateScreen.qml
        VerifyEmailScreen.qml
)
target_link_libraries(desktopauth PUBLIC desktop_themeplugin desktop_componentsplugin typographyplugin Qt6::Quick)
