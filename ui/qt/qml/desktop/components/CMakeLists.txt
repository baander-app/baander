set_source_files_properties(LucideIcons.qml PROPERTIES QT_QML_SINGLETON_TYPE TRUE)
set_source_files_properties(DesktopClipboard.qml PROPERTIES QT_QML_SINGLETON_TYPE TRUE)
set_source_files_properties(DesktopKeys.qml PROPERTIES QT_QML_SINGLETON_TYPE TRUE)
set_source_files_properties(DesktopRadio.qml PROPERTIES QT_QML_SINGLETON_TYPE TRUE)
set_source_files_properties(DesktopSelection.qml PROPERTIES QT_QML_SINGLETON_TYPE TRUE)
set_source_files_properties(DesktopSongDrag.qml PROPERTIES QT_QML_SINGLETON_TYPE TRUE)
set_source_files_properties(DesktopToasts.qml PROPERTIES QT_QML_SINGLETON_TYPE TRUE)
set_source_files_properties(DesktopTooltipLayer.qml PROPERTIES QT_QML_SINGLETON_TYPE TRUE)
set_source_files_properties(DesktopUuid.qml PROPERTIES QT_QML_SINGLETON_TYPE TRUE)
set_source_files_properties(DesktopRelativeTime.qml PROPERTIES QT_QML_SINGLETON_TYPE TRUE)

# The TV mode's components contain the same file.
set(server_picture "${CMAKE_CURRENT_SOURCE_DIR}/../../pictures/ServerPicture.qml")
set_source_files_properties("${server_picture}" PROPERTIES QT_RESOURCE_ALIAS ServerPicture.qml)

qt_add_library(desktop_components STATIC)
qt_add_qml_module(desktop_components
    URI Baander.Desktop.Components
    VERSION 1.0
    SOURCES
        ../../../src/desktop/arrow_group.cpp
        ../../../src/desktop/arrow_group.h
        ../../../src/desktop/arrow_pass.cpp
        ../../../src/desktop/arrow_pass.h
        ../../../src/desktop/book_view.cpp
        ../../../src/desktop/book_view.h
        ../../../src/desktop/client_actions.cpp
        ../../../src/desktop/client_actions.h
        ../../../src/desktop/client_read.cpp
        ../../../src/desktop/client_read.h
        ../../../src/desktop/client_watch.cpp
        ../../../src/desktop/client_watch.h
        ../../../src/desktop/focus_reveal.cpp
        ../../../src/desktop/focus_reveal.h
        ../../../src/desktop/input_mode.cpp
        ../../../src/desktop/input_mode.h
        ../../../src/desktop/row_model.cpp
        ../../../src/desktop/row_model.h
        ../../../src/desktop/row_selection.cpp
        ../../../src/desktop/row_selection.h
        ../../../src/desktop/tab_fence.cpp
        ../../../src/desktop/tab_fence.h
    QML_FILES
        DesktopAnnouncement.qml
        DesktopArtwork.qml
        DesktopBadge.qml
        DesktopButton.qml
        DesktopCard.qml
        DesktopCheckBox.qml
        DesktopClipboard.qml
        DesktopComboBox.qml
        DesktopCopyMenu.qml
        DesktopDialog.qml
        DesktopDropLine.qml
        DesktopDropTracker.qml
        DesktopEmptyState.qml
        DesktopErrorState.qml
        DesktopErrorText.qml
        DesktopFact.qml
        DesktopFocusRing.qml
        DesktopIcon.qml
        DesktopIconButton.qml
        DesktopKeys.qml
        DesktopListRow.qml
        DesktopListView.qml
        DesktopLyricList.qml
        DesktopLiveReload.qml
        DesktopMenu.qml
        DesktopMosaic.qml
        DesktopPalette.qml
        DesktopPanel.qml
        DesktopPlaybackDestinationMenu.qml
        DesktopPopup.qml
        DesktopRadio.qml
        DesktopScrollArea.qml
        DesktopSelection.qml
        DesktopShortcutGroup.qml
        DesktopSkeleton.qml
        DesktopSlider.qml
        DesktopSongDrag.qml
        DesktopSpeedControl.qml
        DesktopSpinner.qml
        DesktopSwitch.qml
        DesktopTable.qml
        DesktopTabs.qml
        DesktopText.qml
        DesktopTextArea.qml
        DesktopTextField.qml
        DesktopTextMenu.qml
        DesktopToasts.qml
        DesktopTooltip.qml
        DesktopTooltipLayer.qml
        DesktopUuid.qml
        DesktopRelativeTime.qml
        LucideIcons.qml
        "${server_picture}"
    RESOURCES
        logo.svg
)
# The generated type registration includes the headers by their names alone.
target_include_directories(desktop_components PRIVATE ../../../src/desktop)
target_link_libraries(desktop_components PUBLIC desktop typographycore books desktop_themeplugin typographyplugin Qt6::Quick Qt6::QuickControls2)
