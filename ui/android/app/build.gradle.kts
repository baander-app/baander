plugins {
    alias(libs.plugins.android.application)
    alias(libs.plugins.kotlin.compose)
    alias(libs.plugins.kotlin.serialization)
    alias(libs.plugins.roborazzi)
}

android {
    namespace = "app.baander"
    compileSdk {
        version = release(libs.versions.compileSdk.get().toInt()) {
            minorApiLevel = libs.versions.compileSdkMinor.get().toInt()
        }
    }
    ndkVersion = libs.versions.ndk.get()

    defaultConfig {
        applicationId = "app.baander"
        minSdk = libs.versions.minSdk.get().toInt()
        targetSdk = libs.versions.targetSdk.get().toInt()
        // The release workflow takes both from the tag.
        versionCode = providers.gradleProperty("baander.versionCode").orElse("1").get().toInt()
        versionName = providers.gradleProperty("baander.versionName").orElse("0.1.0").get()
        testInstrumentationRunner = "androidx.test.runner.AndroidJUnitRunner"
        ndk {
            abiFilters += listOf("arm64-v8a", "armeabi-v7a", "x86_64")
        }
    }

    buildTypes {
        release {
            optimization { enable = true }
            // The packaged libraries lose their symbols, which then lie in build/outputs/native-debug-symbols.
            ndk { debugSymbolLevel = "FULL" }
        }
    }

    testOptions.unitTests.isIncludeAndroidResources = true
}

// The engine for books is a page for the browser view of the device. `yarn build:check` in that folder keeps it current. The
// browser view reads the fonts for simple text as they are.
androidComponents.onVariants { variant ->
    for (folder in listOf("../../book-view/dist", "../../qt/fonts/reading")) variant.sources.assets?.addStaticSourceDirectory(folder)
}

// Robolectric would download the Android that it runs by itself, without the checksums of this build.
val robolectricAndroid = configurations.create("robolectricAndroid") {
    isCanBeConsumed = false
    isTransitive = false
}

tasks.withType<Test>().configureEach {
    val android: FileCollection = robolectricAndroid
    inputs.files(android).withPropertyName("robolectricAndroid").withPathSensitivity(PathSensitivity.NONE)
    jvmArgumentProviders.add(
        CommandLineArgumentProvider {
            listOf("-Drobolectric.offline=true", "-Drobolectric.dependency.dir=${android.singleFile.parent}")
        },
    )
}

// A page reads and changes data by the names of the client core, so no Kotlin names a route of the server.
val checkDomainRoutes = tasks.register<Exec>("checkDomainRoutes") {
    workingDir = rootProject.file("scripts")
    commandLine("node", "check-domain-routes.mjs")
}
val testDomainRoutes = tasks.register<Exec>("testDomainRoutes") {
    workingDir = rootProject.file("scripts")
    commandLine("node", "--test", "check-domain-routes.test.mjs")
}

tasks.named("check") {
    dependsOn("verifyRoborazziDebug", checkDomainRoutes, testDomainRoutes)
}

dependencies {
    implementation(project(":client"))
    implementation(project(":design"))
    implementation(project(":playback"))
    implementation(platform(libs.compose.bom))
    implementation(libs.activity.compose)
    implementation(libs.compose.foundation)
    implementation(libs.navigation3.runtime)
    implementation(libs.navigation3.ui)
    implementation(libs.okhttp)
    implementation(libs.webkit)

    // The diagnostics page plays while it measures.
    debugImplementation(libs.media3.exoplayer)
    // The tests that run on this computer show the pages in an activity of this library.
    debugImplementation(platform(libs.compose.bom))
    debugImplementation(libs.compose.ui.test.manifest)

    testImplementation(platform(libs.compose.bom))
    testImplementation(libs.compose.ui.test.junit4)
    testImplementation(libs.junit)
    testImplementation(libs.roborazzi)
    testImplementation(libs.robolectric)
    testImplementation(libs.test.junit)
    robolectricAndroid(libs.robolectric.android)

    androidTestImplementation(platform(libs.compose.bom))
    androidTestImplementation(libs.compose.ui.test.junit4)
    androidTestImplementation(libs.media3.datasource.okhttp)
    androidTestImplementation(libs.okhttp.mockwebserver)
    androidTestImplementation(libs.okhttp.tls)
    androidTestImplementation(libs.test.core)
    androidTestImplementation(libs.test.junit)
    androidTestImplementation(libs.test.runner)
}
