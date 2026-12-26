package app.baander.fonts;

import java.io.File;
import java.io.IOException;
import java.nio.file.Files;
import java.nio.file.Path;
import java.util.Locale;
import org.gradle.api.DefaultTask;
import org.gradle.api.file.ConfigurableFileCollection;
import org.gradle.api.file.DirectoryProperty;
import org.gradle.api.tasks.CacheableTask;
import org.gradle.api.tasks.InputFiles;
import org.gradle.api.tasks.OutputDirectory;
import org.gradle.api.tasks.PathSensitive;
import org.gradle.api.tasks.PathSensitivity;
import org.gradle.api.tasks.TaskAction;

/** Writes each WOFF2 file as a font resource, so {@code GeistMono.woff2} becomes {@code font/geist_mono.ttf}. */
@CacheableTask
public abstract class ConvertFonts extends DefaultTask {
    @InputFiles
    @PathSensitive(PathSensitivity.NAME_ONLY)
    public abstract ConfigurableFileCollection getSources();

    @OutputDirectory
    public abstract DirectoryProperty getResources();

    @TaskAction
    void convert() throws IOException {
        Path fonts = getResources().get().getAsFile().toPath().resolve("font");
        Files.createDirectories(fonts);
        for (File source : getSources()) {
            String name = source.getName().replace(".woff2", "").replaceAll("(?<=[a-z])(?=[A-Z])", "_").toLowerCase(Locale.ROOT);
            Files.write(fonts.resolve(name + ".ttf"), Woff2.toTrueType(Files.readAllBytes(source.toPath())));
        }
    }
}
