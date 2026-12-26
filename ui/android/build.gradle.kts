plugins {
    alias(libs.plugins.android.application) apply false
    alias(libs.plugins.android.library) apply false
    // The Android plugin compiles Kotlin with the version it finds here.
    alias(libs.plugins.kotlin.android) apply false
    alias(libs.plugins.kotlin.compose) apply false
}

// Every control is drawn in Bånder's own design language, so no classpath may hold Google's
// Material components, whether a module asks for them or a library brings them along.
subprojects {
    configurations.matching { it.name.endsWith("CompileClasspath") || it.name.endsWith("RuntimeClasspath") }.configureEach {
        resolutionStrategy.eachDependency {
            if (requested.group.startsWith("androidx.compose.material") || "${requested.group}:${requested.name}".startsWith("androidx.tv:tv-material")) {
                throw GradleException("${requested.group}:${requested.name} is a Material library, and this app uses none (ui/android/README.md, \"No Material\").")
            }
        }
    }
}
