/**
 * The Chinese, Japanese and Korean families. Their `@font-face` rules are 97 percent of the app's
 * styles, so they load in a chunk of their own after the first render and swap in like any slice.
 */
import '@fontsource-variable/noto-sans-sc'
import '@fontsource-variable/noto-sans-tc'
import '@fontsource-variable/noto-sans-jp'
import '@fontsource-variable/noto-sans-kr'

// Says that the rules are in place, which `document.fonts.ready` does not wait for. Without a statement
// of its own the build would drop this module's script, which Symfony's entry points still name.
document.documentElement.dataset.eastAsianFonts = 'declared'
