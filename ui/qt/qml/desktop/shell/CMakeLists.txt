qt_add_library(desktop_shell STATIC)
qt_add_qml_module(desktop_shell
    URI Baander.Desktop.Shell
    VERSION 1.0
    QML_FILES
        DesktopContextPanel.qml
        DesktopDetailsView.qml
        DesktopDragLabel.qml
        DesktopLiveOutage.qml
        DesktopLyricsView.qml
        DesktopNowPlayingBar.qml
        DesktopPlaybackState.qml
        DesktopQueueView.qml
        DesktopRecentItems.qml
        DesktopResizeHandles.qml
        DesktopRoot.qml
        DesktopRouter.qml
        DesktopShell.qml
        DesktopShortcuts.qml
        DesktopShortcutsOverlay.qml
        DesktopSidebar.qml
        DesktopSongDropPanel.qml
        DesktopSidebarModel.qml
        DesktopSpokenDisplay.qml
        DesktopSpokenTools.qml
        DesktopSpokenTransport.qml
        DesktopSpotlight.qml
        DesktopTitleBar.qml
        DesktopTitleBarButton.qml
        DesktopToastOverlay.qml
)
target_link_libraries(desktop_shell PUBLIC desktop_componentsplugin desktop_screensplugin desktop_themeplugin Qt6::Quick Qt6::QuickControls2)
