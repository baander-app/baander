plugins {
    alias(libs.plugins.android.application) apply false
    alias(libs.plugins.android.library) apply false
    // The Android plugin compiles Kotlin with the version it finds here.
    alias(libs.plugins.kotlin.android) apply false
    alias(libs.plugins.kotlin.compose) apply false
    alias(libs.plugins.kotlin.serialization) apply false
    alias(libs.plugins.roborazzi) apply false
}

// Every control is drawn in Bånder's own design language, so no classpath may hold Google's
// Material components, whether a module asks for them or a library brings them along.
subprojects {
    configurations.matching { it.name.endsWith("CompileClasspath") || it.name.endsWith("RuntimeClasspath") }.configureEach {
        resolutionStrategy.eachDependency {
            val library = "${requested.group}:${requested.name}"
            val material = listOf("androidx.compose.material", "androidx.tv:tv-material", "com.google.android.material")
            if (material.any(library::startsWith)) {
                throw GradleException("$library is a Material library, and this app uses none (ui/android/README.md, \"No Material\").")
            }
        }
    }
}
