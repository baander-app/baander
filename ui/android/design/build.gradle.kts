import app.baander.fonts.ConvertFonts

plugins {
    alias(libs.plugins.android.library)
    alias(libs.plugins.kotlin.compose)
    alias(libs.plugins.roborazzi)
}

android {
    namespace = "app.baander.design"
    compileSdk {
        version = release(libs.versions.compileSdk.get().toInt()) {
            minorApiLevel = libs.versions.compileSdkMinor.get().toInt()
        }
    }

    defaultConfig {
        minSdk = libs.versions.minSdk.get().toInt()
    }

    testOptions.unitTests.isIncludeAndroidResources = true
}

// Android loads no WOFF2, the format that the project keeps its fonts in.
val fonts = tasks.register<ConvertFonts>("convertFonts") {
    sources.from("../../qt/fonts/Geist.woff2", "../../qt/fonts/GeistMono.woff2")
}

androidComponents.onVariants { variant ->
    // The design tokens write the theme there, and `node build.mjs --check` keeps it current.
    variant.sources.kotlin?.addStaticSourceDirectory("../../design-tokens/build/android")
    variant.sources.res?.addGeneratedSourceDirectory(fonts, ConvertFonts::getResources)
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

tasks.named("check") {
    dependsOn("verifyRoborazziDebug")
}

dependencies {
    implementation(platform(libs.compose.bom))
    api(libs.compose.foundation)

    debugImplementation(platform(libs.compose.bom))
    debugImplementation(libs.compose.ui.test.manifest)
    testImplementation(platform(libs.compose.bom))
    testImplementation(libs.compose.ui.test.junit4)
    testImplementation(libs.roborazzi)
    testImplementation(libs.robolectric)
    testImplementation(libs.test.junit)
    robolectricAndroid(libs.robolectric.android)
}
