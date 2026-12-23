set_source_files_properties(LucideIcons.qml PROPERTIES QT_QML_SINGLETON_TYPE TRUE)
set_source_files_properties(DesktopRadio.qml PROPERTIES QT_QML_SINGLETON_TYPE TRUE)
set_source_files_properties(DesktopSelection.qml PROPERTIES QT_QML_SINGLETON_TYPE TRUE)
set_source_files_properties(DesktopToasts.qml PROPERTIES QT_QML_SINGLETON_TYPE TRUE)
set_source_files_properties(DesktopTooltipLayer.qml PROPERTIES QT_QML_SINGLETON_TYPE TRUE)
set_source_files_properties(DesktopUuid.qml PROPERTIES QT_QML_SINGLETON_TYPE TRUE)
set_source_files_properties(DesktopRelativeTime.qml PROPERTIES QT_QML_SINGLETON_TYPE TRUE)

qt_add_library(desktop_components STATIC)
qt_add_qml_module(desktop_components
    URI Baander.Desktop.Components
    VERSION 1.0
    SOURCES
        ../../../src/desktop/client_actions.cpp
        ../../../src/desktop/client_actions.h
        ../../../src/desktop/client_read.cpp
        ../../../src/desktop/client_read.h
        ../../../src/desktop/client_watch.cpp
        ../../../src/desktop/client_watch.h
    QML_FILES
        DesktopArtwork.qml
        DesktopBadge.qml
        DesktopButton.qml
        DesktopCard.qml
        DesktopCheckBox.qml
        DesktopComboBox.qml
        DesktopDialog.qml
        DesktopDropdown.qml
        DesktopEmptyState.qml
        DesktopErrorState.qml
        DesktopFact.qml
        DesktopIcon.qml
        DesktopIconButton.qml
        DesktopListRow.qml
        DesktopListView.qml
        DesktopLiveReload.qml
        DesktopMenu.qml
        DesktopPanel.qml
        DesktopPlaybackDestinationMenu.qml
        DesktopRadio.qml
        DesktopScrollArea.qml
        DesktopSelection.qml
        DesktopSkeleton.qml
        DesktopSlider.qml
        DesktopSpinner.qml
        DesktopSwitch.qml
        DesktopTable.qml
        DesktopTabs.qml
        DesktopText.qml
        DesktopTextArea.qml
        DesktopTextField.qml
        DesktopToasts.qml
        DesktopTooltip.qml
        DesktopTooltipLayer.qml
        DesktopUuid.qml
        DesktopRelativeTime.qml
        LucideIcons.qml
    RESOURCES
        logo.svg
)
# The generated type registration includes the headers by their names alone.
target_include_directories(desktop_components PRIVATE ../../../src/desktop)
target_link_libraries(desktop_components PUBLIC desktop desktop_themeplugin typographyplugin Qt6::Quick Qt6::QuickControls2)
