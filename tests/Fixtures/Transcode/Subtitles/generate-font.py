#!/usr/bin/env python3
"""Regenerate the original qualification font; requires fonttools==4.69.1."""
from pathlib import Path
from fontTools.fontBuilder import FontBuilder
from fontTools.pens.ttGlyphPen import TTGlyphPen

builder = FontBuilder(1000, isTTF=True)
builder.setupGlyphOrder(['.notdef', 'space', 'marker'])
builder.setupCharacterMap({32: 'space', 0xE000: 'marker'})
glyphs = {}
for name in ['.notdef', 'space', 'marker']:
    pen = TTGlyphPen(None)
    if name == 'marker':
        # An asymmetric staircase: a fallback missing-glyph box cannot match it.
        pen.moveTo((0, 0))
        for point in [(900, 0), (900, 200), (600, 200), (600, 500),
                      (300, 500), (300, 800), (0, 800)]:
            pen.lineTo(point)
        pen.closePath()
    glyphs[name] = pen.glyph()
builder.setupGlyf(glyphs)
builder.setupHorizontalMetrics({name: (1000, 0) for name in glyphs})
builder.setupHorizontalHeader(ascent=800, descent=-200)
builder.setupNameTable({'familyName': 'Baander Qualification', 'styleName': 'Regular',
    'uniqueFontIdentifier': 'BaanderQualification-1', 'fullName': 'Baander Qualification',
    'psName': 'BaanderQualification', 'version': 'Version 1.0',
    'copyright': 'Original Baander qualification artwork. CC0-1.0.'})
builder.setupOS2(sTypoAscender=800, sTypoDescender=-200, usWinAscent=800, usWinDescent=200)
builder.setupPost()
builder.setupMaxp()
builder.font['head'].created = builder.font['head'].modified = 2082844800
builder.save(Path(__file__).with_name('qualification.ttf'))
