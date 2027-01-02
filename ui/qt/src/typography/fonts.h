#pragma once

#include <QByteArray>
#include <QObject>
#include <QString>
#include <QStringList>
#include <QVariantMap>

#include <future>
#include <vector>

namespace baander::typography {

/** Family names the bundled variable fonts provide after registration. */
QStringList bundledFontFamilies();

/** The rules of a style sheet for the fonts of running text, whose files lie in `folder` beside it. */
QByteArray bundledFontRules(const QByteArray &folder);

/** The families of those rules as a style sheet lists them, in the order in which one stands in for another. */
QString bundledTextFamilies();

/** The same rules for the typefaces that a book can be read in beside those of running text. No text of the application uses them. */
QByteArray readingFontRules(const QByteArray &folder);

/** The family of each, by the name that the client core has for it. */
QVariantMap readingTypefaces();

/** Whether the bundled font resource holds the given file name. */
bool bundledFontResourceExists(const QString &fileName);

/**
 * The font that the WOFF2 file `packed` holds. FreeType would unpack it again for every weight and size, on the thread
 * that lays out the text and for up to 150 ms each time. Returns `packed` where no FreeType with WOFF2 is there.
 */
QByteArray unpackedFont(const QByteArray &packed);

/** Registers all bundled fonts and returns once they are there. Call it after QGuiApplication exists. */
bool registerBundledFonts(QString *errorMessage = nullptr);

/**
 * The bundled fonts of the running application. The Latin ones are there from the start. The others are unpacked on
 * threads of their own: those of the small scripts at once, and the East Asian ones, which take 50 MB, when a text
 * needs them.
 */
class BundledFonts : public QObject
{
    Q_OBJECT

public:
    explicit BundledFonts(QObject *parent = nullptr);

    /**
     * Registers the fonts of the small scripts and waits for them if it must. It belongs before the first text, since
     * Qt lays out every text again for each font that comes later.
     */
    void finish();

public slots:
    /** The East Asian fonts follow in a moment, and the texts that need them take them when their window is drawn next. */
    void addEastAsian();

signals:
    void eastAsianNeeded();
    void eastAsianAdded();

private:
    std::vector<std::future<QByteArray>> smallScripts_;
    std::vector<std::future<QByteArray>> eastAsian_;
    bool addsEastAsian_ = false;
};

} // namespace baander::typography
