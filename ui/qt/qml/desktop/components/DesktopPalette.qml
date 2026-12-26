import QtQuick
import Baander.DesktopTheme

/**
 * The theme's colours for what Qt Quick Controls draws itself in a window, which are the scroll bars. Qt draws them at
 * 75 % opacity, so they take a stronger tone than muted text to reach 3:1.
 */
Palette {
    window: DesktopTheme.color.popover
    windowText: DesktopTheme.color.popoverForeground
    base: DesktopTheme.color.background
    text: DesktopTheme.color.foreground
    placeholderText: DesktopTheme.color.mutedForeground
    button: DesktopTheme.color.secondary
    buttonText: DesktopTheme.color.secondaryForeground
    light: DesktopTheme.color.hover
    midlight: DesktopTheme.color.pressed
    mid: DesktopTheme.color.stateMutedForeground
    dark: DesktopTheme.color.foreground
    highlight: DesktopTheme.color.primary
    highlightedText: DesktopTheme.color.primaryForeground
}
