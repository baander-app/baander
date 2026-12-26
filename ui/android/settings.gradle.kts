pluginManagement {
    repositories {
        google()
        mavenCentral()
        gradlePluginPortal()
    }
}

plugins {
    id("org.gradle.toolchains.foojay-resolver-convention") version "1.0.0"
}

dependencyResolutionManagement {
    repositoriesMode = RepositoriesMode.FAIL_ON_PROJECT_REPOS
    repositories {
        google()
        mavenCentral()
    }
}

rootProject.name = "baander-android"

include(":app")
include(":design")
include(":playback")

// The Kotlin layer of the client core lives with the core, so that other apps can use it. When
// packages/baander-client-core/kotlin exists, it joins the build here:
//
//     include(":client")
//     project(":client").projectDir = file("../../packages/baander-client-core/kotlin")
